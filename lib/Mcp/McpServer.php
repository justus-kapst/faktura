<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\MappingRequiredException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mcp\Tools\AccountingTools;
use OCA\Faktura\Mcp\Tools\BackupTools;
use OCA\Faktura\Mcp\Tools\BankTools;
use OCA\Faktura\Mcp\Tools\CashBookTools;
use OCA\Faktura\Mcp\Tools\DocumentTools;
use OCA\Faktura\Mcp\Tools\ExpenseTools;
use OCA\Faktura\Mcp\Tools\InboxTools;
use OCA\Faktura\Mcp\Tools\MasterDataTools;
use OCA\Faktura\Mcp\Tools\PaymentTools;
use OCA\Faktura\Mcp\Tools\RecurringTools;
use OCA\Faktura\Mcp\Tools\SepaTools;
use OCA\Faktura\Mcp\Tools\SettingsTools;
use OCA\Faktura\Payment\Import\CsvPresets;
use OCA\Faktura\Payment\Import\ImportException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ImportMessageTranslator;
use OCA\Faktura\Service\LockService;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Model Context Protocol server (JSON-RPC 2.0) of Faktura.
 *
 * MCP lets AI assistants such as Claude call "tools" of an application.
 * This class handles the protocol messages; McpController handles HTTP and
 * authentication. The server is stateless: every request carries everything
 * needed, so no MCP session is kept.
 *
 * It speaks both protocol eras:
 *  - up to 2025-11-25: client sends `initialize` first, then requests
 *  - 2026-07-28: no handshake, every request carries its protocol version in
 *    params._meta, results carry `resultType`
 */
class McpServer {
	/** Versions with the initialize handshake, newest first */
	public const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
	/** Versions with per-request version in _meta */
	public const MODERN_VERSIONS = ['2026-07-28'];

	private const META_VERSION = 'io.modelcontextprotocol/protocolVersion';
	private const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

	private const INSTRUCTIONS = <<<'TEXT'
		Faktura is invoicing and simple bookkeeping in Nextcloud (Austria and Germany).
		- Start with list_companies; most tools take a companyId, which may be left out when the user has only one company.
		- Money totals in results (netTotal, grossTotal, paidTotal, openAmount, amounts in reports) are integer cents.
		- Quantities, prices and percentages in document lines are decimal strings, e.g. "12.50"; dates are YYYY-MM-DD.
		- Documents have type quote, invoice or credit_note. Drafts can be changed; finalized documents are immutable and are corrected with a credit note.
		- Some tools may be switched off by the Nextcloud admin; only the tools listed are available.
		- Before finalizing or sending anything, show the user what will happen and ask for confirmation.
		TEXT;

	/** @var array<string, Tool>|null */
	private ?array $tools = null;

	public function __construct(
		private McpSettings $settings,
		private CompanyService $companies,
		private IAppManager $appManager,
		private LoggerInterface $logger,
		private ImportMessageTranslator $importMessages,
		private DocumentTools $documentTools,
		private MasterDataTools $masterDataTools,
		private PaymentTools $paymentTools,
		private ExpenseTools $expenseTools,
		private RecurringTools $recurringTools,
		private BankTools $bankTools,
		private SepaTools $sepaTools,
		private AccountingTools $accountingTools,
		private SettingsTools $settingsTools,
		private InboxTools $inboxTools,
		private BackupTools $backupTools,
		private CashBookTools $cashBookTools,
	) {
	}

	/**
	 * Handles one JSON-RPC message (or a batch of the legacy protocol).
	 *
	 * @return array{status: int, body: array<mixed>|null} body null = 202 Accepted without body
	 */
	public function handle(mixed $payload, string $userId): array {
		if (is_array($payload) && array_is_list($payload) && $payload !== []) {
			$responses = [];
			foreach ($payload as $message) {
				$response = $this->handle($message, $userId)['body'];
				if ($response !== null) {
					$responses[] = $response;
				}
			}
			return ['status' => $responses === [] ? 202 : 200, 'body' => $responses === [] ? null : $responses];
		}
		if (!is_array($payload) || ($payload['jsonrpc'] ?? null) !== '2.0') {
			return self::error(null, new McpException(McpException::INVALID_REQUEST, 'Invalid JSON-RPC message', null, 400));
		}
		$id = $payload['id'] ?? null;
		$method = $payload['method'] ?? null;
		if (!is_string($method) || !array_key_exists('id', $payload)) {
			// Notifications (initialized, cancelled, …) and responses need no answer
			return ['status' => 202, 'body' => null];
		}
		$params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
		try {
			$modern = $this->modernVersion($params);
			$result = $this->dispatch($method, $params, $userId, $modern !== null);
			if ($modern !== null) {
				$result = ['resultType' => 'complete'] + $result;
				$result['_meta'] = [self::META_SERVER_INFO => $this->serverInfo()];
			}
			return ['status' => 200, 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? (object)[] : $result]];
		} catch (McpException $e) {
			return self::error($id, $e);
		}
	}

	/** Protocol version of a 2026+ request, null for the legacy protocol. */
	private function modernVersion(array $params): ?string {
		$version = $params['_meta'][self::META_VERSION] ?? null;
		if ($version === null) {
			return null;
		}
		if (!in_array($version, self::MODERN_VERSIONS, true)) {
			throw new McpException(McpException::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
				'supported' => [...self::MODERN_VERSIONS, ...self::LEGACY_VERSIONS],
				'requested' => is_string($version) ? $version : '',
			], 400);
		}
		return $version;
	}

	/** @return array<string, mixed> */
	private function dispatch(string $method, array $params, string $userId, bool $modern): array {
		return match ($method) {
			'initialize' => $this->initialize($params),
			'server/discover' => [
				'supportedVersions' => [...self::MODERN_VERSIONS, ...self::LEGACY_VERSIONS],
				'capabilities' => ['tools' => (object)[]],
				'instructions' => self::INSTRUCTIONS,
				'ttlMs' => 60000,
				'cacheScope' => 'private',
			],
			'ping' => [],
			'tools/list' => ['tools' => array_values(array_map(static fn (Tool $t): array => $t->describe(), $this->enabledTools()))]
				+ ($modern ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : []),
			'tools/call' => $this->callTool($params, $userId),
			'resources/list' => ['resources' => []] + ($modern ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : []),
			'resources/templates/list' => ['resourceTemplates' => []] + ($modern ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : []),
			'prompts/list' => ['prompts' => []] + ($modern ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : []),
			default => throw new McpException(McpException::METHOD_NOT_FOUND, 'Method not found: ' . $method, null, $modern ? 404 : 200),
		};
	}

	/** @return array<string, mixed> */
	private function initialize(array $params): array {
		$requested = $params['protocolVersion'] ?? null;
		return [
			// Answer with the client's version if supported, else our newest
			'protocolVersion' => in_array($requested, self::LEGACY_VERSIONS, true) ? $requested : self::LEGACY_VERSIONS[0],
			'capabilities' => ['tools' => ['listChanged' => false]],
			'serverInfo' => $this->serverInfo(),
			'instructions' => self::INSTRUCTIONS,
		];
	}

	/** @return array<string, mixed> */
	private function callTool(array $params, string $userId): array {
		$name = $params['name'] ?? null;
		$tool = is_string($name) ? ($this->enabledTools()[$name] ?? null) : null;
		if ($tool === null) {
			$known = is_string($name) && isset($this->allTools()[$name]);
			throw new McpException(McpException::INVALID_PARAMS, $known
				? sprintf('Tool %s is switched off in the Faktura admin settings', $name)
				: sprintf('Unknown tool: %s', is_string($name) ? $name : ''));
		}
		$arguments = $params['arguments'] ?? [];
		if (!is_array($arguments)) {
			throw new McpException(McpException::INVALID_PARAMS, 'arguments must be an object');
		}
		if ($tool->readOnly) {
			// An empty filter is none; automations send their empty fields like that
			$arguments = array_filter($arguments, static fn (mixed $value): bool => $value !== '');
		}
		$args = new Args($arguments, fn (): ?int => $this->defaultCompany($userId));
		try {
			$errors = Schema::errors($tool->inputSchema, $arguments);
			if ($errors !== []) {
				throw new ValidationException($errors);
			}
			$result = ($tool->handler)($args, $userId);
		} catch (ValidationException $e) {
			return self::toolError(['error' => 'validation', 'message' => $e->getMessage(), 'fields' => $e->errors]);
		} catch (ForbiddenException $e) {
			return self::toolError(['error' => 'forbidden', 'message' => $e->getMessage()]);
		} catch (DoesNotExistException) {
			return self::toolError(['error' => 'not_found', 'message' => 'Not found']);
		} catch (FinalizationException|EInvoiceException $e) {
			return self::toolError(['error' => $e->reason, 'message' => $e->getMessage(), 'missing' => $e->fields]);
		} catch (LockedException) {
			return self::toolError(['error' => 'locked', 'message' => LockService::LOCKED]);
		} catch (MappingRequiredException $e) {
			return self::toolError(['error' => 'mapping_required', 'message' => $e->getMessage() . ' Call the tool again with "mapping".',
				'delimiter' => $e->delimiter, 'preview' => array_slice($e->preview, 0, 5), 'presets' => CsvPresets::list()]);
		} catch (ImportException $e) {
			return self::toolError(['error' => 'import', 'message' => $this->importMessages->exception($e)]);
		} catch (Throwable $e) {
			$this->logger->error('MCP tool {tool} failed', ['tool' => $tool->name, 'exception' => $e]);
			return self::toolError(['error' => 'internal', 'message' => 'The tool failed. Details are in the Nextcloud log.']);
		}
		if ($result instanceof ToolResult) {
			return ['content' => [self::json($result->data), ...$result->content], 'isError' => false];
		}
		return ['content' => [self::json($result)], 'isError' => false];
	}

	/** @return array<string, Tool> tools of the enabled groups, by name */
	public function enabledTools(): array {
		$groups = $this->settings->enabledGroups();
		return array_filter($this->allTools(), static fn (Tool $t): bool => in_array($t->group, $groups, true));
	}

	/** @return array<string, Tool> */
	public function allTools(): array {
		if ($this->tools === null) {
			$this->tools = [];
			$providers = [$this->documentTools, $this->masterDataTools, $this->paymentTools, $this->expenseTools,
				$this->recurringTools, $this->bankTools, $this->sepaTools, $this->accountingTools, $this->settingsTools, $this->inboxTools, $this->backupTools, $this->cashBookTools];
			foreach ($providers as $provider) {
				foreach ($provider->tools() as $tool) {
					$this->tools[$tool->name] = $tool;
				}
			}
		}
		return $this->tools;
	}

	private function defaultCompany(string $userId): ?int {
		$memberships = $this->companies->listForUser($userId);
		return count($memberships) === 1 ? (int)$memberships[0]['company']->getId() : null;
	}

	/** @return array{name: string, title: string, version: string} */
	private function serverInfo(): array {
		return ['name' => Application::APP_ID, 'title' => 'Faktura', 'version' => $this->appManager->getAppVersion(Application::APP_ID)];
	}

	/** @return array{type: string, text: string} */
	private static function json(mixed $data): array {
		return ['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
	}

	/** @return array<string, mixed> */
	private static function toolError(array $error): array {
		return ['content' => [self::json($error)], 'isError' => true];
	}

	/** @return array{status: int, body: array<string, mixed>} */
	private static function error(mixed $id, McpException $e): array {
		$error = ['code' => $e->getCode(), 'message' => $e->getMessage()];
		if ($e->data !== null) {
			$error['data'] = $e->data;
		}
		return ['status' => $e->httpStatus, 'body' => ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error]];
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mcp;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolResult;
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
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ImportMessageTranslator;
use OCP\App\IAppManager;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class McpServerTest extends TestCase {
	/** @var list<string> */
	private array $groups = ['read', 'drafts'];
	/** @var list<array{0: array<string, mixed>, 1: string}> */
	private array $calls = [];

	private function server(int $companies = 1): McpServer {
		$settings = $this->createMock(McpSettings::class);
		$settings->method('enabledGroups')->willReturnCallback(fn () => $this->groups);
		$company = new Company();
		$company->setId(7);
		$companyService = $this->createMock(CompanyService::class);
		$companyService->method('listForUser')->willReturn(array_fill(0, $companies, ['company' => $company, 'role' => 'owner']));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.5.0');

		$documents = $this->createMock(DocumentTools::class);
		$documents->method('tools')->willReturn([
			new Tool('echo', 'read', 'Echo', 'Returns the arguments', Schema::company(['text' => Schema::string('Text')]),
				function (Args $a, string $user): array {
					$this->calls[] = [$a->all(), $user];
					return ['companyId' => $a->companyId(), 'text' => $a->optString('text'), 'user' => $user];
				}, readOnly: true),
			new Tool('lines', 'read', 'Lines', 'Takes lines', Schema::object([
				'id' => Schema::int('ID'),
				'kind' => Schema::string('Kind', ['a', 'b']),
				'kinds' => Schema::array(Schema::string('Kind', ['a', 'b']), 'Kinds'),
				'day' => Schema::date('Day'),
				'lines' => Schema::array(Schema::object(['name' => Schema::string('Name'), 'price' => Schema::decimal('Price')], ['name']), 'Lines'),
				'settings' => ['type' => 'object', 'description' => 'Free form'],
			], ['id']), fn (Args $a) => $a->all()),
			new Tool('fail', 'drafts', 'Fail', 'Always invalid', Schema::object(),
				fn () => throw new ValidationException(['name' => 'Required'])),
			new Tool('locked', 'documents', 'Locked', 'Needs a file that is in use', Schema::object(),
				fn () => throw new LockedException('files/123')),
			new Tool('pdf', 'read', 'Pdf', 'Returns a file', Schema::object(),
				fn () => ToolResult::file('faktura://x/a.pdf', 'application/pdf', '%PDF', ['filename' => 'a.pdf'])),
			new Tool('finalize', 'documents', 'Finalize', 'Off by default', Schema::object(), fn () => ['done' => true]),
		]);
		$empty = fn (string $class) => $this->emptyProvider($class);
		return new McpServer($settings, $companyService, $apps, new NullLogger(), $this->createMock(ImportMessageTranslator::class), $documents,
			$empty(MasterDataTools::class), $empty(PaymentTools::class), $empty(ExpenseTools::class), $empty(RecurringTools::class),
			$empty(BankTools::class), $empty(SepaTools::class), $empty(AccountingTools::class), $empty(SettingsTools::class), $empty(InboxTools::class), $empty(BackupTools::class), $empty(CashBookTools::class));
	}

	private function emptyProvider(string $class): object {
		$mock = $this->createMock($class);
		$mock->method('tools')->willReturn([]);
		return $mock;
	}

	private static function request(string $method, array $params = [], int|string|null $id = 1): array {
		return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
	}

	public function testInitializeAnswersWithTheClientVersionIfSupported(): void {
		$result = $this->server()->handle(self::request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => []]), 'alice');
		self::assertSame(200, $result['status']);
		self::assertSame('2025-06-18', $result['body']['result']['protocolVersion']);
		self::assertSame('faktura', $result['body']['result']['serverInfo']['name']);
		self::assertSame('0.5.0', $result['body']['result']['serverInfo']['version']);
		self::assertArrayHasKey('tools', $result['body']['result']['capabilities']);
	}

	public function testInitializeFallsBackToNewestLegacyVersion(): void {
		$result = $this->server()->handle(self::request('initialize', ['protocolVersion' => '1999-01-01']), 'alice');
		self::assertSame(McpServer::LEGACY_VERSIONS[0], $result['body']['result']['protocolVersion']);
	}

	public function testNotificationsAreAcceptedWithoutBody(): void {
		$result = $this->server()->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], 'alice');
		self::assertSame(['status' => 202, 'body' => null], $result);
	}

	public function testInvalidMessage(): void {
		$result = $this->server()->handle(['id' => 1, 'method' => 'ping'], 'alice');
		self::assertSame(400, $result['status']);
		self::assertSame(-32600, $result['body']['error']['code']);
	}

	public function testUnknownMethod(): void {
		$result = $this->server()->handle(self::request('sampling/createMessage'), 'alice');
		self::assertSame(-32601, $result['body']['error']['code']);
	}

	public function testToolsListOnlyShowsEnabledGroups(): void {
		$tools = $this->server()->handle(self::request('tools/list'), 'alice')['body']['result']['tools'];
		self::assertSame(['echo', 'lines', 'fail', 'pdf'], array_column($tools, 'name'));
		self::assertTrue($tools[0]['annotations']['readOnlyHint']);
		self::assertSame('object', $tools[0]['inputSchema']['type']);

		$this->groups = ['read', 'drafts', 'documents'];
		$tools = $this->server()->handle(self::request('tools/list'), 'alice')['body']['result']['tools'];
		self::assertContains('finalize', array_column($tools, 'name'));
	}

	public function testDisabledToolCannotBeCalled(): void {
		$result = $this->server()->handle(self::request('tools/call', ['name' => 'finalize', 'arguments' => []]), 'alice');
		self::assertSame(-32602, $result['body']['error']['code']);
		self::assertStringContainsString('switched off', $result['body']['error']['message']);

		$result = $this->server()->handle(self::request('tools/call', ['name' => 'nope']), 'alice');
		self::assertStringContainsString('Unknown tool', $result['body']['error']['message']);
	}

	public function testToolCallRunsAsTheUserAndDefaultsTheCompany(): void {
		$result = $this->server()->handle(self::request('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hi']]), 'alice');
		self::assertFalse($result['body']['result']['isError']);
		self::assertSame(['companyId' => 7, 'text' => 'hi', 'user' => 'alice'], json_decode($result['body']['result']['content'][0]['text'], true));
	}

	public function testCompanyIsRequiredWithSeveralCompanies(): void {
		$result = $this->server(2)->handle(self::request('tools/call', ['name' => 'echo', 'arguments' => []]), 'alice');
		self::assertTrue($result['body']['result']['isError']);
		$error = json_decode($result['body']['result']['content'][0]['text'], true);
		self::assertSame('validation', $error['error']);
		self::assertArrayHasKey('companyId', $error['fields']);
	}

	/** A misspelled or missing key must not be ignored: the call would succeed with other data than meant. */
	public function testArgumentsAreCheckedAgainstTheSchema(): void {
		$call = function (array $arguments): array {
			$result = $this->server()->handle(self::request('tools/call', ['name' => 'lines', 'arguments' => $arguments]), 'alice')['body']['result'];
			return [$result['isError'], json_decode($result['content'][0]['text'], true)];
		};
		[$error, $body] = $call(['ID' => 5, 'lines' => [['name' => 'A'], ['prize' => 3], 'x']]);
		self::assertTrue($error);
		self::assertSame('validation', $body['error']);
		self::assertSame([
			'id' => 'Required',
			'ID' => 'Unknown field. Allowed: id, kind, kinds, day, lines, settings',
			'lines.1.name' => 'Required',
			'lines.1.prize' => 'Unknown field. Allowed: name, price',
			'lines.2' => 'Must be an object',
		], $body['fields']);
		self::assertSame(['id' => 'Required'], $call(['id' => null])[1]['fields']);

		self::assertSame([
			'kind' => 'Invalid value. Allowed: a, b',
			'kinds.1' => 'Invalid value. Allowed: a, b',
			'day' => 'Invalid date. Expected: YYYY-MM-DD',
			'lines' => 'Must be a list',
		], $call(['id' => 5, 'kind' => 'c', 'kinds' => ['a', 'A'], 'day' => '24.12.2026', 'lines' => 'x'])[1]['fields']);
		$empty = ['id' => 5, 'kind' => '', 'kinds' => null, 'day' => ''];
		self::assertSame([false, $empty], $call($empty));

		$valid = ['id' => 5, 'kind' => 'a', 'kinds' => ['a', 'b'], 'day' => '2026-12-24', 'lines' => [['name' => 'A', 'price' => '1.5'], ['name' => 'B', 'price' => null]], 'settings' => ['any' => ['thing' => 1]]];
		self::assertSame([false, $valid], $call($valid));
		self::assertSame([false, ['id' => 5]], $call(['id' => 5]));
	}

	public function testDomainErrorsBecomeToolErrors(): void {
		$result = $this->server()->handle(self::request('tools/call', ['name' => 'fail', 'arguments' => []]), 'alice');
		self::assertTrue($result['body']['result']['isError']);
		self::assertSame(['name' => 'Required'], json_decode($result['body']['result']['content'][0]['text'], true)['fields']);
	}

	public function testLockedFileCanBeTriedAgain(): void {
		$this->groups = ['documents'];
		$result = $this->server()->handle(self::request('tools/call', ['name' => 'locked']), 'alice')['body']['result'];
		self::assertTrue($result['isError']);
		$error = json_decode($result['content'][0]['text'], true);
		self::assertSame('locked', $error['error']);
		self::assertStringContainsString('try again in a minute', $error['message']);
	}

	public function testFilesAreEmbeddedResources(): void {
		$content = $this->server()->handle(self::request('tools/call', ['name' => 'pdf']), 'alice')['body']['result']['content'];
		self::assertSame('resource', $content[1]['type']);
		self::assertSame('application/pdf', $content[1]['resource']['mimeType']);
		self::assertSame('%PDF', base64_decode($content[1]['resource']['blob']));
	}

	public function testModernRequestsCarryResultTypeAndCacheHints(): void {
		$meta = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']];
		$result = $this->server()->handle(self::request('tools/list', $meta), 'alice')['body']['result'];
		self::assertSame('complete', $result['resultType']);
		self::assertSame('private', $result['cacheScope']);
		self::assertIsInt($result['ttlMs']);
		self::assertSame('faktura', $result['_meta']['io.modelcontextprotocol/serverInfo']['name']);

		$discover = $this->server()->handle(self::request('server/discover', $meta), 'alice')['body']['result'];
		self::assertContains('2026-07-28', $discover['supportedVersions']);
		self::assertContains('2025-06-18', $discover['supportedVersions']);
	}

	public function testUnsupportedModernVersion(): void {
		$meta = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099-01-01']];
		$result = $this->server()->handle(self::request('tools/list', $meta), 'alice');
		self::assertSame(400, $result['status']);
		self::assertSame(-32022, $result['body']['error']['code']);
		self::assertSame('2099-01-01', $result['body']['error']['data']['requested']);
	}

	public function testBatch(): void {
		$result = $this->server()->handle([self::request('ping', [], 1), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], self::request('ping', [], 2)], 'alice');
		self::assertSame([1, 2], array_column($result['body'], 'id'));
	}

	public function testEmptyResultIsAnObject(): void {
		$body = $this->server()->handle(self::request('ping'), 'alice')['body'];
		self::assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', json_encode($body));
	}
}

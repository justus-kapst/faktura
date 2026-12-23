<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Controller;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Controller\DocumentController;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Calls every route below /api/companies/{companyId} as a user who is not a
 * member of the company. New routes are covered automatically.
 */
final class CompanyAccessTest extends TestCase {
	private const OWNER = 'faktura-access-owner';
	private const OUTSIDER = 'faktura-access-outsider';

	/** Routes that reject the empty test request before looking at the company. */
	private const INVALID_REQUEST_FIRST = [
		'BankController::upload', 'BankController::previewUpload', 'BankController::confirm', 'ExpenseController::upload',
	];

	private int $companyId;
	private int $invoiceId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::OWNER, self::OUTSIDER] as $uid) {
			if (!$users->userExists($uid)) {
				$users->createUser($uid, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::OWNER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
			'email' => 'office@muster.example', 'phone' => '+43 1 234567',
		])->getId();
		$customerId = Server::get(CustomerService::class)->create(self::OWNER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::OWNER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		$this->invoiceId = (int)$documents->finalize(self::OWNER, $this->companyId, $draft->getId())->getId();
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::OWNER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function login(string $uid): void {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
	}

	/** @return iterable<string, array{class-string, string}> */
	public static function companyRoutes(): iterable {
		foreach (glob(__DIR__ . '/../../../lib/Controller/*Controller.php') ?: [] as $path) {
			/** @var class-string $class */
			$class = 'OCA\\Faktura\\Controller\\' . basename($path, '.php');
			foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				foreach ($method->getAttributes(FrontpageRoute::class) as $attribute) {
					if (str_contains((string)($attribute->getArguments()['url'] ?? ''), '{companyId}')) {
						yield basename($path, '.php') . '::' . $method->getName() => [$class, $method->getName()];
					}
				}
			}
		}
	}

	public function testRoutesAreFound(): void {
		$routes = array_keys(iterator_to_array(self::companyRoutes()));
		self::assertGreaterThan(100, count($routes));
		self::assertContains('DocumentController::xml', $routes);
	}

	/** @param class-string $class */
	#[DataProvider('companyRoutes')]
	public function testOutsiderGetsNoAccess(string $class, string $method): void {
		$this->login(self::OUTSIDER);
		$arguments = [];
		foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
			$arguments[] = match (true) {
				$parameter->getName() === 'companyId' => $this->companyId,
				$parameter->getName() === 'year' => 2026,
				$parameter->getName() === 'period' => '01',
				$parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
				(string)$parameter->getType() === 'int' => $this->invoiceId,
				default => 'x',
			};
		}
		$status = Server::get($class)->$method(...$arguments)->getStatus();
		$route = substr($class, strrpos($class, '\\') + 1) . '::' . $method;
		self::assertSame(in_array($route, self::INVALID_REQUEST_FIRST, true) ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_FORBIDDEN, $status);
	}

	public function testOnlyMembersCanDownloadTheInvoiceXml(): void {
		$controller = Server::get(DocumentController::class);
		$audit = Server::get(AuditLogEntryMapper::class);

		$this->login(self::OUTSIDER);
		$before = $audit->findLatest($this->companyId)?->getId();
		self::assertSame(Http::STATUS_FORBIDDEN, $controller->xml($this->companyId, $this->invoiceId)->getStatus());
		// Nothing was archived on behalf of the outsider either
		self::assertSame($before, $audit->findLatest($this->companyId)?->getId());

		$this->login(self::OWNER);
		$response = $controller->xml($this->companyId, $this->invoiceId);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertStringContainsString('AT611904300234573201', $response->render());
		$file = Server::get(DocumentExportService::class)->export($this->companyId, $this->invoiceId, self::OWNER)['xml'];
		self::assertSame($file->getContent(), $response->render());
	}
}

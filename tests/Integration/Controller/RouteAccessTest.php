<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Controller;

use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\MemberService;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Calls every route of a company as somebody who must not get in. The
 * routes are read from the controllers, so a new one is covered without
 * being added here. The ids do not exist: a route that looks something up
 * before it checks the membership answers "not found" and fails the test.
 */
final class RouteAccessTest extends TestCase {
	private const OWNER = 'faktura-route-owner';
	private const VIEWER = 'faktura-route-viewer';
	private const OUTSIDER = 'faktura-route-outsider';
	private const TABLES = ['faktura_audit_log', 'faktura_company_users', 'faktura_number_ranges'];

	/** Not a GET, but changes nothing in the company */
	private const VIEWER_MAY = [
		'DesignController::storePreview',
		'ExpenseController::travelAllowance',
		// Looks the invoice up first; an existing draft is refused by DocumentService::finalize()
		'DocumentController::finalize',
	];

	/** These answer "file missing" (or "allocations missing") before anything else; see testUploadsAreRefused() */
	private const NEED_CONTENT = [
		'BankController::upload', 'BankController::previewUpload', 'BankController::confirm', 'ExpenseController::upload',
	];

	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::OWNER, self::VIEWER, self::OUTSIDER] as $uid) {
			if (!$users->userExists($uid)) {
				$users->createUser($uid, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::OWNER, ['name' => 'Muster IT e.U.', 'countryCode' => 'AT'])->getId();
		Server::get(MemberService::class)->add(self::OWNER, $this->companyId, self::VIEWER, 'viewer');
	}

	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
	}

	/** @return array<string, array{class-string, string, string}> controller, method, verb */
	public static function companyRoutes(): array {
		$routes = [];
		foreach (glob(dirname(__DIR__, 3) . '/lib/Controller/*Controller.php') ?: [] as $file) {
			$short = basename($file, '.php');
			$class = 'OCA\\Faktura\\Controller\\' . $short;
			foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
				foreach ($method->getAttributes(FrontpageRoute::class) as $attribute) {
					$route = $attribute->newInstance()->toArray();
					if (str_contains($route['url'], '{companyId}')) {
						$routes[$short . '::' . $method->getName()] = [$class, $method->getName(), $route['verb']];
					}
				}
			}
		}
		return $routes;
	}

	public function testRoutesAreFound(): void {
		self::assertGreaterThan(150, count(self::companyRoutes()));
	}

	/** @param class-string $class */
	#[DataProvider('companyRoutes')]
	public function testNonMemberIsRefused(string $class, string $method, string $verb): void {
		self::assertSame(in_array(self::route($class, $method), self::NEED_CONTENT, true) ? 422 : 403, $this->call(self::OUTSIDER, $class, $method), $verb);
	}

	/** @param class-string $class */
	#[DataProvider('companyRoutes')]
	public function testViewerCannotWrite(string $class, string $method, string $verb): void {
		$status = $this->call(self::VIEWER, $class, $method);
		if (in_array(self::route($class, $method), self::NEED_CONTENT, true)) {
			self::assertSame(422, $status);
		} elseif ($verb !== 'GET' && !in_array(self::route($class, $method), self::VIEWER_MAY, true)) {
			self::assertSame(403, $status);
		} else {
			self::assertLessThan(500, $status);
		}
	}

	/** The services behind the routes that need content first. */
	public function testUploadsAreRefused(): void {
		$calls = [
			fn (string $u) => Server::get(BankImportService::class)->import($u, $this->companyId, 'x.csv', 'x'),
			fn (string $u) => Server::get(BankImportService::class)->preview($u, $this->companyId, 'x'),
			fn (string $u) => Server::get(BankImportService::class)->confirm($u, $this->companyId, 999999999, []),
			fn (string $u) => Server::get(CashBookService::class)->storeReceipt($u, $this->companyId, 'x.pdf', '%PDF'),
			fn (string $u) => Server::get(ExpenseImportService::class)->upload($u, $this->companyId, 'x.pdf', '%PDF'),
		];
		foreach ([self::OUTSIDER, self::VIEWER] as $user) {
			foreach ($calls as $i => $call) {
				try {
					$call($user);
					self::fail($user . ' got through call ' . $i);
				} catch (ForbiddenException) {
					$this->addToAssertionCount(1);
				}
			}
		}
	}

	private static function route(string $class, string $method): string {
		return substr((string)strrchr($class, '\\'), 1) . '::' . $method;
	}

	/** @param class-string $class */
	private function call(string $userId, string $class, string $method): int {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($userId));
		$arguments = [];
		foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
			$arguments[] = match (true) {
				$parameter->getName() === 'companyId' => $this->companyId,
				// The routes accept four digits only; PostgreSQL refuses a year beyond its range
				$parameter->getName() === 'year' => 2026,
				$parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
				(string)$parameter->getType() === 'int' => 999999999,
				(string)$parameter->getType() === 'array' => [],
				(string)$parameter->getType() === 'bool' => false,
				default => '2026-01',
			};
		}
		return Server::get($class)->$method(...$arguments)->getStatus();
	}
}

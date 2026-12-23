<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\BankSyncProvider;
use OCA\Faktura\BankSync\EnableBanking\EnableBankingProvider;
use OCA\Faktura\BankSync\EnableBanking\TransactionMapper;
use OCA\Faktura\BankSync\ProviderCredentials;
use OCA\Faktura\BankSync\ProviderRegistry;
use OCA\Faktura\BankSync\ProviderSession;
use OCA\Faktura\BankSync\PsuContext;
use OCA\Faktura\BankSync\RemoteAccount;
use OCA\Faktura\BankSync\TransactionPage;
use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\BankConnection;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankStatement;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BankAccountService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\BankSyncService;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** A bank data provider that answers from memory. */
final class FakeBankProvider implements BankSyncProvider {
	public ?string $state = null;
	/** @var list<array<string, mixed>> raw transactions in the Enable Banking format */
	public array $transactions = [];
	public ?BankSyncException $fail = null;
	/** @var list<array{string, ?PsuContext}> */
	public array $calls = [];

	public function id(): string {
		return 'enablebanking';
	}

	public function name(): string {
		return 'Enable Banking';
	}

	public function application(ProviderCredentials $credentials): array {
		return ['name' => 'Test', 'environment' => 'PRODUCTION', 'active' => true, 'redirectUrls' => []];
	}

	public function institutions(ProviderCredentials $credentials, string $country): array {
		return [['name' => 'N26', 'country' => 'DE', 'logo' => null, 'psuTypes' => ['business', 'personal'], 'maxConsentDays' => 180, 'beta' => false, 'bic' => null]];
	}

	public function startAuthorization(ProviderCredentials $credentials, string $institution, string $country, string $psuType, string $redirectUrl, string $state, int $validUntil, string $language = 'de'): string {
		$this->state = $state;
		return 'https://bank.example/login';
	}

	public function completeAuthorization(ProviderCredentials $credentials, string $code): ProviderSession {
		return new ProviderSession('session-' . $code, time() + 180 * 86400, [
			new RemoteAccount('uid-main', BankSyncServiceTest::IBAN, 'Geschäftskonto', 'EUR'),
			new RemoteAccount('uid-space', 'DE02120300000000202051', 'Space', 'EUR'),
		]);
	}

	public function transactions(ProviderCredentials $credentials, string $sessionId, string $accountUid, ?string $accountIban, string $dateFrom, ?PsuContext $psu = null): TransactionPage {
		$this->calls[] = [$accountUid, $psu];
		if ($this->fail !== null) {
			throw $this->fail;
		}
		$list = array_values(array_filter(array_map(static fn (array $t) => TransactionMapper::map($t, $accountIban), $this->transactions)));
		return new TransactionPage($list, count($this->transactions) - count($list));
	}

	public function deleteSession(ProviderCredentials $credentials, string $sessionId): void {
	}
}

/**
 * Bank sync against the real database, with a fake provider: connecting,
 * account assignment, import with automatic booking, duplicates, consent
 * expiry.
 */
final class BankSyncServiceTest extends TestCase {
	public const IBAN = 'DE89370400440532013000';
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments', 'faktura_bank_connections',
		'faktura_sepa_run_items', 'faktura_sepa_runs', 'faktura_bank_entries', 'faktura_bank_imports', 'faktura_bank_accounts', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-banksync-test';

	private FakeBankProvider $fake;
	private BankSyncService $sync;
	private DocumentService $documents;
	private int $companyId;
	private int $customerId;
	private int $accountId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->fake = new FakeBankProvider();
		$registry = new ProviderRegistry(Server::get(EnableBankingProvider::class));
		$registry->add($this->fake);
		$this->sync = new BankSyncService(
			Server::get(CompanyAccess::class), Server::get(CompanyMapper::class), Server::get(BankConnectionMapper::class),
			Server::get(BankAccountMapper::class), Server::get(BankImportService::class), $registry, Server::get(ICrypto::class),
			Server::get(ISecureRandom::class), Server::get(ITimeFactory::class), Server::get(IURLGenerator::class),
			Server::get(INotificationManager::class), Server::get(ICacheFactory::class), Server::get(IDBConnection::class),
			Server::get(AuditLogService::class), Server::get(LoggerInterface::class),
		);
		$this->documents = Server::get(DocumentService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Sync Test GmbH', 'countryCode' => 'DE', 'vatId' => 'DE123456789',
			'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'DE', 'city' => 'Hamburg', 'postalCode' => '20095',
		])->getId();
		$this->accountId = (int)Server::get(BankAccountService::class)->create(self::USER, $this->companyId, ['name' => 'N26', 'iban' => self::IBAN])->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function invoice(string $net): Document {
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $net, 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function reload(Document $d): Document {
		return $this->documents->get(self::USER, $this->companyId, $d->getId())['document'];
	}

	/** @return array<string, mixed> */
	private static function tx(string $ref, string $amount, string $text, string $indicator = 'CRDT', string $name = 'Beispiel GmbH'): array {
		return [
			'entry_reference' => $ref, 'transaction_amount' => ['currency' => 'EUR', 'amount' => $amount],
			'credit_debit_indicator' => $indicator, 'status' => 'BOOK', 'booking_date' => gmdate('Y-m-d'),
			'debtor' => ['name' => $name], 'creditor' => ['name' => 'Vermieter'], 'remittance_information' => [$text],
		];
	}

	private function enable(bool $autoMatch = true): void {
		$view = $this->sync->saveSettings(self::USER, $this->companyId, [
			'enabled' => true, 'applicationId' => 'cf589be3-3755-465b-a8df-a90a16a31403', 'autoMatch' => $autoMatch,
			'privateKey' => \OCA\Faktura\Tests\Unit\BankSync\JwtTest::key(),
		]);
		self::assertTrue($view['hasKey']);
		self::assertStringNotContainsString('PRIVATE KEY', (string)json_encode($view));
		self::assertStringEndsWith('/apps/faktura/bank-sync/callback', $view['redirectUrl']);
	}

	private function connect(): int {
		$started = $this->sync->connect(self::USER, $this->companyId, 'N26', 'DE', 'business');
		self::assertSame('https://bank.example/login', $started['url']);
		self::assertSame('pending', $started['connection']['status']);
		self::assertSame($this->companyId, $this->sync->complete(self::USER, (string)$this->fake->state, 'abc', null, null, new PsuContext('203.0.113.5', 'Firefox')));
		return (int)$started['connection']['id'];
	}

	private function connection(int $id): BankConnection {
		return Server::get(BankConnectionMapper::class)->findInCompany($this->companyId, $id);
	}

	public function testConnectSyncAndBookClearPayments(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$a = $this->invoice('100');  // 119.00
		$b = $this->invoice('50');   // 59.50
		$this->enable();
		$this->fake->transactions = [
			self::tx('E1', '119.00', 'Rechnung ' . $a->getNumber()),
			self::tx('E2', '20.00', 'Anzahlung ' . $b->getNumber()),
			self::tx('E3', '77.00', 'Irgendwas', 'CRDT', 'Fremd'),
			self::tx('E4', '800.00', 'Miete', 'DBIT'),
			['status' => 'PDNG'] + self::tx('E5', '5.00', 'vorgemerkt'),
		];
		$id = $this->connect();

		$connection = $this->connection($id);
		self::assertSame('active', $connection->getStatus());
		self::assertSame('session-abc', $connection->getSessionId());
		self::assertNull($connection->getAuthState());
		$accounts = $connection->accountList();
		// The account with the known IBAN is assigned, the other one is not synced
		self::assertSame($this->accountId, $accounts[0]['bankAccountId']);
		self::assertNull($accounts[1]['bankAccountId']);
		// Synced right after connecting, with the user present
		self::assertEquals([['uid-main', new PsuContext('203.0.113.5', 'Firefox')]], $this->fake->calls);
		$result = json_decode((string)$connection->getLastResult(), true);
		self::assertSame(['fetched' => 4, 'imported' => 4, 'booked' => 2, 'review' => 1, 'open' => 2, 'pending' => 1], array_intersect_key($result, array_flip(['fetched', 'imported', 'booked', 'review', 'open', 'pending'])));
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		self::assertSame('partial', $this->reload($b)->getPaymentStatus());
		self::assertSame(2000, $this->reload($b)->getPaidTotal());

		// Booked automatically, and can be undone
		$bank = Server::get(BankImportService::class);
		$booked = $bank->entries(self::USER, $this->companyId, 'booked');
		self::assertCount(2, $booked);
		self::assertNull($booked[0]['resolvedBy']);
		self::assertSame('enablebanking', $booked[0]['source']);
		$bank->reopen(self::USER, $this->companyId, $booked[0]['id']);
		self::assertCount(3, $bank->entries(self::USER, $this->companyId, 'open'));

		// Fetching again: the same transactions are not imported twice
		$view = $this->sync->syncNow(self::USER, $this->companyId, $id, null);
		self::assertSame(0, $view['connections'][0]['lastResult']['imported']);
		self::assertSame(4, $view['connections'][0]['lastResult']['duplicates']);
	}

	public function testWithoutAutoMatchEverythingWaitsForReview(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$a = $this->invoice('100');
		$this->enable(false);
		$this->fake->transactions = [self::tx('E1', '119.00', 'Rechnung ' . $a->getNumber())];
		$id = $this->connect();
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertSame(1, json_decode((string)$this->connection($id)->getLastResult(), true)['open']);
	}

	public function testAssignAccountsAndAvoidDoubleTargets(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$this->enable();
		$id = $this->connect();
		$c = $this->sync->assignAccounts(self::USER, $this->companyId, $id, [['uid' => 'uid-space', 'bankAccountId' => 'new']]);
		self::assertNotNull($c['accounts'][1]['bankAccountId']);
		self::assertNotSame($this->accountId, $c['accounts'][1]['bankAccountId']);
		$this->expectException(ValidationException::class);
		$this->sync->assignAccounts(self::USER, $this->companyId, $id, [['uid' => 'uid-space', 'bankAccountId' => $this->accountId]]);
	}

	public function testExpiryReminderAndExpiredSession(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$this->enable();
		$id = $this->connect();
		$mapper = Server::get(BankConnectionMapper::class);

		$c = $this->connection($id);
		$c->setValidUntil(time() + 10 * 86400);
		$mapper->update($c);
		$this->sync->runDue();
		self::assertSame('soon', $this->connection($id)->getNotified());
		self::assertSame('active', $this->connection($id)->getStatus());

		// The bank answers that the consent is gone
		$c = $this->connection($id);
		$c->setLastSyncAt(null);
		$mapper->update($c);
		$this->fake->fail = new BankSyncException('Enable Banking: EXPIRED_SESSION: Session is expired', 'expired', 'EXPIRED_SESSION');
		$this->sync->runDue();
		$c = $this->connection($id);
		self::assertSame('expired', $c->getStatus());
		self::assertSame('expired', $c->getNotified());

		// Connecting again renews it and keeps the account assignment
		$this->fake->fail = null;
		$renew = $this->sync->reconnect(self::USER, $this->companyId, $id);
		self::assertTrue($renew['connection']['authorizing']);
		$this->sync->complete(self::USER, (string)$this->fake->state, 'renewed', null, null, null);
		$c = $this->connection($id);
		self::assertSame('active', $c->getStatus());
		self::assertNull($c->getNotified());
		self::assertSame('session-renewed', $c->getSessionId());
		self::assertSame($this->accountId, $c->accountList()[0]['bankAccountId']);
	}

	public function testDeniedConsentAndForeignState(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$this->enable();
		$started = $this->sync->connect(self::USER, $this->companyId, 'N26', 'DE', 'business');
		self::assertNull($this->sync->complete(self::USER, 'unknown-state', 'x', null, null, null));
		try {
			$this->sync->complete('someone-else', (string)$this->fake->state, 'x', null, null, null);
			self::fail('expected ForbiddenException');
		} catch (ForbiddenException) {
		}
		$this->sync->complete(self::USER, (string)$this->fake->state, null, 'access_denied', 'Cancelled by user', null);
		$c = $this->connection((int)$started['connection']['id']);
		self::assertSame('failed', $c->getStatus());
		self::assertStringContainsString('Cancelled by user', (string)$c->getLastError());
	}

	public function testOffByDefault(): void {
		$view = $this->sync->view(self::USER, $this->companyId);
		self::assertFalse($view['settings']['enabled']);
		self::assertFalse($view['hasKey']);
		$this->expectException(ValidationException::class);
		$this->sync->connect(self::USER, $this->companyId, 'N26', 'DE', 'business');
	}

	public function testAReturnDebitIsReportedForReview(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$bank = Server::get(BankImportService::class);
		$statement = new BankStatement([
			new BankTransaction(gmdate('Y-m-d'), Money::ofMinor(-11900), remittanceInfo: 'Rechnung RE-7', source: 'enablebanking'),
			new BankTransaction(gmdate('Y-m-d'), Money::ofMinor(-80000), remittanceInfo: 'Miete', source: 'enablebanking'),
		]);
		$a = $this->invoice('100');
		$db = Server::get(IDBConnection::class);
		$insert = static function (string $table, array $values) use ($db): int {
			$qb = $db->getQueryBuilder();
			$qb->insert($table)->values(array_map(static fn ($v) => $qb->createNamedParameter($v), $values))->executeStatement();
			return $qb->getLastInsertId();
		};
		$day = gmdate('Y-m-d');
		$run = $insert('faktura_sepa_runs', ['company_id' => $this->companyId, 'message_id' => 'T-' . bin2hex(random_bytes(6)), 'collection_date' => $day,
			'pain_version' => 'pain.008.001.08', 'status' => 'created', 'item_count' => 1, 'total' => 11900, 'currency' => 'EUR', 'xml' => 'x',
			'created_by' => self::USER, 'created_at' => 1, 'updated_at' => 1]);
		$insert('faktura_sepa_run_items', ['company_id' => $this->companyId, 'run_id' => $run, 'document_id' => $a->getId(), 'mandate_id' => 1,
			'amount' => 11900, 'end_to_end_id' => 'RE-7', 'sequence_type' => 'RCUR', 'prev_sequence_state' => 'recurring']);
		$account = Server::get(BankAccountMapper::class)->findInCompany($this->companyId, $this->accountId);
		$result = $bank->importSynced(self::USER, $this->companyId, 'Sync', $statement, $account, false);
		self::assertSame(2, $result['open']);
		self::assertSame(1, $result['openIncoming'], 'the return debit needs a decision, the rent does not');
	}

	public function testAFailedFetchIsNoSuccessfulOne(): void {
		require_once __DIR__ . '/../../Unit/BankSync/JwtTest.php';
		$this->enable();
		$id = $this->connect();
		$c = $this->connection($id);
		self::assertNotNull($c->lastSuccessAt());
		// The last success was three days ago; two attempts since then fail
		$success = time() - 3 * 86400;
		$c->setLastResult(json_encode(['successAt' => $success], JSON_THROW_ON_ERROR));
		Server::get(BankConnectionMapper::class)->update($c);
		$this->fake->fail = new BankSyncException('The bank does not answer', 'connect');
		$this->sync->syncNow(self::USER, $this->companyId, $id, null);
		$this->sync->syncNow(self::USER, $this->companyId, $id, null);
		$c = $this->connection($id);
		self::assertGreaterThan($success, $c->getLastSyncAt());
		self::assertSame($success, $c->lastSuccessAt());
	}
}

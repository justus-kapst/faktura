<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\BankConnection;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DunningMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningAutoService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\OpenItems;
use OCA\Faktura\Service\PaymentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DunningAutoServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_dunnings', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users',
		'faktura_bank_connections', 'faktura_bank_entries'];
	private const USER = 'faktura-dunning-auto-test';

	private DocumentService $documents;
	private DunningService $dunning;
	private DunningAutoService $auto;
	private int $companyId;
	private int $customerId;
	/** @var list<IMessage> */
	private array $sent = [];
	/** @var list<string> subjects of notifications */
	private array $notified = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);

		$real = Server::get(IMailer::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturnCallback(fn () => $real->createMessage());
		$mailer->method('createAttachment')->willReturnCallback(fn (...$a) => $real->createAttachment(...$a));
		$mailer->method('validateMailAddress')->willReturnCallback(fn (string $e) => $real->validateMailAddress($e));
		$mailer->method('send')->willReturnCallback(function (IMessage $m): array {
			$this->sent[] = $m;
			return [];
		});
		$mail = new DocumentMailService(
			Server::get(DocumentMapper::class), Server::get(CompanyMapper::class), Server::get(CustomerMapper::class),
			Server::get(CompanyAccess::class), $this->documents, Server::get(DocumentExportService::class),
			Server::get(DocumentPreviewService::class), Server::get(InvoiceDataFactory::class), $mailer,
			Server::get(AuditLogService::class), Server::get(ITimeFactory::class), Server::get(IDBConnection::class), new NullLogger(),
		);
		$this->dunning = $this->dunning($mail, Server::get(ITimeFactory::class));
		$realNotifications = Server::get(INotificationManager::class);
		$notifications = $this->createMock(INotificationManager::class);
		$notifications->method('createNotification')->willReturnCallback(fn () => $realNotifications->createNotification());
		$notifications->method('notify')->willReturnCallback(function (INotification $n): void {
			$this->notified[] = $n->getSubject();
		});
		$this->auto = new DunningAutoService(
			$this->dunning, Server::get(CompanyMapper::class), Server::get(CompanyUserMapper::class), Server::get(CompanyAccess::class),
			Server::get(BankConnectionMapper::class), $mail, $notifications, Server::get(IAppConfig::class), Server::get(IConfig::class),
			Server::get(ITimeFactory::class), new NullLogger(),
		);

		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'email' => 'office@example.org',
		])->getId();
		$this->customerId = $this->customer('buchhaltung@example.org');
	}

	private function dunning(DocumentMailService $mail, ITimeFactory $time): DunningService {
		return new DunningService(
			Server::get(DunningMapper::class), Server::get(DocumentMapper::class), Server::get(CompanyMapper::class),
			Server::get(CustomerMapper::class), Server::get(CompanyAccess::class), Server::get(DesignService::class),
			Server::get(InvoicePdfRenderer::class), Server::get(DocumentExportService::class), $mail,
			Server::get(AuditLogService::class), $time, Server::get(IDBConnection::class),
			Server::get(BankEntryMapper::class), Server::get(OpenItems::class), new NullLogger(),
		);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		Server::get(IAppConfig::class)->deleteKey('faktura', 'dunning_auto_state_' . $this->companyId);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function customer(?string $email, string $kind = 'business'): int {
		return Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'email' => $email, 'kind' => $kind,
		])->getId();
	}

	private function invoice(int $overdueDays = 40, ?int $customerId = null): Document {
		$due = (new DateTimeImmutable('today'))->modify(sprintf('-%d days', $overdueDays))->format('Y-m-d');
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId ?? $this->customerId, 'dueDate' => $due,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function mode(string $mode, int $maxLevel = 0): void {
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$saved = $this->dunning->updateSettings(self::USER, $this->companyId, [
			'levels' => $settings['levels'], 'interestRate' => null, 'auto' => ['mode' => $mode, 'maxLevel' => $maxLevel, 'hour' => 0],
		]);
		self::assertSame($mode === 'off' ? null : self::USER, $saved['auto']['runAs']);
	}

	public function testOffByDefault(): void {
		self::assertSame('off', $this->dunning->settings(self::USER, $this->companyId)['auto']['mode']);
		$this->invoice();
		self::assertSame([], $this->auto->runAll($this->companyId, true));
		self::assertSame([], $this->sent);
	}

	public function testApprovalModeOnlyProposes(): void {
		$this->mode('approve');
		$invoice = $this->invoice(40);
		$this->invoice(3); // level 1 waits 7 days

		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([['documentId' => $invoice->getId(), 'number' => $invoice->getNumber()]], $run['pending']);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
		self::assertSame([], $this->sent);
		self::assertSame(['dunning_auto_pending'], $this->notified);

		// Same list again: no second notification
		$this->auto->runAll($this->companyId, true);
		self::assertSame(['dunning_auto_pending'], $this->notified);

		$results = $this->dunning->approve(self::USER, $this->companyId, [$invoice->getId()]);
		self::assertTrue($results[0]['sent'], (string)$results[0]['error']);
		self::assertCount(1, $this->sent);
		self::assertStringContainsString('buchhaltung@example.org', json_encode($this->sent[0]->getTo(), JSON_THROW_ON_ERROR));
		$history = $this->dunning->history(self::USER, $this->companyId, $invoice->getId());
		self::assertCount(1, $history);
		self::assertNotNull($history[0]->getSentAt());

		// Approving again does not issue a second reminder
		self::assertFalse($this->dunning->approve(self::USER, $this->companyId, [$invoice->getId()])[0]['sent']);
		self::assertCount(1, $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
	}

	public function testChangedFilesAreNotSentAndDoNotStopTheOthers(): void {
		$this->mode('approve');
		[$changed, $good] = [$this->invoice(40), $this->invoice(40)];
		$files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$pdf = Server::get(DocumentExportService::class)->export($this->companyId, $changed->getId(), self::USER)['pdf'];
		$original = $pdf->getContent();
		$files->getFirstNodeById($pdf->getId())->putContent('changed');

		$results = $this->dunning->approve(self::USER, $this->companyId, [$changed->getId(), $good->getId()]);
		self::assertSame([false, true], array_column($results, 'sent'));
		self::assertStringContainsString('was changed after it was issued', (string)$results[0]['error']);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $changed->getId()), 'No reminder without sending it');

		$files->getFirstNodeById($pdf->getId())->putContent($original);
		$dunning = $this->dunning->create(self::USER, $this->companyId, $changed->getId());
		$mail = ['to' => 'buchhaltung@example.org', 'subject' => 'Mahnung', 'body' => 'Text'];
		$files->getFirstNodeById((int)$dunning->getPdfFileId())->putContent('changed');
		try {
			$this->dunning->send(self::USER, $this->companyId, $dunning->getId(), $mail);
			self::fail('Changed letter sent');
		} catch (EInvoiceException $e) {
			self::assertSame('file_changed', $e->reason);
		}
		self::assertCount(1, $this->sent);
	}

	public function testSendModeRemindsAndRespectsBlocksAndDeadlines(): void {
		$this->mode('send');
		$invoice = $this->invoice(40);
		$blocked = $this->invoice(40);
		$this->dunning->setBlocked(self::USER, $this->companyId, $blocked->getId(), true);
		$noMail = $this->invoice(40, $this->customer(null));

		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([$invoice->getId()], array_column($run['sent'], 'documentId'));
		self::assertSame([['documentId' => $noMail->getId(), 'number' => $noMail->getNumber(), 'reason' => 'no_email']], $run['attention']);
		self::assertCount(1, $this->sent);
		self::assertSame(['dunning_auto_sent'], $this->notified);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $blocked->getId()));
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $noMail->getId()));

		$rows = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId');
		self::assertSame('blocked', $rows[$blocked->getId()]['autoReason']);
		self::assertTrue($rows[$blocked->getId()]['blocked']);
		self::assertSame('not_due', $rows[$invoice->getId()]['autoReason']);

		$details = array_values(array_filter(
			Server::get(AuditLogEntryMapper::class)->findByEntity($this->companyId, 'document', $invoice->getId()),
			static fn ($e) => $e->getAction() === 'dunning_send',
		));
		self::assertStringContainsString('"automatic":true', (string)$details[0]->getPayload());

		// The next level waits: nothing more today
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([], $run['sent']);
		self::assertCount(1, $this->sent);

		// Not forced: only once a day
		self::assertSame([], $this->auto->runAll($this->companyId));
	}

	public function testHighestAutomaticLevel(): void {
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$this->dunning->updateSettings(self::USER, $this->companyId, [
			'interestRate' => null,
			'levels' => [
				['name' => 'Erinnerung', 'days' => 0, 'fee' => '0', 'deadlineDays' => 1],
				['name' => 'Mahnung', 'days' => 0, 'fee' => '0', 'deadlineDays' => 1],
			],
			'auto' => ['mode' => 'send', 'maxLevel' => 1, 'hour' => 0],
		]);
		$invoice = $this->invoice(40);
		$this->auto->runAll($this->companyId, true);
		self::assertCount(1, $this->sent);
		$row = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId')[$invoice->getId()];
		self::assertSame('max_level', $row['autoReason']);
		self::assertCount(3, $settings['levels']);
	}

	public function testFeesAndInterestOnlyForBusinessCustomers(): void {
		$this->dunning->updateSettings(self::USER, $this->companyId, [
			'interestRate' => '9.2',
			'levels' => [['name' => 'Mahnung', 'days' => 0, 'fee' => '5', 'deadlineDays' => 7]],
			'auto' => ['mode' => 'send', 'hour' => 0],
		]);
		$business = $this->invoice(40);
		$consumer = $this->invoice(40, $this->customer('privat@example.org', 'consumer'));
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertCount(2, $run['sent']);

		$b = $this->dunning->history(self::USER, $this->companyId, $business->getId())[0];
		self::assertSame(500, $b->getFee());
		self::assertGreaterThan(0, $b->getInterest());
		$c = $this->dunning->history(self::USER, $this->companyId, $consumer->getId())[0];
		self::assertSame(0, $c->getFee());
		self::assertSame(0, $c->getInterest());

		// By hand the configured fee applies to everybody
		$manual = $this->dunning->create(self::USER, $this->companyId, $this->invoice(40, $this->customer('privat@example.org', 'consumer'))->getId());
		self::assertSame(500, $manual->getFee());
	}

	public function testSettingsWithoutAutoKeepIt(): void {
		$this->mode('approve');
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$saved = $this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'interestRate' => '4']);
		self::assertSame('approve', $saved['auto']['mode']);
		self::assertSame(self::USER, $saved['auto']['runAs']);

		$this->expectException(ValidationException::class);
		$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'auto' => ['mode' => 'always']]);
	}

	private function connection(string $status, int $lastSyncAt, ?string $error, ?int $successAt = null, array $accounts = []): void {
		$c = new BankConnection();
		$c->setCompanyId($this->companyId);
		$c->setUserId(self::USER);
		$c->setProvider('enablebanking');
		$c->setInstitution('Testbank ' . bin2hex(random_bytes(3)));
		$c->setCountry('AT');
		$c->setStatus($status);
		$c->setLastSyncAt($lastSyncAt);
		$c->setLastError($error);
		$c->setLastResult($successAt !== null ? json_encode(['successAt' => $successAt]) : null);
		$c->setAccountList($accounts);
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		Server::get(BankConnectionMapper::class)->insert($c);
	}

	/** @return array<string, array{list<array<int, mixed>>, ?string}> connections, hold reason */
	public static function connections(): array {
		$account = static fn (int $id): array => [['uid' => 'u' . $id, 'iban' => null, 'name' => 'Konto', 'currency' => 'EUR', 'bankAccountId' => $id, 'syncedUntil' => null]];
		return [
			'works' => [[['active', 0, null]], null],
			'failing for days, tried just now' => [[['active', 0, 'Bank down', 3]], 'bank_stale'],
			'failing since today' => [[['active', 0, 'Bank down', 1]], null],
			'failing, last success unknown' => [[['active', 0, 'Bank down']], 'bank_stale'],
			'one of two is dead' => [[['active', 0, null], ['active', 0, 'Bank down', 3]], 'bank_stale'],
			'never finished setting up' => [[['active', 0, null], ['pending', 0, null], ['failed', 0, 'No access']], null],
			'expired' => [[['expired', 3, 'Expired', 3, $account(1)]], 'bank_stale'],
			'expired and replaced' => [[['expired', 3, 'Expired', 3, $account(1)], ['active', 0, null, null, $account(1)]], null],
		];
	}

	/** @param list<array<int, mixed>> $connections status, days since the last attempt, error, days since the last success, accounts */
	#[DataProvider('connections')]
	public function testHeldUnlessEveryBankConnectionWorks(array $connections, ?string $held): void {
		$this->mode('send');
		$this->invoice(40);
		foreach ($connections as $c) {
			$this->connection($c[0], time() - $c[1] * 86400, $c[2], isset($c[3]) ? time() - $c[3] * 86400 : null, $c[4] ?? []);
		}
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame($held, $run['held']);
		self::assertCount($held === null ? 1 : 0, $this->sent);
	}

	/** @param array{date?: string, iban?: string, bookedFor?: int} $more bookedFor: booked before for this customer */
	private function bankEntry(int $amount, string $remittance, string $name = 'Jemand Anders', array $more = []): int {
		$entry = new BankEntry();
		$entry->setCompanyId($this->companyId);
		$entry->setImportId(1);
		$entry->setFingerprint('dun-test-' . bin2hex(random_bytes(6)));
		$entry->setSource('camt');
		$entry->setBookingDate($more['date'] ?? LocalDate::today(Server::get(ITimeFactory::class)));
		$entry->setCounterpartyIban($more['iban'] ?? null);
		$entry->setCustomerId($more['bookedFor'] ?? null);
		$entry->setAmount($amount);
		$entry->setCurrency('EUR');
		$entry->setCounterpartyName($name);
		$entry->setRemittance($remittance);
		$entry->setStatus(isset($more['bookedFor']) ? BankEntry::STATUS_BOOKED : BankEntry::STATUS_OPEN);
		$entry->setCreatedAt(time());
		return (int)Server::get(BankEntryMapper::class)->insert($entry)->getId();
	}

	public function testNoReminderWhileAnUnassignedPaymentFits(): void {
		$this->mode('send');
		$named = $this->invoice(40);
		$this->bankEntry(5000, 'Danke', 'Beispiel GmbH');
		$payment = $this->bankEntry(5000, 'Rechnung ' . $named->getNumber());
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([], $run['sent']);
		self::assertSame([['documentId' => $named->getId(), 'number' => $named->getNumber(), 'reason' => 'payment_to_assign']], $run['attention']);
		self::assertSame([], $this->sent);
		self::assertFalse($this->dunning->approve(self::USER, $this->companyId, [$named->getId()])[0]['sent']);
		// The payment that fits best is shown, to be found in the bank view
		self::assertSame([
			'id' => $payment, 'bookingDate' => LocalDate::today(Server::get(ITimeFactory::class)), 'amount' => 5000, 'currency' => 'EUR', 'counterpartyName' => 'Jemand Anders',
		], $this->dunning->overdue(self::USER, $this->companyId)[0]['waitingPayment']);

		// By hand it stays possible
		self::assertSame(1, $this->dunning->create(self::USER, $this->companyId, $named->getId())->getLevel());
	}

	public function testAPaymentOfTheSameAmountHoldsTheReminderAnotherDoesNot(): void {
		$this->mode('send');
		$this->invoice(40);
		$this->bankEntry(777, 'Kleinbetrag');
		$this->bankEntry(-12000, 'Abbuchung');
		self::assertCount(1, $this->auto->runAll($this->companyId, true)[0]['sent']);
		$this->invoice(40);
		$this->bankEntry(12000, 'Danke');
		self::assertSame([], $this->auto->runAll($this->companyId, true)[0]['sent']);
	}

	public function testMoneyFromBeforeTheInvoiceDoesNotHoldTheReminder(): void {
		$this->mode('send');
		$this->invoice(40);
		$this->bankEntry(12000, 'Danke', 'Beispiel GmbH', ['date' => (new DateTimeImmutable('today'))->modify('-3 days')->format('Y-m-d')]);
		self::assertCount(1, $this->auto->runAll($this->companyId, true)[0]['sent']);

		// Paid in advance: it names the invoice
		$prepaid = $this->invoice(40);
		$this->bankEntry(12000, 'Rechnung ' . $prepaid->getNumber(), 'Beispiel GmbH', ['date' => (new DateTimeImmutable('today'))->modify('-3 days')->format('Y-m-d')]);
		self::assertSame([], $this->auto->runAll($this->companyId, true)[0]['sent']);
	}

	public function testAPaymentFromAKnownIbanHoldsTheReminder(): void {
		$this->mode('send');
		$this->invoice(40);
		$this->bankEntry(5000, 'Anzahlung', 'Holding', ['iban' => 'AT022050302101023600']);
		self::assertCount(1, $this->auto->runAll($this->companyId, true)[0]['sent']);

		$this->bankEntry(9900, 'Rechnung vom Vorjahr', 'Holding', ['iban' => 'AT022050302101023600', 'bookedFor' => $this->customerId]);
		$this->invoice(40);
		self::assertSame([], $this->auto->runAll($this->companyId, true)[0]['sent']);
	}

	public function testHeldInvoicesAreToldOnce(): void {
		$this->mode('approve');
		$first = $this->invoice(40);
		$this->bankEntry(5000, 'Rechnung ' . $first->getNumber());
		$this->auto->runAll($this->companyId, true);
		$this->auto->runAll($this->companyId, true);
		self::assertSame(['dunning_auto_payment'], $this->notified);

		$second = $this->invoice(40);
		$this->bankEntry(5000, 'Rechnung ' . $second->getNumber());
		$this->auto->runAll($this->companyId, true);
		self::assertSame(['dunning_auto_payment', 'dunning_auto_payment'], $this->notified);
		// One of them sorted out: nothing new to tell
		$this->dunning->setBlocked(self::USER, $this->companyId, $second->getId(), true);
		$this->auto->runAll($this->companyId, true);
		self::assertCount(2, $this->notified);
	}

	public function testTheDayOfAReminderIsTheLocalOne(): void {
		$invoice = $this->invoice(40);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn((int)strtotime('tomorrow 23:30 UTC'));
		$dunning = $this->dunning($this->createMock(DocumentMailService::class), $time)->create(self::USER, $this->companyId, $invoice->getId());
		self::assertSame(gmdate('Y-m-d', (int)strtotime('tomorrow 00:00 UTC') + 86400), substr($dunning->getIssueDate(), 0, 10));
	}

	public function testTheBankViewReachesOldOpenTransactions(): void {
		$db = Server::get(IDBConnection::class);
		$db->beginTransaction();
		for ($i = 0; $i < 600; $i++) {
			$this->bankEntry(100 + $i, 'Umsatz ' . $i, 'Kunde ' . $i);
		}
		$old = $this->bankEntry(5000, 'Danke', 'Beispiel GmbH', ['date' => '2020-01-01']);
		$db->commit();
		$open = Server::get(BankImportService::class)->entries(self::USER, $this->companyId, 'open');
		self::assertCount(601, $open);
		self::assertSame($old, $open[600]['id'], 'the oldest one can be reached too');
	}

	/** Cash discount, rounding or bank fees leave a rest that is not worth a reminder. */
	public function testASmallRestIsNotRemindedAutomatically(): void {
		$this->mode('send');
		$rest = $this->invoice(40);
		$unpaid = $this->invoice(40);
		$payments = Server::get(PaymentService::class);
		$payments->record($this->companyId, (int)$rest->getId(), $rest->getGrossTotal() - 1, date('Y-m-d'), 'transfer', null, null, self::USER);
		$rows = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId');
		self::assertSame(['small_rest', true, false], [$rows[$rest->getId()]['autoReason'], $rows[$rest->getId()]['smallRest'], $rows[$rest->getId()]['reminderDue']]);
		// Corrected down to a small amount, but the customer has paid nothing
		$corrected = $this->invoice(40);
		$credit = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'credit_note', 'customerId' => $this->customerId, 'referencedDocumentId' => (int)$corrected->getId(),
			'lines' => [['name' => 'Nachlass', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '98', 'vatRateKey' => 'standard']],
		]);
		$this->documents->finalize(self::USER, $this->companyId, (int)$credit->getId());
		$row = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId')[$corrected->getId()];
		self::assertSame([240, false, true], [$row['openAmount'], $row['smallRest'], $row['reminderDue']]);
		self::assertSame([null, false, true], [$rows[$unpaid->getId()]['autoReason'], $rows[$unpaid->getId()]['smallRest'], $rows[$unpaid->getId()]['reminderDue']]);
	}

	/** The limit is a setting of the company; 0 reminds every rest. */
	public function testTheLimitForSmallRestsCanBeChanged(): void {
		$this->mode('send');
		$rest = $this->invoice(40);
		Server::get(PaymentService::class)->record($this->companyId, (int)$rest->getId(), $rest->getGrossTotal() - 700, date('Y-m-d'), 'transfer', null, null, self::USER);
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		self::assertSame('5', $settings['smallRest']);
		$smallRest = fn (): bool => $this->dunning->overdue(self::USER, $this->companyId)[0]['smallRest'];
		self::assertFalse($smallRest());
		foreach (['7' => false, '7,01' => true, '0' => false, '10.50' => true] as $limit => $expected) {
			$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'smallRest' => (string)$limit]);
			self::assertSame($expected, $smallRest(), (string)$limit);
		}
		// Without the field the limit stays as it is
		self::assertSame('10.5', $this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels']])['smallRest']);
		foreach (['', '-1', '100.01', '1.005', '1.500', 'x'] as $wrong) {
			try {
				$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'smallRest' => $wrong]);
				self::fail('Accepted ' . $wrong);
			} catch (ValidationException $e) {
				self::assertSame(['smallRest'], array_keys($e->errors));
			}
		}
	}

	/** Its rest matters: only a paid down payment is deducted from the final invoice. */
	public function testASmallRestOfADownPaymentIsReminded(): void {
		$this->mode('send');
		$down = $this->invoice(40);
		$mapper = Server::get(DocumentMapper::class);
		$document = $mapper->findInCompany($this->companyId, (int)$down->getId());
		$document->setPrepayment(true);
		$mapper->update($document);
		Server::get(PaymentService::class)->record($this->companyId, (int)$down->getId(), $down->getGrossTotal() - 1, date('Y-m-d'), 'transfer', null, null, self::USER);
		$row = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId')[$down->getId()];
		self::assertSame([1, false, true], [$row['openAmount'], $row['smallRest'], $row['reminderDue']]);
	}
}

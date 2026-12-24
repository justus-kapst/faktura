<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\PaymentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class DunningServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_dunnings', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-dunning-test';

	private DocumentService $documents;
	private PaymentService $payments;
	private DunningService $dunning;
	private int $companyId;
	private int $customerId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);
		$this->payments = Server::get(PaymentService::class);
		$this->dunning = Server::get(DunningService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'email' => 'buchhaltung@example.org',
		])->getId();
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

	public function testCreditNoteIsOnlyOpenForMoneyToPayBack(): void {
		$paid = $this->invoice();
		$this->payments->add(self::USER, $this->companyId, $paid->getId(), ['amount' => '50', 'paidOn' => '2026-12-01']);
		$draft = $this->documents->derive(self::USER, $this->companyId, $paid->getId(), 'credit_note');
		$credit = $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
		// 50 of 120 were paid, so 50 go back
		self::assertSame('partial', $credit->getPaymentStatus());
		self::assertSame(5000, PaymentService::openAmount($credit));
		$this->payments->add(self::USER, $this->companyId, $credit->getId(), ['amount' => '50', 'paidOn' => '2026-12-05']);
		self::assertSame('paid', $this->reload($credit)->getPaymentStatus());

		// Nothing was paid: nothing to pay back, until money arrives after all
		$unpaid = $this->invoice();
		$credit = $this->documents->finalize(self::USER, $this->companyId, $this->documents->derive(self::USER, $this->companyId, $unpaid->getId(), 'credit_note')->getId());
		self::assertSame('paid', $credit->getPaymentStatus());
		$this->payments->add(self::USER, $this->companyId, $unpaid->getId(), ['amount' => '120', 'paidOn' => '2026-12-05']);
		self::assertSame(12000, PaymentService::openAmount($this->reload($credit)));
	}

	/** Final invoice over 120.00 gross (100 net + 20 % VAT), due $overdueDays ago. */
	private function invoice(int $overdueDays = 40): Document {
		$due = (new DateTimeImmutable('today'))->modify(sprintf('%+d days', -$overdueDays))->format('Y-m-d');
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId, 'dueDate' => $due,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function reload(Document $document): Document {
		return $this->documents->get(self::USER, $this->companyId, $document->getId())['document'];
	}

	public function testPaymentsUpdateStatus(): void {
		$invoice = $this->invoice();
		self::assertSame(12000, $invoice->getGrossTotal());
		self::assertSame('open', $this->reload($invoice)->getPaymentStatus());

		$first = $this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '50.00', 'paidOn' => '2026-12-01', 'method' => 'transfer']);
		self::assertSame(5000, $first->getAmount());
		self::assertSame('partial', $this->reload($invoice)->getPaymentStatus());
		self::assertSame(7000, PaymentService::openAmount($this->reload($invoice)));

		$this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '70', 'paidOn' => '2026-12-05']);
		$paid = $this->reload($invoice);
		self::assertSame('paid', $paid->getPaymentStatus());
		self::assertSame(12000, $paid->getPaidTotal());

		$this->payments->delete(self::USER, $this->companyId, $first->getId());
		self::assertSame('partial', $this->reload($invoice)->getPaymentStatus());
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditLogEntryMapper::class)->findByEntity($this->companyId, 'document', $invoice->getId()));
		self::assertContains('payment', $actions);
		self::assertContains('payment_delete', $actions);
	}

	public function testRepeatedRequestReturnsTheFirstPayment(): void {
		$invoice = $this->invoice();
		$other = $this->invoice();
		$add = fn (Document $d, string $amount, array $more = []): Payment => $this->payments->add(self::USER, $this->companyId, $d->getId(), $more + ['amount' => $amount, 'paidOn' => '2026-12-01', 'requestId' => 'run-1']);
		$first = $add($invoice, '50');
		self::assertSame($first->getId(), $add($invoice, '50.00')->getId());
		self::assertSame(5000, $this->reload($invoice)->getPaidTotal());

		// The same id for something else is a mistake of the caller; saying nothing would lose the payment
		foreach ([[$other, '50'], [$invoice, '20'], [$invoice, '50', ['paidOn' => '2026-12-02']], [$invoice, '50', ['method' => 'card']]] as $payment) {
			try {
				$add(...$payment);
				self::fail('Accepted a requestId used for another payment');
			} catch (ValidationException $e) {
				self::assertSame(['requestId'], array_keys($e->errors));
			}
		}
		self::assertSame(0, $this->reload($other)->getPaidTotal());

		self::assertSame(5000, $this->reload($invoice)->getPaidTotal());

		$this->payments->delete(self::USER, $this->companyId, $first->getId());
		self::assertNotSame($first->getId(), $add($invoice, '50')->getId(), 'The id is free again');

		// Without an id nothing changes: every call is a payment
		$this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '10', 'paidOn' => '2026-12-01']);
		$this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '10', 'paidOn' => '2026-12-01']);
		self::assertSame(7000, $this->reload($invoice)->getPaidTotal());
	}

	public function testPaymentOfAnotherInvoiceIsNotDeleted(): void {
		$invoice = $this->invoice();
		$other = $this->invoice();
		$payment = $this->payments->add(self::USER, $this->companyId, $other->getId(), ['amount' => '50', 'paidOn' => '2026-12-01']);
		try {
			$this->payments->delete(self::USER, $this->companyId, $payment->getId(), documentId: $invoice->getId());
			self::fail('Deleted the payment of another invoice');
		} catch (DoesNotExistException) {
			self::assertSame(5000, $this->reload($other)->getPaidTotal());
		}
		$this->payments->delete(self::USER, $this->companyId, $payment->getId(), documentId: $other->getId());
		self::assertSame(0, $this->reload($other)->getPaidTotal());
	}

	public function testInvalidPayments(): void {
		$invoice = $this->invoice();
		foreach ([['amount' => '0', 'paidOn' => '2026-12-01'], ['amount' => '1.234', 'paidOn' => '2026-12-01'], ['amount' => '10', 'paidOn' => '2026-02-30']] as $input) {
			try {
				$this->payments->add(self::USER, $this->companyId, $invoice->getId(), $input);
				self::fail('Accepted ' . json_encode($input));
			} catch (ValidationException) {
				self::assertTrue(true);
			}
		}
		$draft = $this->documents->create(self::USER, $this->companyId, ['type' => 'invoice', 'customerId' => $this->customerId]);
		$this->expectException(FinalizationException::class);
		$this->payments->add(self::USER, $this->companyId, $draft->getId(), ['amount' => '10', 'paidOn' => '2026-12-01']);
	}

	public function testCreditNoteSettlesInvoice(): void {
		$invoice = $this->invoice();
		$credit = $this->documents->derive(self::USER, $this->companyId, $invoice->getId(), 'credit_note');
		$this->documents->finalize(self::USER, $this->companyId, $credit->getId());
		self::assertSame('paid', $this->reload($invoice)->getPaymentStatus());
		self::assertSame([], $this->dunning->overdue(self::USER, $this->companyId));
	}

	public function testOverdueAndReminderLevels(): void {
		$invoice = $this->invoice(40);
		$this->invoice(3); // overdue, but level 1 waits 7 days
		$this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '20', 'paidOn' => '2026-12-01']);

		$rows = $this->dunning->overdue(self::USER, $this->companyId);
		self::assertCount(2, $rows);
		$byId = array_column($rows, null, 'documentId');
		self::assertTrue($byId[$invoice->getId()]['reminderDue']);
		self::assertSame(10000, $byId[$invoice->getId()]['openAmount']);
		self::assertSame('Zahlungserinnerung', $byId[$invoice->getId()]['nextLevelName']);
		self::assertSame(40, $byId[$invoice->getId()]['daysOverdue']);
		$young = array_values(array_filter($rows, fn ($r) => $r['documentId'] !== $invoice->getId()))[0];
		self::assertFalse($young['reminderDue']);

		$first = $this->dunning->create(self::USER, $this->companyId, $invoice->getId());
		self::assertSame(1, $first->getLevel());
		self::assertSame(10000, $first->getOpenAmount());
		self::assertSame(0, $first->getFee());
		self::assertSame(0, $first->getInterest());
		self::assertNotNull($first->getPdfFileId());

		$pdf = $this->dunning->pdf(self::USER, $this->companyId, $first->getId());
		self::assertStringStartsWith('%PDF-', $pdf['pdf']);
		self::assertStringEndsWith('-Mahnstufe-1.pdf', $pdf['filename']);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		self::assertTrue($folder->nodeExists('Faktura/Muster IT e.U./Mahnungen/' . date('Y') . '/' . $pdf['filename'])
			|| count($folder->getById($first->getPdfFileId())) === 1);

		// Level 2 waits 14 days after the first reminder
		$row = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId')[$invoice->getId()];
		self::assertSame(1, $row['level']);
		self::assertSame(2, $row['nextLevel']);
		self::assertFalse($row['reminderDue']);
		self::assertSame(1, $this->reload($invoice)->getDunningLevel());

		$this->yesterday();
		$second = $this->dunning->create(self::USER, $this->companyId, $invoice->getId());
		self::assertSame(2, $second->getLevel());
		self::assertCount(2, $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));

		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditLogEntryMapper::class)->findByEntity($this->companyId, 'document', $invoice->getId()));
		self::assertContains('dunning', $actions);
		self::assertContains('dunning_export', $actions);
	}

	public function testPreviewIssuesNothing(): void {
		$invoice = $this->invoice(40);
		$pdf = $this->dunning->preview(self::USER, $this->companyId, $invoice->getId());
		self::assertStringStartsWith('%PDF-', $pdf['pdf']);
		self::assertStringEndsWith('-Mahnstufe-1.pdf', $pdf['filename']);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
		self::assertSame(0, $this->reload($invoice)->getDunningLevel());
	}

	public function testReminderRendersInEveryLayout(): void {
		$design = Server::get(DesignService::class);
		foreach (InvoicePdfRenderer::LAYOUTS as $layout) {
			$design->update(self::USER, $this->companyId, ['layout' => $layout, 'accent' => '#123456']);
			// Creating the reminder renders and archives its PDF
			$dunning = $this->dunning->create(self::USER, $this->companyId, $this->invoice(40)->getId());
			$pdf = $this->dunning->pdf(self::USER, $this->companyId, $dunning->getId());
			self::assertStringStartsWith('%PDF-', $pdf['pdf'], $layout);
		}
	}

	public function testVatIdIsCalledAsInTheCountryOfTheCompany(): void {
		$snapshot = json_decode($this->dunning->create(self::USER, $this->companyId, $this->invoice(10)->getId())->getSnapshot(), true);
		self::assertSame('UID', $snapshot['t']['vat_id']);
		self::assertStringStartsWith('sicher ist es', $snapshot['letter']);

		$invoice = $this->invoice(10);
		$invoice->setCompanySnapshot(json_encode(['country_code' => 'DE'] + json_decode((string)$invoice->getCompanySnapshot(), true)));
		Server::get(DocumentMapper::class)->update($invoice);
		$snapshot = json_decode($this->dunning->create(self::USER, $this->companyId, $invoice->getId())->getSnapshot(), true);
		self::assertSame('USt-IdNr.', $snapshot['t']['vat_id']);
		self::assertSame('USt-IdNr. des Leistungsempfängers', $snapshot['t']['buyer_vat_id']);
	}

	public function testFeeIsNeverMisread(): void {
		$level = ['name' => 'Mahnung', 'days' => 0, 'deadlineDays' => 7];
		foreach (['1500' => '1500', '1234,50' => '1234.5', '' => '0'] as $fee => $stored) {
			$settings = $this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => [['fee' => (string)$fee] + $level]]);
			self::assertSame($stored, $settings['levels'][0]['fee']);
		}
		foreach (['1.500', '1,500', '-5'] as $fee) {
			try {
				$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => [['fee' => $fee] + $level]]);
				self::fail($fee . ' was accepted');
			} catch (ValidationException $e) {
				self::assertArrayHasKey('levels.0.fee', $e->errors);
			}
		}
	}

	public function testFeesInterestAndCustomSettings(): void {
		$settings = $this->dunning->updateSettings(self::USER, $this->companyId, [
			'interestRate' => '4',
			'levels' => [
				['name' => 'Erinnerung', 'days' => 0, 'fee' => '0', 'deadlineDays' => 7],
				['name' => 'Mahnung', 'days' => 0, 'fee' => '5.50', 'deadlineDays' => 10, 'text' => 'Offen: {open}, gesamt {total}, bis {deadline}. Rechnung {number}'],
			],
		]);
		self::assertSame('4', $settings['interestRate']);
		$invoice = $this->invoice(73);
		$this->dunning->create(self::USER, $this->companyId, $invoice->getId());
		$this->yesterday();
		$second = $this->dunning->create(self::USER, $this->companyId, $invoice->getId());
		self::assertSame(550, $second->getFee());
		// 120.00 × 4 % × 73 / 365 = 0.96
		self::assertSame(96, $second->getInterest());
		$snapshot = json_decode($second->getSnapshot(), true);
		self::assertSame('Mahnung', $snapshot['title']);
		self::assertSame('5,50 €', str_replace("\u{a0}", ' ', $snapshot['fees']));
		self::assertStringContainsString('gesamt 126,46 €', str_replace("\u{a0}", ' ', $snapshot['letter']));
		self::assertStringContainsString((string)$invoice->getNumber(), $snapshot['letter']);

		// Highest level is repeated, never exceeded
		$this->yesterday();
		self::assertSame(2, $this->dunning->create(self::USER, $this->companyId, $invoice->getId())->getLevel());

		$this->expectException(ValidationException::class);
		$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => [], 'interestRate' => null]);
	}

	public function testPaidInvoiceCannotBeReminded(): void {
		$invoice = $this->invoice();
		$this->payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '120', 'paidOn' => '2026-12-01']);
		$this->expectException(FinalizationException::class);
		$this->dunning->create(self::USER, $this->companyId, $invoice->getId());
	}

	/** @param callable(): mixed $fn */
	private function whileLocked(Folder $folder, callable $fn): mixed {
		$locks = Server::get(ILockingProvider::class);
		$folder->getStorage()->acquireLock($folder->getInternalPath(), ILockingProvider::LOCK_EXCLUSIVE, $locks);
		try {
			return $fn();
		} finally {
			// Also those that Nextcloud keeps on the folders above until the request ends
			$locks->releaseAll();
		}
	}

	public function testLockedFolderDoesNotLoseAReminder(): void {
		$first = $this->dunning->create(self::USER, $this->companyId, $this->invoice()->getId());
		$letters = Server::get(IRootFolder::class)->getUserFolder(self::USER)->getFirstNodeById((int)$first->getPdfFileId())->getParent();
		$second = $this->whileLocked($letters, fn () => $this->dunning->create(self::USER, $this->companyId, $this->invoice()->getId()));
		self::assertNull($second->getPdfFileId());
		self::assertStringStartsWith('%PDF', $this->dunning->pdf(self::USER, $this->companyId, $second->getId())['pdf']);
	}

	public function testNoReminderIsIssuedWhileTheInvoiceIsLocked(): void {
		$export = Server::get(DocumentExportService::class);
		$invoices = $export->export($this->companyId, $this->invoice()->getId(), self::USER)['pdf']->getParent();
		$invoice = $this->invoice();
		try {
			$this->whileLocked($invoices, fn () => $this->dunning->remindAndSend(self::USER, $this->companyId, $invoice->getId(), true));
			self::fail('A reminder without the invoice');
		} catch (FinalizationException $e) {
			self::assertSame('locked', $e->reason);
		}
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
	}

	/** Moves the reminders of the company one day back: only one a day is possible */
	private function yesterday(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_dunnings')->set('issue_date', $qb->createNamedParameter((new DateTimeImmutable(LocalDate::today(Server::get(ITimeFactory::class))))->modify('-1 day')->format('Y-m-d')))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
	}

	public function testARepeatedRequestDoesNotIssueTheNextLevel(): void {
		$invoice = $this->invoice(40);
		$this->dunning->create(self::USER, $this->companyId, $invoice->getId());
		try {
			$this->dunning->create(self::USER, $this->companyId, $invoice->getId());
			self::fail('A second reminder on the same day');
		} catch (FinalizationException $e) {
			self::assertStringContainsString('already got a reminder today', $e->getMessage());
		}
		self::assertCount(1, $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
		$this->yesterday();
		self::assertSame(2, $this->dunning->create(self::USER, $this->companyId, $invoice->getId())->getLevel());
	}

	public function testAnInvoiceThatIsNotDueYetIsNotReminded(): void {
		foreach ([0, -5] as $overdueDays) {
			$invoice = $this->invoice($overdueDays);
			try {
				$this->dunning->create(self::USER, $this->companyId, $invoice->getId());
				self::fail('Reminded before the due date');
			} catch (FinalizationException $e) {
				self::assertStringContainsString('not due yet', $e->getMessage());
			}
			self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
		}
	}
}

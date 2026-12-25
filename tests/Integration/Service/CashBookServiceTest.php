<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\CashClosingMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Export\Accounting\AccountingSettings;
use OCA\Faktura\Export\Accounting\BookingCollector;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\Tools\CashBookTools;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CashBookPdf;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\SmallBusinessMonitor;
use OCA\Faktura\Service\VatReturnService;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Cash book: rules of the entries, payments and expenses, months, export. */
final class CashBookServiceTest extends TestCase {
	private const USER = 'faktura-cashbook-test';

	private int $companyId;
	private int $customerId;
	private CashBookService $book;
	private string $today;
	/** Two months ago, last month, this month: Y-m */
	private string $m2;
	private string $m1;
	private string $m0;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Kassen Test', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'DE', 'street' => 'Weg 1', 'postalCode' => '10115', 'city' => 'Berlin'])->getId();
		$this->book = Server::get(CashBookService::class);
		$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Vienna'));
		$this->today = $now->format('Y-m-d');
		$this->m0 = $now->format('Y-m');
		$this->m1 = $now->modify('first day of -1 month')->format('Y-m');
		$this->m2 = $now->modify('first day of -2 month')->format('Y-m');
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		foreach (['Faktura', 'quittung.pdf'] as $name) {
			if ($folder->nodeExists($name)) {
				$folder->get($name)->delete();
			}
		}
	}

	private function start(string $opening = '100', ?string $date = null): void {
		$this->book->start(self::USER, $this->companyId, ['startDate' => $date ?? $this->m2 . '-01', 'openingBalance' => $opening]);
	}

	private function invoice(string $net): Document {
		$documents = Server::get(DocumentService::class);
		return $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId,
			'lines' => [['name' => 'Arbeit', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $net, 'vatRateKey' => 'standard']],
		])->getId());
	}

	private function pay(Document $invoice, string $amount, string $date): int {
		return (int)Server::get(PaymentService::class)->add(self::USER, $this->companyId, (int)$invoice->getId(), ['amount' => $amount, 'paidOn' => $date, 'method' => 'cash'])->getId();
	}

	private function expense(string $gross, string $paidOn, ?string $receiptDate = null): Expense {
		$expenses = Server::get(ExpenseService::class);
		$draft = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Baumarkt', 'receiptNumber' => 'B-77', 'receiptDate' => $receiptDate ?? $paidOn, 'paidOn' => $paidOn, 'paymentMethod' => 'cash',
			'lines' => [['category' => 'office', 'amount' => $gross, 'vatRate' => '19']],
		]);
		return $expenses->book(self::USER, $this->companyId, (int)$draft->getId());
	}

	private function income(string $gross, string $date, string $rate = '19'): array {
		return $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'amount' => $gross, 'vatRate' => $rate, 'date' => $date, 'text' => 'Verkauf Regal']);
	}

	private function add(string $type, string $amount, string $date): array {
		return $this->book->add(self::USER, $this->companyId, ['type' => $type, 'amount' => $amount, 'date' => $date]);
	}

	/** @param callable(): mixed $action */
	private function assertRefused(string $reason, callable $action): void {
		try {
			$action();
			self::fail('Expected ' . $reason);
		} catch (FinalizationException $e) {
			self::assertSame($reason, $e->reason, $e->getMessage());
		}
	}

	private function month(?string $month = null): array {
		return $this->book->month(self::USER, $this->companyId, $month);
	}

	public function testRepeatedCashPaymentIsInTheBookOnce(): void {
		$this->start();
		$invoice = $this->invoice('100');
		$payments = Server::get(PaymentService::class);
		$input = ['amount' => '50', 'paidOn' => $this->today, 'method' => 'cash', 'requestId' => 'run-1'];
		$first = $payments->add(self::USER, $this->companyId, (int)$invoice->getId(), $input);
		self::assertSame($first->getId(), $payments->add(self::USER, $this->companyId, (int)$invoice->getId(), $input)->getId());
		self::assertSame(15000, $this->month()['closingBalance']);
	}

	public function testWithoutBookNothingChanges(): void {
		self::assertNull($this->month()['book']);
		$payment = $this->pay($this->invoice('100'), '50', $this->today);
		$this->expense('500', $this->today);
		Server::get(PaymentService::class)->delete(self::USER, $this->companyId, $payment);
		$this->assertRefused('cash_book', fn () => $this->add('private_deposit', '1', $this->today));
	}

	private function useCashBook(bool $on): void {
		$companies = Server::get(CompanyMapper::class);
		$company = $companies->find($this->companyId);
		$company->setCashBook($on);
		$companies->update($company);
	}

	public function testTurnedOffItCannotBeStarted(): void {
		$this->useCashBook(false);
		$this->assertRefused('cash_book', fn () => $this->start());
		self::assertNull($this->month()['book']);
	}

	/** Turning it off hides the book; the figures and later cash payments must not get lost. */
	public function testTurningItOffLosesNothing(): void {
		$this->start('0', $this->m1 . '-01');
		$this->income('119', $this->m1 . '-05');
		[$year, $month] = explode('-', $this->m1);
		$figures = fn (): array => [
			Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)$year, $month)['outputTax'],
			Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)$year)['income'],
		];
		$before = $figures();
		self::assertSame(1900, $before[0]);
		$this->useCashBook(false);
		self::assertSame($before, $figures());
		$this->pay($this->invoice('100'), '50', $this->today);
		$this->useCashBook(true);
		self::assertSame([16900, true], [$this->month()['balance'], $this->month()['complete']]);
	}

	public function testStartTakesOverWhatWasRecordedSince(): void {
		$invoice = $this->invoice('100');
		$this->pay($invoice, '19', $this->m2 . '-20'); // before the start: part of the opening balance
		$this->expense('30', $this->m1 . '-05');
		$this->pay($invoice, '50', $this->m1 . '-05');
		$payments = Server::get(PaymentService::class);
		self::assertNull($payments->cashBookStart(self::USER, $this->companyId));
		$this->start('10', $this->m1 . '-01');
		self::assertSame($this->m1 . '-01', $payments->cashBookStart(self::USER, $this->companyId));

		$month = $this->month($this->m1);
		self::assertSame([5000, -3000], array_column($month['entries'], 'amount'));
		self::assertSame([6000, 3000], array_column($month['entries'], 'balance'));
		self::assertSame([1000, 3000], [$month['opening'], $month['closingBalance']]);
		$this->assertRefused('cash_book', fn () => $this->start());
	}

	public function testStartRefusesAnOpeningBalanceThatCannotBeRight(): void {
		$this->expense('30', $this->m1 . '-05');
		$this->assertRefused('cash_negative', fn () => $this->start('29.99', $this->m1 . '-01'));
		self::assertNull($this->month()['book']);
		$this->start('30', $this->m1 . '-01');
		self::assertSame(0, $this->month()['balance']);
	}

	public function testPaymentsAndExpensesEnterTheBookWithTheirVat(): void {
		$this->start();
		$this->pay($this->invoice('100'), '59.50', $this->m2 . '-10');
		$expense = $this->expense('11.90', $this->m2 . '-11');
		$month = $this->month($this->m2);
		[$in, $out] = $month['entries'];
		self::assertSame(['payment', 'in', 5950, 15950], [$in['type'], $in['direction'], $in['amount'], $in['balance']]);
		self::assertSame([['rateE6' => 19000000, 'net' => 5000, 'tax' => 950]], $in['taxes']);
		self::assertSame(['expense', 'out', -1190, 14760, $expense->getNumber()], [$out['type'], $out['direction'], $out['amount'], $out['balance'], $out['receiptNumber']]);
		self::assertSame([['rateE6' => 19000000, 'net' => -1000, 'tax' => -190]], $out['taxes']);
		self::assertSame([10000, 5950, 1190, 14760], [$month['opening'], $month['income'], $month['expenses'], $month['closingBalance']]);
		self::assertMatchesRegularExpression('/^KB-\d{4}-0001$/', $in['number']);
	}

	public function testBalanceIsNeverNegative(): void {
		$this->start('100');
		$this->add('to_bank', '80', $this->m1 . '-15');
		// 100 are there on that day, but 80 of them leave later
		$this->assertRefused('cash_negative', fn () => $this->add('private_withdrawal', '20.01', $this->m2 . '-10'));
		$this->assertRefused('cash_negative', fn () => $this->expense('20.01', $this->today));
		$this->add('private_withdrawal', '20', $this->m2 . '-10');
		self::assertSame(0, $this->month()['balance']);
		// The refused expense is still a draft
		self::assertCount(1, Server::get(ExpenseService::class)->search(self::USER, $this->companyId, 'draft'));
	}

	public function testCashPaymentIsReversedInsteadOfDeleted(): void {
		$this->start();
		$payments = Server::get(PaymentService::class);
		$invoice = $this->invoice('100');
		$id = $this->pay($invoice, '119', $this->m1 . '-10');
		self::assertSame('paid', Server::get(DocumentService::class)->get(self::USER, $this->companyId, (int)$invoice->getId())['document']->getPaymentStatus());
		$this->assertRefused('cash_book', fn () => $payments->delete(self::USER, $this->companyId, $id));

		$payments->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $id, null, 'Tippfehler');
		$document = Server::get(DocumentService::class)->get(self::USER, $this->companyId, (int)$invoice->getId())['document'];
		self::assertSame(['open', 0], [$document->getPaymentStatus(), $document->getPaidTotal()]);
		$month = $this->month($this->m1);
		self::assertSame([11900, -11900], array_column($month['entries'], 'amount'));
		self::assertSame(['in', 'in'], array_column($month['entries'], 'direction'));
		self::assertSame([true, false], array_column($month['entries'], 'reversed'));
		self::assertSame([0, 0, []], [$month['income'], $month['expenses'], array_filter($month['taxes'], static fn ($t) => $t['net'] !== 0)]);
		$this->assertRefused('payment', fn () => $payments->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $id, null, 'Tippfehler'));
	}

	public function testCashRefundOfAnInvoicePaidTooMuch(): void {
		$this->start();
		$payments = Server::get(PaymentService::class);
		$invoice = $this->invoice('100');
		$this->pay($invoice, '129', $this->m1 . '-10');
		$refund = $payments->add(self::USER, $this->companyId, (int)$invoice->getId(), ['amount' => '10', 'paidOn' => $this->m1 . '-12', 'method' => 'cash', 'refund' => true]);
		$entry = $this->month($this->m1)['entries'][1];
		self::assertSame(-1000, $entry['amount']);
		self::assertStringStartsWith('Rückzahlung Rechnung ', $entry['text']);
		$overpaid = fn (): int => Server::get(DocumentService::class)->get(self::USER, $this->companyId, (int)$invoice->getId())['document']->getOverpaid();
		self::assertSame(0, $overpaid());
		$payments->reverse(self::USER, $this->companyId, (int)$invoice->getId(), (int)$refund->getId(), null, 'Tippfehler');
		self::assertSame(1000, $overpaid());
	}

	public function testReversalsFromTheBook(): void {
		$this->start();
		$invoice = $this->invoice('100');
		$this->pay($invoice, '119', $this->m1 . '-02');
		$expense = $this->expense('30', $this->m1 . '-03');
		$this->add('private_deposit', '50', $this->m1 . '-04');
		foreach ($this->month($this->m1)['entries'] as $entry) {
			$reversal = $this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Tippfehler');
			self::assertSame([-$entry['amount'], $entry['date'], $entry['id']], [$reversal['amount'], $reversal['date'], $reversal['reversesId']]);
			$this->assertRefused('cash_reversed', fn () => $this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Tippfehler'));
			$this->assertRefused('cash_reversed', fn () => $this->book->reverse(self::USER, $this->companyId, $reversal['id'], reason: 'Tippfehler'));
		}
		self::assertSame(10000, $this->month()['balance']);
		// The receipts behind the entries were reversed as well
		self::assertSame('open', Server::get(DocumentService::class)->get(self::USER, $this->companyId, (int)$invoice->getId())['document']->getPaymentStatus());
		$this->assertRefused('expense', fn () => Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$expense->getId()));
	}

	public function testMoneyAlreadySpentCannotBeReversed(): void {
		$this->start('0');
		$deposit = $this->add('private_deposit', '50', $this->m1 . '-04');
		$this->add('to_bank', '30', $this->m1 . '-05');
		$this->assertRefused('cash_negative', fn () => $this->book->reverse(self::USER, $this->companyId, $deposit['id'], reason: 'Tippfehler'));
	}

	public function testMonthsAreClosedInOrderWithCarryOver(): void {
		$this->start('100');
		$early = $this->add('private_deposit', '50', $this->m2 . '-04');
		self::assertSame($this->m2, $this->month()['nextToClose']);
		$this->assertRefused('cash_month', fn () => $this->book->close(self::USER, $this->companyId, $this->m1));

		$closed = $this->book->close(self::USER, $this->companyId, $this->m2);
		self::assertSame(15000, $closed['closing']['closingBalance']);
		self::assertTrue($closed['intact']);
		self::assertSame(15000, $this->month($this->m1)['opening']);
		$this->assertRefused('cash_closed', fn () => $this->book->close(self::USER, $this->companyId, $this->m2));

		// Nothing gets into a closed month, by no way
		$this->assertRefused('cash_closed', fn () => $this->add('private_deposit', '1', $this->m2 . '-28'));
		$this->assertRefused('cash_closed', fn () => $this->pay($this->invoice('10'), '5', $this->m2 . '-28'));
		$this->assertRefused('cash_closed', fn () => $this->expense('5', $this->m2 . '-28'));
		$this->assertRefused('cash_closed', fn () => $this->book->count(self::USER, $this->companyId, ['date' => $this->m2 . '-28', 'counted' => '1']));
		// A reversal goes into the current month
		self::assertSame($this->today, $this->book->reverse(self::USER, $this->companyId, $early['id'], reason: 'Tippfehler')['date']);

		$this->book->close(self::USER, $this->companyId, $this->m1);
		self::assertNull($this->month()['nextToClose']);
		$this->assertRefused('cash_month', fn () => $this->book->close(self::USER, $this->companyId, $this->m0));
	}

	public function testPdfOfOpenAndClosedMonth(): void {
		$this->start('100');
		$this->pay($this->invoice('100'), '119', $this->m2 . '-04');
		$open = $this->book->pdf(self::USER, $this->companyId, $this->m2);
		self::assertStringStartsWith('%PDF', $open['content']);
		self::assertSame('Kassenbuch-' . $this->m2 . '-vorlaeufig.pdf', $open['filename']);

		$this->book->close(self::USER, $this->companyId, $this->m2);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$path = 'Faktura/Kassenbuch/' . substr($this->m2, 0, 4) . '/Kassenbuch-' . $this->m2 . '.pdf';
		self::assertTrue($folder->nodeExists($path));
		$final = $this->book->pdf(self::USER, $this->companyId, $this->m2);
		self::assertSame($folder->get($path)->getContent(), $final['content']);
		self::assertSame('Kassenbuch-' . $this->m2 . '.pdf', $final['filename']);
	}

	public function testManipulatedEntryIsNoticed(): void {
		$this->start('100');
		$entry = $this->add('private_deposit', '50', $this->m2 . '-04');
		$this->book->close(self::USER, $this->companyId, $this->m2);
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_cash_entries')->set('amount', $qb->createNamedParameter(4000))->where($qb->expr()->eq('id', $qb->createNamedParameter($entry['id'])))->executeStatement();
		self::assertFalse($this->month($this->m2)['intact']);
	}

	public function testCashCount(): void {
		$this->start('100');
		$count = $this->book->count(self::USER, $this->companyId, ['counted' => '98.50', 'note' => 'Wechselgeld']);
		self::assertSame([9850, 10000, -150, false], [$count['counted'], $count['expected'], $count['difference'], $count['booked']]);
		self::assertSame(10000, $this->month()['balance']);

		$count = $this->book->count(self::USER, $this->companyId, ['denominations' => ['5000' => 1, '2000' => '2', '200' => 4, '50' => 1, '10' => 0], 'bookAs' => 'difference']);
		self::assertSame([9850, true], [$count['counted'], $count['booked']]);
		self::assertSame(9850, $this->month()['balance']);
		self::assertCount(2, $this->month()['counts']);

		foreach ([['counted' => '1', 'denominations' => ['5000' => 1]], ['denominations' => ['33' => 1]], ['denominations' => ['5000' => -1]], ['counted' => '-1'], []] as $input) {
			try {
				$this->book->count(self::USER, $this->companyId, $input);
				self::fail('Accepted ' . json_encode($input));
			} catch (ValidationException) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function testInputIsChecked(): void {
		$this->start('100', $this->m1 . '-10');
		$tomorrow = (new DateTimeImmutable($this->today))->modify('+1 day')->format('Y-m-d');
		$valid = ['type' => 'private_deposit', 'amount' => '5', 'date' => $this->today];
		foreach (['type' => 'payment', 'amount' => '0', 'date' => $tomorrow] as $field => $value) {
			try {
				$this->book->add(self::USER, $this->companyId, [$field => $value] + $valid);
				self::fail('Accepted ' . $field . ' ' . $value);
			} catch (ValidationException $e) {
				self::assertSame([$field], array_keys($e->errors));
			}
		}
		$this->expectException(ValidationException::class);
		$this->book->add(self::USER, $this->companyId, ['date' => $this->m1 . '-09'] + $valid);
	}

	public function testReceiptIsArchived(): void {
		$this->start();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$folder->newFile('quittung.pdf', '%PDF-test');
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'to_bank', 'amount' => '20', 'filePath' => 'quittung.pdf']);
		$folder->get('quittung.pdf')->delete();
		self::assertTrue($entry['hasFile']);
		self::assertSame('%PDF-test', $this->book->receiptFile(self::USER, $this->companyId, $entry['id'])->getContent());
	}

	public function testOthersHaveNoAccess(): void {
		$this->start();
		$this->expectException(ForbiddenException::class);
		$this->book->month('somebody-else', $this->companyId);
	}

	/** The cash account of the booking export moves exactly like the cash book, every day. */
	public function testExportMatchesTheCashBookAndBooksNothingTwice(): void {
		$this->start('500');
		$invoice = $this->invoice('100');
		$payment = $this->pay($invoice, '119', $this->m1 . '-02');
		Server::get(PaymentService::class)->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $payment, $this->m1 . '-03', reason: 'Tippfehler');
		$this->pay($invoice, '60', $this->m1 . '-04');
		$this->expense('20', $this->m1 . '-05');
		$this->expense('30', $this->m1 . '-06', $this->m2 . '-20'); // paid later than the receipt date
		$wrong = $this->expense('40', $this->m1 . '-07');
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$wrong->getId(), $this->m1 . '-08', reason: 'Tippfehler');
		$this->add('private_deposit', '10', $this->m1 . '-09');
		$this->add('private_withdrawal', '11', $this->m1 . '-10');
		$this->add('from_bank', '12', $this->m1 . '-11');
		$back = $this->add('to_bank', '13', $this->m1 . '-12');
		$this->book->reverse(self::USER, $this->companyId, $back['id'], $this->m1 . '-13', reason: 'Tippfehler');
		$this->book->count(self::USER, $this->companyId, ['date' => $this->m1 . '-14', 'counted' => '500', 'bookAs' => 'difference']);
		$this->income('119', $this->m1 . '-15');
		$mixed = $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'date' => $this->m1 . '-16', 'text' => 'Tageseinnahme', 'lines' => [['amount' => '11.90', 'vatRate' => '19'], ['amount' => '10.70', 'vatRate' => '7'], ['amount' => '3', 'vatRate' => '0']]]);
		$this->book->reverse(self::USER, $this->companyId, $mixed['id'], $this->m1 . '-17', 'Doppelt');

		$expected = [];
		foreach ($this->month($this->m1)['entries'] as $e) {
			$expected[$e['date']] = ($expected[$e['date']] ?? 0) + $e['amount'];
		}
		$company = Server::get(CompanyMapper::class)->find($this->companyId);
		$settings = AccountingSettings::of($company);
		foreach ([null, static fn (Expense $e): string => '70001'] as $creditor) {
			$bookings = Server::get(BookingCollector::class)->collect($company, $settings, $this->m2 . '-01', $this->m0 . '-01', [], $creditor)['bookings'];
			$cash = $transit = [];
			foreach ($bookings as $b) {
				foreach ([[$b->account, $b->debit], [$b->contraAccount, !$b->debit]] as [$account, $debit]) {
					if ($account === $settings['accounts']['cash']) {
						$cash[$b->date] = ($cash[$b->date] ?? 0) + ($debit ? $b->amount : -$b->amount);
					} elseif ($account === $settings['accounts']['cash_transit']) {
						$transit[] = $debit ? $b->amount : -$b->amount;
					}
				}
			}
			ksort($cash);
			self::assertSame($expected, $cash);
			// Only the 12 fetched from the bank wait for their bank booking
			self::assertSame(-1200, array_sum($transit));
		}
		Server::get(AccountingExportService::class)->updateSettings(self::USER, $this->companyId, ['chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815']);
		$file = Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'datev', (int)substr($this->m1, 0, 4), substr($this->m1, 5));
		self::assertStringContainsString('Kasse Privateinlage', mb_convert_encoding($file['content'], 'UTF-8', 'Windows-1252'));
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));
	}

	public function testIncomeWithoutInvoiceCountsInAllReports(): void {
		$this->start('0');
		$sale = $this->income('119', $this->m1 . '-05');
		self::assertSame([['rateE6' => 19000000, 'net' => 10000, 'tax' => 1900]], $sale['taxes']);
		$takings = $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'date' => $this->m1 . '-06', 'text' => 'Tageseinnahme', 'lines' => [['amount' => '107', 'vatRate' => '7'], ['amount' => '119,00', 'vatRate' => '19'], ['amount' => '1.19', 'vatRate' => '19']]]);
		self::assertSame([22719, [['rateE6' => 19000000, 'net' => 10100, 'tax' => 1919], ['rateE6' => 7000000, 'net' => 10000, 'tax' => 700]]], [$takings['amount'], $takings['taxes']]);
		$wrong = $this->income('50', $this->m1 . '-07');
		$this->book->reverse(self::USER, $this->companyId, $wrong['id'], reason: 'Doppelt erfasst');
		$this->book->count(self::USER, $this->companyId, ['date' => $this->m1 . '-08', 'counted' => '344.19', 'bookAs' => 'difference']);

		[$year, $month] = explode('-', $this->m1);
		$vat = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)$year, $month);
		$fields = array_column($vat['fields'], null, 'key');
		self::assertSame([20100, 3819, 10000, 700], [$fields['81']['base'], $fields['81']['tax'], $fields['86']['base'], $fields['86']['tax']]);
		self::assertSame(4519, $vat['outputTax']);

		$eur = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)$year);
		self::assertSame([30100, 4519, 34619], [$eur['income']['net'], $eur['income']['tax'], $eur['income']['gross']]);
		self::assertSame([200, 34419], [$eur['expenseTotal'], $eur['profit']]);
	}

	public function testIncomeNeedsTextAndAValidRate(): void {
		$this->start('0');
		foreach ([['text' => ''], ['vatRate' => ''], ['vatRate' => '16'], ['amount' => '-5'], ['lines' => []], ['lines' => [['amount' => '1', 'vatRate' => '20']]]] as $wrong) {
			try {
				$this->book->add(self::USER, $this->companyId, $wrong + ['type' => 'income', 'amount' => '5', 'vatRate' => '19', 'text' => 'Verkauf']);
				self::fail('Accepted ' . json_encode($wrong));
			} catch (ValidationException) {
				self::addToAssertionCount(1);
			}
		}
		self::assertSame([], $this->month()['entries']);
	}

	public function testSmallBusinessIncomeHasNoVatAndCountsAgainstTheLimit(): void {
		Server::get(CompanyService::class)->update(self::USER, $this->companyId, ['name' => 'Klein', 'countryCode' => 'DE', 'smallBusiness' => true]);
		$this->start('0', $this->today);
		$before = Server::get(SmallBusinessMonitor::class)->status(self::USER, $this->companyId)['turnover'];
		self::assertSame(['0'], $this->month()['vatRates']);
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'amount' => '100', 'text' => 'Verkauf']);
		self::assertSame([['rateE6' => 0, 'net' => 10000, 'tax' => 0]], $entry['taxes']);
		self::assertSame($before + 10000, Server::get(SmallBusinessMonitor::class)->status(self::USER, $this->companyId)['turnover']);
	}

	public function testPurchaseTakesTheVatAsItIsSent(): void {
		$this->start('100');
		$input = ['type' => 'expense', 'supplierName' => 'Baumarkt', 'category' => 'office', 'amount' => '23.80', 'date' => $this->today];
		// Forms and automations send texts: "false" must not become true
		$entry = $this->book->add(self::USER, $this->companyId, $input + ['vatRate' => '19', 'deductible' => 'false']);
		self::assertSame(0, Server::get(ExpenseService::class)->get(self::USER, $this->companyId, $entry['expenseId'])['expense']->getDeductibleTax());
		try {
			$this->book->add(self::USER, $this->companyId, $input);
			self::fail('A purchase without a VAT rate must be refused');
		} catch (ValidationException $e) {
			self::assertSame(['vatRate' => 'Required'], $e->errors);
		}
	}

	public function testPurchaseIsBookedAsExpense(): void {
		$this->start('100', $this->m1 . '-01');
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$folder->newFile('quittung.pdf', '%PDF-test');
		$input = ['type' => 'expense', 'supplierName' => 'Baumarkt', 'category' => 'office', 'amount' => '23.80', 'vatRate' => '19', 'date' => $this->today, 'filePath' => 'quittung.pdf'];
		$entry = $this->book->add(self::USER, $this->companyId, $input);
		self::assertSame(['expense', -2380, 7620], [$entry['type'], $entry['amount'], $entry['balance']]);
		$expense = Server::get(ExpenseService::class)->get(self::USER, $this->companyId, $entry['expenseId']);
		self::assertSame(['booked', 'cash', 380], [$expense['expense']->getStatus(), $expense['expense']->getPaymentMethod(), $expense['expense']->getDeductibleTax()]);
		self::assertNotNull($expense['fileName']);

		// Too much: neither an entry nor a draft is left behind
		$this->assertRefused('cash_negative', fn () => $this->book->add(self::USER, $this->companyId, ['amount' => '76.21'] + $input));
		self::assertSame([], Server::get(ExpenseService::class)->search(self::USER, $this->companyId, 'draft'));
		foreach (['supplierName' => '', 'category' => '', 'amount' => '-1'] as $field => $value) {
			try {
				$this->book->add(self::USER, $this->companyId, [$field => $value] + $input);
				self::fail('Accepted ' . $field);
			} catch (ValidationException $e) {
				self::assertSame([$field], array_keys($e->errors));
			}
		}
	}

	public function testRefundLowersTheExpenseAndIsNoIncome(): void {
		$this->start('100', $this->m1 . '-01');
		$input = ['supplierName' => 'Baumarkt', 'category' => 'goods', 'vatRate' => '19', 'date' => $this->today, 'text' => 'Schrauben'];
		$this->book->add(self::USER, $this->companyId, ['type' => 'expense', 'amount' => '59.50'] + $input);
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'refund', 'amount' => '11,90', 'requestId' => 'back'] + $input);
		self::assertSame(['expense', 'in', 1190, 5240, 'Erstattung Baumarkt: Schrauben'], [$entry['type'], $entry['direction'], $entry['amount'], $entry['balance'], $entry['text']]);
		self::assertSame([['rateE6' => 19000000, 'net' => 1000, 'tax' => 190]], $entry['taxes']);
		self::assertSame($entry['id'], $this->book->add(self::USER, $this->companyId, ['type' => 'refund', 'amount' => '11,90', 'requestId' => 'back'] + $input)['id']);

		$year = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($this->today, 0, 4));
		self::assertSame([0, 4000, 760], [$year['income']['gross'], $year['expenseTotal'], $year['vat']['inputTax']]);
		self::assertSame([], Server::get(CashBookService::class)->incomeByMonth(self::USER, $this->companyId, $this->m1 . '-01'));

		self::assertSame([['direction' => 'out', 'rateE6' => 19000000, 'net' => 4000, 'tax' => 760]], $this->month()['taxes']);

		// Split over two rates
		$this->book->add(self::USER, $this->companyId, ['type' => 'refund', 'lines' => [['amount' => '1.19', 'vatRate' => '19'], ['amount' => '1.07', 'vatRate' => '7']]] + $input);
		self::assertSame(5466, $this->month()['closingBalance']);
		foreach (['supplierName' => '', 'category' => '', 'amount' => '-1'] as $field => $value) {
			try {
				$this->book->add(self::USER, $this->companyId, [$field => $value] + ['type' => 'refund', 'amount' => '1'] + $input);
				self::fail('Accepted ' . $field);
			} catch (ValidationException $e) {
				self::assertSame([$field], array_keys($e->errors));
			}
		}

		$this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Doppelt');
		$last = $this->month()['entries'];
		self::assertSame(['in', -1190], [end($last)['direction'], end($last)['amount']]);
	}

	public function testTotalsPerCategoryAddUpToTheMonth(): void {
		$this->start('500', $this->m1 . '-01');
		$this->income('119', $this->today);
		$this->add('private_deposit', '10', $this->today);
		$buy = fn (string $type, string $category, string $amount): array => $this->book->add(self::USER, $this->companyId, ['type' => $type, 'supplierName' => 'Laden', 'category' => $category, 'amount' => $amount, 'vatRate' => '19', 'date' => $this->today]);
		$buy('expense', 'goods', '50');
		$wrong = $buy('expense', 'goods', '7');
		$this->book->reverse(self::USER, $this->companyId, $wrong['id'], reason: 'Falsch');
		$buy('refund', 'goods', '20');
		$expenses = Server::get(ExpenseService::class);
		$draft = $expenses->create(self::USER, $this->companyId, ['supplierName' => 'Markt', 'receiptDate' => $this->today, 'paidOn' => $this->today, 'paymentMethod' => 'cash', 'amountsAreGross' => true,
			'lines' => [['category' => 'office', 'amount' => '11.90', 'vatRate' => '19'], ['category' => 'vehicle', 'amount' => '30', 'vatRate' => '19']]]);
		$expenses->book(self::USER, $this->companyId, (int)$draft->getId());

		$month = $this->month();
		self::assertSame([
			'income' => [1, 11900, 0], 'goods' => [4, 2000, 5000], 'vehicle' => [1, 0, 3000], 'office' => [1, 0, 1190], 'private_deposit' => [1, 1000, 0],
		], array_map(static fn (array $c): array => [$c['count'], $c['in'], $c['out']], array_column($month['categories'], null, 'category')));
		self::assertSame([$month['income'], $month['expenses']], [array_sum(array_column($month['categories'], 'in')), array_sum(array_column($month['categories'], 'out'))]);
		$csv = $this->book->csv(self::USER, $this->companyId, $this->today, $this->today)['content'];
		self::assertStringContainsString(';Erstattung;"Waren, Rohstoffe, Hilfsstoffe";', $csv);
		self::assertStringContainsString('"Büro, EDV, Arbeitsmittel, Kfz-Kosten"', $csv);
		self::assertStringStartsWith('%PDF', $this->book->pdf(self::USER, $this->companyId, substr($this->today, 0, 7))['content']);
	}

	public function testCorrectionReversesAndRecordsInOneStep(): void {
		$this->start('0');
		$wrong = $this->income('100', $this->m1 . '-05');
		$this->add('to_bank', '95', $this->m1 . '-05');
		// 95 of the 100 are already gone: the right amount comes first, then the reversal
		$right = $this->book->correct(self::USER, $this->companyId, $wrong['id'], ['type' => 'income', 'amount' => '98', 'vatRate' => '19', 'date' => $this->m1 . '-05', 'text' => 'Verkauf', 'reason' => 'Zahlendreher']);
		self::assertSame(9800, $right['amount']);
		$month = $this->month($this->m1);
		self::assertSame([10000, -9500, 9800, -10000], array_column($month['entries'], 'amount'));
		self::assertGreaterThanOrEqual(0, min(array_column($month['entries'], 'balance')));
		self::assertSame(['Zahlendreher', true], [$month['entries'][3]['reason'], $month['entries'][0]['reversed']]);

		// Too little: nothing changes
		$this->assertRefused('cash_negative', fn () => $this->book->correct(self::USER, $this->companyId, $right['id'], ['type' => 'income', 'amount' => '94', 'vatRate' => '19', 'date' => $this->m1 . '-05', 'text' => 'Verkauf', 'reason' => 'x']));
		self::assertCount(4, $this->month($this->m1)['entries']);
		self::assertTrue($this->month()['complete']);
		$this->expectException(ValidationException::class);
		$this->book->reverse(self::USER, $this->companyId, $right['id'], reason: ' ');
	}

	public function testTakingsAreWorkedOutFromTheCount(): void {
		$this->start('100');
		$this->expense('20', $this->today);
		$count = $this->book->count(self::USER, $this->companyId, ['denominations' => ['10000' => 1, '5000' => 2], 'bookAs' => 'income', 'vatRate' => '19']);
		self::assertSame([12000, true], [$count['difference'], $count['booked']]);
		$entry = $this->month()['entries'][1];
		self::assertSame(['income', 12000, 20000, 1916], [$entry['type'], $entry['amount'], $entry['balance'], $entry['taxes'][0]['tax']]);
		$this->assertRefused('cash_takings', fn () => $this->book->count(self::USER, $this->companyId, ['counted' => '1', 'bookAs' => 'income', 'vatRate' => '19']));

		$company = Server::get(CompanyMapper::class)->find($this->companyId);
		$rows = $this->month()['entries'];
		$model = Server::get(CashBookPdf::class)->dayModel($company, $this->today, ['opening' => 10000, 'closingBalance' => 20000, 'entries' => $rows], $count);
		$amounts = array_column($model['rows'], 'amount', 'label');
		self::assertStringStartsWith('120,00', $amounts['= Tageseinnahme (ohne Rechnungen)']);
		self::assertStringStartsWith('0,00', $amounts['Differenz']);
		self::assertStringStartsWith('%PDF', $this->book->dayPdf(self::USER, $this->companyId, $this->today)['content']);
		self::assertStringStartsWith('%PDF', $this->book->voucher(self::USER, $this->companyId, $entry['id'])['content']);
		$this->assertRefused('cash_voucher', fn () => $this->book->voucher(self::USER, $this->companyId, $rows[0]['id']));
	}

	public function testCsvHoldsEverythingAndNoFormulas(): void {
		$this->start('100');
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'amount' => '119', 'vatRate' => '19', 'date' => $this->m1 . '-05', 'text' => '=1+1;"x"']);
		$this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Doppelt');
		$csv = $this->book->csv(self::USER, $this->companyId, $this->m1 . '-01', $this->today)['content'];
		$lines = explode("\r\n", trim(substr($csv, 3)));
		self::assertCount(4, $lines);
		$row = str_getcsv($lines[2], ';', '"', '');
		self::assertSame(["'=1+1;\"x\"", '119,00', '219,00', '19 %: 100,00 / 19,00'], [$row[4], $row[6], $row[8], $row[9]]);
		$back = str_getcsv($lines[3], ';', '"', '');
		self::assertSame(['-119,00', $entry['number'], 'Doppelt'], [$back[6], $back[11], $back[12]]);
	}

	public function testDeletedRowIsNoticed(): void {
		$this->start('100');
		$this->add('private_deposit', '50', $this->m1 . '-04');
		$last = $this->add('private_deposit', '60', $this->m1 . '-05');
		self::assertTrue($this->month()['complete']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('faktura_cash_entries')->where($qb->expr()->eq('id', $qb->createNamedParameter($last['id'])))->executeStatement();
		self::assertFalse($this->month()['complete']);
	}

	/** Hundreds of random movements: the balance always equals a simple sum and is never negative. */
	public function testRandomMovementsKeepTheBookConsistent(): void {
		mt_srand(20261222);
		$this->start('200');
		$types = ['income', 'private_deposit', 'private_withdrawal', 'from_bank', 'to_bank'];
		$done = [];
		$sum = 20000;
		for ($i = 0; $i < 250; $i++) {
			$date = [$this->m2, $this->m1][mt_rand(0, 1)] . sprintf('-%02d', mt_rand(1, 28));
			try {
				if ($done !== [] && mt_rand(0, 4) === 0) {
					$entry = $this->book->reverse(self::USER, $this->companyId, array_splice($done, mt_rand(0, count($done) - 1), 1)[0], reason: 'Zufall');
				} else {
					$type = $types[mt_rand(0, 4)];
					$entry = $this->book->add(self::USER, $this->companyId, ['type' => $type, 'amount' => sprintf('%d.%02d', mt_rand(0, 150), mt_rand(1, 99)), 'vatRate' => ['19', '7', '0'][mt_rand(0, 2)], 'date' => $date, 'text' => 'Zufall']);
					$done[] = $entry['id'];
				}
				$sum += $entry['amount'];
			} catch (FinalizationException $e) {
				self::assertSame('cash_negative', $e->reason);
			}
		}
		$all = $this->book->period(self::USER, $this->companyId, $this->m2 . '-01', $this->today);
		self::assertSame($sum, $all['closingBalance']);
		self::assertSame($sum, 20000 + $all['income'] - $all['expenses']);
		self::assertGreaterThanOrEqual(0, min(array_column($all['entries'], 'balance')));
		foreach ($all['entries'] as $e) {
			self::assertSame($e['type'] === 'income' ? $e['amount'] : 0, array_sum(array_column($e['taxes'], 'net')) + array_sum(array_column($e['taxes'], 'tax')));
		}
		$first = $this->book->close(self::USER, $this->companyId, $this->m2);
		$second = $this->book->close(self::USER, $this->companyId, $this->m1);
		self::assertSame($first['closingBalance'], $second['opening']);
		self::assertTrue($second['intact'] && $second['complete']);
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));
	}

	/** A date before the start must not take a reversal past the book. */
	public function testReversalCannotBypassTheBook(): void {
		$this->start('100');
		$invoice = $this->invoice('100');
		$payment = $this->pay($invoice, '50', $this->m1 . '-10');
		$expense = $this->expense('20', $this->m1 . '-11');
		$payments = Server::get(PaymentService::class);
		$expenses = Server::get(ExpenseService::class);
		foreach (['1999-12-31', $this->m2 . '-01'] as $date) {
			$this->assertRefused('cash_date', fn () => $payments->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $payment, $date, 'x'));
			try {
				$expenses->reverse(self::USER, $this->companyId, (int)$expense->getId(), $date, 'x');
				self::fail('Accepted ' . $date);
			} catch (ValidationException $e) {
				self::assertSame(['date'], array_keys($e->errors));
			}
		}
		foreach ([fn () => $payments->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $payment), fn () => $expenses->reverse(self::USER, $this->companyId, (int)$expense->getId())] as $withoutReason) {
			try {
				$withoutReason();
				self::fail('Accepted without a reason');
			} catch (ValidationException $e) {
				self::assertSame(['reason'], array_keys($e->errors));
			}
		}
		self::assertCount(1, $payments->list(self::USER, $this->companyId, (int)$invoice->getId()));
		self::assertCount(2, $this->month($this->m1)['entries']);
	}

	/** A payment cannot be taken back in the future either. */
	public function testReversalIsNotDatedInTheFuture(): void {
		$this->start('100');
		$invoice = $this->invoice('100');
		$payment = $this->pay($invoice, '50', $this->m1 . '-10');
		$tomorrow = LocalDate::dayAfter($this->today);
		$this->assertRefused('cash_date', fn () => Server::get(PaymentService::class)->reverse(self::USER, $this->companyId, (int)$invoice->getId(), $payment, $tomorrow, 'x'));
	}

	/** Paid before the receipt was issued: the reversal follows the receipt date, by default as well. */
	public function testReversalOfAPurchaseIsNotDatedBeforeItsReceipt(): void {
		$this->start('100');
		$expenses = Server::get(ExpenseService::class);
		$paid = $this->m2 . '-10';
		$receipt = $this->m1 . '-05';
		$first = fn (): string => $this->month($this->m2)['entries'][0]['reversibleFrom'];
		$expense = $this->expense('10', $paid, $receipt);
		self::assertSame([$receipt, $receipt], [$first(), $expenses->get(self::USER, $this->companyId, (int)$expense->getId())['reversibleFrom']]);
		try {
			$this->book->reverse(self::USER, $this->companyId, $this->month($this->m2)['entries'][0]['id'], $paid, 'Doppelt');
			self::fail('Accepted before the receipt date');
		} catch (ValidationException $e) {
			self::assertSame(['date'], array_keys($e->errors));
		}
		self::assertSame($receipt, $this->book->reverse(self::USER, $this->companyId, $this->month($this->m2)['entries'][0]['id'], reason: 'Doppelt')['date']);

		// A receipt date in the future is no limit: the mistake is taken back on its own day
		$ahead = $this->expense('10', $this->m1 . '-06', LocalDate::dayAfter($this->today));
		self::assertSame($this->m1 . '-06', substr((string)$expenses->reverse(self::USER, $this->companyId, (int)$ahead->getId(), reason: 'Tippfehler')->getPaidOn(), 0, 10));

		// Its month is closed: today
		$late = $this->expense('10', $this->m2 . '-11');
		$this->book->close(self::USER, $this->companyId, $this->m2);
		self::assertSame($this->today, substr((string)$expenses->reverse(self::USER, $this->companyId, (int)$late->getId(), reason: 'Doppelt')->getPaidOn(), 0, 10));
	}

	/** Each count comes with the balance its day has now. */
	/** @return array<string, string> amounts of the daily cash report by label */
	private function dayReport(): array {
		$month = $this->month();
		$entries = array_values(array_filter($month['entries'], fn (array $e): bool => $e['date'] === $this->today));
		$model = Server::get(CashBookPdf::class)->dayModel(Server::get(CompanyMapper::class)->find($this->companyId), $this->today, [
			'opening' => $entries[0]['balance'] - $entries[0]['amount'], 'closingBalance' => end($entries)['balance'], 'entries' => $entries,
		], end($month['counts']));
		self::assertStringStartsWith('%PDF', $this->book->dayPdf(self::USER, $this->companyId, $this->today)['content']);
		return array_map(static fn (string $a): string => (string)preg_replace('/[^\d,\-]/', '', $a), array_column([...$model['rows'], ...$model['later'] ?? []], 'amount', 'label'));
	}

	public function testMoneyTakenToTheBankAfterTheCountIsNoDifference(): void {
		$this->start('100');
		$this->income('95', $this->today);
		$this->book->count(self::USER, $this->companyId, ['counted' => '195']);
		$this->add('to_bank', '95', $this->today);
		$report = $this->dayReport();
		self::assertSame(['95,00', '0,00'], [$report['= Tageseinnahme (ohne Rechnungen)'], $report['Differenz']]);
		self::assertSame(['195,00', '100,00'], [$report['Kassenbestand laut Kassensturz (gezählt)'], $report['= Kassenbestand laut Kassenbuch am Ende des Tages']]);
		self::assertSame([1, 0], [count($this->month()['counts'][0]['movedAfter']), $this->month()['counts'][0]['open']]);

		// Counted again: now it is before the count
		$this->book->count(self::USER, $this->companyId, ['counted' => '100']);
		$report = $this->dayReport();
		self::assertSame(['95,00', '0,00'], [$report['= Tageseinnahme (ohne Rechnungen)'], $report['Differenz']]);
		self::assertArrayNotHasKey('= Kassenbestand laut Kassenbuch am Ende des Tages', $report);
	}

	public function testForgottenReceiptExplainsTheDifferenceOfTheCount(): void {
		$this->start('100');
		$this->book->count(self::USER, $this->companyId, ['counted' => '80']);
		$this->add('to_bank', '50', $this->today);
		self::assertSame(['-20,00', '20,00'], [$this->dayReport()['Differenz'], $this->dayReport()['Ausgleich der nicht gebuchten Differenz']]);
		$this->expense('20', $this->today);
		$report = $this->dayReport();
		self::assertSame(['0,00', '30,00'], [$report['Differenz'], $report['= Kassenbestand laut Kassenbuch am Ende des Tages']]);
		self::assertSame(0, $this->month()['counts'][0]['open']);
	}

	public function testBookedDifferenceIsReversedWhenTheReceiptIsFound(): void {
		$this->start('100');
		$count = $this->book->count(self::USER, $this->companyId, ['counted' => '80', 'bookAs' => 'difference']);
		$this->add('to_bank', '50', $this->today);
		$report = $this->dayReport();
		self::assertSame(['-20,00', '-20,00', '30,00'], [$report['Differenz'], $report['Davon als Kassendifferenz gebucht'], $report['= Kassenbestand laut Kassenbuch am Ende des Tages']]);
		$this->book->reverse(self::USER, $this->companyId, $count['entryId'], reason: 'Beleg gefunden');
		$report = $this->dayReport();
		self::assertSame(['-20,00', '0,00'], [$report['Differenz'], $report['Davon als Kassendifferenz gebucht']]);
		self::assertSame(-2000, $this->month()['counts'][0]['open']);
		$this->expense('20', $this->today);
		self::assertSame('0,00', $this->dayReport()['Differenz']);
		self::assertSame(0, $this->month()['counts'][0]['open']);
	}

	public function testEntryOfAnEarlierDayWasMissingAtTheCount(): void {
		$this->start('100');
		$this->book->count(self::USER, $this->companyId, ['counted' => '80']);
		$this->add('private_withdrawal', '20', (new DateTimeImmutable($this->today))->modify('-1 day')->format('Y-m-d'));
		$count = $this->month()['counts'][0];
		self::assertSame([0, []], [$count['open'], $count['movedAfter']]);
	}

	/** The time is stored in seconds; the balance at the count tells the order within one. */
	public function testOrderWithinTheSecondOfTheCount(): void {
		$this->start('100');
		$this->add('to_bank', '30', $this->today);
		$this->book->count(self::USER, $this->companyId, ['counted' => '70']);
		$this->add('to_bank', '50', $this->today);
		$db = Server::get(IDBConnection::class);
		foreach (['faktura_cash_entries', 'faktura_cash_counts'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->update($table)->set('created_at', $qb->createNamedParameter(1797000000))->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		self::assertSame([$this->month()['entries'][1]['id']], $this->month()['counts'][0]['movedAfter']);
		self::assertSame('0,00', $this->dayReport()['Differenz']);
	}

	public function testCountIsComparedWithTheBookAsItIsNow(): void {
		$this->start('100');
		$this->book->count(self::USER, $this->companyId, ['counted' => '100', 'date' => $this->m1 . '-10']);
		$count = fn (): array => array_intersect_key($this->month($this->m1)['counts'][0], ['difference' => 1, 'expected' => 1, 'balance' => 1]);
		self::assertSame(['expected' => 10000, 'difference' => 0, 'balance' => 10000], $count());
		$this->add('private_deposit', '7', $this->m1 . '-11');
		self::assertSame(10000, $count()['balance']);
		$this->add('private_deposit', '5', $this->m1 . '-09');
		self::assertSame(['expected' => 10000, 'difference' => 0, 'balance' => 10500], $count());
	}

	public function testStartWithMovementsAroundIt(): void {
		$old = $this->expense('50', $this->m2 . '-20');
		$undone = $this->expense('500', $this->m1 . '-10');
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$undone->getId(), $this->m1 . '-10');
		$ahead = $this->expense('5', (new \DateTimeImmutable($this->today))->modify('+3 days')->format('Y-m-d'));
		$this->assertRefused('cash_future', fn () => $this->start('100', $this->m1 . '-01'));
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$ahead->getId());
		$this->start('100', $this->m1 . '-01');
		self::assertSame([], $this->month($this->m1)['entries']);
		// Paid before the start: the counted opening balance already has it right
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$old->getId());
		self::assertSame([[], 10000], [$this->month()['entries'], $this->month()['closingBalance']]);
	}

	public function testReceiptIsHashedAndRemovedWhenRefused(): void {
		$this->start('10');
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$folder->newFile('bank.pdf', '%PDF-bank');
		$folder->newFile('seite.html', '<script></script>');
		$input = ['type' => 'to_bank', 'amount' => '5', 'filePath' => 'bank.pdf', 'date' => $this->today];
		$entry = $this->book->add(self::USER, $this->companyId, $input);
		self::assertSame(hash('sha256', '%PDF-bank'), $entry['fileSha256']);
		$file = $this->book->receiptFile(self::USER, $this->companyId, $entry['id']);
		$before = count($file->getParent()->getDirectoryListing());
		$this->assertRefused('cash_negative', fn () => $this->book->correct(self::USER, $this->companyId, $entry['id'], ['amount' => '11', 'reason' => 'x'] + $input));
		self::assertCount($before, $file->getParent()->getDirectoryListing());
		$right = $this->book->correct(self::USER, $this->companyId, $entry['id'], ['filePath' => null, 'amount' => '6', 'reason' => 'x'] + $input);
		self::assertSame($entry['fileSha256'], $right['fileSha256']);
		$this->expectException(ValidationException::class);
		$this->book->add(self::USER, $this->companyId, ['filePath' => 'seite.html'] + $input);
	}

	public function testSameRequestIsRecordedOnce(): void {
		$this->start('100');
		$input = ['type' => 'income', 'amount' => '11.90', 'vatRate' => '19', 'text' => 'Verkauf', 'date' => $this->today, 'requestId' => 'abc-1'];
		$first = $this->book->add(self::USER, $this->companyId, $input);
		self::assertSame($first['id'], $this->book->add(self::USER, $this->companyId, $input)['id']);
		$purchase = ['type' => 'expense', 'supplierName' => 'Baumarkt', 'category' => 'office', 'amount' => '5', 'vatRate' => '19', 'date' => $this->today, 'requestId' => 'abc-2'];
		$bought = $this->book->add(self::USER, $this->companyId, $purchase);
		self::assertSame($bought['id'], $this->book->add(self::USER, $this->companyId, $purchase)['id']);
		self::assertCount(1, Server::get(ExpenseService::class)->search(self::USER, $this->companyId, 'booked'));
		$fix = ['amount' => '12', 'reason' => 'Tippfehler', 'requestId' => 'abc-3'] + $input;
		$right = $this->book->correct(self::USER, $this->companyId, $first['id'], $fix);
		self::assertSame($right['id'], $this->book->correct(self::USER, $this->companyId, $first['id'], $fix)['id']);
		$count = ['counted' => '110', 'bookAs' => 'difference', 'requestId' => 'abc-4'];
		self::assertSame($this->book->count(self::USER, $this->companyId, $count)['id'], $this->book->count(self::USER, $this->companyId, $count)['id']);
		self::assertCount(1, $this->month()['counts']);
		// sale, purchase, right sale, reversal, difference
		self::assertCount(5, $this->month()['entries']);
		self::assertSame([11000, true], [$this->month()['balance'], $this->month()['complete']]);
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));
	}

	public function testCountIsRefusedWhenTheBookHasChanged(): void {
		$this->start('100');
		$this->add('private_deposit', '5', $this->today);
		$this->assertRefused('cash_expected', fn () => $this->book->count(self::USER, $this->companyId, ['counted' => '100', 'expected' => '100', 'bookAs' => 'difference']));
		self::assertSame([[], 10500], [$this->month()['counts'], $this->month()['balance']]);
		$count = $this->book->count(self::USER, $this->companyId, ['counted' => '104', 'expected' => '105', 'bookAs' => 'difference']);
		self::assertSame([-100, false], [$count['difference'], $count['reversed']]);
		$this->book->reverse(self::USER, $this->companyId, $this->month()['entries'][1]['id'], reason: 'Doch gefunden');
		self::assertSame([true, -100], [$this->month()['counts'][0]['reversed'], $this->month()['counts'][0]['open']]);
	}

	/** "1.200" could mean 1.20 or 1,200: it is refused instead of guessed. */
	public function testAmbiguousAmountsAndWrongDatesAreRefused(): void {
		$this->start('100');
		$invoice = $this->invoice('5000');
		$valid = ['type' => 'private_deposit', 'amount' => '5', 'date' => $this->today];
		$payments = Server::get(PaymentService::class);
		foreach ([
			'amount' => ['1.200', '1.005', '0.001', '1e3', 'abc', '', '1 200', '99999999999999999999'],
			'date' => ['2026-02-30', '2026-13-01', '0000-00-00', '01.12.2026', 'gestern', '2026-1-1'],
		] as $field => $values) {
			foreach ($values as $value) {
				foreach ([
					fn () => $this->book->add(self::USER, $this->companyId, [$field => $value] + $valid),
					fn () => $payments->add(self::USER, $this->companyId, (int)$invoice->getId(), $field === 'amount' ? ['amount' => $value, 'paidOn' => $this->today, 'method' => 'cash'] : ['amount' => '5', 'paidOn' => $value, 'method' => 'cash']),
				] as $action) {
					try {
						$action();
						self::fail('Accepted ' . $field . ' ' . $value);
					} catch (ValidationException) {
						self::addToAssertionCount(1);
					}
				}
			}
		}
		self::assertSame([], $this->month()['entries']);
	}

	public function testExpenseOfAnAssetCannotBeReversed(): void {
		$this->start('1000');
		$expenses = Server::get(ExpenseService::class);
		$draft = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Elektro GmbH', 'receiptNumber' => 'E-1', 'receiptDate' => $this->today, 'paidOn' => $this->today, 'paymentMethod' => 'cash',
			'lines' => [['category' => 'depreciation', 'description' => 'Drucker', 'amount' => '595', 'vatRate' => '19']],
		]);
		$expense = $expenses->book(self::USER, $this->companyId, (int)$draft->getId());
		$entry = $this->month()['entries'][0];
		self::assertSame([$entry['number'], $this->today, false], array_values($expenses->get(self::USER, $this->companyId, (int)$expense->getId())['cashEntry']));
		$assets = Server::get(AssetService::class);
		$asset = $assets->create(self::USER, $this->companyId, [
			'name' => 'Drucker', 'acquiredOn' => $this->today, 'cost' => '500', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $assets->candidates(self::USER, $this->companyId)[0]['expenseLineId'],
		]);
		$this->assertRefused('expense_asset', fn () => $this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Zurückgegeben'));
		$assets->delete(self::USER, $this->companyId, $asset['id']);
		$this->book->reverse(self::USER, $this->companyId, $entry['id'], reason: 'Zurückgegeben');
		self::assertSame(100000, $this->month()['balance']);
	}

	/** § 12 (3) UStG: taxed at 0 %, which is field 87 and not the exempt turnover of field 48. */
	public function testZeroRateIsNotTaxExempt(): void {
		$this->start('0', $this->m1 . '-01');
		self::assertSame(['19', '7', '0', 'zero'], $this->book->month(self::USER, $this->companyId)['vatRates']);
		$this->income('1000', $this->m1 . '-05', 'zero');
		$mixed = $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'date' => $this->m1 . '-06', 'text' => 'Gemischt', 'lines' => [
			['amount' => '119', 'vatRate' => '19'], ['amount' => '40', 'vatRate' => '0'], ['amount' => '60', 'vatRate' => 'zero'],
		]]);
		$wrong = $this->income('5', $this->m1 . '-07', 'zero');
		$this->book->reverse(self::USER, $this->companyId, $wrong['id'], $this->m1 . '-07', 'Tippfehler');
		$this->book->count(self::USER, $this->companyId, ['date' => $this->m1 . '-08', 'counted' => '1229', 'bookAs' => 'income', 'vatRate' => 'zero']);

		[$year, $month] = explode('-', $this->m1);
		$vat = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)$year, $month);
		$fields = array_column($vat['fields'], null, 'key');
		self::assertSame([10000, 107000, 4000], [$fields['81']['base'], $fields['87']['base'], $fields['48']['base']]);
		self::assertSame([1900, []], [$vat['outputTax'], $vat['unreported']]);
		// The Anlage EÜR has one field for all income without VAT
		$eur = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)$year);
		self::assertSame([121000, 111000], [$eur['income']['net'], $eur['income']['taxFree']]);

		$company = Server::get(CompanyMapper::class)->find($this->companyId);
		$bookings = Server::get(BookingCollector::class)->collect($company, AccountingSettings::of($company), $this->m1 . '-01', $this->m0 . '-01', [])['bookings'];
		$accounts = [];
		foreach ($bookings as $b) {
			$accounts[$b->contraAccount] = ($accounts[$b->contraAccount] ?? 0) + ($b->debit ? $b->amount : -$b->amount);
		}
		ksort($accounts);
		self::assertSame(['8100' => 4000, '8290' => 107000, '8400' => 11900], array_combine(array_map(strval(...), array_keys($accounts)), $accounts));

		$rows = array_column($this->month($this->m1)['entries'], null, 'id');
		self::assertSame([null, null, 'Z'], [$rows[$mixed['id']]['taxes'][0]['category'] ?? null, $rows[$mixed['id']]['taxes'][2]['category'] ?? null, $rows[$mixed['id']]['taxes'][1]['category'] ?? null]);
		self::assertStringContainsString('0 % (Nullsteuersatz): 60,00 / 0,00 | 0 %: 40,00 / 0,00', $this->book->csv(self::USER, $this->companyId, $this->m1 . '-01', $this->today)['content']);
		$pdf = (new Parser())->parseContent($this->book->pdf(self::USER, $this->companyId, $this->m1)['content'])->getText();
		self::assertStringContainsString('Nullsteuersatz', $pdf);
	}

	public function testZeroRateIsOnlyForGermanCompaniesWithVat(): void {
		$this->start('0', $this->m1 . '-01');
		$companies = Server::get(CompanyMapper::class);
		foreach ([['AT', false], ['DE', true]] as [$country, $small]) {
			$company = $companies->find($this->companyId);
			$company->setCountryCode($country);
			$company->setSmallBusiness($small);
			$companies->update($company);
			self::assertNotContains('zero', $this->book->month(self::USER, $this->companyId)['vatRates']);
			try {
				$this->income('10', $this->m1 . '-05', 'zero');
				self::fail('Accepted for ' . $country);
			} catch (ValidationException $e) {
				self::assertSame(['vatRate'], array_keys($e->errors));
			}
		}
	}

	/** Income without VAT has a field of its own in the VAT return and the yearly form. */
	public function testIncomeWithoutVatIsReportedSeparately(): void {
		$this->start('0', $this->m1 . '-01');
		$this->income('119', $this->m1 . '-05');
		$this->income('40', $this->m1 . '-06', '0');
		$this->book->add(self::USER, $this->companyId, ['type' => 'income', 'date' => $this->m1 . '-07', 'text' => 'Gemischt', 'lines' => [['amount' => '10.70', 'vatRate' => '7'], ['amount' => '3', 'vatRate' => '0']]]);
		[$year, $month] = explode('-', $this->m1);
		$vat = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)$year, $month);
		$fields = array_column($vat['fields'], null, 'key');
		self::assertSame([10000, 1000, 4300], [$fields['81']['base'], $fields['86']['base'], $fields['48']['base']]);
		self::assertSame([1970, []], [$vat['outputTax'], $vat['unreported']]);

		$eur = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)$year);
		self::assertSame([15300, 4300, 1970, 17270], [$eur['income']['net'], $eur['income']['taxFree'], $eur['income']['tax'], $eur['income']['gross']]);
		self::assertSame(17270, $eur['profit']);
		$perField = [];
		foreach ($eur['entries'] as $e) {
			$perField[$e['field']] = ($perField[$e['field']] ?? 0) + $e['net'];
		}
		self::assertSame([$eur['income']['field'] => 11000, $eur['income']['taxFreeField'] => 4300], $perField);
		$form = Server::get(AnnualReportService::class)->viewModel(self::USER, $this->companyId, (int)$year)['form'];
		self::assertStringStartsWith('110,00', $form[0]['amount']);
		self::assertStringStartsWith('43,00', $form[1]['amount']);
	}

	public function testTurnoverPerMonthAndYear(): void {
		$this->start('0');
		$this->income('119', $this->m2 . '-05');
		$wrong = $this->income('238', $this->m1 . '-05');
		$this->income('11.90', $this->m1 . '-06');
		$this->book->reverse(self::USER, $this->companyId, $wrong['id'], reason: 'Doppelt');
		$this->add('private_deposit', '50', $this->m1 . '-06');
		self::assertSame([$this->m2 => ['net' => 10000, 'gross' => 11900], $this->m1 => ['net' => 1000, 'gross' => 1190]], $this->book->incomeByMonth(self::USER, $this->companyId, $this->m2 . '-01'));
		self::assertSame([], $this->book->incomeByMonth(self::USER, $this->companyId, $this->m0 . '-01'));
	}

	public function testSmallBusinessIsWarnedBeforeTheSchemeEnds(): void {
		Server::get(CompanyService::class)->update(self::USER, $this->companyId, ['name' => 'Klein', 'countryCode' => 'DE', 'smallBusiness' => true]);
		$this->start('0', $this->today);
		$sell = fn (string $amount) => $this->book->add(self::USER, $this->companyId, ['type' => 'income', 'amount' => $amount, 'text' => 'Verkauf', 'date' => $this->today]);
		$sell('25000');
		self::assertSame(['ok', false], [$this->month()['smallBusiness']['level'], $this->month()['smallBusiness']['endsNextYear']]);
		$sell('0.01');
		self::assertSame(['warning', true], [$this->month()['smallBusiness']['level'], $this->month()['smallBusiness']['endsNextYear']]);
		$sell('75000');
		self::assertSame('exceeded', $this->month()['smallBusiness']['level']);
	}

	/** The server runs in UTC, the business does not: 23:30 UTC on 31 December is the new year. */
	public function testNewYearBeginsAtLocalMidnight(): void {
		foreach (['2026-12-31 22:59:59' => '2026-12-31', '2026-12-31 23:00:00' => '2027-01-01', '2026-06-30 21:59:59' => '2026-06-30', '2026-06-30 22:00:00' => '2026-07-01'] as $utc => $day) {
			$time = $this->createMock(ITimeFactory::class);
			$time->method('getTime')->willReturn((new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp());
			self::assertSame($day, LocalDate::today($time), $utc);
		}
	}

	public function testUploadedReceipt(): void {
		$this->start('10');
		$stored = $this->book->storeReceipt(self::USER, $this->companyId, 'bon.pdf', '%PDF-1.4 bon');
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'to_bank', 'amount' => '5', 'filePath' => $stored['path'], 'date' => $this->today]);
		self::assertSame(hash('sha256', '%PDF-1.4 bon'), $entry['fileSha256']);
		foreach (['foto.heic' => '....ftypheic', 'leer.pdf' => '', 'gross.pdf' => '%PDF' . str_repeat('x', InboundInvoiceReader::MAX_BYTES)] as $name => $content) {
			try {
				$this->book->storeReceipt(self::USER, $this->companyId, $name, $content);
				self::fail('Accepted ' . $name);
			} catch (ValidationException $e) {
				self::assertSame(['filePath' => $name === 'foto.heic' ? 'Unsupported file type' : 'Invalid file size'], $e->errors);
			}
		}
	}

	/** Files in the archive can be changed by everyone with access to the folder: they are checked before use. */
	public function testChangedArchiveFiles(): void {
		$this->start('10');
		$stored = $this->book->storeReceipt(self::USER, $this->companyId, 'bon.pdf', '%PDF-1.4 bon');
		$entry = $this->book->add(self::USER, $this->companyId, ['type' => 'to_bank', 'amount' => '5', 'filePath' => $stored['path'], 'date' => $this->today]);
		$receipt = $this->book->receiptFile(self::USER, $this->companyId, $entry['id']);
		self::assertSame('%PDF-1.4 bon', $receipt->getContent());
		$receipt->putContent('%PDF-1.4 anderer Betrag');
		try {
			$this->book->receiptFile(self::USER, $this->companyId, $entry['id']);
			self::fail('Served a changed receipt');
		} catch (FinalizationException $e) {
			self::assertSame('cash_receipt_changed', $e->reason);
		}

		$this->book->close(self::USER, $this->companyId, $this->m2);
		$original = $this->book->pdf(self::USER, $this->companyId, $this->m2)['content'];
		self::assertSame($original, $this->book->pdf(self::USER, $this->companyId, $this->m2)['content']);
		$closings = Server::get(CashClosingMapper::class);
		$closing = $closings->findByMonth($this->companyId)[$this->m2];
		Server::get(DocumentExportService::class)->archivedFile($this->companyId, $closing->getPdfFileId())->putContent('%PDF-1.4 falsch');
		$again = $this->book->pdf(self::USER, $this->companyId, $this->m2)['content'];
		self::assertStringNotContainsString('falsch', $again);
		self::assertSame(hash('sha256', $again), $closings->findByMonth($this->companyId)[$this->m2]->getPdfSha256());
	}

	public function testReceiptPathStaysInTheFilesOfTheUser(): void {
		$this->start('10');
		foreach (['to_bank' => [], 'expense' => ['supplierName' => 'S', 'category' => 'office', 'vatRate' => '0']] as $type => $more) {
			foreach (['..', '../admin/files/x.pdf', 'x/../../admin/files/x.pdf', '/admin/files/x.pdf'] as $path) {
				try {
					$this->book->add(self::USER, $this->companyId, $more + ['type' => $type, 'amount' => '1', 'filePath' => $path, 'date' => $this->today]);
					self::fail('Accepted ' . $path);
				} catch (ValidationException $e) {
					self::assertArrayHasKey('filePath', $e->errors);
				}
			}
		}
	}

	/** An AI client with only the cash book must not reverse payments or expenses. */
	public function testMcpReversalNeedsTheGroupOfTheOrigin(): void {
		$this->start('100');
		$expense = $this->book->add(self::USER, $this->companyId, ['type' => 'expense', 'amount' => '5', 'vatRate' => '0', 'supplierName' => 'S', 'category' => 'office', 'date' => $this->today]);
		$private = $this->book->add(self::USER, $this->companyId, ['type' => 'private_withdrawal', 'amount' => '5', 'date' => $this->today]);
		foreach ([false, true] as $enabled) {
			$settings = $this->createMock(McpSettings::class);
			$settings->method('isGroupEnabled')->willReturn($enabled);
			$tools = (new CashBookTools($this->book, $settings))->tools();
			$reverse = array_values(array_filter($tools, static fn (Tool $t): bool => $t->name === 'reverse_cash_entry'))[0];
			$call = fn (int $id) => ($reverse->handler)(new Args(['companyId' => $this->companyId, 'id' => $id, 'reason' => 'x'], fn (): int => $this->companyId), self::USER);
			if ($enabled) {
				self::assertSame(500, $call($expense['id'])['amount']);
				continue;
			}
			self::assertSame(500, $call($private['id'])['amount']);
			try {
				$call($expense['id']);
				self::fail('Reversed an expense without its group');
			} catch (ValidationException $e) {
				self::assertArrayHasKey('id', $e->errors);
			}
		}
	}

	/** A month with many entries is rendered in parts, so it does not run out of memory. */
	public function testPdfOfABusyMonth(): void {
		$rows = [];
		$balance = 1000;
		$number = 2 * InvoicePdfRenderer::CASH_ROWS_PER_PART + 1;
		for ($i = 1; $i <= $number; $i++) {
			$balance += 119;
			$rows[] = ['id' => $i, 'number' => sprintf('KB-2026-%04d', $i), 'date' => '2026-11-10', 'type' => 'income', 'text' => 'Verkauf', 'receiptNumber' => null, 'amount' => 119, 'direction' => 'in',
				'balance' => $balance, 'taxes' => [['rateE6' => 19000000, 'net' => 100, 'tax' => 19]], 'reversed' => false, 'reason' => null, 'createdBy' => 'x', 'createdAt' => 1797000000];
		}
		$pdf = Server::get(CashBookPdf::class)->render(Server::get(CompanyMapper::class)->find($this->companyId), '2026-11', [
			'intact' => true, 'complete' => true, 'opening' => 1000, 'income' => $balance - 1000, 'expenses' => 0, 'closingBalance' => $balance, 'entries' => $rows, 'taxes' => [], 'counts' => [],
			'categories' => [['category' => 'income', 'type' => 'income', 'label' => 'Bareinnahme', 'count' => $number, 'in' => $balance - 1000, 'out' => 0]],
		], null);
		$text = preg_replace('/\s+/u', ' ', (new Parser())->parseContent($pdf)->getText());
		foreach ($rows as $row) {
			self::assertSame(1, substr_count($text, $row['number']), $row['number']);
		}
		// Opening, closing and signature once, the balance carried over to both further parts
		self::assertSame([1, 1, 1], array_map(static fn (string $s): int => substr_count($text, $s), ['Anfangsbestand /', 'Endbestand /', 'Datum, Unterschrift']));
		self::assertSame(4, substr_count($text, 'Übertrag'));
	}

	/** A mistyped receipt date in the future, reversed before the cash book is started: no cash is missing afterwards. */
	public function testStartAfterReversalsOfMistypedPurchases(): void {
		$expenses = Server::get(ExpenseService::class);
		$day = fn (string $days): string => (new DateTimeImmutable($this->today))->modify($days)->format('Y-m-d');
		$expenses->reverse(self::USER, $this->companyId, (int)$this->expense('119', $this->m1 . '-10', $day('+1 year'))->getId());
		// Paid and received in the future: taken back before any cash moved
		$expenses->reverse(self::USER, $this->companyId, (int)$this->expense('50', $day('+3 days'), $day('+5 days'))->getId());
		$this->start('200', $this->m1 . '-01');
		self::assertSame([20000, true], [$this->month()['balance'], $this->month()['complete']]);
		self::assertSame([$this->m1 . '-10' => -11900, $this->today => 11900], array_column([...$this->month($this->m1)['entries'], ...$this->month()['entries']], 'amount', 'date'));
	}

	/** The cash account follows the book, the expense account the receipt date, and both end at zero. */
	public function testExportOfAReversedPurchaseWithAReceiptDateInTheFuture(): void {
		$this->start('200');
		$receipt = (new DateTimeImmutable($this->today))->modify('+2 months')->format('Y-m-d');
		$expense = $this->expense('119', $this->m1 . '-10', $receipt);
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, (int)$expense->getId(), $this->today, 'Tippfehler');
		$company = Server::get(CompanyMapper::class)->find($this->companyId);
		$settings = AccountingSettings::of($company);
		foreach ([null, static fn (): string => '70000'] as $creditor) {
			$move = [];
			foreach (Server::get(BookingCollector::class)->collect($company, $settings, $this->m2 . '-01', '2999-01-01', [], $creditor)['bookings'] as $b) {
				$sign = $b->debit ? 1 : -1;
				foreach ([[$b->account, $sign], [$b->contraAccount, -$sign]] as [$account, $s]) {
					$move[$account][$b->date] = ($move[$account][$b->date] ?? 0) + $s * $b->amount;
				}
			}
			$cash = array_filter($move[$settings['accounts']['cash']] ?? []);
			ksort($cash);
			self::assertSame([$this->m1 . '-10' => -11900, $this->today => 11900], $cash);
			self::assertSame([], array_filter(array_map('array_sum', $move)));
			self::assertSame(0, array_sum($move[$settings['accounts'][AccountingSettings::expenseKey('office')]]));
		}
	}
}

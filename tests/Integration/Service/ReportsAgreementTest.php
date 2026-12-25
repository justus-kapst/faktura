<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** VAT return, yearly summary and booking export of a company tell the same story (Germany, some tests Austria). */
final class ReportsAgreementTest extends TestCase {
	private const USER = 'faktura-reports-test';

	private int $companyId;
	private string $today;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->today = date('Y-m-d');
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		])->getId();
		$this->change(static fn ($c) => $c->setVatCashBasis(true));
		Server::get(AccountingExportService::class)->updateSettings(self::USER, $this->companyId, [
			'chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4', 'fiscalYearStartMonth' => '1',
		]);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function change(callable $change): void {
		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$change($company);
		$mapper->update($company);
	}

	private function customer(string $country): int {
		return (int)Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Kunde ' . $country, 'countryCode' => $country, 'street' => 'Weg 1', 'postalCode' => '10117', 'city' => 'Ort',
		] + (['FR' => ['vatId' => 'FR40303265045'], 'CH' => ['vatId' => 'CHE123456788MWST']][$country] ?? []))->getId();
	}

	/** @param list<array{string, string}> $lines unit price and VAT rate key */
	private function document(int $customer, array $lines, array $more = ['type' => 'invoice']): int {
		$documents = Server::get(DocumentService::class);
		return (int)$documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, $more + [
			'customerId' => $customer,
			'lines' => array_map(static fn (array $l): array => ['name' => 'Position', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $l[0], 'vatRateKey' => $l[1]], $lines),
		])->getId())->getId();
	}

	private function pay(int $document, string $amount): void {
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $document, ['amount' => $amount, 'paidOn' => $this->today]);
	}

	/** @param array<string, mixed> $line */
	private function expense(array $line, ?string $date = null, array $supplier = []): int {
		$expenses = Server::get(ExpenseService::class);
		$date ??= $this->today;
		$e = $expenses->create(self::USER, $this->companyId, $supplier + ['supplierName' => 'Händler', 'receiptDate' => $date, 'paidOn' => $date, 'lines' => [$line + ['vatRate' => '19']]]);
		return (int)$expenses->book(self::USER, $this->companyId, (int)$e->getId())->getId();
	}

	/** @return array<string, mixed> with the fields by number */
	private function vatReturn(): array {
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)date('Y'), date('m'));
		return ['fields' => array_column($r['fields'], null, 'key')] + $r;
	}

	private function summary(): array {
		return Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)date('Y'));
	}

	/** @return list<list<string>> amount, side, account, contra account, tax key */
	private function export(): array {
		$content = Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'datev', (int)date('Y'), date('m'))['content'];
		$lines = array_slice(explode("\r\n", rtrim(mb_convert_encoding($content, 'UTF-8', 'Windows-1252'))), 2);
		return array_map(static function (string $l): array {
			$r = str_getcsv($l, ';', '"', '');
			return [$r[0], $r[1], $r[6], $r[7], $r[8]];
		}, $lines);
	}

	private function warnings(): array {
		return Server::get(AccountingExportService::class)->preview(self::USER, $this->companyId, 'datev', (int)date('Y'), date('m'))['warnings'];
	}

	public function testCreditNoteOfOneRateLeavesTheVatOfTheOther(): void {
		$customer = $this->customer('DE');
		$invoice = $this->document($customer, [['100', 'standard'], ['100', 'reduced_7']]);
		$credit = $this->document($customer, [['100', 'reduced_7']], ['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
		$this->pay($invoice, '119');
		$f = $this->vatReturn()['fields'];
		self::assertSame([10000, 1900], [$f['81']['base'], $f['81']['tax']]);
		self::assertArrayNotHasKey('86', $f);
		$s = $this->summary();
		self::assertSame([11900, 1900], [$s['income']['gross'], $s['income']['tax']]);

		// Paid in full and refunded in money: the same result
		$this->pay($invoice, '107');
		$this->pay($credit, '107');
		$f = $this->vatReturn()['fields'];
		self::assertSame([10000, 1900], [$f['81']['base'], $f['81']['tax']]);
		self::assertArrayNotHasKey('86', $f);
		$s = $this->summary();
		self::assertSame([11900, 1900], [$s['income']['gross'], $s['income']['tax']]);
	}

	/** 119 with 3 % discount: 115.43 arrive, net and VAT shrink with both VAT methods, and the account of the customer is even */
	public function testCashDiscountLowersTurnoverAndVat(): void {
		$invoice = $this->document($this->customer('DE'), [['100', 'standard']], ['type' => 'invoice', 'discountPercent' => '3', 'discountDays' => '7']);
		$payments = Server::get(PaymentService::class);
		try {
			$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '100', 'paidOn' => $this->today, 'withDiscount' => true]);
			self::fail('more than the agreed discount');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('withDiscount', $e->errors);
		}
		$payment = $payments->add(self::USER, $this->companyId, $invoice, ['amount' => '115.43', 'paidOn' => $this->today, 'withDiscount' => true]);
		$document = Server::get(DocumentService::class)->get(self::USER, $this->companyId, $invoice)['document'];
		self::assertSame(['paid', 11900], [$document->getPaymentStatus(), $document->getPaidTotal()]);
		foreach ([true, false] as $cashBasis) {
			$this->change(static fn ($c) => $c->setVatCashBasis($cashBasis));
			$f = $this->vatReturn()['fields'];
			self::assertSame([9700, 1843], [$f['81']['base'], $f['81']['tax']], $cashBasis ? 'cash basis' : 'accrual');
		}
		$s = $this->summary();
		self::assertSame([11543, 1843, 1], [$s['income']['gross'], $s['income']['tax'], $s['income']['count']]);
		self::assertSame([['119,00', 'S', '10000', '8400', ''], ['3,57', 'H', '10000', '8400', ''], ['115,43', 'S', '1200', '10000', '']], $this->export());

		// Without the payment there is no discount either
		$payments->delete(self::USER, $this->companyId, (int)$payment->getId());
		self::assertSame([], $payments->list(self::USER, $this->companyId, $invoice));
		self::assertSame(1900, $this->vatReturn()['fields']['81']['tax']);
	}

	/**
	 * Quote over 1,000 + 200 net, 30 % down payment, final invoice: the VAT of
	 * the down payment is due when it is paid, and together the two invoices
	 * report the order once.
	 */
	public function testDownPaymentAndFinalInvoice(): void {
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$customer = $this->customer('DE');
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $customer, 'lines' => [
			['name' => 'Arbeit', 'quantity' => '10', 'unitCode' => 'HUR', 'unitPrice' => '100', 'vatRateKey' => 'standard'],
			['name' => 'Buch', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '200', 'vatRateKey' => 'reduced_7'],
		]]);
		$order = $documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'order_confirmation');
		self::assertSame('accepted', $documents->get(self::USER, $this->companyId, (int)$quote->getId())['document']->getStatus());
		$down = $documents->downPayment(self::USER, $this->companyId, (int)$order->getId(), ['percent' => '30']);
		$order = $documents->get(self::USER, $this->companyId, (int)$order->getId())['document'];
		self::assertSame('sent', $order->getStatus());
		self::assertStringStartsWith('AU-', (string)$order->getNumber());
		self::assertSame([36000, 5700 + 420], [$down->getNetTotal(), $down->getTaxTotal()]);
		$down = $documents->finalize(self::USER, $this->companyId, (int)$down->getId());

		// Issued only: no VAT yet, nothing to deduct
		self::assertArrayNotHasKey('81', $this->vatReturn()['fields']);
		self::assertSame([], $this->export());
		$early = $documents->derive(self::USER, $this->companyId, (int)$order->getId(), 'invoice');
		self::assertSame(120000, $early->getNetTotal());
		$documents->delete(self::USER, $this->companyId, (int)$early->getId());

		$payments->add(self::USER, $this->companyId, (int)$down->getId(), ['amount' => '421.20', 'paidOn' => $this->today]);
		$f = $this->vatReturn()['fields'];
		self::assertSame([[30000, 5700], [6000, 420]], [[$f['81']['base'], $f['81']['tax']], [$f['86']['base'], $f['86']['tax']]]);
		self::assertCount(3, $this->export(), 'payment and its revenue in two rates');

		// The final invoice may start from the quote as well: same order
		$final = $documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'invoice');
		self::assertSame(['Schlussrechnung', 84000, 13300 + 980], [$final->getTitle(), $final->getNetTotal(), $final->getTaxTotal()]);
		$again = $documents->derive(self::USER, $this->companyId, (int)$order->getId(), 'invoice');
		self::assertSame(120000, $again->getNetTotal(), 'deducted only once');
		$input = DocumentService::copyInput($final, $documents->get(self::USER, $this->companyId, (int)$final->getId())['lines']);
		$documents->update(self::USER, $this->companyId, (int)$again->getId(), $input);
		$partial = $input;
		array_pop($partial['lines']);
		$documents->update(self::USER, $this->companyId, (int)$final->getId(), $partial);
		$refused = function (Document $document, string $message) use ($documents): void {
			try {
				$documents->finalize(self::USER, $this->companyId, (int)$document->getId());
				self::fail($message);
			} catch (FinalizationException $e) {
				self::assertStringContainsString($message, $e->getMessage());
			}
		};
		$refused($final, 'must be deducted in full');
		$documents->update(self::USER, $this->companyId, (int)$final->getId(), $input);
		$final = $documents->finalize(self::USER, $this->companyId, (int)$final->getId());
		$refused($again, 'already deducted');

		$f = $this->vatReturn()['fields'];
		self::assertSame([[100000, 19000], [20000, 1400]], [[$f['81']['base'], $f['81']['tax']], [$f['86']['base'], $f['86']['tax']]]);
		$payments->add(self::USER, $this->companyId, (int)$final->getId(), ['amount' => '982.80', 'paidOn' => $this->today]);
		$s = $this->summary();
		self::assertSame([140400, 20400], [$s['income']['gross'], $s['income']['tax']]);
	}

	/** @return iterable<string, array{string, bool}> */
	public static function countriesAndMethods(): iterable {
		foreach (['AT', 'DE'] as $country) {
			yield "$country by invoice" => [$country, false];
			yield "$country by payment" => [$country, true];
		}
	}

	/**
	 * One order from the quote to the bank statement, over four months:
	 * down payment issued in September and paid in October, final invoice in
	 * November, paid with cash discount in December through a bank import.
	 */
	#[DataProvider('countriesAndMethods')]
	public function testOrderOverSeveralMonths(string $country, bool $cashBasis): void {
		$at = $country === 'AT';
		$this->change(static function ($c) use ($at, $cashBasis): void {
			$c->setVatCashBasis($cashBasis);
			if ($at) {
				$c->setCountryCode('AT');
				$c->setVatId('ATU12345678');
				$c->setAccountingSettings(null);
			}
		});
		$documents = Server::get(DocumentService::class);
		$bank = Server::get(BankImportService::class);
		$finalize = fn (Document $d, array $changes): Document => $documents->finalize(self::USER, $this->companyId, (int)$documents->update(self::USER, $this->companyId, (int)$d->getId(),
			$changes + DocumentService::copyInput($d, $documents->get(self::USER, $this->companyId, (int)$d->getId())['lines']))->getId());
		$camt = static fn (string $amount, string $date, string $text): string => '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
			. '<GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-09T00:00:00</CreDtTm></GrpHdr><Stmt><Id>1</Id><Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>'
			. "<Ntry><Amt Ccy=\"EUR\">$amount</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>$date</Dt></BookgDt><AcctSvcrRef>$date</AcctSvcrRef><BkTxCd/>"
			. "<NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Kunde $country</Nm></Dbtr></RltdPties><RmtInf><Ustrd>$text</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>";
		$pay = function (Document $d, string $amount, string $date) use ($bank, $camt, $documents): void {
			$bank->import(self::USER, $this->companyId, "$date.xml", $camt($amount, $date, 'Rechnung ' . $d->getNumber()));
			self::assertSame([], $bank->entries(self::USER, $this->companyId, 'open'), 'booked without a question');
			$paid = $documents->get(self::USER, $this->companyId, (int)$d->getId())['document'];
			self::assertSame(['paid', $d->getGrossTotal()], [$paid->getPaymentStatus(), $paid->getPaidTotal()]);
		};

		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer($country), 'lines' => [
			['name' => 'Arbeit', 'quantity' => '100', 'unitCode' => 'HUR', 'unitPrice' => '100', 'vatRateKey' => 'standard'],
			['name' => 'Buch', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => $at ? 'reduced_10' : 'reduced_7'],
		]]);
		$order = $documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'order_confirmation');
		$down = $finalize($documents->downPayment(self::USER, $this->companyId, (int)$order->getId(), ['percent' => '30']), ['issueDate' => '2026-09-10']);
		$pay($down, $at ? '3930.00' : '3891.00', '2026-10-05');
		$draft = $documents->derive(self::USER, $this->companyId, (int)$order->getId(), 'invoice');
		$final = $finalize($draft, ['issueDate' => '2026-11-20', 'discountPercent' => '3', 'discountDays' => '14']);
		self::assertSame($at ? 917000 : 907900, $final->getGrossTotal());
		$pay($final, $at ? '8894.90' : '8806.63', '2026-12-02');

		self::assertSame($at ? 'Erhalten: 3.000,00 € netto + 20 % USt 600,00 € = 3.600,00 €' : 'Erhalten: 3.000,00 € netto + 19 % USt 570,00 € = 3.570,00 €',
			$documents->get(self::USER, $this->companyId, (int)$final->getId())['lines'][2]->getDescription());

		// 000 and the VAT to pay, then the two rates. Net 11,000 less 3 % of the final invoice (210 + 21).
		$vat = [];
		$export = [];
		foreach (['09', '10', '11', '12'] as $month) {
			$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, 2026, $month);
			$f = array_column($r['fields'], null, 'key');
			$vat[$month] = [$r['payable'], $f[$at ? '022' : '81']['base'] ?? 0, $f[$at ? '029' : '86']['base'] ?? 0, $f['000']['base'] ?? 0, $f['090']['tax'] ?? 0];
			$content = mb_convert_encoding((string)Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, $at ? 'rzl' : 'datev', 2026, $month)['content'], 'UTF-8', 'Windows-1252');
			// Balance per account of the customer and of the revenue
			$cents = static fn (string $n): int => (int)round(100 * (float)str_replace(',', '.', $n));
			foreach (explode("\r\n", rtrim($content)) as $line) {
				$c = str_getcsv($line, ';', '"', '');
				if ($at && isset($c[7])) {
					$export[$c[0]] = ($export[$c[0]] ?? 0) + $cents($c[6]) - $cents($c[7]);
				} elseif (!$at && in_array($c[1] ?? '', ['S', 'H'], true)) {
					$amount = $c[1] === 'S' ? $cents($c[0]) : -$cents($c[0]);
					$export[$c[6]] = ($export[$c[6]] ?? 0) + $amount;
					$export[$c[7]] = ($export[$c[7]] ?? 0) - $amount;
				}
			}
		}
		self::assertSame(match (true) {
			$at && !$cashBasis => ['09' => [0, 0, 0, 0, 0], '10' => [63000, 300000, 30000, 330000, 0], '11' => [147000, 700000, 70000, 770000, 0], '12' => [-4410, 0, 0, 0, -4410]],
			$at => ['09' => [0, 0, 0, 0, 0], '10' => [63000, 300000, 30000, 330000, 0], '11' => [0, 0, 0, 0, 0], '12' => [142590, 679000, 67900, 746900, 0]],
			!$cashBasis => ['09' => [0, 0, 0, 0, 0], '10' => [59100, 300000, 30000, 0, 0], '11' => [137900, 700000, 70000, 0, 0], '12' => [-4137, -21000, -2100, 0, 0]],
			default => ['09' => [0, 0, 0, 0, 0], '10' => [59100, 300000, 30000, 0, 0], '11' => [0, 0, 0, 0, 0], '12' => [133763, 679000, 67900, 0, 0]],
		}, $vat);

		// The year has the VAT of the four returns, and the account of the customer is even
		$income = $this->summary()['income'];
		self::assertSame([1076900, array_sum(array_column($vat, 0))], [$income['net'], $income['tax']]);
		self::assertSame($at ? [0, 1282490, -979000, -97900] : [0, 1269763, -979000 - 186010, -97900 - 6853],
			$at ? [$export['20000'], $export['2800'], $export['4000'], $export['4010']] : [$export['10000'], $export['1200'], $export['8400'], $export['8300']]);
	}

	public function testDeliveryNoteHasNoAmounts(): void {
		$documents = Server::get(DocumentService::class);
		$invoice = $this->document($this->customer('DE'), [['100', 'standard']]);
		$note = $documents->derive(self::USER, $this->companyId, $invoice, 'delivery_note');
		$note = $documents->setQuoteStatus(self::USER, $this->companyId, (int)$note->getId(), 'sent');
		self::assertStringStartsWith('LS-', (string)$note->getNumber());
		self::assertStringStartsWith('%PDF', Server::get(DocumentPreviewService::class)->pdf(self::USER, $this->companyId, (int)$note->getId())['pdf']);
		self::assertSame(1900, $this->vatReturn()['fields']['81']['tax'] ?? 1900);
		$this->expectException(FinalizationException::class);
		$documents->finalize(self::USER, $this->companyId, (int)$note->getId());
	}

	public function testOverpaymentIsIncomeWithoutVat(): void {
		$invoice = $this->document($this->customer('DE'), [['1000', 'standard']]);
		$this->pay($invoice, '700');
		$this->pay($invoice, '700');
		$f = $this->vatReturn()['fields'];
		self::assertSame([100000, 19000], [$f['81']['base'], $f['81']['tax']]);
		$income = $this->summary()['income'];
		self::assertSame([140000, 19000, 21000], [$income['gross'], $income['tax'], $income['taxFree']]);
		$overpaid = array_column($this->warnings(), 'document', 'code')['overpaid'];
		self::assertStringEndsWith('(210,00 EUR)', $overpaid);
	}

	public function testReverseChargeOutsideTheEu(): void {
		$this->document($this->customer('FR'), [['300', 'reverse_charge']]);
		$swiss = $this->document($this->customer('CH'), [['200', 'reverse_charge']]);
		$f = $this->vatReturn()['fields'];
		self::assertSame(30000, $f['21']['base'], 'by invoice date (§ 18b UStG)');
		self::assertArrayNotHasKey('45', $f, 'by payment');
		$this->pay($swiss, '200');
		self::assertSame(20000, $this->vatReturn()['fields']['45']['base']);
		$rows = $this->export();
		self::assertContains(['300,00', 'S', '10000', '8336', ''], $rows);
		self::assertContains(['200,00', 'S', '10000', '8338', ''], $rows);
	}

	public function testDiscountOfAnotherRateIsBookedOnTheOtherSide(): void {
		$this->document($this->customer('DE'), [['1000', 'standard'], ['-100', 'reduced_7']]);
		$rows = $this->export();
		self::assertContains(['1190,00', 'S', '10000', '8400', ''], $rows);
		self::assertContains(['107,00', 'H', '10000', '8300', ''], $rows);
	}

	public function testExportKeepsTheVatStatusOfTheBooking(): void {
		$this->expense(['category' => 'office', 'amount' => '119']);
		$this->change(static fn ($c) => $c->setSmallBusiness(true));
		$this->expense(['category' => 'office', 'amount' => '238']);
		$this->document($this->customer('DE'), [['50', 'standard']]);
		foreach ([true, false] as $small) {
			$this->change(static fn ($c) => $c->setSmallBusiness($small));
			$rows = $this->export();
			self::assertContains(['119,00', 'S', '4930', '1200', '9'], $rows);
			self::assertContains(['238,00', 'S', '4930', '1200', ''], $rows);
			self::assertContains(['50,00', 'S', '10000', '8195', ''], $rows);
		}
	}

	public function testFixedAssetAndRateWithoutTaxKey(): void {
		$this->expense(['category' => 'depreciation', 'amount' => '2380']);
		$this->expense(['category' => 'office', 'amount' => '120', 'vatRate' => '20']);
		self::assertContains(['2380,00', 'S', '4830', '1200', '9'], $this->export());
		$assets = Server::get(AssetService::class);
		$assets->create(self::USER, $this->companyId, ['name' => 'Laptop', 'acquiredOn' => $this->today, 'cost' => '2000', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $assets->candidates(self::USER, $this->companyId)[0]['expenseLineId']]);
		self::assertContains(['2380,00', 'S', '0490', '1200', '9'], $this->export());
		$warnings = array_values(array_filter($this->warnings(), static fn (array $w): bool => $w['code'] === 'no_tax_key'));
		self::assertCount(1, $warnings);
		self::assertStringEndsWith('(20 %)', $warnings[0]['document']);
	}

	public function testAustria(): void {
		$this->change(static function ($c): void {
			$c->setCountryCode('AT');
			$c->setVatId('ATU12345678');
			$c->setAccountingSettings(null);
		});
		$this->document($this->customer('FR'), [['300', 'reverse_charge']]);
		$this->document($this->customer('FR'), [['500', 'intra_community']]);
		$this->document($this->customer('CH'), [['200', 'reverse_charge']]);
		self::assertSame(50000, $this->vatReturn()['fields']['017']['base'], 'by invoice date, although nothing is paid');

		$this->expense(['category' => 'depreciation', 'amount' => '2400', 'vatRate' => '20']);
		$this->expense(['category' => 'office', 'amount' => '119', 'vatRate' => '19']);
		$assets = Server::get(AssetService::class);
		$assets->create(self::USER, $this->companyId, ['name' => 'Laptop', 'acquiredOn' => $this->today, 'cost' => '2000', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $assets->candidates(self::USER, $this->companyId)[0]['expenseLineId']]);

		$export = Server::get(AccountingExportService::class);
		$content = $export->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'))['content'];
		$net = [];
		foreach (explode("\r\n", rtrim((string)$content)) as $line) {
			$f = explode(';', $line);
			$net[$f[0]] = [$f[6], $f[7], $f[16]];
		}
		self::assertSame(['0,00', '300,00', '03'], $net['4160'], 'services in the EU');
		self::assertSame(['0,00', '200,00', ''], $net['4195'], 'services outside the EU');
		self::assertSame('2000,00', $net['0600'][0], 'fixed asset');

		$warnings = array_values(array_filter($export->preview(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'))['warnings'],
			static fn (array $w): bool => $w['code'] === 'foreign_vat_rate'));
		self::assertCount(1, $warnings);
		self::assertStringEndsWith('(19 %)', $warnings[0]['document']);
	}

	public function testRecordsBookedAfterTheExportAreListed(): void {
		$date = date('Y-m-15', (int)strtotime('first day of last month'));
		[$year, $month] = [(int)substr($date, 0, 4), substr($date, 5, 2)];
		$export = Server::get(AccountingExportService::class);
		$this->expense(['category' => 'office', 'amount' => '119'], $date);
		self::assertNull($export->preview(self::USER, $this->companyId, 'datev', $year, $month)['late']);
		$export->export(self::USER, $this->companyId, 'datev', $year, $month);
		self::assertSame([], $export->preview(self::USER, $this->companyId, 'datev', $year, $month)['late']['records']);
		sleep(2);
		$this->expense(['category' => 'office', 'amount' => '59.50'], $date);
		$late = $export->preview(self::USER, $this->companyId, 'datev', $year, $month)['late']['records'];
		self::assertCount(1, $late);
		self::assertSame(['expense', $date, 5950], [$late[0]['kind'], $late[0]['date'], $late[0]['amount']]);
		self::assertSame($late, Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $month)['late']['records']);
		$export->export(self::USER, $this->companyId, 'datev', $year, $month);
		self::assertSame([], $export->preview(self::USER, $this->companyId, 'datev', $year, $month)['late']['records']);
	}

	/** The tax advisor still has it in the file. */
	public function testAPaymentDeletedAfterTheExportIsListed(): void {
		$date = date('Y-m-15', (int)strtotime('first day of last month'));
		[$year, $month] = [(int)substr($date, 0, 4), substr($date, 5, 2)];
		$export = Server::get(AccountingExportService::class);
		$payments = Server::get(PaymentService::class);
		$late = fn (): array => $export->preview(self::USER, $this->companyId, 'datev', $year, $month)['late']['records'];
		$customer = $this->customer('DE');
		$invoice = $this->document($customer, [['100', 'standard']]);
		$credit = $this->document($customer, [['100', 'standard']], ['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
		$paid = $payments->add(self::USER, $this->companyId, $invoice, ['amount' => '119', 'paidOn' => $date]);
		$refund = $payments->add(self::USER, $this->companyId, $credit, ['amount' => '19', 'paidOn' => $date]);
		$other = $payments->add(self::USER, $this->companyId, $credit, ['amount' => '1', 'paidOn' => $this->today]);
		$export->export(self::USER, $this->companyId, 'datev', $year, $month);
		sleep(2);
		// Recorded and deleted since: the file never had it. Of another month: not in this file.
		$new = $payments->add(self::USER, $this->companyId, $credit, ['amount' => '2', 'paidOn' => $date]);
		foreach ([$new, $other] as $p) {
			$payments->delete(self::USER, $this->companyId, (int)$p->getId());
		}
		self::assertSame([], $late());
		// A restored backup gives the payments new ids; the log keeps the old ones
		$db = Server::get(IDBConnection::class);
		$db->beginTransaction();
		Server::get(AuditLogService::class)->record($this->companyId, self::USER, 'document', $credit, 'payment', ['payment_id' => (int)$refund->getId(), 'amount' => 1900, 'paid_on' => $date]);
		$db->commit();

		foreach ([$paid, $refund] as $p) {
			$payments->delete(self::USER, $this->companyId, (int)$p->getId());
		}
		self::assertEqualsCanonicalizing([['payment_deleted', $date, -11900], ['payment_deleted', $date, 1900]], array_map(static fn (array $r): array => [$r['kind'], $r['date'], $r['amount']], $late()));
		// The VAT of this company depends on payments
		self::assertSame($late(), Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $month)['late']['records']);
		$export->export(self::USER, $this->companyId, 'datev', $year, $month);
		self::assertSame([], $late());
	}

	/** @return iterable<string, array{string, string, string, ?string, array<string, ?int>}> country, customer, rate, field, tax base by month */
	public static function downPaymentPeriods(): iterable {
		// Order over 1,000: 30 % invoiced in September and paid in October, final invoice in November
		$total = ['09' => null, '10' => null, '11' => 100000];
		$payment = ['09' => null, '10' => 30000, '11' => 70000];
		yield 'DE supply to the EU' => ['DE', 'FR', 'intra_community', '41', $total];
		yield 'DE service to the EU' => ['DE', 'FR', 'reverse_charge', '21', $total];
		yield 'DE domestic reverse charge' => ['DE', 'DE', 'reverse_charge', '60', $payment];
		yield 'DE service outside the EU' => ['DE', 'CH', 'reverse_charge', '45', $total];
		yield 'DE export' => ['DE', 'CH', 'export', '43', $total];
		yield 'AT export' => ['AT', 'CH', 'export', '011', $payment];
		yield 'AT supply to the EU' => ['AT', 'FR', 'intra_community', '017', $total];
		yield 'AT service to the EU' => ['AT', 'FR', 'reverse_charge', null, $total];
		yield 'AT domestic reverse charge' => ['AT', 'AT', 'reverse_charge', '021', $payment];
	}

	/** @param array<string, ?int> $expected */
	#[DataProvider('downPaymentPeriods')]
	public function testPeriodOfDownPaymentsWithoutVat(string $country, string $buyer, string $rate, ?string $field, array $expected): void {
		$this->change(static function ($c) use ($country): void {
			$c->setVatCashBasis(false);
			$c->setCountryCode($country);
			$c->setVatId($country === 'AT' ? 'ATU12345678' : 'DE123456789');
			$c->setAccountingSettings(null);
		});
		$documents = Server::get(DocumentService::class);
		$service = Server::get(VatReturnService::class);
		$issue = fn (Document $d, string $date): Document => $documents->finalize(self::USER, $this->companyId, (int)$documents->update(self::USER, $this->companyId, (int)$d->getId(),
			['issueDate' => $date] + DocumentService::copyInput($d, $documents->get(self::USER, $this->companyId, (int)$d->getId())['lines']))->getId());
		$report = fn (string $period): array => $service->report(self::USER, $this->companyId, 2026, $period);
		$base = static function (array $r) use ($field): ?int {
			return $field === null
				? (array_sum(array_column($r['unreported'], 'base')) ?: null)
				: array_column($r['fields'], 'base', 'key')[$field] ?? null;
		};
		$customer = $this->customer($buyer);
		if ($buyer === $country) {
			$c = Server::get(CustomerService::class);
			$c->update(self::USER, $this->companyId, $customer, ['name' => 'Bau GmbH', 'countryCode' => $buyer, 'street' => 'Weg 1', 'postalCode' => '1010', 'city' => 'Ort', 'vatId' => $buyer === 'AT' ? 'ATU12345675' : 'DE136695976']);
		}
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $customer, 'lines' => [
			['name' => 'Auftrag', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => $rate],
		]]);
		$down = $issue($documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '30']), '2026-09-10');
		$id = (int)$down->getId();
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $id, ['amount' => '300', 'paidOn' => '2026-10-05']);
		$deferred = $expected['11'] === 100000;
		$ask = $field === '011';
		self::assertSame($deferred ? [$id] : [], array_column($report('10')['downPayments']['waiting'], 'id'));
		$final = $issue($documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'invoice'), '2026-11-20');
		self::assertSame(70000, $final->getNetTotal());

		$months = static fn (): array => array_map(static fn (string $m): ?int => $base($report($m)), array_combine(['09', '10', '11'], ['09', '10', '11']));
		self::assertSame($expected, $months());
		self::assertSame([], $report('11')['downPayments']['waiting']);
		self::assertSame($ask ? [[$id, '2026-10', false, true]] : [], array_map(static fn (array $d): array => [$d['id'], $d['month'], $d['chosen'], $d['paid']], $report('10')['downPayments']['choices']));
		self::assertSame([], $report('11')['downPayments']['choices']);

		if (!$ask) {
			$this->expectException(FinalizationException::class);
			$service->chooseMonth(self::USER, $this->companyId, $id, '2026-10');
		}
		foreach (['2026-10' => ['09' => null, '10' => 30000, '11' => 70000], '2026-11' => ['09' => null, '10' => null, '11' => 100000]] as $month => $chosen) {
			$service->chooseMonth(self::USER, $this->companyId, $id, $month);
			self::assertSame($chosen, $months());
			self::assertSame(100000, $base($report('Q4')));
			self::assertSame([$month], array_column($report(substr($month, 5))['downPayments']['choices'], 'month'));
		}
		$service->chooseMonth(self::USER, $this->companyId, $id, null);
		self::assertSame($expected, $months());
		$this->expectException(ValidationException::class);
		$service->chooseMonth(self::USER, $this->companyId, $id, '2026-13');
	}

	/** Cash-basis VAT: the total of an export stands in the month of the final invoice, its payment and a credit note's refund change nothing. */
	public function testExportAfterADownPaymentWithCashBasis(): void {
		$this->change(static function ($c): void {
			$c->setVatCashBasis(true);
			$c->setCountryCode('DE');
		});
		$documents = Server::get(DocumentService::class);
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer('CH'), 'lines' => [
			['name' => 'Ware', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'export'],
		]]);
		$down = $documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '30'])->getId());
		$this->pay((int)$down->getId(), '300');
		$field = fn (): int => $this->vatReturn()['fields']['43']['base'] ?? 0;
		self::assertSame(0, $field());
		$final = $documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'invoice')->getId());
		self::assertSame(100000, $field());
		$this->pay((int)$final->getId(), '700');
		self::assertSame(100000, $field());
		$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$final->getId(), 'credit_note')->getId());
		self::assertSame(0, $field());
	}

	/** The final invoice is taken back in full: so is the down payment it reported, until it is deducted again. */
	public function testFinalInvoiceOfAnEuSupplyTakenBack(): void {
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$documents = Server::get(DocumentService::class);
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer('FR'), 'lines' => [
			['name' => 'Ware', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'intra_community'],
		]]);
		$down = $documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '30'])->getId());
		$this->pay((int)$down->getId(), '300');
		$field = fn (): int => $this->vatReturn()['fields']['41']['base'] ?? 0;
		self::assertSame(0, $field());
		foreach ([1, 2] as $round) {
			$final = $documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'invoice')->getId());
			self::assertSame(100000, $field(), "invoice $round");
			$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$final->getId(), 'credit_note')->getId());
			self::assertSame(0, $field(), "taken back $round");
			self::assertCount(1, $this->vatReturn()['downPayments']['waiting']);
		}
	}

	/** With accrual taxation the VAT still follows the payments of a down payment and cash discounts. */
	public function testDownPaymentOnThePersonalAccountAndDeletedAfterTheExport(): void {
		$date = date('Y-m-15', (int)strtotime('first day of last month'));
		[$year, $month] = [(int)substr($date, 0, 4), substr($date, 5, 2)];
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$export = Server::get(AccountingExportService::class);
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$export->updateSettings(self::USER, $this->companyId, ['chart' => 'SKR03', 'consultantNumber' => '1001', 'clientNumber' => '1', 'personalDebtors' => true, 'firstDebtorAccount' => '10001']);
		$customer = $this->customer('DE');
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $customer, 'lines' => [
			['name' => 'Arbeit', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard'],
		]]);
		$down = $documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '30']);
		$documents->finalize(self::USER, $this->companyId, (int)$down->getId());
		$downPaid = $payments->add(self::USER, $this->companyId, (int)$down->getId(), ['amount' => '357', 'paidOn' => $date]);
		$file = $export->export(self::USER, $this->companyId, 'datev', $year, $month);
		self::assertSame(2, $file['count'], 'the payment and its revenue');
		self::assertSame(2, substr_count($file['content'], '10001'), 'both on the account of the customer');

		// An ordinary payment does not change this VAT return, a discount does
		$ordinary = $this->document($customer, [['100', 'standard']]);
		$discounted = $this->document($customer, [['100', 'standard']], ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => 14]);
		$paid = [
			$payments->add(self::USER, $this->companyId, $ordinary, ['amount' => '119', 'paidOn' => $date]),
			$payments->add(self::USER, $this->companyId, $discounted, ['amount' => '116.62', 'paidOn' => $date, 'withDiscount' => true]),
		];
		$export->export(self::USER, $this->companyId, 'datev', $year, $month);
		sleep(2);
		$late = fn (): array => array_map(static fn (array $r): array => [$r['kind'], $r['amount']], Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $month)['late']['records']);
		self::assertSame([], $late());
		foreach ([$downPaid, ...$paid] as $p) {
			$payments->delete(self::USER, $this->companyId, (int)$p->getId());
		}
		self::assertEqualsCanonicalizing([['payment_deleted', -35700], ['payment_deleted', -238]], $late());
		$payments->add(self::USER, $this->companyId, (int)$down->getId(), ['amount' => '100', 'paidOn' => $date]);
		$payments->add(self::USER, $this->companyId, $ordinary, ['amount' => '100', 'paidOn' => $date]);
		self::assertEqualsCanonicalizing([['payment_deleted', -35700], ['payment_deleted', -238], ['payment', 10000]], $late());
	}

	public function testPurchasesWithoutVatThatMayBeReverseChargeAreReported(): void {
		$service = ['category' => 'telecom', 'amount' => '50', 'vatRate' => '0'];
		$expected = [
			$this->expense($service, null, ['supplierName' => 'Cloud Ltd', 'supplierVatId' => 'IE6388047V']),
			$this->expense($service, null, ['supplierName' => 'Hosting Inc.', 'supplierCountry' => 'US']),
			$this->expense(['category' => 'subcontractors'] + $service, null, ['supplierName' => 'Trockenbau', 'supplierVatId' => 'DE123456789']),
			// The scan takes the country from the address of a branch
			$this->expense($service, null, ['supplierName' => 'Ads Ltd', 'supplierCountry' => 'DE', 'supplierVatId' => 'IE6388047V']),
		];
		$this->expense($service, null, ['supplierName' => 'Post', 'supplierCountry' => 'DE']);
		$this->expense($service);
		$this->expense(['category' => 'subcontractors', 'amount' => '119']);
		$this->expense(['vatRate' => '20'] + $service, null, ['supplierName' => 'Hotel Wien', 'supplierCountry' => 'AT']);
		$numbers = array_map(fn (int $id): string => (string)Server::get(ExpenseService::class)->get(self::USER, $this->companyId, $id)['expense']->getNumber(), $expected);
		$reported = array_column(array_filter($this->warnings(), static fn (array $w): bool => $w['code'] === 'reverse_charge'), 'document');
		self::assertSame([$numbers[0] . ' (Cloud Ltd)', $numbers[1] . ' (Hosting Inc.)', $numbers[2] . ' (Trockenbau)', $numbers[3] . ' (Ads Ltd)'], $reported);
	}

	/** A reversal from before the update, on a day before the receipt date: its input tax counts in the month of the receipt. */
	public function testALateReversalIsListedInTheMonthItsTaxBelongsTo(): void {
		[$paid, $receipt] = array_map(static fn (string $m): string => date('Y-m-15', (int)strtotime('first day of ' . $m)), ['-2 months', 'last month']);
		$expenses = Server::get(ExpenseService::class);
		$export = Server::get(AccountingExportService::class);
		$id = (int)$expenses->create(self::USER, $this->companyId, ['supplierName' => 'Händler', 'receiptDate' => $receipt, 'paidOn' => $paid, 'lines' => [['category' => 'office', 'amount' => '119', 'vatRate' => '19']]])->getId();
		$expenses->book(self::USER, $this->companyId, $id);
		foreach ([$paid, $receipt] as $d) {
			$export->export(self::USER, $this->companyId, 'datev', (int)substr($d, 0, 4), substr($d, 5, 2));
		}
		sleep(2);
		$reversal = $expenses->reverse(self::USER, $this->companyId, $id, $receipt);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_expenses')->set('paid_on', $qb->createNamedParameter($paid))->where($qb->expr()->eq('id', $qb->createNamedParameter($reversal->getId())))->executeStatement();

		$late = fn (object $view, string $d): array => array_map(static fn (array $r): array => [$r['kind'], $r['date'], $r['amount']],
			($view instanceof VatReturnService ? $view->report(self::USER, $this->companyId, (int)substr($d, 0, 4), substr($d, 5, 2))
				: $view->preview(self::USER, $this->companyId, 'datev', (int)substr($d, 0, 4), substr($d, 5, 2)))['late']['records']);
		$vat = Server::get(VatReturnService::class);
		self::assertSame([[], [['reversal', $receipt, -11900]]], [$late($vat, $paid), $late($vat, $receipt)]);
		self::assertSame([[['reversal', $paid, -11900]], [['reversal', $receipt, -11900]]], [$late($export, $paid), $late($export, $receipt)]);
	}
}

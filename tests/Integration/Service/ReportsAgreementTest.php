<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Migration\Version001320Date20261225160000;
use OCA\Faktura\Migration\Version001340Date20261225180000;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\ChangedFigures;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaidTaxes;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\VatPaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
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
	 * Orders of events after an invoice with 2 % cash discount: what the
	 * customer gets back is never more than was received, and in the end the
	 * VAT is that of the money kept, with both VAT methods, in the VAT return,
	 * the yearly summary and the booking export.
	 *
	 * @return iterable<string, array{string, list<array{string, string}>, list<array{string, mixed}>, int, array<string, array{int, int}>}>
	 */
	public static function creditedAfterDiscount(): iterable {
		$one = [['1000', 'standard']];
		$two = [['1000', 'standard'], ['1000', 'reduced_7']];
		foreach (['DE', 'AT'] as $country) {
			// Events: pay (amount, with discount), credit (lines), refund (amount; null: what is open), take back the payment
			yield "$country in full" => [$country, $one, [['pay', true], ['credit', $one], ['refund', null]], 0, []];
			yield "$country in full, refund in parts" => [$country, $one, [['pay', true], ['credit', $one], ['refund', '100'], ['refund', null]], 0, []];
			yield "$country in full, the discount paid back as well" => [$country, $one, [['pay', true], ['credit', $one], ['refund', '1190']], 0, []];
			yield "$country two rates, the discount paid back as well" => [$country, $two, [['pay', true], ['credit', $two], ['refund', '2260']], 0, []];
			yield "$country in part" => [$country, $one, [['pay', true], ['credit', [['500', 'standard']]], ['refund', null]], 1, ['standard' => [50000 - 2000, 0]]];
			yield "$country in two parts" => [$country, $one, [['pay', true], ['credit', [['500', 'standard']]], ['refund', null], ['credit', [['500', 'standard']]], ['refund', null]], 0, []];
			yield "$country credited before the payment" => [$country, $one, [['credit', [['500', 'standard']]], ['pay', true]], 1, ['standard' => [50000 - 2000, 0]]];
			yield "$country credited before the payment and in full after it" => [$country, $one, [['credit', [['500', 'standard']]], ['pay', true], ['credit', [['500', 'standard']]], ['refund', null]], 0, []];
			yield "$country payment deleted after the credit note" => [$country, $one, [['pay', true], ['credit', $one], ['delete', null]], 0, []];
			yield "$country debit returned after the credit note" => [$country, $one, [['pay', true], ['credit', $one], ['return', null]], 0, []];
			yield "$country two rates, in full" => [$country, $two, [['pay', true], ['credit', $two], ['refund', null]], 0, []];
			yield "$country two rates, one of them credited" => [$country, $two, [['pay', true], ['credit', $one], ['refund', null]], 2, []];
		}
	}

	#[DataProvider('creditedAfterDiscount')]
	public function testCreditNoteAfterACashDiscount(string $country, array $lines, array $events, int $kept, array $expected): void {
		$reduced = $country === 'AT' ? 'reduced_10' : 'reduced_7';
		$fix = static fn (array $lines): array => array_map(static fn (array $l): array => [$l[0], $l[1] === 'reduced_7' ? $reduced : $l[1]], $lines);
		if ($country === 'AT') {
			$this->change(static function ($c): void {
				$c->setCountryCode('AT');
				$c->setVatId('ATU12345678');
				$c->setAccountingSettings(null);
			});
		}
		$payments = Server::get(PaymentService::class);
		$documents = Server::get(DocumentService::class);
		$customer = $this->customer($country);
		$open = fn (int $id): int => PaymentService::openAmount($documents->get(self::USER, $this->companyId, $id)['document']);
		$money = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');
		$invoice = $this->document($customer, $fix($lines), ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '10']);
		$total = $open($invoice);
		$discount = intdiv($total * 2, 100);
		$balance = 0;
		$credits = [];
		$paid = null;
		foreach ($events as [$event, $value]) {
			if ($event === 'pay') {
				$balance = $open($invoice) - $discount;
				$paid = $payments->add(self::USER, $this->companyId, $invoice, ['amount' => $money($balance), 'paidOn' => $this->today, 'withDiscount' => $value]);
			} elseif ($event === 'credit') {
				$credits[] = $this->document($customer, $fix($value), ['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
				self::assertLessThanOrEqual($balance, array_sum(array_map($open, $credits)), 'never more than was received');
			} elseif ($event === 'refund') {
				$amount = $value === null ? $open(end($credits)) : (int)$value * 100;
				$payments->add(self::USER, $this->companyId, end($credits), ['amount' => $money($amount), 'paidOn' => $this->today]);
				$balance -= $amount;
			} elseif ($event === 'delete') {
				$payments->delete(self::USER, $this->companyId, (int)$paid->getId());
				$balance = 0;
			} else {
				$payments->record($this->companyId, $invoice, -$balance, $this->today, 'transfer', 'Rücklastschrift', null, self::USER);
				$balance = 0;
			}
		}
		foreach ([$invoice, ...$credits] as $id) {
			self::assertSame(['paid', 0], [$documents->get(self::USER, $this->companyId, $id)['document']->getPaymentStatus(), $open($id)]);
		}
		self::assertSame($kept > 0, $balance > 0);

		$returns = [];
		foreach ([true, false] as $cashBasis) {
			$this->change(static fn ($c) => $c->setVatCashBasis($cashBasis));
			$r = $this->vatReturn();
			$fields = array_diff_key($r['fields'], array_flip(['66', '83', '060', '095', '000']));
			$returns[] = $fields;
			self::assertSame(max(0, $balance), array_sum(array_column($fields, 'base')) + $r['outputTax'], 'net and VAT are the money kept');
			foreach ($fields as $key => $f) {
				$rate = ['81' => 19, '86' => 7, '022' => 20, '029' => 10][$key];
				self::assertEqualsWithDelta($f['base'] * $rate / 100, $f['tax'], 1, "field $key");
			}
		}
		foreach ($returns[0] + $returns[1] as $key => $_) {
			self::assertEqualsWithDelta($returns[0][$key]['tax'] ?? 0, $returns[1][$key]['tax'] ?? 0, 1, "both methods, field $key");
		}
		if ($expected !== []) {
			self::assertSame([$expected['standard'][0]], array_column($returns[1], 'base'));
		}
		$s = $this->summary();
		self::assertSame($balance, $s['income']['gross']);

		// The account of the customer is even, or has what was paid back too much
		$export = Server::get(AccountingExportService::class);
		$tooMuch = max(0, -$balance);
		self::assertSame($tooMuch > 0 ? ['overpaid'] : [], array_values(array_intersect(['overpaid'], array_column($export->preview(self::USER, $this->companyId, $country === 'DE' ? 'datev' : 'rzl', (int)date('Y'), date('m'))['warnings'], 'code'))));
		if ($country === 'DE') {
			$account = 0;
			foreach ($this->export() as [$amount, $side, $debit, $contra]) {
				$cents = (int)str_replace(',', '', $amount) * ($side === 'S' ? 1 : -1);
				$account += $debit === '10000' ? $cents : ($contra === '10000' ? -$cents : 0);
			}
			self::assertSame($tooMuch, $account);
		} else {
			$items = [];
			foreach (explode("\r\n", trim((string)$export->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'))['content'])) as $line) {
				$r = explode(';', $line);
				if ($r[0] === '20000') {
					$items[$r[2]] = ($items[$r[2]] ?? 0) + (int)str_replace(',', '', $r[6]) - (int)str_replace(',', '', $r[7]);
				}
			}
			self::assertCount(1 + count($credits), $items);
			self::assertSame($tooMuch, array_sum($items));
			if ($tooMuch === 0 && $events[0][0] === 'pay' && end($events)[0] === 'refund') {
				self::assertSame([0], array_values(array_unique($items)), 'every open item is cleared');
			}
		}
	}

	/** The discount was reported for one month, the credit note takes it back when the money is paid back */
	public function testDiscountIsTakenBackWithTheRefund(): void {
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$first = date('Y-m-15', (int)strtotime('first day of last month'));
		$report = fn (string $date): array => array_column(Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($date, 0, 4), substr($date, 5, 2))['fields'], null, 'key');
		$late = fn (string $date): array => array_map(static fn (array $r): array => [$r['kind'], $r['date'], $r['amount']],
			Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($date, 0, 4), substr($date, 5, 2))['late']['records'] ?? []);
		$customer = $this->customer('DE');
		$payments = Server::get(PaymentService::class);
		$before = date('Y-m-15', (int)strtotime('first day of -2 month'));
		$invoice = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'issueDate' => $before, 'discountPercent' => '2', 'discountDays' => '10']);
		$paid = $payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1166.20', 'paidOn' => $before, 'withDiscount' => true]);
		self::assertSame([98000, 18620], [$report($before)['81']['base'], $report($before)['81']['tax']]);

		$draft = Server::get(DocumentService::class)->create(self::USER, $this->companyId, ['type' => 'credit_note', 'referencedDocumentId' => $invoice, 'customerId' => $customer, 'issueDate' => $first,
			'lines' => [['name' => 'Position', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']]]);
		self::assertSame([['kind' => 'discount', 'discount' => 2380, 'refund' => 116620]], Server::get(DocumentService::class)->check(self::USER, $this->companyId, (int)$draft->getId())['hints']);
		$credit = Server::get(DocumentService::class)->finalize(self::USER, $this->companyId, (int)$draft->getId());
		self::assertSame(116620, PaymentService::openAmount($credit));
		self::assertSame([98000, 18620], [$report($before)['81']['base'], $report($before)['81']['tax']], 'reported already');
		self::assertArrayNotHasKey('81', $report($first), 'not paid back yet');
		$refund = $payments->add(self::USER, $this->companyId, (int)$credit->getId(), ['amount' => '1166.20', 'paidOn' => $first]);
		self::assertSame([-98000, -18620], [$report($first)['81']['base'], $report($first)['81']['tax']]);
		$payments->delete(self::USER, $this->companyId, (int)$refund->getId());
		$rows = array_slice(explode("\r\n", rtrim((string)Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'datev', (int)substr($first, 0, 4), substr($first, 5, 2))['content'])), 2);
		self::assertCount(2, $rows);
		foreach ($rows as $row) {
			self::assertStringContainsString((string)$credit->getNumber(), $row);
		}

		// Without the payment the month of the credit note changes as well, so it is listed there
		sleep(2);
		$payments->delete(self::USER, $this->companyId, (int)$paid->getId());
		self::assertSame(-100000, $report($first)['81']['base']);
		self::assertEqualsCanonicalizing([['payment_deleted', $before, -2380], ['payment_deleted', $before, -116620]], $late($first));
		// With cash-basis VAT nothing was received or paid back in that month, before and after
		$this->change(static fn ($c) => $c->setVatCashBasis(true));
		self::assertSame([], $late($first));
	}

	/** Paid with cash discount in January, entered after the exports: the return of February changes as well, as the 19 % were credited there */
	public function testAnEarlierDiscountEnteredAfterTheExportIsListed(): void {
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		[$first, $second] = array_map(static fn (int $ago): string => date('Y-m-15', (int)strtotime("first day of -$ago month")), [2, 1]);
		$report = fn (string $date): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($date, 0, 4), substr($date, 5, 2));
		$late = static fn (array $r): array => array_map(static fn (array $r): array => [$r['kind'], $r['date'], $r['amount']], $r['late']['records']);
		$customer = $this->customer('DE');
		$invoice = $this->document($customer, [['1000', 'standard'], ['1000', 'reduced_7']], ['type' => 'invoice', 'issueDate' => $first, 'discountPercent' => '2', 'discountDays' => '10']);
		$other = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'issueDate' => $first]);
		$this->document($customer, [['1000', 'standard']], ['type' => 'credit_note', 'issueDate' => $second, 'referencedDocumentId' => $invoice]);
		$export = Server::get(AccountingExportService::class);
		foreach ([$first, $second] as $date) {
			$export->export(self::USER, $this->companyId, 'datev', (int)substr($date, 0, 4), substr($date, 5, 2));
		}
		sleep(2);
		$payments = Server::get(PaymentService::class);
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1048.60', 'paidOn' => $first, 'withDiscount' => true]);
		$payments->add(self::USER, $this->companyId, $other, ['amount' => '1190', 'paidOn' => $first]);
		$r = $report($second);
		self::assertSame(-18820, array_column($r['fields'], 'tax', 'key')['81']);
		self::assertSame([['payment', $first, 2140]], $late($r));
		self::assertSame([['payment', $first, 2140]], $late($export->preview(self::USER, $this->companyId, 'datev', (int)substr($second, 0, 4), substr($second, 5, 2))));
		// By payment: the credit note says for which rate the money was. The other invoice has no part in it.
		$this->change(static fn ($c) => $c->setVatCashBasis(true));
		self::assertEqualsCanonicalizing([['payment', $first, 2140], ['payment', $first, 104860]], $late($report($second)));
	}

	/** Goods for 119 and office supplies for -119 on one receipt: no VAT in the end, but booked with input tax */
	public function testReceiptWhoseVatCancelsOut(): void {
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, ['supplierName' => 'Händler', 'receiptDate' => $this->today, 'paidOn' => $this->today, 'lines' => [
			['category' => 'goods', 'amount' => '119', 'vatRate' => '19'], ['category' => 'office', 'amount' => '-119', 'vatRate' => '19'],
		]]);
		$expenses->book(self::USER, $this->companyId, (int)$e->getId());
		self::assertSame(['goods' => 10000, 'office' => -10000], array_column($this->summary()['expenses'], 'amount', 'category'));
		self::assertEqualsCanonicalizing([['119,00', 'S', '3200', '1200', '9'], ['119,00', 'H', '4930', '1200', '9']], $this->export());
	}

	/** @return iterable<string, array{string, bool, int}> */
	public static function entriesByCompany(): iterable {
		yield 'DE' => ['DE', false, 38000];
		yield 'DE small business' => ['DE', true, 0];
		yield 'AT' => ['AT', false, 38000];
		yield 'AT small business' => ['AT', true, 0];
	}

	/** Purchased, sold, withdrawn and destroyed assets, VAT payments, a cash discount and its credit note */
	#[DataProvider('entriesByCompany')]
	public function testEntriesAddUpToTheProfit(string $country, bool $small, int $inputTax): void {
		$this->change(static function ($c) use ($country, $small): void {
			$c->setCountryCode($country);
			$c->setSmallBusiness($small ? 1 : 0);
		});
		$this->expense(['category' => 'depreciation', 'amount' => '2380']);
		$assets = Server::get(AssetService::class);
		$assets->create(self::USER, $this->companyId, ['name' => 'Laptop', 'acquiredOn' => $this->today, 'cost' => $small ? '2380' : '2000', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $assets->candidates(self::USER, $this->companyId)[0]['expenseLineId']]);
		$year = (int)date('Y');
		$old = ['acquiredOn' => ($year - 1) . '-02-01', 'usefulLifeYears' => 5, 'method' => 'linear', 'disposedOn' => $this->today, 'privatePercent' => '20'];
		foreach ([['Säge', '5000', 'sold', '700'], ['Kamera', '1500', 'withdrawn', '400'], ['Rad', '1200', 'destroyed', '']] as [$name, $cost, $kind, $proceeds]) {
			$assets->create(self::USER, $this->companyId, $old + ['name' => $name, 'cost' => $cost, 'disposalKind' => $kind, 'proceeds' => $proceeds]);
		}
		foreach ([['300.50', false], ['50', true]] as [$amount, $refund]) {
			Server::get(VatPaymentService::class)->create(self::USER, $this->companyId, ['paidOn' => $this->today, 'amount' => $amount, 'refund' => $refund, 'vatYear' => $year, 'period' => '01']);
		}
		$customer = $this->customer($country);
		$payments = Server::get(PaymentService::class);
		$rate = $small ? 'exempt' : 'standard';
		foreach ([false, true] as $credited) {
			$invoice = $this->document($customer, [['1000', $rate]], ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '10']);
			$open = PaymentService::openAmount(Server::get(DocumentService::class)->get(self::USER, $this->companyId, $invoice)['document']);
			$payments->add(self::USER, $this->companyId, $invoice, ['amount' => number_format($open * 0.98 / 100, 2, '.', ''), 'paidOn' => $this->today, 'withDiscount' => true]);
			if ($credited) {
				$this->pay($this->document($customer, [['1000', $rate]], ['type' => 'credit_note', 'referencedDocumentId' => $invoice]), '500');
			}
		}

		$s = $this->summary();
		self::assertSame([], $s['assetWarnings']);
		self::assertSame([$inputTax, 110000], [$s['vat']['inputTax'], $s['income']['assets']]);
		self::assertSame([30050, 5000], $country === 'AT' ? [$s['vatPayments']['paid'] + 5000, 5000] : [$s['vatPayments']['paid'], $s['vatPayments']['refunded']]);
		$sums = ['income' => 0, 'expense' => 0];
		foreach ($s['entries'] as $e) {
			$sums[$e['kind']] += $e['amount'];
		}
		self::assertSame($s['profit'], $sums['income'] - $sums['expense']);
	}

	/** @return iterable<string, array{string, bool, array<string, array{int, int}>, ?int}> country, VAT when paid, base and VAT by field of the second year, VAT for the first one */
	public static function yearsWithDiscounts(): iterable {
		// 490 kept in the second year; the last invoice of the first year was paid in January
		yield 'DE by invoice' => ['DE', false, ['81' => [49000 - 98000 - 2000, 9310 - 18620 - 380], '86' => [-19600, -1372]], null];
		yield 'DE by payment' => ['DE', true, ['81' => [49000 - 98000 + 98000, 9310 - 18620 + 18620], '86' => [-19600, -1372]], null];
		yield 'AT by invoice' => ['AT', false, ['022' => [49000, 9800], '000' => [49000, 0]], -19600 - 1960 - 400];
		yield 'AT by payment' => ['AT', true, ['022' => [49000 + 98000, 9800 + 19600], '000' => [49000 + 98000, 0]], -19600 - 1960];
	}

	/**
	 * Cash discounts granted, and taken back by a credit note, in the same and in the next year.
	 *
	 * @param array<string, array{int, int}> $expected
	 */
	#[DataProvider('yearsWithDiscounts')]
	public function testTheYearIsTheSumOfItsMonths(string $country, bool $cashBasis, array $expected, ?int $earlier): void {
		$this->change(static function ($c) use ($country, $cashBasis): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
		});
		$customer = $this->customer($country);
		[$first, $second] = [(int)date('Y') - 2, (int)date('Y') - 1];
		$standard = [['1000', 'standard']];
		$both = [['1000', 'standard'], ['200', $country === 'AT' ? 'reduced_10' : 'reduced_7']];
		foreach ([[$both, "$first-03-05", "$first-03-10", "$second-02-10"], [$standard, "$first-12-28", "$second-01-04", null],
			[$standard, "$second-01-10", "$second-01-15", "$second-04-10"], [[['500', 'standard']], "$second-05-05", "$second-05-10", null]] as [$lines, $issued, $paid, $credited]) {
			$invoice = $this->document($customer, $lines, ['type' => 'invoice', 'issueDate' => $issued, 'discountPercent' => '2', 'discountDays' => '10']);
			$open = PaymentService::openAmount(Server::get(DocumentService::class)->get(self::USER, $this->companyId, $invoice)['document']);
			Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoice, ['amount' => number_format($open * 0.98 / 100, 2, '.', ''), 'paidOn' => $paid, 'withDiscount' => true]);
			if ($credited !== null) {
				$credit = $this->document($customer, $lines, ['type' => 'credit_note', 'issueDate' => $credited, 'referencedDocumentId' => $invoice]);
				// The discount as well: too much, but without VAT
				Server::get(PaymentService::class)->add(self::USER, $this->companyId, $credit, ['amount' => number_format($open / 100, 2, '.', ''), 'paidOn' => $credited]);
			}
		}

		$report = fn (int $year, string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period);
		// What each field reports, without the VAT that is only moved to the field for corrections
		$sum = static function (array $reports): array {
			$total = ['payable' => 0, 'fields' => 0];
			foreach ($reports as $r) {
				$total['payable'] += $r['payable'];
				$total['fields'] += array_sum(array_column(array_filter($r['fields'], static fn (array $f): bool => !in_array($f['key'], ['83', '095'], true)), 'tax'));
			}
			return $total;
		};
		foreach ([$first, $second] as $year) {
			$whole = $report($year, 'year');
			self::assertSame($whole['payable'], $whole['outputTax']);
			foreach ([array_map(static fn (int $m): string => sprintf('%02d', $m), range(1, 12)), ['Q1', 'Q2', 'Q3', 'Q4']] as $periods) {
				$parts = array_map(static fn (string $p): array => $report($year, $p), $periods);
				self::assertSame($sum([$whole]), $sum($parts), "$year in " . count($periods) . ' periods');
				if ($country === 'DE') {
					$fields = [];
					foreach (array_merge(...array_column($parts, 'fields')) as $f) {
						$fields[$f['key']] = [($fields[$f['key']][0] ?? 0) + $f['base'], ($fields[$f['key']][1] ?? 0) + $f['tax']];
					}
					self::assertEquals(array_filter($fields), array_map(static fn (array $f): array => [$f['base'], $f['tax']], array_column($whole['fields'], null, 'key')));
				}
			}
		}
		$fields = array_column($report($second, 'year')['fields'], null, 'key');
		self::assertEquals($expected, array_map(static fn (array $f): array => [$f['base'], $f['tax']], array_diff_key($fields, array_flip(['66', '83', '060', '090', '095']))));
		self::assertSame($earlier, $fields['090']['tax'] ?? null);
		self::assertSame((int)$earlier, array_sum(array_column($report($second, 'year')['earlierYears'], 'tax')));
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

	public function testOverpaymentIsTurnover(): void {
		$invoice = $this->document($this->customer('DE'), [['1000', 'standard']]);
		$this->pay($invoice, '700');
		$this->pay($invoice, '700');
		$f = $this->vatReturn()['fields'];
		self::assertSame([117647, 22353], [$f['81']['base'], $f['81']['tax']]);
		$income = $this->summary()['income'];
		self::assertSame([140000, 22353, 0], [$income['gross'], $income['tax'], $income['taxFree']]);
		$overpaid = array_column($this->warnings(), 'document', 'code')['overpaid_vat'];
		self::assertStringEndsWith('(210,00 EUR, 33,53 EUR)', $overpaid);

		// A supplier invoice paid later in the same period does not hide the note
		$expenses = Server::get(ExpenseService::class);
		$id = (int)$expenses->create(self::USER, $this->companyId, ['supplierName' => 'Druck GmbH', 'receiptDate' => $this->today, 'lines' => [['category' => 'office', 'amount' => '119', 'vatRate' => '19']]])->getId();
		$expenses->book(self::USER, $this->companyId, $id, unpaid: true);
		$expenses->pay(self::USER, $this->companyId, $id, ['paidOn' => $this->today]);
		self::assertSame($overpaid, array_column($this->warnings(), 'document', 'code')['overpaid_vat'] ?? null);
	}

	/** @return iterable<string, array{string, bool, bool, list<int>}> country, VAT when paid, small business, base by month (the whole year for a small business) */
	public static function overpayments(): iterable {
		// 1,000 net in January, paid in February and once more in March; half of that paid back in April, the rest in May
		yield 'DE by invoice' => ['DE', false, false, [100000, 0, 100000, -50000, -50000]];
		yield 'DE by payment' => ['DE', true, false, [0, 100000, 100000, -50000, -50000]];
		yield 'AT by invoice' => ['AT', false, false, [100000, 0, 100000, -50000, -50000]];
		yield 'AT by payment' => ['AT', true, false, [0, 100000, 100000, -50000, -50000]];
		yield 'DE small business' => ['DE', false, true, []];
		yield 'AT small business' => ['AT', false, true, []];
	}

	/**
	 * DE UStAE 10.1 Abs. 3 S. 6, AT UStR Rz 651: turnover until it is paid back.
	 *
	 * @param list<int> $expected
	 */
	#[DataProvider('overpayments')]
	public function testWhatWasPaidTwiceCountsUntilItIsPaidBack(string $country, bool $cashBasis, bool $small, array $expected): void {
		$this->change(static function ($c) use ($country, $cashBasis, $small): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
			$c->setSmallBusiness($small);
		});
		$year = (int)date('Y') - 1;
		$rate = $country === 'DE' ? 19 : 20;
		$gross = $small ? 1000 : 1000 + 10 * $rate;
		$payments = Server::get(PaymentService::class);
		$export = Server::get(AccountingExportService::class);
		$format = $country === 'DE' ? 'datev' : 'rzl';
		$documents = Server::get(DocumentMapper::class);
		$overpaid = fn (int $id): int => $documents->findInCompany($this->companyId, $id)->getOverpaid();
		$pay = fn (int $id, float $amount, string $month, bool $refund = false) => $payments->add(self::USER, $this->companyId, $id, ['amount' => (string)$amount, 'paidOn' => "$year-$month-20", 'refund' => $refund]);
		$invoice = $this->document($this->customer($country), [['1000', $small ? 'exempt' : 'standard']], ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$pay($invoice, $gross, '02');
		self::assertSame(0, $overpaid($invoice));
		$pay($invoice, $gross, '03');
		self::assertSame($gross * 100, $overpaid($invoice));
		$export->export(self::USER, $this->companyId, $format, $year, '04');
		sleep(2);
		$pay($invoice, $gross / 2, '04', true);
		try {
			$pay($invoice, $gross / 2 + 0.01, '05', true);
			self::fail('more than was paid too much');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('amount', $e->errors);
		}
		self::assertSame($gross * 50, $overpaid($invoice));

		$report = fn (string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period);
		$income = fn (): array => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year)['income'];
		self::assertSame($gross * 150, $income()['gross']);
		if (!$small) {
			self::assertSame($gross * 50, $report('year')['overpaid'][0]['amount']);
			self::assertCount(1, $report('04')['late']['records'], 'the refund was entered after the export');
			$warned = array_column($export->preview(self::USER, $this->companyId, $format, $year, '03')['warnings'], 'document', 'code')['overpaid_vat'];
			self::assertStringContainsString(number_format($rate * 10, 2, ',', '.') . ' EUR)', $warned);
		}
		$pay($invoice, $gross / 2, '05', true);
		self::assertSame([0, $gross * 100], [$overpaid($invoice), $income()['gross']]);
		self::assertSame('paid', $documents->findInCompany($this->companyId, $invoice)->getPaymentStatus());
		foreach ($expected as $i => $base) {
			$r = $report(sprintf('%02d', $i + 1));
			self::assertSame((int)round($base * $rate / 100), $r['payable'], 'month ' . ($i + 1));
		}
		self::assertSame($small ? 0 : $rate * 1000, $report('year')['payable']);
		self::assertSame([], $report('year')['overpaid']);

		// Periods that were over before the update
		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		try {
			$config->setValueInt('faktura', ChangedFigures::SINCE, time() + 5);
			self::assertSame($small && $country === 'DE' ? [0, 0, 0, 0, 0] : [0, 0, 1, 1, 1], array_map(static fn (int $m): int => count($report(sprintf('%02d', $m))['changed']['documents'] ?? []), [1, 2, 3, 4, 5]));
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}
	}

	/** @return iterable<string, array{string, bool, bool}> country, VAT when paid, small business */
	public static function setOffs(): iterable {
		foreach (['DE', 'AT'] as $country) {
			yield "$country by invoice" => [$country, false, false];
			yield "$country by payment" => [$country, true, false];
			yield "$country small business" => [$country, false, true];
		}
	}

	/** What was paid too much settles another invoice: no money moves, and nothing counts twice or not at all. */
	#[DataProvider('setOffs')]
	public function testSurplusSetOffAgainstAnotherInvoice(string $country, bool $cashBasis, bool $small): void {
		$this->change(static function ($c) use ($country, $cashBasis, $small): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
			$c->setSmallBusiness($small);
		});
		$year = (int)date('Y') - 1;
		$vat = $small ? 0 : ($country === 'DE' ? 19 : 20);
		$gross = 1000 + 10 * $vat;
		$payments = Server::get(PaymentService::class);
		$mapper = Server::get(DocumentMapper::class);
		$line = [['1000', $small ? 'exempt' : 'standard']];
		$customer = $this->customer($country);
		$paid = $this->document($customer, $line, ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$open = $this->document($customer, $line, ['type' => 'invoice', 'issueDate' => "$year-02-05"]);
		$foreign = $this->document($this->customer($country), $line, ['type' => 'invoice', 'issueDate' => "$year-02-05"]);
		$payments->add(self::USER, $this->companyId, $paid, ['amount' => (string)$gross, 'paidOn' => "$year-01-20"]);
		$payments->add(self::USER, $this->companyId, $paid, ['amount' => (string)($gross / 2), 'paidOn' => "$year-02-20"]);
		$document = fn (int $id) => $mapper->findInCompany($this->companyId, $id);
		self::assertSame([$open], array_column($payments->offsetTargets($document($paid)), 'id'));

		foreach ([['targetId' => $foreign], ['targetId' => $paid], ['amount' => (string)($gross / 2 + 1)], ['paidOn' => "$year-02-19"], ['targetId' => null]] as $wrong) {
			try {
				$payments->offset(self::USER, $this->companyId, $paid, $wrong + ['targetId' => $open, 'paidOn' => "$year-03-10"]);
				self::fail(json_encode($wrong));
			} catch (ValidationException) {
				self::assertSame(0, $document($open)->getPaidTotal());
			}
		}
		$payments->offset(self::USER, $this->companyId, $paid, ['targetId' => $open, 'paidOn' => "$year-03-10"]);
		self::assertSame([0, 'paid'], [$document($paid)->getOverpaid(), $document($paid)->getPaymentStatus()]);
		self::assertSame([$gross * 50, 'partial'], [$document($open)->getPaidTotal(), $document($open)->getPaymentStatus()]);
		self::assertSame([], $payments->offsetTargets($document($paid)));

		$payable = fn (string $period): int => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period)['payable'];
		$income = fn (): int => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year)['income']['gross'];
		self::assertSame($gross * 150, $income());
		if (!$small) {
			// By invoice the three invoices count in January and February, and the surplus from February to March
			self::assertSame($cashBasis ? [$vat * 1000, $vat * 500, 0] : [$vat * 1000, $vat * 2500, -$vat * 500], array_map($payable, ['01', '02', '03']));
		}
		$csv = Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, $country === 'DE' ? 'datev' : 'rzl', $year, '03')['content'];
		$rows = array_values(array_filter(explode("\r\n", $csv), static fn (string $l): bool => str_contains($l, 'Verrechnung ')));
		self::assertCount($country === 'DE' ? 2 : 4, $rows, $csv);
		if ($country === 'DE') {
			$fields = array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), $rows);
			self::assertSame([$fields[0][0], $fields[0][6], $fields[0][7]], [$fields[1][0], $fields[1][6], $fields[1][7]]);
			self::assertSame('1360', $fields[0][6]);
			self::assertEqualsCanonicalizing(['S', 'H'], array_column($fields, 1));
		}

		// Undone from either side
		$offsets = $payments->list(self::USER, $this->companyId, $open);
		$payments->delete(self::USER, $this->companyId, (int)$offsets[0]->getId(), documentId: $open);
		self::assertSame([$gross * 50, 0, 2], [$document($paid)->getOverpaid(), $document($open)->getPaidTotal(), count($payments->list(self::USER, $this->companyId, $paid))]);
		$payments->offset(self::USER, $this->companyId, $paid, ['targetId' => $open, 'paidOn' => "$year-03-10", 'amount' => '10']);
		self::assertSame([$gross * 50 - 1000, 1000], [$document($paid)->getOverpaid(), $document($open)->getPaidTotal()]);
		$last = array_values(array_filter($payments->list(self::USER, $this->companyId, $paid), static fn ($p): bool => $p->getMethod() === 'offset'))[0];
		$payments->delete(self::USER, $this->companyId, (int)$last->getId());
		self::assertSame([$gross * 50, 0], [$document($paid)->getOverpaid(), $document($open)->getPaidTotal()]);
	}

	/** A few cents that nobody pays back: no longer shown, but still turnover. */
	public function testKeepsASmallSurplus(): void {
		$invoice = $this->document($this->customer('DE'), [['100', 'standard']], ['type' => 'invoice']);
		$payments = Server::get(PaymentService::class);
		$state = function () use ($invoice): array {
			$document = Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice);
			return [$document->getOverpaid(), $document->getOverpaidKept()];
		};
		try {
			$payments->keepOverpaid(self::USER, $this->companyId, $invoice, true);
			self::fail('Nothing to keep');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('amount', $e->errors);
		}
		$this->pay($invoice, '119.10');
		$tax = $this->vatReturn()['outputTax'];
		$payments->keepOverpaid(self::USER, $this->companyId, $invoice, true);
		self::assertSame([10, 10], $state());
		self::assertSame(1902, $tax);
		self::assertSame($tax, $this->vatReturn()['outputTax']);

		// More than was kept is shown again
		$this->pay($invoice, '5');
		self::assertSame([510, 10], $state());
		$payments->keepOverpaid(self::USER, $this->companyId, $invoice, true);
		$payments->keepOverpaid(self::USER, $this->companyId, $invoice, false);
		self::assertSame([510, 0], $state());
		$payments->keepOverpaid(self::USER, $this->companyId, $invoice, true);
		// Paid back after all: the next surplus is a new one
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '5.10', 'paidOn' => date('Y-m-d'), 'refund' => true]);
		self::assertSame([0, 0], $state());
	}

	/** @return iterable<string, array{string, bool, bool}> country, VAT when paid, small business */
	public static function writeOffs(): iterable {
		yield from self::setOffs();
	}

	/**
	 * AT § 16 Abs. 3 Z 1, DE § 17 Abs. 2 Nr. 1 UStG: what the customer will never pay lowers turnover and VAT in that
	 * month, and a payment after all brings them back.
	 */
	#[DataProvider('writeOffs')]
	public function testUncollectibleInvoice(string $country, bool $cashBasis, bool $small): void {
		$this->change(static function ($c) use ($country, $cashBasis, $small): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
			$c->setSmallBusiness($small);
			$c->setAccountingSettings($country === 'AT' ? null : $c->getAccountingSettings());
		});
		$year = (int)date('Y') - 1;
		// 1,000 at the standard rate and 500 at the reduced one
		$vat = $small ? 0 : ($country === 'DE' ? 19000 + 3500 : 20000 + 5000);
		$gross = 150000 + $vat;
		$payments = Server::get(PaymentService::class);
		$export = Server::get(AccountingExportService::class);
		$format = $country === 'DE' ? 'datev' : 'rzl';
		$euro = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');
		$lines = [['1000', $small ? 'exempt' : 'standard'], ['500', $small ? 'exempt' : ($country === 'DE' ? 'reduced_7' : 'reduced_10')]];
		$invoice = $this->document($this->customer($country), $lines, ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$document = fn (): Document => Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice);
		$pay = fn (int $cents, string $month, bool $refund = false) => $payments->add(self::USER, $this->companyId, $invoice, ['amount' => $euro($cents), 'paidOn' => "$year-$month-20", 'refund' => $refund]);
		$writeOff = fn (array $input) => $payments->writeOff(self::USER, $this->companyId, $invoice, $input + ['writtenOffOn' => "$year-03-10", 'reason' => 'Insolvenz eröffnet']);
		$report = fn (string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period);
		$payable = static fn (string ...$months): array => array_map(static fn (string $m): int => $report($m)['payable'], $months);
		$income = fn (): int => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year)['income']['gross'];
		$rows = function (string $month) use ($export, $format, $year): array {
			$csv = $export->export(self::USER, $this->companyId, $format, $year, $month)['content'];
			return array_values(array_filter(explode("\r\n", $csv), static fn (string $l): bool => str_contains($l, 'Forderungsausfall ')));
		};

		// Paid in part, the rest is lost
		$pay((int)($gross / 5), '02');
		$rest = $gross - (int)($gross / 5);
		foreach ([['writtenOffOn' => "$year-01-04"], ['writtenOffOn' => date('Y-m-d', time() + 3 * 86400)], ['reason' => ' '], ['amount' => $euro($rest + 1)], ['amount' => '0']] as $wrong) {
			try {
				$writeOff($wrong);
				self::fail(json_encode($wrong));
			} catch (ValidationException $e) {
				self::assertSame([array_key_first($wrong)], array_keys($e->errors));
			}
		}
		$entry = $writeOff([]);
		self::assertSame([$rest, 'write_off', 'Insolvenz eröffnet', $rest], [$entry->getAmount(), $entry->getMethod(), $entry->getReference(), $document()->getWrittenOff()]);
		self::assertSame(['paid', 0, 0], [$document()->getPaymentStatus(), PaymentService::openAmount($document()), $document()->getOverpaid()]);
		try {
			$writeOff([]);
			self::fail('nothing left');
		} catch (FinalizationException) {
			self::assertCount(2, $payments->list(self::USER, $this->companyId, $invoice));
		}
		$lost = (int)($vat * 0.8);
		self::assertSame($gross - $rest, $income());
		self::assertSame($cashBasis ? [0, $vat - $lost, 0] : [$vat, 0, -$lost], $payable('01', '02', '03'));
		self::assertSame($vat - $lost, $report('year')['payable']);
		$additional = array_column($report('03')['fields'], 'base', 'key')['50'] ?? null;
		self::assertSame($country === 'DE' && !$cashBasis && !$small ? 120000 : null, $additional);
		$booked = $rows('03');
		$count = $country === 'DE' ? ($small ? 1 : 2) : ($small ? 2 : 3);
		self::assertCount($count, $booked, implode("\n", $booked));
		if ($country === 'DE') {
			$fields = array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), $booked);
			self::assertSame($small ? ['2400'] : ['2406', '2401'], array_column($fields, 7), 'account');
		} else {
			self::assertStringStartsWith($small ? '7807;' : '7804;', $booked[1]);
		}

		// The customer pays half of it after all, and takes that back again
		$back = $pay((int)($rest / 2), '05');
		self::assertSame([$rest / 2, 'paid', 0], [$document()->getWrittenOff(), $document()->getPaymentStatus(), $document()->getOverpaid()]);
		self::assertSame([(int)($lost / 2)], $payable('05'));
		self::assertSame($gross - $rest / 2, $income());
		self::assertCount($count, $rows('05'));
		$additional = array_column($report('05')['fields'], 'base', 'key')['50'] ?? null;
		self::assertNull($additional, 'only reductions');
		$linked = array_values(array_filter($payments->list(self::USER, $this->companyId, $invoice), static fn ($p): bool => $p->getDiscountOf() === (int)$back->getId()));
		self::assertSame(-(int)($rest / 2), $linked[0]->getAmount());
		try {
			$payments->delete(self::USER, $this->companyId, (int)$linked[0]->getId());
			self::fail('goes with its payment');
		} catch (FinalizationException) {
			self::assertSame($rest / 2, $document()->getWrittenOff());
		}
		$payments->delete(self::USER, $this->companyId, (int)$back->getId());
		self::assertSame([$rest, [0]], [$document()->getWrittenOff(), $payable('05')]);

		// More than was lost: the rest was paid too much
		$pay($rest + 1000, '06');
		self::assertSame([0, 1000, 'paid'], [$document()->getWrittenOff(), $document()->getOverpaid(), $document()->getPaymentStatus()]);
		$pay(1000, '06', true);
		self::assertSame([0, 0], [$document()->getWrittenOff(), $document()->getOverpaid()]);
		self::assertSame([$lost], $payable('06'));
		self::assertSame([$vat, $gross], [$report('year')['payable'], $income()]);

		// Without the write-off the payment is an ordinary one
		$payments->delete(self::USER, $this->companyId, (int)$entry->getId());
		self::assertSame([0, $gross, 'paid'], [$document()->getWrittenOff(), $document()->getPaidTotal(), $document()->getPaymentStatus()]);
		self::assertSame($cashBasis ? [0, 0, $lost] : [$vat, 0, 0], $payable('01', '03', '06'));
		self::assertSame([$vat, $gross], [$report('year')['payable'], $income()]);
		self::assertNull($report('03')['changed'], 'nothing that an update has changed');
	}

	/** A credit note takes back what is left of the invoice, not what was written off already. */
	#[DataProvider('writeOffs')]
	public function testCreditNoteAfterAWriteOff(string $country, bool $cashBasis, bool $small): void {
		$this->change(static function ($c) use ($country, $cashBasis, $small): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
			$c->setSmallBusiness($small);
		});
		$year = (int)date('Y') - 1;
		$payments = Server::get(PaymentService::class);
		$customer = $this->customer($country);
		$line = [['1000', $small ? 'exempt' : 'standard']];
		$invoice = $this->document($customer, $line, ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$payments->writeOff(self::USER, $this->companyId, $invoice, ['writtenOffOn' => "$year-03-10", 'reason' => 'Insolvenz']);
		$this->document($customer, $line, ['type' => 'credit_note', 'referencedDocumentId' => $invoice, 'issueDate' => "$year-04-05"]);
		$document = Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice);
		self::assertSame(['paid', 0], [$document->getPaymentStatus(), $document->getOverpaid()]);
		$report = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, 'year');
		self::assertSame([0, []], [$report['payable'], $report['overpaid']]);
		self::assertSame(0, Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year)['income']['gross']);
	}

	/** The VAT of a down payment is only due when it is paid, so there is nothing to give back. */
	public function testDownPaymentInvoiceIsNotWrittenOff(): void {
		$documents = Server::get(DocumentService::class);
		$order = $documents->create(self::USER, $this->companyId, ['type' => 'order_confirmation', 'customerId' => $this->customer('DE'), 'lines' => [
			['name' => 'Arbeit', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard'],
		]]);
		$down = $documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$order->getId(), ['percent' => '30'])->getId());
		$this->expectException(FinalizationException::class);
		$this->expectExceptionMessage('down payment');
		Server::get(PaymentService::class)->writeOff(self::USER, $this->companyId, (int)$down->getId(), ['writtenOffOn' => $this->today, 'reason' => 'Insolvenz']);
	}

	/** Reminder fees are damages without VAT, whatever else was paid too much. */
	public function testReminderFeesPaidWithTheInvoice(): void {
		$invoice = $this->document($this->customer('DE'), [['1000', 'standard']], ['type' => 'invoice', 'issueDate' => date('Y-m-d', (int)strtotime('-60 days'))]);
		$dunning = Server::get(DunningService::class);
		$settings = $dunning->settings(self::USER, $this->companyId);
		$settings['levels'][0]['fee'] = '5';
		$dunning->updateSettings(self::USER, $this->companyId, $settings);
		$dunning->create(self::USER, $this->companyId, $invoice);
		$payments = Server::get(PaymentService::class);
		$this->pay($invoice, '1200');
		$document = Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice);
		self::assertSame(['surplus' => 500, 'charges' => 500], $payments->overpaid($document));
		self::assertSame(500, $document->getOverpaid());
		self::assertSame(19000 + 80, $this->vatReturn()['outputTax']);
		self::assertStringEndsWith('(5,00 EUR)', array_column($this->warnings(), 'document', 'code')['overpaid']);
		$income = $this->summary()['income'];
		self::assertSame([120000, 19080, 500], [$income['gross'], $income['tax'], $income['taxFree']]);

		// The user knows better
		self::assertSame(0, $payments->setCharges(self::USER, $this->companyId, $invoice, '10')->getOverpaid());
		self::assertSame(19000, $this->vatReturn()['outputTax']);
		self::assertSame(1000, $payments->setCharges(self::USER, $this->companyId, $invoice, '0')->getOverpaid());
		self::assertSame(500, $payments->setCharges(self::USER, $this->companyId, $invoice, null)->getOverpaid());
		$this->expectException(ValidationException::class);
		$payments->setCharges(self::USER, $this->companyId, $invoice, '10.01');
	}

	/** By invoice the discount has lowered the turnover already, so 23.80 more are turnover again. */
	public function testDiscountPaidLater(): void {
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$invoice = $this->document($this->customer('DE'), [['1000', 'standard']], ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '14']);
		$payments = Server::get(PaymentService::class);
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1166.20', 'paidOn' => $this->today, 'withDiscount' => true]);
		self::assertSame(18620, $this->vatReturn()['outputTax']);
		$this->pay($invoice, '23.80');
		self::assertSame(19000, $this->vatReturn()['outputTax']);
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '23.80', 'paidOn' => $this->today, 'refund' => true]);
		self::assertSame(18620, $this->vatReturn()['outputTax']);
		$document = Server::get(DocumentMapper::class)->findInCompany($this->companyId, $invoice);
		self::assertSame(['paid', 0], [$document->getPaymentStatus(), $document->getOverpaid()], 'the discount stays');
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

	/** Austria: down payment of 600 at 20 % and 300 at 10 %, credited and paid back in two parts */
	public function testDownPaymentPaidBackClearsItsOpenItems(): void {
		$this->change(static function ($c): void {
			$c->setCountryCode('AT');
			$c->setAccountingSettings(null);
		});
		$documents = Server::get(DocumentService::class);
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer('AT'), 'lines' => [
			['name' => 'Arbeit', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1200', 'vatRateKey' => 'standard'],
			['name' => 'Buch', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '600', 'vatRateKey' => 'reduced_10'],
		]]);
		$down = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '50'])->getId())->getId();
		$this->pay($down, '1050');
		$credit = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, $down, 'credit_note')->getId())->getId();
		$this->pay($credit, '100');
		$this->pay($credit, '950');

		$items = [];
		$content = (string)Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'))['content'];
		foreach (explode("\r\n", trim($content)) as $line) {
			$r = explode(';', $line);
			$items[$r[0]][$r[2]] = ($items[$r[0]][$r[2]] ?? 0) + (int)str_replace(',', '', $r[6]) - (int)str_replace(',', '', $r[7]);
		}
		self::assertSame([0, 0], array_values($items['20000']), 'the open items of both documents');
		self::assertSame([0, 0], [array_sum($items['4000']), array_sum($items['4010'])], 'no revenue is left');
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

	/** @return iterable<string, array{string, string, string, ?string, int}> country, customer, rate, field, tax base of the down payment left when the final invoice is credited */
	public static function discountsAfterADownPayment(): iterable {
		yield 'DE standard' => ['DE', 'DE', 'standard', '81', 30000];
		yield 'DE supply to the EU' => ['DE', 'FR', 'intra_community', '41', 0];
		yield 'DE service to the EU' => ['DE', 'FR', 'reverse_charge', '21', 0];
		yield 'DE service outside the EU' => ['DE', 'CH', 'reverse_charge', '45', 0];
		yield 'DE export' => ['DE', 'CH', 'export', '43', 0];
		yield 'AT standard' => ['AT', 'AT', 'standard', '022', 30000];
		yield 'AT supply to the EU' => ['AT', 'FR', 'intra_community', '017', 0];
		yield 'AT export' => ['AT', 'CH', 'export', '011', 30000];
		yield 'AT service to the EU' => ['AT', 'FR', 'reverse_charge', null, 0];
	}

	/** Order over 1,000 with 30 % paid before: the discount is on the 700 left, and falls away with the final invoice. */
	#[DataProvider('discountsAfterADownPayment')]
	public function testDiscountOnAFinalInvoiceAfterADownPayment(string $country, string $buyer, string $rate, ?string $field, int $left): void {
		$this->change(static function ($c) use ($country): void {
			$c->setCountryCode($country);
			$c->setVatId($country === 'AT' ? 'ATU12345678' : 'DE123456789');
			$c->setAccountingSettings(null);
		});
		$documents = Server::get(DocumentService::class);
		$open = fn (int $id): string => number_format(PaymentService::openAmount($documents->get(self::USER, $this->companyId, $id)['document']) / 100, 2, '.', '');
		$bases = function () use ($field): array {
			$bases = [];
			foreach ([true, false] as $cashBasis) {
				$this->change(static fn ($c) => $c->setVatCashBasis($cashBasis));
				$r = $this->vatReturn();
				$bases[] = $field === null ? array_sum(array_column($r['unreported'], 'base')) : $r['fields'][$field]['base'] ?? 0;
			}
			return $bases;
		};
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer($buyer), 'lines' => [
			['name' => 'Auftrag', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => $rate],
		]]);
		$down = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '30'])->getId())->getId();
		$this->pay($down, $open($down));
		$draft = $documents->derive(self::USER, $this->companyId, (int)$quote->getId(), 'invoice');
		$final = $documents->update(self::USER, $this->companyId, (int)$draft->getId(), ['discountPercent' => '2', 'discountDays' => 10]
			+ DocumentService::copyInput($draft, $documents->get(self::USER, $this->companyId, (int)$draft->getId())['lines']));
		$final = $documents->finalize(self::USER, $this->companyId, (int)$final->getId());
		$rest = $final->getGrossTotal() - (int)round($final->getGrossTotal() * 0.02);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, (int)$final->getId(), ['amount' => (string)($rest / 100), 'paidOn' => $this->today, 'withDiscount' => true]);
		self::assertSame([98600, 98600], $bases());

		$credit = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$final->getId(), 'credit_note')->getId())->getId();
		self::assertSame($rest, (int)str_replace('.', '', $open($credit)));
		$this->pay($credit, $open($credit));
		self::assertSame([$left, $left], $bases());

		$credit = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, $down, 'credit_note')->getId())->getId();
		$this->pay($credit, $open($credit));
		self::assertSame([0, 0], $bases());
		self::assertSame(0, $this->summary()['income']['gross']);
	}

	/** Down payment of 595, of which 300 were received and 400 paid back: its VAT is due by payment for every company */
	public function testDownPaymentPaidBackWithMoreThanWasReceived(): void {
		$this->change(static fn ($c) => $c->setVatCashBasis(false));
		$documents = Server::get(DocumentService::class);
		$quote = $documents->create(self::USER, $this->companyId, ['type' => 'quote', 'customerId' => $this->customer('DE'), 'lines' => [
			['name' => 'Auftrag', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard'],
		]]);
		$down = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->downPayment(self::USER, $this->companyId, (int)$quote->getId(), ['percent' => '50'])->getId())->getId();
		$this->pay($down, '300');
		self::assertSame(4790, $this->vatReturn()['outputTax']);
		$credit = (int)$documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, $down, 'credit_note')->getId())->getId();
		$this->pay($credit, '400');
		self::assertSame(0, $this->vatReturn()['outputTax']);
		self::assertContains('overpaid', array_column(Server::get(AccountingExportService::class)->preview(self::USER, $this->companyId, 'datev', (int)date('Y'), date('m'))['warnings'], 'code'));
	}

	/** Two credit notes of 595 after a payment of 1,166.20 and 23.80 discount: the second one takes the discount back, whatever was refunded before. */
	public function testTheCreditNoteThatTakesTheDiscountBackIsTheLastOne(): void {
		$customer = $this->customer('DE');
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$half = [['500', 'standard']];
		foreach ([['500'], ['595'], ['600'], []] as $refunds) {
			$invoice = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '10']);
			$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1166.20', 'paidOn' => $this->today, 'withDiscount' => true]);
			$first = $this->document($customer, $half, ['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
			foreach ($refunds as $amount) {
				$payments->add(self::USER, $this->companyId, $first, ['amount' => $amount, 'paidOn' => $this->today]);
			}
			$draft = $documents->create(self::USER, $this->companyId, ['type' => 'credit_note', 'referencedDocumentId' => $invoice, 'customerId' => $customer,
				'lines' => [['name' => 'Position', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '500', 'vatRateKey' => 'standard']]]);
			self::assertSame(57120, $documents->check(self::USER, $this->companyId, (int)$draft->getId())['hints'][0]['refund']);
			$second = $documents->finalize(self::USER, $this->companyId, (int)$draft->getId());
			$paid = array_sum(array_map(static fn (string $a): int => (int)$a * 100, $refunds));
			self::assertSame([max(0, 59500 - $paid), 57120], [PaymentService::openAmount($documents->get(self::USER, $this->companyId, $first)['document']), PaymentService::openAmount($second)]);
		}
		// The second one paid back in full by mistake: less is left for the first
		$payments->add(self::USER, $this->companyId, (int)$second->getId(), ['amount' => '595', 'paidOn' => $this->today]);
		$open = fn (int ...$ids): array => array_map(fn (int $id): int => PaymentService::openAmount($documents->get(self::USER, $this->companyId, $id)['document']), $ids);
		self::assertSame([57120, 0], $open($first, (int)$second->getId()));

		// The last one by date, as in the reports and the export
		$date = static fn (int $days): string => date('Y-m-d', (int)strtotime("-$days days"));
		$invoice = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'issueDate' => $date(20), 'discountPercent' => '2', 'discountDays' => '10']);
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1166.20', 'paidOn' => $date(15), 'withDiscount' => true]);
		[$later, $earlier] = array_map(fn (int $days): int => $this->document($customer, $half, ['type' => 'credit_note', 'referencedDocumentId' => $invoice, 'issueDate' => $date($days)]), [5, 10]);
		self::assertSame([57120, 59500], $open($later, $earlier));
		$rows = array_values(array_filter(Server::get(PaidTaxes::class)->discounts($this->companyId, $date(12), $this->today), static fn (array $r): bool => $r['invoice_id'] === $invoice));
		self::assertSame([[$later, -2000, -380]], array_map(static fn (array $r): array => [$r['document_id'], $r['base'], $r['tax']], $rows));
	}

	/** Amounts stored before discounts were taken into account: corrected by the update and in a restored backup. */
	public function testStoredAmountsOfOldCreditNotesAreCorrected(): void {
		$customer = $this->customer('DE');
		$invoice = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '10']);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoice, ['amount' => '1166.20', 'paidOn' => $this->today, 'withDiscount' => true]);
		$credit = $this->document($customer, [['1000', 'standard']], ['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
		$other = $this->document($customer, [['100', 'standard']]);
		$mapper = Server::get(DocumentMapper::class);
		foreach ([$credit, $other] as $id) {
			$document = $mapper->findInCompany($this->companyId, $id);
			$document->setPaidTotal(1);
			$document->setPaymentStatus('partial');
			$mapper->update($document);
		}
		$number = fn (int $id): string => (string)$mapper->findInCompany($this->companyId, $id)->getNumber();
		foreach ([$number($invoice) . ' (' . $number($credit) . ' open 1166.20 instead of 1189.99)', $number($invoice)] as $named) {
			$output = $this->createMock(IOutput::class);
			$message = '';
			$output->method('info')->willReturnCallback(static function (string $m) use (&$message): void {
				$message .= $m;
			});
			Server::get(Version001320Date20261225160000::class)->postSchemaChange($output, static fn () => null, []);
			self::assertStringContainsString("company $this->companyId ", $message);
			self::assertStringEndsWith(': ' . $named, $message);
			self::assertSame([[2380, 'partial'], [238000, 'paid'], [1, 'partial']], array_map(function (int $id) use ($mapper): array {
				$document = $mapper->findInCompany($this->companyId, $id);
				return [$document->getPaidTotal(), $document->getPaymentStatus()];
			}, [$credit, $invoice, $other]), 'only invoices with a discount and their credit notes');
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

	/** What was filed for a past period may differ from what the reports show since the update. */
	public function testPeriodsWithOtherFiguresSinceTheUpdateNameTheInvoices(): void {
		[$date, $refunded] = array_map(static fn (string $m): string => date('Y-m-15', (int)strtotime('first day of ' . $m)), ['-2 months', 'last month']);
		$customer = $this->customer('DE');
		$payments = Server::get(PaymentService::class);
		$pay = fn (int $id, string $amount, string $on, array $more = []) => $payments->add(self::USER, $this->companyId, $id, $more + ['amount' => $amount, 'paidOn' => $on]);
		$issue = fn (array $more = []): int => $this->document($customer, [['1000', 'standard']], $more + ['type' => 'invoice', 'issueDate' => $date]);
		$number = fn (int $id): string => (string)Server::get(DocumentMapper::class)->findInCompany($this->companyId, $id)->getNumber();
		// Credited after a cash discount, and the full amount paid back
		$invoice = $issue(['discountPercent' => '2', 'discountDays' => '14']);
		$pay($invoice, '1166.20', $date, ['withDiscount' => true]);
		$credit = $issue(['type' => 'credit_note', 'referencedDocumentId' => $invoice]);
		$pay($credit, '1190', $refunded);
		// Nothing changed for these
		$plain = $issue();
		$pay($plain, '1190', $date);
		$plainCredit = $issue(['type' => 'credit_note', 'referencedDocumentId' => $plain]);
		$pay($plainCredit, '1190', $refunded);
		$pay($issue(['discountPercent' => '2', 'discountDays' => '14']), '1166.20', $date, ['withDiscount' => true]);

		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		$vat = fn (string $day): ?array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)substr($day, 0, 4), substr($day, 5, 2))['changed'];
		$export = fn (string $day): ?array => Server::get(AccountingExportService::class)->preview(self::USER, $this->companyId, 'datev', (int)substr($day, 0, 4), substr($day, 5, 2))['changed'];
		try {
			self::assertSame([null, null], [$vat($date), $vat($refunded)], 'recorded after the update');
			$update = time() + 5;
			$config->setValueInt('faktura', ChangedFigures::SINCE, $update);
			$changed = ['since' => $update, 'documents' => [['invoice' => $number($invoice), 'creditNotes' => [$number($credit)]]]];
			self::assertSame([null, $changed], [$vat($date), $vat($refunded)], 'by payment');
			self::assertSame([$changed, null], [$export($date), $export($refunded)], 'bookings by invoice');
			$this->change(static fn ($c) => $c->setVatCashBasis(false));
			// In Germany the other paid invoice as well: its credit note counts when it is paid back
			$both = [$changed['documents'][0], ['invoice' => $number($plain), 'creditNotes' => [$number($plainCredit)]]];
			self::assertSame([$both, $both], [$vat($date)['documents'], $vat($refunded)['documents']], 'by invoice');
			self::assertNull($vat($this->today), 'not over yet');
			$config->setValueInt('faktura', ChangedFigures::SINCE, (int)strtotime($date));
			self::assertNull($vat($date), 'the update was before the end of the period');
			// The summary of the year, once it is over
			$config->setValueInt('faktura', ChangedFigures::SINCE, (int)strtotime('+1 year'));
			self::assertSame([['invoice' => $number($invoice), 'creditNotes' => [$number($credit)]]],
				Server::get(CashBasisService::class)->year(self::USER, $this->companyId, (int)substr($refunded, 0, 4))['changed']['documents']);
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}
	}

	/** The advance return has no field for the turnover of a small business: nothing to compare. */
	public function testASmallBusinessIsNotAskedToCompareItsAdvanceReturn(): void {
		$this->change(static function ($c): void {
			$c->setVatCashBasis(false);
			$c->setSmallBusiness(1);
		});
		$year = (int)date('Y') - 1;
		$customer = $this->customer('DE');
		$invoice = $this->document($customer, [['1000', 'exempt']], ['type' => 'invoice', 'issueDate' => "$year-01-10", 'discountPercent' => '2', 'discountDays' => '14']);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoice, ['amount' => '980', 'paidOn' => "$year-01-15", 'withDiscount' => true]);
		$this->document($customer, [['1000', 'exempt']], ['type' => 'credit_note', 'issueDate' => "$year-01-20", 'referencedDocumentId' => $invoice]);
		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		try {
			$config->setValueInt('faktura', ChangedFigures::SINCE, time() + 5);
			$changed = fn (string $period): int => count(Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period)['changed']['documents'] ?? []);
			self::assertSame([0, 1], [$changed('01'), $changed('year')]);
			self::assertSame([], Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, '01')['pendingRefunds']);
			self::assertNotContains('vat_when_refunded', array_column(Server::get(AccountingExportService::class)->preview(self::USER, $this->companyId, 'datev', $year, '01')['warnings'], 'code'));
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}
	}

	/** @return iterable<string, array{string, bool, array<string, int>}> country, VAT when paid, VAT payable by month */
	public static function creditNotesForPaidInvoices(): iterable {
		// 1,000 invoiced and paid in January, credited in February, 400 gross paid back in March and the rest in April
		yield 'DE by invoice' => ['DE', false, ['01' => 19000, '02' => 0, '03' => -6387, '04' => -12613]];
		yield 'DE by payment' => ['DE', true, ['01' => 19000, '02' => 0, '03' => -6387, '04' => -12613]];
		yield 'AT by invoice' => ['AT', false, ['01' => 20000, '02' => -20000, '03' => 0, '04' => 0]];
	}

	/**
	 * DE: UStAE 17.1 Abs. 2 S. 3, the VAT is corrected when the money is paid back.
	 *
	 * @param array<string, int> $expected
	 */
	#[DataProvider('creditNotesForPaidInvoices')]
	public function testMonthOfACreditNoteForAPaidInvoice(string $country, bool $cashBasis, array $expected): void {
		$this->change(static function ($c) use ($country, $cashBasis): void {
			$c->setCountryCode($country);
			$c->setVatCashBasis($cashBasis);
		});
		$year = (int)date('Y') - 1;
		$customer = $this->customer($country);
		$payments = Server::get(PaymentService::class);
		$export = Server::get(AccountingExportService::class);
		$format = $country === 'DE' ? 'datev' : 'rzl';
		$pay = fn (int $id, string $amount, string $month) => $payments->add(self::USER, $this->companyId, $id, ['amount' => $amount, 'paidOn' => "$year-$month-20"]);
		$invoice = $this->document($customer, [['1000', 'standard']], ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$gross = $country === 'DE' ? 1190 : 1200;
		$pay($invoice, (string)$gross, '01');
		$credit = $this->document($customer, [['1000', 'standard']], ['type' => 'credit_note', 'issueDate' => "$year-02-05", 'referencedDocumentId' => $invoice]);
		$number = (string)Server::get(DocumentMapper::class)->findInCompany($this->companyId, $credit)->getNumber();
		$pay($credit, '400', '03');
		$export->export(self::USER, $this->companyId, $format, $year, '04');
		sleep(2);
		$pay($credit, (string)($gross - 400), '04');

		$report = fn (string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period);
		self::assertSame($expected, array_combine(array_keys($expected), array_map(static fn (string $m): int => $report($m)['payable'], array_keys($expected))));
		self::assertSame(0, $report('year')['payable']);

		$waits = $country === 'DE' && !$cashBasis;
		self::assertSame($waits ? [['number' => $number, 'date' => "$year-02-05", 'amount' => $gross * 100]] : [], $report('02')['pendingRefunds']);
		self::assertSame($waits ? [['number' => $number, 'date' => "$year-02-05", 'amount' => $gross * 100 - 40000]] : [], $report('Q1')['pendingRefunds']);
		self::assertSame([], $report('year')['pendingRefunds']);
		// The file has the credit note in February
		$warned = fn (string $period): array => array_column(array_filter($export->preview(self::USER, $this->companyId, $format, $year, $period)['warnings'], static fn (array $w): bool => $w['code'] === 'vat_when_refunded'), 'document');
		self::assertSame($waits ? [[], [$number], [$number], []] : [[], [], [], []], [$warned('01'), $warned('02'), $warned('04'), $warned('year')]);
		// The refund was entered after the export of April
		self::assertCount($country === 'DE' ? 1 : 0, $report('04')['late']['records']);

		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		try {
			$config->setValueInt('faktura', ChangedFigures::SINCE, time() + 5);
			self::assertSame($waits ? [0, 1, 1, 1] : [0, 0, 0, 0], array_map(static fn (string $m): int => count($report($m)['changed']['documents'] ?? []), array_keys($expected)));
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}
	}

	/** Supplies to other EU countries go by the invoice with both methods, and by the refund in Germany (§ 18b UStG). */
	public function testEuSupplyCreditedAfterThePaymentWithCashBasis(): void {
		$year = (int)date('Y') - 1;
		$customer = $this->customer('FR');
		$payments = Server::get(PaymentService::class);
		$invoice = $this->document($customer, [['1000', 'intra_community']], ['type' => 'invoice', 'issueDate' => "$year-01-05"]);
		$payments->add(self::USER, $this->companyId, $invoice, ['amount' => '1000', 'paidOn' => "$year-01-20"]);
		$credit = $this->document($customer, [['1000', 'intra_community']], ['type' => 'credit_note', 'issueDate' => "$year-02-05", 'referencedDocumentId' => $invoice]);
		$payments->add(self::USER, $this->companyId, $credit, ['amount' => '1000', 'paidOn' => "$year-03-20"]);
		$report = fn (string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $period);
		self::assertSame([100000, 0, -100000], array_map(static fn (string $m): int => array_column($report($m)['fields'], 'base', 'key')['41'] ?? 0, ['01', '02', '03']));
		self::assertCount(1, $report('02')['pendingRefunds']);
	}

	/** Only when updating: a new installation has nothing to compare. */
	public function testTheTimeOfTheUpdateIsKept(): void {
		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		$update = fn () => Server::get(Version001340Date20261225180000::class)->postSchemaChange($this->createStub(IOutput::class), static fn () => null, []);
		try {
			$config->deleteKey('faktura', ChangedFigures::SINCE);
			$before = time();
			$update();
			self::assertGreaterThanOrEqual($before, $config->getValueInt('faktura', ChangedFigures::SINCE));
			$config->setValueInt('faktura', ChangedFigures::SINCE, 1000);
			$update();
			self::assertSame(1000, $config->getValueInt('faktura', ChangedFigures::SINCE), 'the first update counts');
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}
	}
}

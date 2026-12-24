<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** VAT return, yearly summary and booking export of a company tell the same story (Germany, last test Austria). */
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
	private function expense(array $line, ?string $date = null): int {
		$expenses = Server::get(ExpenseService::class);
		$date ??= $this->today;
		$e = $expenses->create(self::USER, $this->companyId, ['supplierName' => 'Händler', 'receiptDate' => $date, 'paidOn' => $date, 'lines' => [$line + ['vatRate' => '19']]]);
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
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\VatPaymentService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VatReturnServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_customers', 'faktura_expense_lines', 'faktura_expenses', 'faktura_vat_payments', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-vatreturn-test';

	private int $companyId = 0;
	private string $today;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->today = date('Y-m-d');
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

	/** Invoice 1,000 net + 20 % (AT) or 19 % (DE), an EU service, and an expense with 20.00 input tax. */
	private function setUpCompany(string $country): int {
		$at = $country === 'AT';
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, $at
			? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'],
		)->getId();
		$customers = Server::get(CustomerService::class);
		$local = $customers->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$eu = $customers->create(self::USER, $this->companyId, ['name' => 'Exemple SARL', 'countryCode' => 'FR', 'vatId' => 'FR40303265045', 'city' => 'Paris', 'postalCode' => '75001', 'street' => 'Rue 1'])->getId();
		$documents = Server::get(DocumentService::class);
		$invoice = $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $local,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		])->getId());
		$documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $eu,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '300', 'vatRateKey' => 'reverse_charge']],
		])->getId());
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Büro GmbH', 'receiptDate' => $this->today, 'paidOn' => $this->today,
			'lines' => [['category' => 'office', 'amount' => '120', 'vatRate' => '20']],
		]);
		$expenses->book(self::USER, $this->companyId, $e->getId());
		return $invoice->getId();
	}

	private function period(): string {
		return date('m');
	}

	public function testAustriaAccrual(): void {
		$this->setUpCompany('AT');
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)date('Y'), $this->period());
		$f = array_column($r['fields'], null, 'key');
		$this->assertSame('U 30', $r['form']);
		$this->assertSame([100000, 20000], [$f['022']['base'], $f['022']['tax']]);
		$this->assertSame(100000, $f['000']['base']);
		$this->assertSame(2000, $f['060']['tax']);
		$this->assertSame(18000, $f['095']['tax']);
		// EU service: not in the U 30, listed as unreported (EC sales list)
		$this->assertCount(1, $r['unreported']);
		$this->assertSame(30000, $r['unreported'][0]['base']);
	}

	public function testGermanyCashBasis(): void {
		$invoiceId = $this->setUpCompany('DE');
		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$company->setVatCashBasis(true);
		$mapper->update($company);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoiceId, ['amount' => '595', 'paidOn' => $this->today]);

		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)date('Y'), $this->period());
		$f = array_column($r['fields'], null, 'key');
		$this->assertTrue($r['cashBasis']);
		// half of 1,190 gross: 500 net, 95 VAT
		$this->assertSame([50000, 9500], [$f['81']['base'], $f['81']['tax']]);
		$this->assertSame(30000, $f['21']['base'], 'EU service by invoice date, although unpaid (§ 18b UStG)');
		$this->assertSame(2000, $f['66']['tax']);
		$this->assertSame(7500, $f['83']['tax']);
	}

	public function testWholeYearLessRecordedPayments(): void {
		$this->setUpCompany('DE');
		$year = (int)date('Y');
		$payments = Server::get(VatPaymentService::class);
		foreach ([['100', '01', $year, false], ['30', 'special', $year, true], ['25', 'year', $year, false], ['999', 'year', $year - 1, false]] as [$amount, $period, $vatYear, $refund]) {
			$payments->create(self::USER, $this->companyId, ['paidOn' => $year . '-03-05', 'amount' => $amount, 'refund' => $refund, 'vatYear' => $vatYear, 'period' => $period]);
		}
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, 'year');
		$f = array_column($r['fields'], null, 'key');
		$this->assertSame('USt 2 A', $r['form']);
		$this->assertSame([$year . '-01-01', $year . '-12-31'], [$r['from'], $r['to']]);
		$this->assertStringContainsString('Kz 177 ', $f['81']['label']);
		$this->assertSame([100000, 19000], [$f['81']['base'], $f['81']['tax']]);
		$this->assertSame(17000, $f['83']['tax']);
		$this->assertSame(['country' => 'DE', 'advance' => 7000, 'final' => 2500, 'open' => 7500, 'recorded' => 3], $r['annual']);
		$this->assertNull(Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $year, $this->period())['annual']);
	}

	public function testAustriaReductionsForEarlierYearsGoIntoField090(): void {
		$invoiceId = $this->setUpCompany('AT');
		$year = (int)date('Y');
		$documents = Server::get(DocumentService::class);
		$service = Server::get(VatReturnService::class);
		$documents->finalize(self::USER, $this->companyId, $documents->derive(self::USER, $this->companyId, $invoiceId, 'credit_note')->getId());

		// Invoice and credit note in the same year cancel each other out
		$same = $service->report(self::USER, $this->companyId, $year, 'year');
		$this->assertSame([], $same['earlierYears']);
		$this->assertArrayNotHasKey('090', array_column($same['fields'], null, 'key'));

		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_documents')->set('issue_date', $qb->createNamedParameter(($year - 1) . '-12-01'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($invoiceId)))->executeStatement();
		$r = $service->report(self::USER, $this->companyId, $year, 'year');
		$f = array_column($r['fields'], null, 'key');
		$this->assertSame('U 1', $r['form']);
		$this->assertArrayNotHasKey('022', $f);
		$this->assertArrayNotHasKey('000', $f, 'does not lower the turnover of this year');
		$this->assertSame(-20000, $f['090']['tax']);
		$this->assertSame(-22000, $f['095']['tax']);
		$this->assertSame([[-100000, -20000]], array_map(static fn (array $e): array => [$e['base'], $e['tax']], $r['earlierYears']));
	}

	/** Less than nothing left in one field: it is 0, and KZ 000 still is the sum of the others, as the BMF checks for the U 1. */
	public function testAustriaTotalFitsTheFieldsSetToZero(): void {
		$invoiceId = $this->setUpCompany('AT');
		$service = Server::get(VatReturnService::class);
		$documents = Server::get(DocumentService::class);
		$customer = $documents->get(self::USER, $this->companyId, $invoiceId)['document']->getCustomerId();
		$export = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Muster AG', 'countryCode' => 'CH', 'vatId' => 'CHE123456788MWST', 'city' => 'Bern', 'postalCode' => '3000', 'street' => 'Weg 1'])->getId();
		$year = (int)date('Y');
		$issue = fn (int $customerId, string $rate, string $price): int => $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId, 'lines' => [['name' => 'Ware', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $price, 'vatRateKey' => $rate]],
		])->getId())->getId();
		$issue($customer, 'reduced_10', '200');
		$old = $issue($export, 'export', '500');
		$documents->finalize(self::USER, $this->companyId, $documents->derive(self::USER, $this->companyId, $old, 'credit_note')->getId());
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_documents')->set('issue_date', $qb->createNamedParameter(($year - 1) . '-12-01'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($old)))->executeStatement();

		$fields = $service->report(self::USER, $this->companyId, $year, 'year')['fields'];
		$f = array_column($fields, 'base', 'key');
		$this->assertSame(0, $f['011'], 'credit note for an export of the year before');
		$this->assertSame(['000' => 0, '011' => -50000], array_column(array_filter($fields, static fn (array $f): bool => isset($f['cut'])), 'cut', 'key'));
		$this->assertSame(120000, $f['000']);
		$this->assertSame($f['000'], $f['022'] + $f['029']);
	}

	public function testGermanyShowsZeroLines(): void {
		$this->setUpCompany('DE');
		$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)date('Y') - 3, '01');
		$this->assertSame(['66', '83'], array_column($r['fields'], 'key'));
	}

	/**
	 * Each amount is taxed once when the method changes: AT § 17 Abs. 4 UStG, DE § 20 S. 3 UStG.
	 *
	 * @param list<int> $expected base of the year before the change, then of January and February after it
	 */
	#[DataProvider('changesOfMethod')]
	public function testChangeOfMethodTaxesEverythingOnce(string $country, bool $toCashBasis, array $expected): void {
		$at = $country === 'AT';
		$data = $at ? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'];
		$companies = Server::get(CompanyService::class);
		$this->companyId = $companies->create(self::USER, $data + ['vatCashBasis' => !$toCashBasis])->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$year = (int)date('Y') - 1;
		$invoice = fn (string $date, string $price): int => $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customer, 'issueDate' => $date,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $price, 'vatRateKey' => 'standard']],
		])->getId())->getId();
		$gross = static fn (int $net): string => (string)($net * ($at ? 1.2 : 1.19));
		$old = $invoice(($year - 1) . '-11-05', '1000');
		$paid = $invoice(($year - 1) . '-11-06', '50');
		$payments->add(self::USER, $this->companyId, $old, ['amount' => $gross(400), 'paidOn' => ($year - 1) . '-12-01']);
		$payments->add(self::USER, $this->companyId, $paid, ['amount' => $gross(50), 'paidOn' => ($year - 1) . '-12-01']);
		$new = $invoice($year . '-01-10', '200');
		$payments->add(self::USER, $this->companyId, $old, ['amount' => $gross(600), 'paidOn' => $year . '-02-01']);
		$payments->add(self::USER, $this->companyId, $new, ['amount' => $gross(200), 'paidOn' => $year . '-02-01']);

		$service = Server::get(VatReturnService::class);
		$report = fn (int $y, string $period): array => $service->report(self::USER, $this->companyId, $y, $period);
		$base = static fn (array $r): int => array_sum(array_column(array_filter($r['fields'], static fn (array $f): bool => $f['tax'] !== 0 && $f['base'] !== 0), 'base'));
		$before = $report($year - 1, 'year');
		try {
			$companies->update(self::USER, $this->companyId, $data + ['vatCashBasis' => $toCashBasis, 'vatCashBasisSince' => $year . '-03-01']);
			$this->fail('only on 1 January');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('vatCashBasisSince', $e->errors);
		}
		$companies->update(self::USER, $this->companyId, $data + ['vatCashBasis' => $toCashBasis, 'vatCashBasisSince' => $year . '-01-01']);

		$this->assertSame($before['fields'], $report($year - 1, 'year')['fields'], 'the year before stays as it was');
		$this->assertSame([$expected[0], $expected[1], $expected[2]], [$base($report($year - 1, 'year')), $base($report($year, '01')), $base($report($year, '02'))]);
		$this->assertSame($expected[1] + $expected[2], $base($report($year, 'year')));
		$this->assertSame(125000, array_sum($expected));
		$open = array_map(static fn (array $o): int => $o['base'], $report($year, 'Q1')['openInvoices']);
		$this->assertSame($at && !$toCashBasis ? [60000] : [], $open);
	}

	/** @return iterable<string, array{string, bool, list<int>}> */
	public static function changesOfMethod(): iterable {
		yield 'AT from payment to invoice: open amounts in January' => ['AT', false, [45000, 80000, 0]];
		yield 'DE from payment to invoice: old invoices when paid' => ['DE', false, [45000, 20000, 60000]];
		yield 'AT from invoice to payment' => ['AT', true, [105000, 0, 20000]];
		yield 'DE from invoice to payment' => ['DE', true, [105000, 0, 20000]];
	}

	/**
	 * An unpaid invoice from before the change is written off and paid after all in March.
	 *
	 * @param list<int> $expected base of the year before, January, February and March
	 */
	#[DataProvider('writeOffsAroundAChange')]
	public function testWriteOffAroundAChangeOfMethod(string $country, bool $toCashBasis, string $writtenOffOn, array $expected): void {
		$at = $country === 'AT';
		$year = (int)date('Y') - 1;
		$companies = Server::get(CompanyService::class);
		$data = ['name' => 'Muster', 'countryCode' => $country, 'vatId' => $at ? 'ATU12345678' : 'DE123456789', 'street' => 'Weg 1', 'postalCode' => $at ? '1010' : '10115', 'city' => 'Ort'];
		$this->companyId = $companies->create(self::USER, $data + ['vatCashBasis' => !$toCashBasis])->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Ort', 'postalCode' => $at ? '4020' : '10117'])->getId();
		$documents = Server::get(DocumentService::class);
		$invoice = $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customer, 'issueDate' => ($year - 1) . '-10-05', 'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '600', 'vatRateKey' => 'standard']],
		])->getId());
		$companies->update(self::USER, $this->companyId, $data + ['vatCashBasis' => $toCashBasis, 'vatCashBasisSince' => $year . '-01-01']);
		$payments = Server::get(PaymentService::class);
		$payments->writeOff(self::USER, $this->companyId, (int)$invoice->getId(), ['writtenOffOn' => ($writtenOffOn[0] === '1' ? $year - 1 : $year) . '-' . $writtenOffOn, 'reason' => 'Insolvenz']);
		$payments->add(self::USER, $this->companyId, (int)$invoice->getId(), ['amount' => $at ? '720' : '714', 'paidOn' => $year . '-03-15']);

		$report = fn (int $y, string $period): array => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $y, $period);
		// From the VAT, as Austria corrects a month with a negative total in KZ 090
		$base = static fn (array $r): int => intdiv($r['payable'] * 100, $at ? 20 : 19);
		$this->assertSame($expected, [$base($report($year - 1, 'year')), $base($report($year, '01')), $base($report($year, '02')), $base($report($year, '03'))]);
		$field = static fn (array $r): ?int => array_column($r['fields'], 'base', 'key')['50'] ?? null;
		$this->assertSame(!$at && $toCashBasis ? 60000 : null, $field($report($year, '02')));
	}

	/** @return iterable<string, array{string, bool, string, list<int>}> */
	public static function writeOffsAroundAChange(): iterable {
		yield 'AT from payment to invoice' => ['AT', false, '02-10', [0, 60000, -60000, 60000]];
		yield 'AT from payment to invoice, written off before' => ['AT', false, '11-10', [0, 0, 0, 60000]];
		yield 'DE from payment to invoice' => ['DE', false, '02-10', [0, 0, 0, 60000]];
		yield 'AT from invoice to payment' => ['AT', true, '02-10', [60000, 0, -60000, 60000]];
		yield 'DE from invoice to payment' => ['DE', true, '02-10', [60000, 0, -60000, 60000]];
	}

	public function testAustriaSmallBusinessTurnoverIsInField016(): void {
		$companies = Server::get(CompanyService::class);
		$this->companyId = $companies->create(self::USER, ['name' => 'Muster e.U.', 'countryCode' => 'AT', 'taxNumber' => '12 345/6789', 'smallBusiness' => true, 'street' => 'Weg 1', 'postalCode' => '1010', 'city' => 'Wien'])->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$documents = Server::get(DocumentService::class);
		$documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customer, 'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000']],
		])->getId());
		foreach ([$this->period(), 'year'] as $period) {
			$r = Server::get(VatReturnService::class)->report(self::USER, $this->companyId, (int)date('Y'), $period);
			$f = array_column($r['fields'], null, 'key');
			$this->assertSame([100000, 100000, 0], [$f['000']['base'], $f['016']['base'], $f['095']['tax']], $period);
			$this->assertSame([], $r['unreported']);
		}
	}

	public function testRange(): void {
		$this->assertSame(['2026-10-01', '2027-01-01'], VatReturnService::range(2026, 'Q4'));
		$this->assertSame(['2026-02-01', '2026-03-01'], VatReturnService::range(2026, '02'));
		$this->assertSame(['2026-01-01', '2027-01-01'], VatReturnService::range(2026, 'year'));
	}
}

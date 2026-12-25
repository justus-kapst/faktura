<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\IncomeTurnOfYearService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\TurnOfYearService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class CashBasisServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_customers', 'faktura_expense_lines', 'faktura_expenses', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-cashbasis-test';

	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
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

	private function setUpCompany(string $country): void {
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, $country === 'AT'
			? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'],
		)->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customer,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		]);
		$invoice = $documents->finalize(self::USER, $this->companyId, $draft->getId());
		$payments = Server::get(PaymentService::class);
		// partial payments in two years
		$payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '600', 'paidOn' => '2026-12-20', 'method' => 'transfer']);
		$payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '100', 'paidOn' => '2027-01-03', 'method' => 'transfer']);

		$expenses = Server::get(ExpenseService::class);
		foreach (['2026-06-01', '2027-02-01'] as $paidOn) {
			$e = $expenses->create(self::USER, $this->companyId, [
				'supplierName' => 'Telekom', 'receiptDate' => $paidOn, 'paidOn' => $paidOn, 'amountsAreGross' => true,
				'lines' => [
					['category' => 'telecom', 'amount' => '120', 'vatRate' => '20', 'privatePercent' => '25'],
					['category' => 'entertainment', 'amount' => '50', 'vatRate' => '10', 'deductible' => false],
				],
			]);
			$expenses->book(self::USER, $this->companyId, $e->getId());
		}
	}

	/** Invoices from the time as a small business stay in their own field of the form, also when they are paid after it */
	public function testGermanyIncomeFromTheTimeAsASmallBusiness(): void {
		$companies = Server::get(CompanyService::class);
		$data = ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'];
		$this->companyId = $companies->create(self::USER, $data + ['smallBusiness' => true])->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'DE', 'street' => 'Ring 5', 'city' => 'Bonn', 'postalCode' => '53111'])->getId();
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$year = (int)date('Y');
		$invoice = fn (string $date): int => $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customer, 'issueDate' => $date,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		])->getId())->getId();
		$old = $invoice(($year - 1) . '-11-05');
		$payments->add(self::USER, $this->companyId, $old, ['amount' => '400', 'paidOn' => ($year - 1) . '-12-01']);
		$payments->add(self::USER, $this->companyId, $old, ['amount' => '600', 'paidOn' => $year . '-01-02']);
		$companies->update(self::USER, $this->companyId, $data + ['smallBusiness' => false, 'smallBusinessSince' => $year . '-01-01']);
		$payments->add(self::USER, $this->companyId, $invoice($year . '-01-02'), ['amount' => '1190', 'paidOn' => $year . '-01-02']);

		$form = fn (int $y): array => array_column(AnnualReportService::formRows(Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $y)), 'amount', 'field');
		$small = 'Betriebseinnahmen als umsatzsteuerlicher Kleinunternehmer';
		$this->assertSame([$small => 40000], $form($year - 1));
		$this->assertSame(['Umsatzsteuerpflichtige Betriebseinnahmen' => 100000, $small => 60000, 'Vereinnahmte Umsatzsteuer' => 19000], $form($year));
		$this->assertStringContainsString('Kleinunternehmer', Server::get(AnnualReportService::class)->viewModel(self::USER, $this->companyId, $year - 1)['method']);

		// Without a day the setting counts for all years, but the invoices still tell what they were
		$companies->update(self::USER, $this->companyId, $data + ['smallBusiness' => false, 'smallBusinessSince' => null]);
		$this->assertSame([$small => 40000], $form($year - 1));
	}

	public function testAustriaNetMethod(): void {
		$this->setUpCompany('AT');
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026);
		$this->assertSame('net', $report['vatMethod']);
		// 600 gross of 1200 (20 %) -> 500 net + 100 VAT
		$this->assertSame(['net' => 50000, 'tax' => 10000, 'gross' => 60000, 'count' => 1, 'taxFree' => 0, 'taxFreeField' => '', 'small' => 0, 'smallField' => '', 'assets' => 0, 'assetsField' => '9060 Anlagenerträge, Entnahmewerte von Anlagevermögen'], array_diff_key($report['income'], ['field' => 0]));
		$this->assertStringStartsWith('9040', $report['income']['field']);
		$byCategory = array_column($report['expenses'], null, 'category');
		// telecom: 120 gross, 25 % private -> 90 business share, minus 15 input tax = 75
		$this->assertSame(7500, $byCategory['telecom']['amount']);
		$this->assertStringStartsWith('9230', $byCategory['telecom']['field']);
		// entertainment: input tax not deductible -> 50 gross, of which 50 % count (§ 20 Abs. 1 Z 3 EStG)
		$this->assertSame(2500, $byCategory['entertainment']['amount']);
		$this->assertSame([['category' => 'entertainment', 'label' => 'Bewirtung', 'percent' => 50, 'law' => '§ 20 Abs. 1 Z 3 EStG', 'full' => 5000, 'amount' => 2500]], $report['nonDeductible']);
		$this->assertSame(1500, $report['vat']['inputTax']);
		$this->assertSame(50000 - 10000, $report['profit']);

		$csv = Server::get(CashBasisService::class)->csv(self::USER, $this->companyId, 2026);
		$this->assertStringContainsString('2026-12-20;Einnahme;', $csv);
		$this->assertStringContainsString(';500,00;100,00;500,00', $csv);
	}

	public function testGermanyGrossMethod(): void {
		$this->setUpCompany('DE');
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2027);
		$this->assertSame('gross', $report['vatMethod']);
		// 700 of 1190 gross contain 111.76 VAT, of which 95.80 were in the 600 of the year before
		$this->assertSame(10000, $report['income']['gross']);
		$this->assertSame(1596, $report['income']['tax']);
		// gross method: income gross - expenses business share incl. input tax; entertainment 70 %
		$this->assertSame(10000 - (9000 + 3500), $report['profit']);
		$this->assertSame(70, $report['nonDeductible'][0]['percent']);
		$this->assertSame(1500, $report['nonDeductible'][0]['amount']);
	}

	/** @param array<string, mixed> $input */
	private function bookRent(string $receiptDate, string $paidOn, array $input = []): int {
		$expenses = Server::get(ExpenseService::class);
		$id = $expenses->create(self::USER, $this->companyId, $input + [
			'supplierName' => 'Vermieter', 'receiptDate' => $receiptDate, 'paidOn' => $paidOn, 'paymentMethod' => 'transfer',
			'lines' => [['category' => 'rent', 'amount' => '500', 'vatRate' => '0']],
		])->getId();
		$expenses->book(self::USER, $this->companyId, $id);
		return $id;
	}

	/** @return array{rent: int, turn: array<string, mixed>} */
	private function rent(int $year): array {
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year);
		return ['rent' => array_column($report['expenses'], 'amount', 'category')['rent'] ?? 0, 'turn' => $report['turnOfYear']];
	}

	public function testRegularPaymentsAroundTheTurnOfTheYearAreAskedAbout(): void {
		$this->setUpCompany('DE');
		$this->bookRent('2025-10-01', '2025-10-05');
		$this->bookRent('2025-11-01', '2025-11-05');
		$id = $this->bookRent('2025-12-01', '2026-01-05');
		// Not regular, and outside the window
		$once = ['supplierName' => 'Baumarkt', 'lines' => [['category' => 'office', 'amount' => '50', 'vatRate' => '0']]];
		$this->bookRent('2025-12-30', '2025-12-30', $once);
		$this->bookRent('2026-01-11', '2026-01-11', []);
		// Another category, but every month the same
		foreach (['2025-10-31', '2025-11-30', '2025-12-31'] as $day) {
			$hosting = $this->bookRent($day, $day, ['supplierName' => 'Hoster'] + $once);
		}
		$turnOfYear = Server::get(TurnOfYearService::class);

		// Nothing changes by itself, both years ask
		foreach ([2025, 2026] as $year) {
			$turn = $this->rent($year)['turn'];
			$this->assertSame([$hosting, $id], array_column($turn['expenses'], 'id'));
			$this->assertSame([2, 10, false], [$turn['open'], $turn['days'], $turn['byDueDate']]);
		}
		$this->assertSame(100000, $this->rent(2025)['rent']);
		$this->assertSame(100000, $this->rent(2026)['rent']);

		$turnOfYear->choose(self::USER, $this->companyId, $id, 2025);
		$this->assertSame(150000, $this->rent(2025)['rent']);
		$this->assertSame(50000, $this->rent(2026)['rent']);
		$this->assertSame(1, $this->rent(2025)['turn']['open']);
		$this->assertStringContainsString('(zählt zu 2025)', Server::get(CashBasisService::class)->csv(self::USER, $this->companyId, 2025));

		// The answer "year of the payment" is one too, and it can be taken back
		$turnOfYear->choose(self::USER, $this->companyId, $id, 2026);
		$this->assertSame([100000, 1], [$this->rent(2025)['rent'], $this->rent(2025)['turn']['open']]);
		$turnOfYear->choose(self::USER, $this->companyId, $id, null);
		$this->assertSame(2, $this->rent(2025)['turn']['open']);

		$this->expectException(ValidationException::class);
		$turnOfYear->choose(self::USER, $this->companyId, $id, 2024);
	}

	public function testReversalCountsInTheYearChosenForItsOriginal(): void {
		$this->setUpCompany('AT');
		$id = $this->bookRent('2025-12-01', '2026-01-15');
		Server::get(TurnOfYearService::class)->choose(self::USER, $this->companyId, $id, 2025);
		$this->assertSame(50000, $this->rent(2025)['rent']);
		Server::get(ExpenseService::class)->reverse(self::USER, $this->companyId, $id, '2026-02-01');
		$this->assertSame([0, 0], [$this->rent(2025)['rent'], $this->rent(2026)['rent']]);
		$this->assertSame([], $this->rent(2025)['turn']['expenses']);

		$this->expectException(FinalizationException::class);
		Server::get(TurnOfYearService::class)->choose(self::USER, $this->companyId, $id, 2026);
	}

	public function testTheDueDayOfAFixedCostDecidesWhetherToAsk(): void {
		$expenses = Server::get(ExpenseMapper::class);
		// [country, due, paid, asked, suggested]
		foreach ([
			['AT', '2026-01-01', '2025-12-30', true, 2026],
			['AT', '2026-01-05', '2026-01-05', false, null],
			['AT', '2025-12-15', '2026-01-05', false, null],
			['DE', '2026-01-05', '2026-01-05', true, null],
			['DE', '2025-12-15', '2026-01-05', false, null],
		] as [$country, $due, $paid, $asked, $suggested]) {
			if (isset($this->companyId)) {
				$this->tearDown();
			}
			$this->setUpCompany($country);
			$expense = $expenses->findInCompany($this->companyId, $this->bookRent($paid, $paid));
			$expense->setFixedCostDue($due);
			$expenses->update($expense);
			$found = $this->rent((int)substr($paid, 0, 4))['turn']['expenses'];
			$this->assertSame($asked ? [$suggested] : [], array_column($found, 'suggestedYear'), $country . ' ' . $due . ' ' . $paid);
		}
	}

	public function testTheDueDayOfASupplierInvoiceDecidesWhetherToAsk(): void {
		$expenses = Server::get(ExpenseService::class);
		// [country, due, asked, suggested], paid on 5 January
		foreach ([
			['AT', '2025-12-31', true, 2025],
			['AT', '2026-01-05', false, null],
			['DE', '2026-01-05', true, null],
			['DE', '2025-12-15', false, null],
		] as [$country, $due, $asked, $suggested]) {
			if (isset($this->companyId)) {
				$this->tearDown();
			}
			$this->setUpCompany($country);
			$id = $expenses->create(self::USER, $this->companyId, ['supplierName' => 'Vermieter', 'receiptDate' => '2025-12-20', 'dueOn' => $due, 'lines' => [['category' => 'rent', 'amount' => '500', 'vatRate' => '0']]])->getId();
			$expenses->book(self::USER, $this->companyId, $id, unpaid: true);
			$expenses->pay(self::USER, $this->companyId, $id, ['paidOn' => '2026-01-05']);
			$found = $this->rent(2026)['turn']['expenses'];
			$this->assertSame($asked ? [[$due, $suggested]] : [], array_map(static fn (array $e): array => [$e['due'], $e['suggestedYear']], $found), $country . ' ' . $due);
		}
	}

	/** Issues an invoice of 100 net and records its payment. */
	private function hosting(int $customer, string $issued, string $due, string $paid, array $more = []): array {
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::USER, $this->companyId, $more + [
			'type' => 'invoice', 'customerId' => $customer, 'issueDate' => $issued, 'dueDate' => $due,
			'lines' => [['name' => 'Hosting', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		$invoice = $documents->finalize(self::USER, $this->companyId, $draft->getId());
		$payment = Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => sprintf('%.2f', $invoice->getGrossTotal() / 100), 'paidOn' => $paid]);
		return [(int)$invoice->getId(), (int)$payment->getId()];
	}

	/** @return array<string, array{string, int}> */
	public static function incomeCountries(): array {
		return ['AT' => ['AT', 12000], 'DE' => ['DE', 11900]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('incomeCountries')]
	public function testRegularIncomeCountsInTheYearChosen(string $country, int $gross): void {
		$this->setUpCompany($country);
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Abo GmbH', 'countryCode' => $country, 'street' => 'Ring 6', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$service = static fn (string $month): array => ['serviceDateFrom' => $month . '-01', 'serviceDateTo' => $month . '-28'];
		$this->hosting($customer, '2025-11-01', '2025-11-08', '2025-11-05', $service('2025-10'));
		$this->hosting($customer, '2025-12-01', '2025-12-08', '2025-12-05', $service('2025-11'));
		[$document, $payment] = $this->hosting($customer, '2025-12-24', '2025-12-31', '2026-01-05', $service('2025-12'));
		// Once only
		[, $other] = $this->hosting($customer, '2025-12-24', '2025-12-31', '2026-01-04', $service('2025-12') + ['lines' => [['name' => 'Domain', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '15', 'vatRateKey' => 'standard']]]);

		$report = fn (int $year): array => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year);
		$vat = fn (): array => array_map(fn (string $p): int => Server::get(VatReturnService::class)->report(self::USER, $this->companyId, $p === '12' ? 2025 : 2026, $p)['payable'], ['12', '01']);
		$income = static fn (int $year): array => [$report($year)['income']['gross'], $report($year)['income']['tax']];
		$ofCustomer = static fn (array $income): array => array_values(array_filter($income, static fn (array $p): bool => $p['customerName'] === 'Abo GmbH'));
		$turn = $report(2026)['turnOfYear'];
		$this->assertSame([[$other, false, 2025], [$payment, true, 2025]], array_map(static fn (array $p): array => [$p['id'], $p['asked'], $p['suggestedYear']], $ofCustomer($turn['income'])));
		$this->assertSame(1, $turn['open']);
		$small = $country === 'AT' ? 1800 : 1785;
		$tax = $gross - 10000;
		$this->assertSame([[2 * $gross, 2 * $tax], 60000 + $gross + $small], [$income(2025), $income(2026)[0]]);
		$taxOf2026 = $income(2026)[1];
		$before = $vat();

		$years = Server::get(IncomeTurnOfYearService::class);
		$years->choose(self::USER, $this->companyId, $document, $payment, 2025);
		$this->assertSame([3 * $gross, 3 * $tax], $income(2025));
		$this->assertSame([60000 + $small, $taxOf2026 - $tax], $income(2026));
		$this->assertSame([0, $before], [$report(2025)['turnOfYear']['open'], $vat()]);
		$this->assertStringContainsString('(zählt zu 2025)', Server::get(CashBasisService::class)->csv(self::USER, $this->companyId, 2025));

		// Returned by the bank a few days later: nothing is left in either year
		Server::get(PaymentService::class)->record($this->companyId, $document, -$gross, '2026-01-09', 'transfer', null, null, self::USER);
		$this->assertSame([2 * $gross, 60000 + $small], [$income(2025)[0], $income(2026)[0]]);
		$this->assertSame([$other], array_column($ofCustomer($report(2026)['turnOfYear']['income']), 'id'));
		$this->expectException(FinalizationException::class);
		$years->choose(self::USER, $this->companyId, $document, $payment, 2026);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('incomeCountries')]
	public function testYearOfIncomeCanBeTakenBack(string $country, int $gross): void {
		$this->setUpCompany($country);
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Abo GmbH', 'countryCode' => $country, 'street' => 'Ring 6', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		// Paid before the turn of the year for the next one
		[$document, $payment] = $this->hosting($customer, '2025-12-20', '2026-01-01', '2025-12-30', ['serviceDateFrom' => '2026-01-01', 'serviceDateTo' => '2026-01-31']);
		$income = fn (int $year): int => Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year)['income']['gross'];
		$years = Server::get(IncomeTurnOfYearService::class);
		$years->choose(self::USER, $this->companyId, $document, $payment, 2026);
		$this->assertSame([0, 60000 + $gross], [$income(2025), $income(2026)]);
		$years->choose(self::USER, $this->companyId, $document, $payment, null);
		$this->assertSame([$gross, 60000], [$income(2025), $income(2026)]);
		$this->expectException(ValidationException::class);
		$years->choose(self::USER, $this->companyId, $document, $payment, 2024);
	}

	public function testYearCannotBeChosenAtOtherTimes(): void {
		$this->setUpCompany('AT');
		$id = $this->bookRent('2026-01-16', '2026-01-16');
		$this->assertNull(Server::get(ExpenseService::class)->get(self::USER, $this->companyId, $id)['turnOfYear']);
		$this->expectException(FinalizationException::class);
		Server::get(TurnOfYearService::class)->choose(self::USER, $this->companyId, $id, 2025);
	}

	public function testOwnSocialInsuranceIsNoBusinessExpenseInGermany(): void {
		foreach (['DE' => 0, 'AT' => 30000] as $country => $counted) {
			if (isset($this->companyId)) {
				$this->tearDown();
			}
			$this->setUpCompany($country);
			$reports = Server::get(CashBasisService::class);
			$before = $reports->year(self::USER, $this->companyId, 2026)['profit'];
			$expenses = Server::get(ExpenseService::class);
			$e = $expenses->create(self::USER, $this->companyId, [
				'supplierName' => 'Kasse', 'receiptDate' => '2026-06-01', 'paidOn' => '2026-06-01',
				'lines' => [['category' => 'social_insurance', 'amount' => '300', 'vatRate' => '0']],
			]);
			$expenses->book(self::USER, $this->companyId, $e->getId());
			$report = $reports->year(self::USER, $this->companyId, 2026);
			$this->assertSame($before - $counted, $report['profit'], $country);
			$this->assertSame($counted, array_column($report['expenses'], 'amount', 'category')['social_insurance'], $country);
			$this->assertSame($country === 'DE' ? 30000 : null, array_column($report['nonDeductible'], 'amount', 'category')['social_insurance'] ?? null, $country);
		}
	}
}

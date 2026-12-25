<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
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

	public function testAustriaNetMethod(): void {
		$this->setUpCompany('AT');
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026);
		$this->assertSame('net', $report['vatMethod']);
		// 600 gross of 1200 (20 %) -> 500 net + 100 VAT
		$this->assertSame(['net' => 50000, 'tax' => 10000, 'gross' => 60000, 'count' => 1, 'taxFree' => 0, 'taxFreeField' => '', 'assets' => 0, 'assetsField' => '9060 Anlagenerträge, Entnahmewerte von Anlagevermögen'], array_diff_key($report['income'], ['field' => 0]));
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

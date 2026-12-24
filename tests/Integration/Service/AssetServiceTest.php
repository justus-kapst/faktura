<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Asset register and its depreciation in the cash-basis summary. */
final class AssetServiceTest extends TestCase {
	private const USER = 'faktura-asset-test';

	private int $companyId;
	private AssetService $assets;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Anlagen Test e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->assets = Server::get(AssetService::class);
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

	private function bookLaptop(): void {
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Elektro GmbH', 'receiptDate' => '2026-08-20', 'paidOn' => '2026-08-20', 'amountsAreGross' => true,
			'lines' => [
				['category' => 'depreciation', 'description' => 'Laptop', 'amount' => '2160', 'vatRate' => '20'],
				['category' => 'office', 'description' => 'Maus', 'amount' => '24', 'vatRate' => '20'],
			],
		]);
		$expenses->book(self::USER, $this->companyId, $e->getId());
	}

	public function testAssetFromReceiptReplacesTheReceiptInTheCashBasisSummary(): void {
		$this->bookLaptop();
		$candidates = $this->assets->candidates(self::USER, $this->companyId);
		self::assertCount(1, $candidates);
		// net 1,800; the input tax is deductible
		self::assertSame(180000, $candidates[0]['cost']);

		$asset = $this->assets->create(self::USER, $this->companyId, [
			'name' => 'Laptop', 'acquiredOn' => '2026-08-20', 'cost' => '1800', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $candidates[0]['expenseLineId'],
		]);
		// second half of the year: half a year's depreciation (§ 7 Abs. 2 EStG)
		self::assertSame([2026 => 30000, 2027 => 60000, 2028 => 60000, 2029 => 30000], array_column($asset['schedule'], 'amount', 'year'));
		self::assertSame([], $this->assets->candidates(self::USER, $this->companyId));

		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026);
		$byCategory = array_column($report['expenses'], null, 'category');
		self::assertSame(30000, $byCategory['depreciation']['amount']);
		self::assertSame(2000, $byCategory['office']['amount']);
		// input tax of laptop and mouse
		self::assertSame(36400, $report['vat']['inputTax']);

		$register = $this->assets->register(self::USER, $this->companyId, 2027);
		self::assertSame(['cost' => 180000, 'opening' => 150000, 'amount' => 60000, 'deductible' => 60000, 'closing' => 90000], $register['totals']);
		self::assertSame(100000, $register['rules']['lowValueLimit']);
		self::assertNull(Server::get(AuditLogService::class)->verify($this->companyId));
	}

	public function testExpenseOfAnAssetCannotBeReversed(): void {
		$this->bookLaptop();
		$candidate = $this->assets->candidates(self::USER, $this->companyId)[0];
		$asset = $this->assets->create(self::USER, $this->companyId, [
			'name' => 'Laptop', 'acquiredOn' => '2026-08-20', 'cost' => '1800', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $candidate['expenseLineId'],
		]);
		$expenses = Server::get(ExpenseService::class);
		try {
			$expenses->reverse(self::USER, $this->companyId, $candidate['expenseId']);
			self::fail('Expense of an asset reversed');
		} catch (FinalizationException $e) {
			self::assertSame('expense_asset', $e->reason);
		}
		$this->assets->delete(self::USER, $this->companyId, $asset['id']);
		self::assertSame(-218400, $expenses->reverse(self::USER, $this->companyId, $candidate['expenseId'])->getGrossTotal());
	}

	public function testInvalidDateGivesAMessage(): void {
		foreach (['20.08.2026', '2026-02-30', 'x'] as $date) {
			try {
				$this->assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => $date, 'cost' => '500', 'usefulLifeYears' => 3, 'method' => 'linear']);
				self::fail('Accepted ' . $date);
			} catch (ValidationException $e) {
				self::assertArrayHasKey('acquiredOn', $e->errors);
			}
		}
	}

	public function testCostOfZeroOrWithThreeDecimalsGivesAMessage(): void {
		foreach (['0', '0.00', '1.200', '-5'] as $cost) {
			try {
				$this->assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => '2026-08-20', 'cost' => $cost, 'usefulLifeYears' => 3, 'method' => 'linear']);
				self::fail('Accepted ' . $cost);
			} catch (ValidationException $e) {
				self::assertSame(['cost'], array_keys($e->errors));
			}
		}
	}

	public function testValidationAndPrivateShare(): void {
		try {
			$this->assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => '2026-02-01', 'cost' => '5000', 'method' => 'immediate']);
			self::fail('Immediate write-off above the limit accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('method', $e->errors);
		}
		try {
			$this->assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => '2026-02-01', 'cost' => '5000', 'method' => 'declining', 'decliningRate' => '40', 'usefulLifeYears' => 5]);
			self::fail('Declining rate above 30 % accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('decliningRate', $e->errors);
		}
		$car = $this->assets->create(self::USER, $this->companyId, [
			'name' => 'E-Auto', 'acquiredOn' => '2026-03-01', 'cost' => '40000', 'usefulLifeYears' => 8, 'method' => 'linear', 'privatePercent' => '30',
		]);
		self::assertSame(500000, $car['schedule'][0]['amount']);
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026);
		$byCategory = array_column($report['expenses'], null, 'category');
		// 5,000 per year, 70 % business
		self::assertSame(350000, $byCategory['depreciation']['amount']);

		$this->assets->update(self::USER, $this->companyId, $car['id'], ['name' => 'E-Auto', 'acquiredOn' => '2026-03-01', 'cost' => '40000', 'usefulLifeYears' => 8, 'method' => 'linear', 'privatePercent' => '30', 'disposedOn' => '2027-06-30']);
		$register = $this->assets->register(self::USER, $this->companyId, 2027);
		self::assertSame(3500000, $register['assets'][0]['amount']);
		$this->assets->delete(self::USER, $this->companyId, $car['id']);
		self::assertSame([], $this->assets->register(self::USER, $this->companyId, 2027)['assets']);
	}

	public function testYearEndReportShowsFormFieldsAndAssets(): void {
		$this->bookLaptop();
		$candidates = $this->assets->candidates(self::USER, $this->companyId);
		$this->assets->create(self::USER, $this->companyId, [
			'name' => 'Laptop', 'acquiredOn' => '2026-08-20', 'cost' => '1800', 'usefulLifeYears' => 3, 'method' => 'linear',
			'expenseLineId' => $candidates[0]['expenseLineId'],
		]);
		$reports = Server::get(AnnualReportService::class);
		$vm = $reports->viewModel(self::USER, $this->companyId, 2026);
		self::assertSame('Einnahmen-Ausgaben-Rechnung 2026', $vm['title']);
		self::assertSame('UID', $vm['company']['vatLabel']);
		self::assertSame([
			['field' => '9040 Erlöse (Waren- und Leistungserlöse)', 'amount' => '0,00 €', 'kind' => 'income'],
			['field' => '9130 Abschreibungen auf das Anlagevermögen', 'amount' => '300,00 €', 'kind' => 'expense'],
			['field' => '9230 Übrige Betriebsausgaben', 'amount' => '20,00 €', 'kind' => 'expense'],
		], $vm['form']);
		self::assertSame('-320,00 €', $vm['summary']['profit']);
		self::assertTrue($vm['summary']['loss']);
		self::assertSame('Laptop', $vm['assets'][0]['name']);
		self::assertSame('1.500,00 €', $vm['assets'][0]['closing']);
		self::assertNull($vm['smallBusiness']);

		$pdf = $reports->pdf(self::USER, $this->companyId, 2026);
		self::assertStringStartsWith('%PDF-', $pdf['content']);
		self::assertSame('Einnahmen-Ausgaben-Rechnung-2026.pdf', $pdf['filename']);
	}

	public function testYearEndReportForAGermanSmallBusiness(): void {
		$this->tearDown();
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Klein GmbH', 'countryCode' => 'DE', 'taxNumber' => '12/345/67890', 'smallBusiness' => true,
			'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		])->getId();
		$reports = Server::get(AnnualReportService::class);
		$vm = $reports->viewModel(self::USER, $this->companyId, 2026);
		self::assertSame('Einnahmenüberschussrechnung 2026', $vm['title']);
		self::assertSame('USt-IdNr.', $vm['company']['vatLabel']);
		self::assertSame('Betriebseinnahmen als umsatzsteuerlicher Kleinunternehmer', $vm['form'][0]['field']);
		self::assertSame(['turnover' => '0,00 €', 'limit' => '100.000,00 €', 'previousTurnover' => '0,00 €', 'previousLimit' => '25.000,00 €', 'exceeded' => false], $vm['smallBusiness']);
		self::assertNull($vm['vatInfo']);
		self::assertSame('EUER-2026.pdf', $reports->pdf(self::USER, $this->companyId, 2026)['filename']);
	}

	private function smallGermanCompany(): void {
		$this->tearDown();
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Klein', 'countryCode' => 'DE', 'taxNumber' => '12/345/67890', 'smallBusiness' => true,
			'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		])->getId();
	}

	/** The VAT is part of the cost, but the limit of 800 EUR is meant without it */
	public function testLowValueLimitIsNetForAGermanSmallBusiness(): void {
		$this->smallGermanCompany();
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Elektro GmbH', 'receiptDate' => '2026-08-20', 'paidOn' => '2026-08-20', 'amountsAreGross' => true,
			'lines' => [['category' => 'low_value_assets', 'description' => 'Monitor', 'amount' => '940.10', 'vatRate' => '19']],
		]);
		$expenses->book(self::USER, $this->companyId, $e->getId());
		$candidate = $this->assets->candidates(self::USER, $this->companyId)[0];
		self::assertSame([79000, 94010], [$candidate['net'], $candidate['cost']]);
		$input = ['name' => 'Monitor', 'acquiredOn' => '2026-08-20', 'category' => 'low_value_assets', 'method' => 'immediate'];
		$asset = $this->assets->create(self::USER, $this->companyId, $input + ['cost' => '940.10', 'expenseLineId' => $candidate['expenseLineId']]);
		self::assertSame(94010, $asset['schedule'][0]['amount']);
		$this->assets->create(self::USER, $this->companyId, $input + ['cost' => '952']);
		$this->expectException(ValidationException::class);
		$this->assets->create(self::USER, $this->companyId, $input + ['cost' => '960']);
	}

	/** The cost of a taken over receipt line can be changed: the VAT in it changes along */
	public function testLowValueLimitCountsForTheEnteredCost(): void {
		$this->smallGermanCompany();
		$expenses = Server::get(ExpenseService::class);
		foreach ([['2 Stühle', '2142'], ['Tisch', '833']] as [$text, $amount]) {
			$e = $expenses->create(self::USER, $this->companyId, [
				'supplierName' => 'Möbel GmbH', 'receiptDate' => '2026-08-20', 'paidOn' => '2026-08-20', 'amountsAreGross' => true,
				'lines' => [['category' => 'low_value_assets', 'description' => $text, 'amount' => $amount, 'vatRate' => '19']],
			]);
			$expenses->book(self::USER, $this->companyId, $e->getId());
		}
		$lines = array_column($this->assets->candidates(self::USER, $this->companyId), 'expenseLineId', 'description');
		$input = ['acquiredOn' => '2026-08-20', 'category' => 'low_value_assets', 'method' => 'immediate'];
		// 798.32 net with accessories
		$table = $this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Tisch', 'cost' => '950', 'expenseLineId' => $lines['Tisch']]);
		self::assertSame(95000, $table['schedule'][0]['amount']);
		// One of the two chairs is 900 net
		$this->expectException(ValidationException::class);
		$this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Stuhl', 'cost' => '1071', 'expenseLineId' => $lines['2 Stühle']]);
	}

	/** An asset written off at once can still be sold after the change to regular taxation */
	public function testLowValueAssetStaysEditableAfterTheSmallBusiness(): void {
		$this->smallGermanCompany();
		$input = ['name' => 'Monitor', 'acquiredOn' => '2026-08-20', 'category' => 'low_value_assets', 'method' => 'immediate', 'cost' => '940.10'];
		$id = $this->assets->create(self::USER, $this->companyId, $input)['id'];
		$companies = Server::get(CompanyService::class);
		$companies->update(self::USER, $this->companyId, ['smallBusiness' => false] + $companies->get(self::USER, $this->companyId)->jsonSerialize());
		$asset = $this->assets->update(self::USER, $this->companyId, $id, ['disposedOn' => '2026-12-01'] + $input);
		self::assertSame('2026-12-01', $asset['disposedOn']);
		$this->expectException(ValidationException::class);
		$this->assets->update(self::USER, $this->companyId, $id, ['cost' => '941'] + $input);
	}

	public function testByFieldMergesKennzahlen(): void {
		self::assertSame([
			['field' => '9130 Abschreibungen auf das Anlagevermögen', 'amount' => 150],
			['field' => 'AfA', 'amount' => 5],
		], AnnualReportService::byField([
			['field' => '9130 Abschreibungen auf das Anlagevermögen', 'amount' => 100],
			['field' => '9130 Abschreibungen auf das Anlagevermögen (GWG)', 'amount' => 50],
			['field' => 'AfA', 'amount' => 5],
		]));
	}
}

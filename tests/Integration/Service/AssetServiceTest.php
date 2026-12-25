<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\PastYearsException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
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
		self::assertSame(['cost' => 180000, 'opening' => 150000, 'additions' => 0, 'amount' => 60000, 'deductible' => 60000, 'disposals' => 0, 'closing' => 90000], $register['totals']);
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
		// Half a year, then the book value
		self::assertSame([250000, 175000, 3250000], [$register['assets'][0]['amount'], $register['assets'][0]['deductible'], $register['assets'][0]['disposals']]);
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

	/**
	 * Bought as a small business in 2025, VAT since 1 January 2026.
	 *
	 * @param array<string, int> $annual field => tax in the annual return
	 */
	#[DataProvider('inputTaxCorrections')]
	public function testInputTaxOfAssetsIsCorrectedAfterTheChangeToVat(string $country, string $rate, array $annual, array $december): void {
		$this->tearDown();
		$companies = Server::get(CompanyService::class);
		$this->companyId = $companies->create(self::USER, [
			'name' => 'Klein', 'countryCode' => $country, 'taxNumber' => $country === 'DE' ? '12/345/67890' : '12 345/6789', 'smallBusiness' => true,
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Elektro GmbH', 'receiptDate' => '2025-01-10', 'paidOn' => '2025-01-10', 'amountsAreGross' => false,
			'lines' => [['category' => 'depreciation', 'description' => 'Maschine', 'amount' => '10000', 'vatRate' => $rate]],
		]);
		$expenses->book(self::USER, $this->companyId, $e->getId());
		$c = $this->assets->candidates(self::USER, $this->companyId)[0];
		$input = ['acquiredOn' => '2025-01-10', 'usefulLifeYears' => 8, 'method' => 'linear'];
		$this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Maschine', 'cost' => (string)($c['cost'] / 100), 'expenseLineId' => $c['expenseLineId']]);
		// Entered by hand, with and without the VAT
		$byHand = $this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Regal', 'cost' => '12000', 'inputTax' => '2000', 'privatePercent' => '25']);
		self::assertSame(200000, $byHand['inputTax']);
		$this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Tisch', 'cost' => '12000']);

		$returns = Server::get(VatReturnService::class);
		self::assertSame([], $returns->report(self::USER, $this->companyId, 2026, 'year')['inputTaxCorrections']['assets']);
		$companies->update(self::USER, $this->companyId, ['smallBusiness' => false, 'smallBusinessSince' => '2026-01-01'] + $companies->get(self::USER, $this->companyId)->jsonSerialize());

		$tax = static fn (array $r): array => array_filter(array_column($r['fields'], 'tax', 'key'));
		$r = $returns->report(self::USER, $this->companyId, 2026, 'year');
		self::assertSame($annual, $tax($r));
		self::assertSame(-$r['payable'], $r['inputTaxCorrections']['amount']);
		self::assertSame('vat', $r['inputTaxCorrections']['stock']);
		self::assertSame(['Maschine' => 'change', 'Regal' => 'change', 'Tisch' => 'unknown_tax'], array_column($r['inputTaxCorrections']['assets'], 'reason', 'asset'));
		self::assertSame($december, $tax($returns->report(self::USER, $this->companyId, 2026, '12')));
		$january = $returns->report(self::USER, $this->companyId, 2026, '01');
		self::assertSame([[], [], 'vat'], [$tax($january), $january['inputTaxCorrections']['assets'], $january['inputTaxCorrections']['stock']]);
		self::assertSame([], $returns->report(self::USER, $this->companyId, 2025, 'year')['inputTaxCorrections']['assets']);
	}

	/** Sold in the second year: the rest of the period at once. Buildings are only named. */
	#[DataProvider('soldAssets')]
	public function testInputTaxOfASoldAssetAndOfABuilding(string $country, string $field, int $rest): void {
		$this->tearDown();
		$companies = Server::get(CompanyService::class);
		$this->companyId = $companies->create(self::USER, [
			'name' => 'Klein', 'countryCode' => $country, 'taxNumber' => $country === 'DE' ? '12/345/67890' : '12 345/6789', 'smallBusiness' => true,
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$input = ['acquiredOn' => '2025-01-10', 'method' => 'linear'];
		$this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Maschine', 'cost' => '12000', 'inputTax' => '2000', 'usefulLifeYears' => 8, 'disposedOn' => '2026-05-20', 'disposalKind' => 'sold', 'proceeds' => '6000', 'proceedsOn' => '2026-05-20']);
		$this->assets->create(self::USER, $this->companyId, $input + ['name' => 'Halle', 'cost' => '120000', 'inputTax' => '20000', 'usefulLifeYears' => 40]);
		$companies->update(self::USER, $this->companyId, ['smallBusiness' => false, 'smallBusinessSince' => '2026-01-01'] + $companies->get(self::USER, $this->companyId)->jsonSerialize());

		$returns = Server::get(VatReturnService::class);
		$of = function (string $period) use ($returns, $field): array {
			$r = $returns->report(self::USER, $this->companyId, 2026, $period);
			return [array_column($r['fields'], 'tax', 'key')[$field] ?? 0, array_column($r['inputTaxCorrections']['assets'], 'amount', 'asset')];
		};
		self::assertSame([$rest, ['Maschine' => $rest]], $of('05'));
		self::assertSame([0, []], $of('04'));
		self::assertSame($rest, $of('year')[0]);
		self::assertSame(['Maschine' => $rest, 'Halle' => null], $of('year')[1]);
	}

	public static function soldAssets(): iterable {
		yield 'AT' => ['AT', '063', 160000];
		yield 'DE' => ['DE', '64', 160000];
	}

	public static function inputTaxCorrections(): iterable {
		yield 'AT' => ['AT', '20', ['063' => 70000, '095' => -70000], ['063' => 70000, '095' => -70000]];
		yield 'DE, only in the annual return' => ['DE', '19', ['64' => 68000, '83' => -68000], []];
	}

	/** Rows of a refused input: field => message */
	private function refused(array $input): array {
		try {
			$this->assets->create(self::USER, $this->companyId, $input);
			self::fail('Accepted');
		} catch (ValidationException $e) {
			return $e->errors;
		}
	}

	public function testReceiptOutsideTheRegisterAndDraftsAreReported(): void {
		$this->bookLaptop();
		$expenses = Server::get(ExpenseService::class);
		// Low-value: may be written off at once, so nothing is missing
		$low = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Elektro GmbH', 'receiptDate' => '2026-08-21', 'paidOn' => '2026-08-21', 'amountsAreGross' => true,
			'lines' => [['category' => 'low_value_assets', 'description' => 'Monitor', 'amount' => '480', 'vatRate' => '20']],
		]);
		$expenses->book(self::USER, $this->companyId, $low->getId());
		$expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Post', 'receiptDate' => '2026-08-31', 'paidOn' => '2027-01-02', 'amountsAreGross' => true,
			'lines' => [['category' => 'office', 'description' => 'Porto', 'amount' => '12', 'vatRate' => '0']],
		]);
		$cashBasis = Server::get(CashBasisService::class);
		$report = $cashBasis->year(self::USER, $this->companyId, 2026);
		self::assertSame(['Laptop'], array_column($report['unregisteredAssets'], 'description'));
		self::assertSame(['count' => 0, 'gross' => 0], $report['drafts']);
		$next = $cashBasis->year(self::USER, $this->companyId, 2027);
		self::assertSame([], $next['unregisteredAssets']);
		self::assertSame(['count' => 1, 'gross' => 1200], $next['drafts']);
		// Input tax goes by the receipt date
		$vat = Server::get(VatReturnService::class);
		self::assertSame(1, $vat->report(self::USER, $this->companyId, 2026, '08')['drafts']['count']);
		self::assertSame(0, $vat->report(self::USER, $this->companyId, 2027, '01')['drafts']['count']);
		$reports = Server::get(AnnualReportService::class);
		self::assertStringContainsString('Laptop', $reports->viewModel(self::USER, $this->companyId, 2026)['warnings'][0]);
		self::assertStringStartsWith('1 Ausgabe dieses Jahres', $reports->viewModel(self::USER, $this->companyId, 2027)['warnings'][0]);

		$candidate = $this->assets->candidates(self::USER, $this->companyId);
		$laptop = array_column($candidate, null, 'description')['Laptop'];
		$this->assets->create(self::USER, $this->companyId, ['name' => 'Laptop', 'acquiredOn' => '2026-08-20', 'cost' => '1800', 'usefulLifeYears' => 3, 'expenseLineId' => $laptop['expenseLineId']]);
		self::assertSame([], $cashBasis->year(self::USER, $this->companyId, 2026)['unregisteredAssets']);
	}

	public function testAustrianCarLimits(): void {
		$car = ['name' => 'Kombi', 'acquiredOn' => '2026-03-01', 'cost' => '60000', 'usefulLifeYears' => 8, 'assetType' => 'car'];
		self::assertSame(['usefulLifeYears'], array_keys($this->refused(['usefulLifeYears' => 3] + $car)));
		self::assertSame(['method'], array_keys($this->refused(['method' => 'declining', 'decliningRate' => '30'] + $car)));
		self::assertSame(['firstRegisteredOn'], array_keys($this->refused(['used' => true] + $car)));
		self::assertSame(['firstRegisteredOn' => 'The year must be between 1900 and 2100'], $this->refused(['used' => true, 'firstRegisteredOn' => '0023-08-01'] + $car));
		self::assertSame(['proceedsOn' => 'The year must be between 1900 and 2100'], $this->refused(['disposedOn' => '2026-06-01', 'disposalKind' => 'sold', 'proceeds' => '100', 'proceedsOn' => '0026-06-01'] + $car));
		// Not older than five years: the original price decides
		$used = ['used' => true, 'firstRegisteredOn' => '2023-08-01', 'cost' => '32000', 'usefulLifeYears' => 5] + $car;
		self::assertSame(['newPrice'], array_keys($this->refused($used)));
		self::assertSame(3200000, $this->assets->create(self::USER, $this->companyId, ['newPrice' => '40000'] + $used)['recognizedCost']);
		self::assertSame(2560000, $this->assets->create(self::USER, $this->companyId, ['newPrice' => '50000'] + $used)['recognizedCost']);

		$new = $this->assets->create(self::USER, $this->companyId, $car);
		// 60,000 / 8 in the register, 40,000 / 8 for tax
		$row = array_column($this->assets->register(self::USER, $this->companyId, 2026)['assets'], null, 'id')[$new['id']];
		self::assertSame([750000, 500000], [$row['amount'], $row['deductible']]);
		// Electric: the VAT is deducted, so the limit is net; new ones may be written off by declining balance
		$electric = ['assetType' => 'car_zero', 'method' => 'declining', 'decliningRate' => '30'] + $car;
		self::assertSame(3333333, $this->assets->create(self::USER, $this->companyId, $electric)['recognizedCost']);
		self::assertSame(['method'], array_keys($this->refused(['used' => true, 'firstRegisteredOn' => '2020-01-01'] + $electric)));
		self::assertSame(['method'], array_keys($this->refused(['name' => 'Fräse', 'assetType' => 'other', 'used' => true] + $electric)));
	}

	/** Cash income without VAT */
	private function income(string $amount, string $date): void {
		$book = Server::get(CashBookService::class);
		$book->start(self::USER, $this->companyId, ['startDate' => $date, 'openingBalance' => '0']);
		$book->add(self::USER, $this->companyId, ['type' => 'income', 'amount' => $amount, 'vatRate' => '0', 'date' => $date, 'text' => 'Verkauf']);
	}

	/** @return array<string, int> amounts of the year by form field, from the single entries */
	private function fields(int $year): array {
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year);
		$out = [];
		foreach ($report['entries'] as $e) {
			$key = substr($e['field'], 0, 4);
			$out[$key] = ($out[$key] ?? 0) + $e['amount'];
		}
		ksort($out);
		return $out;
	}

	public function testDisposalsAndDecliningBalanceGoIntoTheirFormFields(): void {
		$base = ['acquiredOn' => '2025-02-01', 'usefulLifeYears' => 5];
		$this->assets->create(self::USER, $this->companyId, $base + ['name' => 'Fräse', 'cost' => '10000', 'method' => 'declining', 'decliningRate' => '30']);
		$sold = ['name' => 'Säge', 'cost' => '5000', 'disposedOn' => '2026-03-01', 'disposalKind' => 'sold', 'privatePercent' => '20'] + $base;
		$id = $this->assets->create(self::USER, $this->companyId, $sold)['id'];
		$this->assets->create(self::USER, $this->companyId, $base + ['name' => 'Rad', 'cost' => '1500', 'disposedOn' => '2026-03-01', 'disposalKind' => 'destroyed']);
		$cashBasis = Server::get(CashBasisService::class);
		self::assertSame([['reason' => 'proceeds', 'asset' => 'Säge']], $cashBasis->year(self::USER, $this->companyId, 2026)['assetWarnings']);

		// Sold for more than the income of the year: the sale itself is missing
		$sold['proceeds'] = '3500';
		$this->assets->update(self::USER, $this->companyId, $id, $sold);
		self::assertSame([['reason' => 'income', 'asset' => 'Säge']], $cashBasis->year(self::USER, $this->companyId, 2026)['assetWarnings']);

		$this->income('4000', '2026-03-01');
		$report = $cashBasis->year(self::USER, $this->companyId, 2026);
		self::assertSame([], $report['assetWarnings']);
		self::assertSame([
			9040 => 50000,
			9060 => 350000,
			// Säge: half a year, 80 % business; Rad: half a year and the rest, it was destroyed
			9130 => 40000 + 15000 + 105000,
			9134 => 210000,
			// The book value counts in full
			9210 => 350000,
		], $this->fields(2026));
		self::assertSame(400000 - 160000 - 210000 - 350000, $report['profit']);

		$form = array_column(Server::get(AnnualReportService::class)->viewModel(self::USER, $this->companyId, 2026)['form'], 'amount', 'field');
		self::assertSame('500,00 €', $form['9040 Erlöse (Waren- und Leistungserlöse)']);
		self::assertSame('3.500,00 €', $form['9060 Anlagenerträge, Entnahmewerte von Anlagevermögen']);

		// Paid only in the next year: the proceeds count there
		$this->assets->update(self::USER, $this->companyId, $id, ['proceedsOn' => '2027-01-10'] + $sold);
		self::assertSame(400000, $this->fields(2026)[9040]);
	}

	public function testAssetTakenForPrivateUseAddsItsValue(): void {
		$this->assets->create(self::USER, $this->companyId, [
			'name' => 'Kombi', 'assetType' => 'car', 'acquiredOn' => '2026-02-01', 'cost' => '80000', 'usefulLifeYears' => 8,
			'disposedOn' => '2027-02-01', 'disposalKind' => 'withdrawn', 'proceeds' => '60000',
		]);
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2027);
		// Half of the cost counted, so half of the value does
		self::assertSame([3000000, 3000000], [$report['income']['assets'], $report['income']['net']]);
		self::assertSame(3000000 - 250000 - 3250000, $report['profit']);
	}

	public function testAdditionsAndDisposalsOfTheYear(): void {
		$this->assets->create(self::USER, $this->companyId, ['name' => 'Server', 'acquiredOn' => '2026-02-01', 'cost' => '3000', 'usefulLifeYears' => 3, 'disposedOn' => '2027-11-01', 'disposalKind' => 'scrapped']);
		$row = static fn (array $register): array => array_intersect_key($register['totals'], array_flip(['opening', 'additions', 'amount', 'disposals', 'closing']));
		self::assertSame(['opening' => 0, 'additions' => 300000, 'amount' => 100000, 'disposals' => 0, 'closing' => 200000], $row($this->assets->register(self::USER, $this->companyId, 2026)));
		self::assertSame(['opening' => 200000, 'additions' => 0, 'amount' => 100000, 'disposals' => 100000, 'closing' => 0], $row($this->assets->register(self::USER, $this->companyId, 2027)));
	}

	public function testInvestmentAllowanceAndBasicAllowance(): void {
		$this->income('50000', '2026-02-01');
		$machine = ['name' => 'Maschine', 'acquiredOn' => '2026-03-01', 'cost' => '10000', 'usefulLifeYears' => 5, 'method' => 'linear', 'privatePercent' => '10'];
		$asset = $this->assets->create(self::USER, $this->companyId, $machine);
		$cash = Server::get(CashBasisService::class);

		// Not decided yet: only a hint with the possible amount, 20 % of the business share
		$open = $cash->year(self::USER, $this->companyId, 2026)['allowances'];
		self::assertSame([['name' => 'Maschine', 'percent' => 20, 'amount' => 180000]], $open['open']);
		self::assertSame([], $open['claimed']);

		$this->assets->update(self::USER, $this->companyId, $asset['id'], $machine + ['allowance' => 'standard']);
		$report = $cash->year(self::USER, $this->companyId, 2026);
		// The depreciation stays, the allowance comes on top
		self::assertSame(180000, array_column($report['expenses'], null, 'category')['depreciation']['amount']);
		$a = $report['allowances'];
		self::assertSame([], $a['open']);
		self::assertSame(180000, $a['claimed'][0]['amount']);
		self::assertStringStartsWith('9344', $a['claimed'][0]['field']);
		self::assertSame(495000, $a['basic']);
		self::assertSame($report['profit'] - 180000 - 495000, $a['profit']);

		// Sold within four years: added back, but not after an accident
		$sold = $machine + ['allowance' => 'standard', 'disposedOn' => '2028-05-01', 'proceeds' => '1000'];
		$this->assets->update(self::USER, $this->companyId, $asset['id'], $sold + ['disposalKind' => 'sold']);
		self::assertSame([['name' => 'Maschine', 'amount' => 180000]], $cash->year(self::USER, $this->companyId, 2028)['allowances']['addedBack']);
		$this->assets->update(self::USER, $this->companyId, $asset['id'], ['proceeds' => ''] + $sold + ['disposalKind' => 'destroyed']);
		self::assertSame([], $cash->year(self::USER, $this->companyId, 2028)['allowances']['addedBack']);

		$reports = Server::get(AnnualReportService::class);
		self::assertCount(2, $reports->viewModel(self::USER, $this->companyId, 2026)['allowances']['rows']);
		self::assertStringStartsWith('%PDF-', $reports->pdf(self::USER, $this->companyId, 2026)['content']);
	}

	/** 20 % private in the first year, 35 % from the second on: the first year stays as it was */
	public function testPrivateShareByYear(): void {
		$car = ['name' => 'E-Auto', 'acquiredOn' => '2026-03-01', 'cost' => '30000', 'usefulLifeYears' => 8, 'method' => 'linear', 'privatePercent' => '20', 'assetType' => 'car_zero', 'allowance' => 'eco'];
		$id = $this->assets->create(self::USER, $this->companyId, $car)['id'];
		$cash = Server::get(CashBasisService::class);
		$first = $cash->year(self::USER, $this->companyId, 2026);
		$afa = fn (int $year): int => array_column($cash->year(self::USER, $this->companyId, $year)['expenses'], null, 'category')['depreciation']['amount'];
		$planned = $this->assets->register(self::USER, $this->companyId, 2026)['totals']['amount'];
		self::assertSame((int)round($planned * 0.8), $afa(2027));

		$asset = $this->assets->update(self::USER, $this->companyId, $id, $car + ['privateByYear' => [['year' => '2027', 'percent' => '35']]]);
		self::assertSame([['year' => 2027, 'percent' => '35']], $asset['privateByYear']);
		$same = $cash->year(self::USER, $this->companyId, 2026);
		self::assertSame($first['profit'], $same['profit']);
		self::assertSame($first['allowances'], $same['allowances']);
		self::assertSame((int)round($planned * 0.65), $afa(2027));
		// Goes on in the years after
		self::assertSame((int)round($planned * 0.65), $afa(2028));
		self::assertSame('35', $this->assets->register(self::USER, $this->companyId, 2028)['assets'][0]['privateShare']);

		// Input without the list leaves it alone
		$this->assets->update(self::USER, $this->companyId, $id, $car);
		self::assertSame((int)round($planned * 0.65), $afa(2027));
		$this->assets->update(self::USER, $this->companyId, $id, $car + ['privateByYear' => []]);
		self::assertSame((int)round($planned * 0.8), $afa(2027));
	}

	public function testPrivateShareByYearIsChecked(): void {
		$base = ['name' => 'Laptop', 'acquiredOn' => '2026-03-01', 'cost' => '1800', 'usefulLifeYears' => 3, 'method' => 'linear'];
		self::assertArrayHasKey('privateByYear', $this->refused($base + ['privateByYear' => [['year' => 2026, 'percent' => '10']]]));
		self::assertArrayHasKey('privateByYear.0.percent', $this->refused($base + ['privateByYear' => [['year' => 2027, 'percent' => '101']]]));
		self::assertArrayHasKey('privateByYear.1.year', $this->refused($base + ['privateByYear' => [['year' => 2027, 'percent' => '10'], ['year' => 2027, 'percent' => '20']]]));
	}

	public function testAssetThatBecomesPrivatePropertyInAustria(): void {
		$machine = ['name' => 'Maschine', 'acquiredOn' => '2026-03-01', 'cost' => '10000', 'usefulLifeYears' => 5, 'method' => 'linear', 'allowance' => 'standard', 'privateByYear' => [['year' => 2028, 'percent' => '60']]];
		$id = $this->assets->create(self::USER, $this->companyId, $machine)['id'];
		$cash = Server::get(CashBasisService::class);
		$warnings = fn (int $year): array => $cash->year(self::USER, $this->companyId, $year)['assetWarnings'];
		self::assertSame([], $warnings(2027));
		self::assertSame([['reason' => 'private_since', 'asset' => 'Maschine']], $warnings(2028));
		// Taken out as asked: no warning, and the allowance is added back
		$this->assets->update(self::USER, $this->companyId, $id, $machine + ['disposedOn' => '2028-01-01', 'disposalKind' => 'withdrawn', 'proceeds' => '5000']);
		self::assertSame([], $warnings(2028));
		self::assertSame(200000, $cash->year(self::USER, $this->companyId, 2028)['allowances']['addedBack'][0]['amount']);

		$this->assets->update(self::USER, $this->companyId, $id, ['allowance' => null, 'privatePercent' => '60', 'privateByYear' => [], 'disposedOn' => '2028-01-01', 'disposalKind' => 'scrapped'] + $machine);
		self::assertSame([['reason' => 'private_always', 'asset' => 'Maschine']], $warnings(2028));
	}

	public function testGermanyKeepsAnAssetWithMorePrivateUse(): void {
		$this->smallGermanCompany();
		$this->assets->create(self::USER, $this->companyId, ['name' => 'Kombi', 'acquiredOn' => '2026-01-01', 'cost' => '6000', 'usefulLifeYears' => 6, 'method' => 'linear', 'privateByYear' => [['year' => 2027, 'percent' => '60']]]);
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2027);
		self::assertSame([], $report['assetWarnings']);
		self::assertSame(40000, array_column($report['expenses'], null, 'category')['depreciation']['amount']);
	}

	public function testInvestmentAllowanceIsRefused(): void {
		$base = ['name' => 'Laptop', 'acquiredOn' => '2026-03-01', 'cost' => '1800', 'usefulLifeYears' => 3, 'method' => 'linear', 'allowance' => 'standard'];
		self::assertArrayHasKey('allowance', $this->refused($base));
		self::assertArrayHasKey('allowance', $this->refused(['usefulLifeYears' => 5, 'used' => true] + $base));
		self::assertArrayHasKey('allowance', $this->refused(['usefulLifeYears' => 5, 'privatePercent' => '60'] + $base));

		// Not decided: no hint for it either
		$this->assets->create(self::USER, $this->companyId, ['usefulLifeYears' => 5, 'privatePercent' => '60', 'allowance' => null] + $base);
		self::assertSame([], Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026)['allowances']['open']);
	}

	public function testInvestmentAllowanceIsCappedPerYear(): void {
		foreach (['A' => '800000', 'B' => '400000'] as $name => $cost) {
			$this->assets->create(self::USER, $this->companyId, ['name' => $name, 'acquiredOn' => '2026-03-01', 'cost' => $cost, 'usefulLifeYears' => 10, 'method' => 'linear', 'allowance' => 'eco']);
		}
		$a = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026)['allowances'];
		self::assertSame([17600000, 4400000], array_column($a['claimed'], 'amount'));
		self::assertTrue($a['capped']);
		self::assertSame(0, $a['basic']);
	}

	public function testGermanyHasNoAllowances(): void {
		$this->smallGermanCompany();
		self::assertNull(Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026)['allowances']);
	}

	public function testGermanElectricCar(): void {
		$car = ['name' => 'E-Auto', 'acquiredOn' => '2026-11-15', 'inServiceOn' => '2027-01-10', 'cost' => '40000', 'method' => 'electric'];
		self::assertArrayHasKey('method', $this->refused($car));
		$this->smallGermanCompany();
		self::assertArrayHasKey('method', $this->refused(['acquiredOn' => '2025-06-30'] + $car));
		$asset = $this->assets->create(self::USER, $this->companyId, $car);
		self::assertSame([2026 => 3000000, 2027 => 400000, 2028 => 200000, 2029 => 200000, 2030 => 120000, 2031 => 80000], array_column($asset['schedule'], 'amount', 'year'));
		self::assertSame(3000000, array_column(Server::get(CashBasisService::class)->year(self::USER, $this->companyId, 2026)['expenses'], null, 'category')['depreciation']['amount']);
		self::assertStringStartsWith('%PDF-', Server::get(AnnualReportService::class)->pdf(self::USER, $this->companyId, 2026)['content']);
	}

	public function testGermanyHasNoCarLimits(): void {
		$this->smallGermanCompany();
		$car = $this->assets->create(self::USER, $this->companyId, ['name' => 'Kombi', 'acquiredOn' => '2026-03-01', 'cost' => '60000', 'usefulLifeYears' => 6, 'assetType' => 'car', 'used' => true]);
		self::assertSame(['other', 6000000], [$car['assetType'], $car['recognizedCost']]);
	}

	public function testChangesOfPastYearsAreConfirmed(): void {
		$past = (int)date('Y') - 1;
		$input = ['name' => 'Server', 'acquiredOn' => $past . '-03-01', 'cost' => '3000', 'usefulLifeYears' => 3, 'method' => 'linear'];
		$id = $this->assets->create(self::USER, $this->companyId, $input)['id'];
		// The name and a disposal this year leave the past alone
		$this->assets->update(self::USER, $this->companyId, $id, ['name' => 'Server 1', 'disposedOn' => ($past + 1) . '-01-02'] + $input);
		try {
			$this->assets->update(self::USER, $this->companyId, $id, ['usefulLifeYears' => 6] + $input);
			self::fail('Past year changed without asking');
		} catch (PastYearsException $e) {
			self::assertSame([['year' => $past, 'before' => 100000, 'after' => 50000]], $e->years);
		}
		self::assertSame(3, $this->assets->get(self::USER, $this->companyId, $id)['usefulLifeYears']);
		$changed = $this->assets->update(self::USER, $this->companyId, $id, ['usefulLifeYears' => 6, 'confirmPastYears' => true] + $input);
		self::assertSame(6, $changed['usefulLifeYears']);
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

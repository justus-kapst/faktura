<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\VatPaymentService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VatPaymentServiceTest extends TestCase {
	private const USER = 'faktura-vatpayment-test';

	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
	}

	private function company(string $country, bool $small = false): void {
		$this->companyId = (int)Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT', 'countryCode' => $country, 'street' => 'Hauptstraße 1', 'postalCode' => $country === 'DE' ? '10115' : '1010', 'city' => 'Ort',
			'smallBusiness' => $small,
		])->getId();
	}

	private function service(): VatPaymentService {
		return Server::get(VatPaymentService::class);
	}

	/** @param array<string, mixed> $input */
	private function pay(array $input): int {
		return (int)$this->service()->create(self::USER, $this->companyId, $input + ['vatYear' => 2025, 'period' => '03', 'paidOn' => '2025-05-10', 'amount' => '100'])->getId();
	}

	/** @return array<string, mixed> */
	private function report(int $year): array {
		return Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year);
	}

	#[DataProvider('germanCompanies')]
	public function testGermanyCountsPaymentsAndRefunds(bool $small): void {
		$this->company('DE', $small);
		$id = $this->pay(['amount' => '300.50']);
		$this->pay(['amount' => '50', 'refund' => true, 'period' => '04']);

		$report = $this->report(2025);
		self::assertSame(-25050, $report['profit']);
		self::assertSame([30050, 5000], [$report['vatPayments']['paid'], $report['vatPayments']['refunded']]);
		self::assertEquals(['income' => 5000, 'expense' => 30050], array_column($report['entries'], 'amount', 'kind'));

		$vm = Server::get(AnnualReportService::class)->viewModel(self::USER, $this->companyId, 2025);
		$fields = implode('|', array_column($vm['form'], 'field'));
		self::assertStringContainsString('(Kz 141)', $fields);
		self::assertStringContainsString('(Kz 186)', $fields);
		self::assertStringNotContainsString('keine erfasst', $vm['method']);

		$this->service()->update(self::USER, $this->companyId, $id, ['amount' => '200', 'vatYear' => 2025, 'period' => '03', 'paidOn' => '2025-05-10']);
		self::assertSame(-15000, $this->report(2025)['profit']);
		$this->service()->delete(self::USER, $this->companyId, $id);
		self::assertSame(5000, $this->report(2025)['profit']);
	}

	/** @return iterable<string, array{bool}> */
	public static function germanCompanies(): iterable {
		yield 'with VAT' => [false];
		yield 'small business (owes VAT as recipient, § 13b UStG)' => [true];
	}

	public function testAustriaNetMethodLeavesTheProfitAlone(): void {
		$this->company('AT');
		$this->pay([]);
		$report = $this->report(2025);
		self::assertSame(0, $report['profit']);
		self::assertSame([], $report['entries']);
		self::assertCount(1, $this->service()->list(self::USER, $this->companyId, 2025));
	}

	public function testAustrianSmallBusinessCountsTheBalance(): void {
		$this->company('AT', true);
		$this->pay(['amount' => '300']);
		$this->pay(['amount' => '50', 'refund' => true, 'period' => '04']);
		// No ten-day rule: due and paid in January counts in the new year
		$this->pay(['amount' => '70', 'vatYear' => 2024, 'period' => '12', 'paidOn' => '2025-01-09', 'countYear' => 2024]);
		$report = $this->report(2025);
		self::assertSame([-32000, 32000, 0], [$report['profit'], $report['vatPayments']['paid'], $report['vatPayments']['refunded']]);
		self::assertSame(32000, array_sum(array_column($report['entries'], 'amount')));
		self::assertSame(0, $this->report(2024)['profit']);
		$form = Server::get(AnnualReportService::class)->viewModel(self::USER, $this->companyId, 2025)['form'];
		self::assertContains('9230 Übrige Betriebsausgaben', array_column($form, 'field'));
	}

	public function testDecemberPaidInJanuaryCountsInTheYearTheUserChose(): void {
		$this->company('DE');
		$december = ['vatYear' => 2025, 'period' => '12', 'paidOn' => '2026-01-09'];
		try {
			$this->pay($december);
			self::fail('The year has to be chosen');
		} catch (ValidationException $e) {
			self::assertSame(['countYear'], array_keys($e->errors));
		}
		$this->pay($december + ['countYear' => 2025]);
		self::assertSame([-10000, 0], [$this->report(2025)['profit'], $this->report(2026)['profit']]);
		// Only the last returns of a year can be meant: the rest counts when it is paid
		$this->pay(['vatYear' => 2025, 'period' => '10', 'paidOn' => '2026-01-09', 'countYear' => 2025]);
		self::assertSame([-10000, -10000], [$this->report(2025)['profit'], $this->report(2026)['profit']]);
		self::assertCount(2, $this->service()->list(self::USER, $this->companyId, 2025));
	}

	public function testRefusesInvalidInput(): void {
		$this->company('DE');
		foreach ([['amount' => '0'], ['amount' => '-5'], ['period' => '13'], ['paidOn' => '2025-02-30'], ['paidOn' => '0025-05-10'], ['paidOn' => '2099-01-01'], ['vatYear' => '']] as $wrong) {
			try {
				$this->pay($wrong);
				self::fail(json_encode($wrong) ?: '');
			} catch (ValidationException $e) {
				self::assertSame(array_keys($wrong), array_keys($e->errors));
			}
		}
	}
}

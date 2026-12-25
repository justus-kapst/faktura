<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Service\PaidTaxes;
use OCA\Faktura\Service\TaxHistory;
use PHPUnit\Framework\TestCase;

final class TaxHistoryTest extends TestCase {
	private static function set(Company $c, bool $value, ?string $since): void {
		$before = (bool)$c->getVatCashBasis();
		$c->setVatCashBasis($value);
		TaxHistory::change($c, TaxHistory::CASH_BASIS, $before, $since);
	}

	/** @return list<bool> VAT on payments in the middle of 2025 to 2028 */
	private static function years(Company $c): array {
		return array_map(static fn (int $y): bool => TaxHistory::cashBasisOn($c, $y . '-06-01'), [2025, 2026, 2027, 2028]);
	}

	public function testWithoutADayTheSettingCountsForAllYears(): void {
		$c = new Company();
		self::set($c, true, null);
		self::assertSame([true, true, true, true], self::years($c));
		self::assertNull($c->getTaxChanges());
	}

	public function testChangesThereAndBack(): void {
		$c = new Company();
		self::set($c, true, '2026-01-01');
		self::assertSame([false, true, true, true], self::years($c));
		self::set($c, false, '2028-01-01');
		self::assertSame([false, true, true, false], self::years($c));
		self::assertFalse(TaxHistory::cashBasisOn($c, '2025-12-31'));
		self::assertTrue(TaxHistory::cashBasisOn($c, '2026-01-01'));
		self::assertSame('2028-01-01', TaxHistory::since($c, TaxHistory::CASH_BASIS));

		self::set($c, false, '2027-01-01');
		self::assertSame([false, true, false, false], self::years($c), 'only the day was corrected');
		self::set($c, true, '2027-01-01');
		self::assertSame([false, true, true, true], self::years($c), 'turned back from the same day: as if nothing had changed');
		self::assertSame(['2026-01-01'], TaxHistory::cashBasisChanges($c));
		self::set($c, true, null);
		self::assertSame([true, true, true, true], self::years($c));
	}

	public function testADayCanBeAddedLater(): void {
		$c = new Company();
		self::set($c, true, null);
		self::set($c, true, '2027-01-01');
		self::assertSame([false, false, true, true], self::years($c));
	}

	public function testSmallBusinessForAWholeYear(): void {
		$c = new Company();
		$c->setSmallBusiness(false);
		$c->setTaxChanges('{"smallBusiness":["2026-08-15"]}');
		self::assertTrue(TaxHistory::smallBusinessOn($c, '2026-08-14'));
		self::assertFalse(TaxHistory::smallBusinessOn($c, '2026-08-15'));
		self::assertSame([true, false, false], array_map(static fn (int $y): bool => TaxHistory::smallBusinessAllYear($c, $y), [2025, 2026, 2027]));
	}

	public function testOpenAmountAtTheChange(): void {
		$taxes = static fn (int $base): array => [['category' => 'S', 'rate_e6' => 20_000_000, 'base' => $base, 'tax' => intdiv($base, 5)]];
		$invoice = ['id' => 1, 'number' => 'D1', 'date' => '2026-10-01', 'gross' => 120000, 'buyer_country' => 'AT', 'taxes' => $taxes(100000)];
		$credits = [
			['id' => 2, 'number' => 'D2', 'date' => '2026-11-01', 'gross' => 24000, 'buyer_country' => 'AT', 'taxes' => $taxes(20000)],
			['id' => 3, 'number' => 'D3', 'date' => '2027-02-01', 'gross' => 12000, 'buyer_country' => 'AT', 'taxes' => $taxes(10000)],
		];
		$pay = static fn (int $id, int $amount, string $date): array => ['id' => $id, 'document_id' => 1, 'amount' => $amount, 'date' => $date];
		$open = static fn (array $payments): array => array_map(static fn (array $r): array => [$r['base'], $r['tax'], $r['date']], PaidTaxes::openRows($invoice, $credits, $payments, '2027-01-01'));
		self::assertSame([[50000, 10000, '2027-01-01']], $open([$pay(1, 36000, '2026-12-01')]), '1,000 less 200 credited and 300 paid');
		self::assertSame([], $open([$pay(1, 96000, '2026-12-01')]));
		self::assertSame([[-10000, -2000, '2027-01-01']], $open([$pay(1, 108000, '2026-12-01')]), 'to be paid back for the credit note: the refund will not count any more');
	}
}

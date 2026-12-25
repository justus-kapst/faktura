<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Country;

use OCA\Faktura\Asset\AssetInputTax;
use OCA\Faktura\Asset\InputTaxCorrection;
use OCA\Faktura\Country\At\AtInputTaxCorrection;
use OCA\Faktura\Country\De\DeInputTaxCorrection;
use PHPUnit\Framework\TestCase;

final class InputTaxCorrectionTest extends TestCase {
	/**
	 * @param list<string> $changes
	 * @param bool $small whether the company was a small business before the first change
	 * @return array<int, list<array{string, ?int, string, bool}>> by year, without the years that have nothing
	 */
	private static function all(InputTaxCorrection $rules, AssetInputTax $asset, array $changes, bool $small, int $from = 2026, int $to = 2037): array {
		$vat = static fn (string $day): bool => (count(array_filter($changes, static fn (string $c): bool => $c <= $day)) % 2 === 1) === $small;
		$out = [];
		for ($year = $from; $year <= $to; $year++) {
			$items = array_map(static fn (array $i): array => [$i['day'], $i['amount'], $i['reason'], $i['annualOnly']], $rules->inYear($asset, $vat, $changes, $year));
			if ($items !== []) {
				$out[$year] = $items;
			}
		}
		return $out;
	}

	/** @param array<int, list<array{string, ?int, string, bool}>> $all */
	private static function amounts(array $all): array {
		return array_map(static fn (array $items): array => array_column($items, 1), $all);
	}

	public function testAustriaSpreadsOverTheFourYearsAfterTheFirst(): void {
		$at = new AtInputTaxCorrection();
		// UStR 2000 Rz 2084 example 4: computer with EUR 600, small business until the end of the year
		$computer = new AssetInputTax(60000, false, '2026-05-10', '2026-05-10', 3);
		$all = self::all($at, $computer, ['2027-01-01'], true);
		self::assertSame([2027 => [12000], 2028 => [12000], 2029 => [12000], 2030 => [12000]], self::amounts($all));
		self::assertSame(['2027-12-31', 12000, 'change', false], $all[2027][0]);
		// The other way round, and back again after two years
		$deducted = new AssetInputTax(60000, true, '2026-05-10', '2026-05-10', 3);
		self::assertSame([2027 => [-12000], 2028 => [-12000]], self::amounts(self::all($at, $deducted, ['2027-01-01', '2029-01-01'], false)));
		// Starts in the third year
		self::assertSame([2029 => [12000], 2030 => [12000]], self::amounts(self::all($at, $computer, ['2029-01-01'], true)));
	}

	public function testAustriaMinimumPerYear(): void {
		$at = new AtInputTaxCorrection();
		// Rz 2121 example 1: not more than EUR 60 per year
		self::assertSame([], self::all($at, new AssetInputTax(30000, true, '2026-05-10', '2026-05-10', 3), ['2027-01-01'], false));
		self::assertCount(4, self::all($at, new AssetInputTax(30005, true, '2026-05-10', '2026-05-10', 3), ['2027-01-01'], false));
	}

	public function testAustriaSale(): void {
		$at = new AtInputTaxCorrection();
		// Rz 2085: the rest of the period at once, that of the year of the sale included
		$sold = new AssetInputTax(1000000, true, '2026-01-10', '2026-01-10', 5, '2028-05-20', 'sold');
		self::assertSame([2027 => [['2027-12-31', -200000, 'change', false]], 2028 => [['2028-05-20', -600000, 'supply', false]]], self::all($at, $sold, ['2027-01-01'], false));
		// Rz 2075: sold without VAT in the year of the purchase, all of it. Only with a change before
		$same = new AssetInputTax(1000000, true, '2026-01-10', '2026-01-10', 5, '2026-12-01', 'sold');
		self::assertSame([2026 => [['2026-12-01', -1000000, 'supply', false]]], self::all($at, $same, ['2026-07-01'], false));
		// Taxed as at first: nothing. Taken for private use without a deduction: open
		self::assertSame([2027 => [-200000]], self::amounts(self::all($at, $sold, ['2027-01-01', '2028-01-01'], false)));
		$private = new AssetInputTax(1000000, false, '2026-01-10', '2026-01-10', 5, '2027-05-20', 'withdrawn');
		self::assertSame([2027 => [['2027-05-20', null, 'withdrawn', false]]], self::all($at, $private, ['2027-01-01'], true));
	}

	public function testAustriaInFullBeforeTheFirstUse(): void {
		$at = new AtInputTaxCorrection();
		$asset = new AssetInputTax(20000, false, '2026-11-10', '2027-02-01', 5);
		self::assertSame([2027 => [['2027-01-01', 20000, 'unused', false]]], self::all($at, $asset, ['2027-01-01'], true));
		// Back later: a fifth per year of what was deducted by then, if above the minimum
		$asset = new AssetInputTax(100000, false, '2026-11-10', '2027-02-01', 5);
		self::assertSame([2027 => [100000], 2029 => [-20000], 2030 => [-20000], 2031 => [-20000]], self::amounts(self::all($at, $asset, ['2027-01-01', '2029-01-01'], true)));
	}

	public function testAustriaLeavesChangesWithinAYearOpen(): void {
		$at = new AtInputTaxCorrection();
		$asset = new AssetInputTax(600000, false, '2026-01-10', '2026-01-10', 5);
		$all = self::all($at, $asset, ['2026-07-15'], true);
		self::assertSame([2026, 2027, 2028, 2029, 2030], array_keys($all));
		self::assertSame(['2026-12-31', null, 'within_year', false], $all[2026][0]);
		self::assertSame(['2030-12-31', null, 'first_year', false], $all[2030][0]);
		// Later only that year is open
		self::assertSame([2027 => [null], 2028 => [120000], 2029 => [120000], 2030 => [120000]], self::amounts(self::all($at, $asset, ['2027-07-15'], true)));
		// Bought after the change: nothing to correct
		self::assertSame([], self::all($at, new AssetInputTax(600000, true, '2026-08-01', '2026-08-01', 5), ['2026-07-15'], true));
	}

	public function testGermanyByMonths(): void {
		$de = new DeInputTaxCorrection();
		// UStAE 15a.4 Abs. 1: EUR 5,000, from April: nine twelfths in the first year, three in the last
		$machine = new AssetInputTax(500000, false, '2026-03-20', '2026-03-20', 8);
		$all = self::all($de, $machine, ['2027-01-01'], true);
		self::assertSame([2027 => [100000], 2028 => [100000], 2029 => [100000], 2030 => [100000], 2031 => [25000]], self::amounts($all));
		self::assertSame(['2027-12-31', 100000, 'change', true], $all[2027][0]);
		// Change within a year; by days within the month
		self::assertSame(-50000, self::all($de, new AssetInputTax(500000, true, '2026-01-10', '2026-01-10', 8), ['2027-07-01'], false)[2027][0][1]);
		self::assertSame(54167, self::all($de, new AssetInputTax(500000, false, '2026-01-10', '2026-01-10', 8), ['2026-06-16'], true)[2026][0][1]);
		// A useful life of three years: the period is as long
		self::assertSame([2027 => [166667], 2028 => [166667]], self::amounts(self::all($de, new AssetInputTax(500000, false, '2026-01-10', '2026-01-10', 3), ['2027-01-01'], true)));
	}

	public function testGermanyLimits(): void {
		$de = new DeInputTaxCorrection();
		self::assertSame([], self::all($de, new AssetInputTax(100000, false, '2026-01-10', '2026-01-10', 5), ['2027-01-01'], true));
		self::assertCount(4, self::all($de, new AssetInputTax(100001, false, '2026-01-10', '2026-01-10', 5), ['2027-01-01'], true));
		// § 44 Abs. 2 UStDV: December only is less than ten percentage points, unless it is more than EUR 1,000
		self::assertSame([2028, 2029, 2030], array_keys(self::all($de, new AssetInputTax(500000, false, '2026-01-10', '2026-01-10', 5), ['2027-12-01'], true)));
		self::assertSame(150000, array_sum(array_column(self::all($de, new AssetInputTax(9000000, false, '2026-01-10', '2026-01-10', 5), ['2027-12-01'], true)[2027], 1)));
		// § 44 Abs. 3 UStDV: more than EUR 6,000 per year already in the advance returns
		$all = self::all($de, new AssetInputTax(3800000, false, '2026-01-10', '2026-01-10', 5), ['2027-01-01'], true);
		self::assertCount(12, $all[2027]);
		self::assertSame(['2027-01-01', 63333, 'change', false], $all[2027][0]);
		self::assertSame(760000, array_sum(array_column($all[2027], 1)));
	}

	public function testGermanyFirstUseAfterTheChange(): void {
		$de = new DeInputTaxCorrection();
		// UStAE 15a.9 Abs. 3: bought with VAT in 01, small business from 02, first use on 1 July 03
		$all = self::all($de, new AssetInputTax(1900000, true, '2026-03-01', '2028-07-01', 8), ['2027-01-01'], false);
		self::assertSame([2028 => -190000, 2029 => -380000, 2030 => -380000, 2031 => -380000, 2032 => -380000, 2033 => -190000], array_map(static fn (array $i): int => $i[0][1], $all));
	}

	public function testGermanyDisposal(): void {
		$de = new DeInputTaxCorrection();
		// UStAE 15a.11 Abs. 4: the year of the sale and the years after it together, in the advance return
		$sold = new AssetInputTax(500000, true, '2026-01-10', '2026-01-10', 5, '2028-05-20', 'sold');
		self::assertSame([2027 => [['2027-12-31', -100000, 'change', true]], 2028 => [['2028-05-20', -300000, 'supply', false]]], self::all($de, $sold, ['2027-01-01'], false));
		$scrapped = new AssetInputTax(500000, true, '2026-01-10', '2026-01-10', 5, '2028-05-20', 'scrapped');
		self::assertSame(['2028-05-20', null, 'gone', false], self::all($de, $scrapped, ['2027-01-01'], false)[2028][0]);
		self::assertSame([], self::all($de, $sold, [], false));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Asset;

use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\De\DeCountryModule;
use PHPUnit\Framework\TestCase;

final class DepreciationTest extends TestCase {
	/** @return array<int, int> year => amount */
	private static function amounts(array $schedule): array {
		return array_column($schedule, 'amount', 'year');
	}

	public function testAustriaLinearFirstHalf(): void {
		// Laptop 1,800, 3 years, in service in March: full year
		$s = Depreciation::schedule(180000, '2026-03-10', 3, Depreciation::LINEAR, (new AtCountryModule())->getDepreciationRules());
		self::assertSame([2026 => 60000, 2027 => 60000, 2028 => 60000], self::amounts($s));
		self::assertSame(0, end($s)['closing']);
	}

	public function testAustriaLinearSecondHalfTakesHalfAYearAtBothEnds(): void {
		$s = Depreciation::schedule(180000, '2026-07-01', 3, Depreciation::LINEAR, (new AtCountryModule())->getDepreciationRules());
		self::assertSame([2026 => 30000, 2027 => 60000, 2028 => 60000, 2029 => 30000], self::amounts($s));
	}

	public function testGermanyLinearByMonths(): void {
		// October: 3 of 12 months
		$s = Depreciation::schedule(120000, '2026-10-15', 3, Depreciation::LINEAR, (new DeCountryModule())->getDepreciationRules());
		self::assertSame([2026 => 10000, 2027 => 40000, 2028 => 40000, 2029 => 30000], self::amounts($s));
		self::assertSame(120000, array_sum(self::amounts($s)));
	}

	public function testImmediateWriteOff(): void {
		$s = Depreciation::schedule(79900, '2026-11-02', 3, Depreciation::IMMEDIATE, (new DeCountryModule())->getDepreciationRules());
		self::assertSame([2026 => 79900], self::amounts($s));
	}

	public function testDecliningSwitchesToLinear(): void {
		// 10,000, 5 years, 30 %, full first year (AT, January)
		$s = Depreciation::schedule(1000000, '2026-01-05', 5, Depreciation::DECLINING, (new AtCountryModule())->getDepreciationRules(), 30.0);
		$a = self::amounts($s);
		self::assertSame(300000, $a[2026]);
		self::assertSame(210000, $a[2027]);
		// 2028: declining 147,000 vs linear 490,000/3 = 163,333 -> switch
		self::assertSame(163333, $a[2028]);
		self::assertSame('switch', $s[2]['kind']);
		// Linear from then on, another field of the Austrian form
		self::assertSame([true, true, false, false, false], array_column($s, 'declining'));
		self::assertSame(1000000, array_sum($a));
		self::assertCount(5, $s);
	}

	public function testDisposalWritesOffTheRest(): void {
		$s = Depreciation::schedule(180000, '2026-03-10', 3, Depreciation::LINEAR, (new AtCountryModule())->getDepreciationRules(), 0.0, '2027-05-01');
		self::assertSame([2026 => 60000, 2027 => 120000], self::amounts($s));
		self::assertSame('disposal', $s[1]['kind']);
		self::assertSame(120000, Depreciation::bookValueAt(180000, $s, 2026));
		self::assertSame(0, Depreciation::bookValueAt(180000, $s, 2027));
		self::assertSame(180000, Depreciation::bookValueAt(180000, $s, 2025));
	}

	public function testYearOfTheDisposalKeepsItsDepreciation(): void {
		$at = (new AtCountryModule())->getDepreciationRules();
		$de = (new DeCountryModule())->getDepreciationRules();
		$last = static fn (string $from, string $to, $rules, string $method = Depreciation::LINEAR): array => Depreciation::in(
			Depreciation::schedule(120000, $from, 5, $method, $rules, 30.0, $to), (int)substr($to, 0, 4),
		);
		// AT: up to six months half a year, more a full one
		self::assertSame(['planned' => 12000, 'residual' => 84000, 'declining' => false], $last('2026-03-10', '2027-06-30', $at));
		self::assertSame(['planned' => 24000, 'residual' => 72000, 'declining' => false], $last('2026-03-10', '2027-07-01', $at));
		// Bought and sold in the same year: March to August are six months, one more makes the full year
		self::assertSame(['planned' => 12000, 'residual' => 108000, 'declining' => false], $last('2026-03-10', '2026-08-10', $at));
		self::assertSame(['planned' => 24000, 'residual' => 96000, 'declining' => false], $last('2026-03-10', '2026-09-10', $at));
		// DE: by months
		self::assertSame(['planned' => 10000, 'residual' => 90000, 'declining' => false], $last('2026-03-10', '2027-05-31', $de));
		// Declining: 30 % of 84,000 for half a year
		self::assertSame(['planned' => 12600, 'residual' => 71400, 'declining' => true], $last('2026-03-10', '2027-02-01', $at, Depreciation::DECLINING));
		// Nothing left when it was written off already
		self::assertSame(['planned' => 0, 'residual' => 0, 'declining' => false], $last('2020-03-10', '2027-05-31', $de));
	}

	public function testDecliningRateLimits(): void {
		$de = (new DeCountryModule())->getDepreciationRules();
		self::assertSame(30.0, $de->maxDecliningPercent('2026-02-01', 10));
		self::assertSame(20.0, $de->maxDecliningPercent('2026-02-01', 15)); // 3 × 6.67 %
		self::assertNull($de->maxDecliningPercent('2023-06-01', 10));
		self::assertNull($de->maxDecliningPercent('2028-01-01', 10));
		self::assertSame(30.0, (new AtCountryModule())->getDepreciationRules()->maxDecliningPercent('2026-02-01', 3));
		self::assertNull((new AtCountryModule())->getDepreciationRules()->maxDecliningPercent('2019-02-01', 5));
	}

	public function testElectricVehicle(): void {
		$de = (new \OCA\Faktura\Country\De\DeCountryModule())->getDepreciationRules();
		self::assertTrue($de->allowsElectric('2025-07-01'));
		self::assertFalse($de->allowsElectric('2028-01-01'));
		// The month of the purchase does not matter; the last year takes the rounding
		$rows = Depreciation::schedule(3333333, '2025-12-20', 6, Depreciation::ELECTRIC, $de);
		self::assertSame([2025 => 2500000, 2026 => 333333, 2027 => 166667, 2028 => 166667, 2029 => 100000, 2030 => 66666], array_column($rows, 'amount', 'year'));
		self::assertSame(0, end($rows)['closing']);
		// Sold in June: half of the 10 % of that year, the rest is book value
		$sold = Depreciation::schedule(4000000, '2025-12-20', 6, Depreciation::ELECTRIC, $de, 0.0, '2026-06-10');
		self::assertSame(['planned' => 200000, 'residual' => 800000, 'declining' => false], Depreciation::in($sold, 2026));
		// Bought and sold in the same year
		$short = Depreciation::schedule(4000000, '2026-07-01', 6, Depreciation::ELECTRIC, $de, 0.0, '2026-09-30');
		self::assertSame(['planned' => 1500000, 'residual' => 2500000, 'declining' => false], Depreciation::in($short, 2026));
	}
}

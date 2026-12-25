<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Asset;

use OCA\Faktura\Asset\CarRules;
use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\Asset\ProfitAllowances;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfitAllowancesTest extends TestCase {
	public function testRatesByAcquisitionDate(): void {
		self::assertNull(ProfitAllowances::rates('2022-12-31'));
		self::assertSame(10, ProfitAllowances::rates('2025-10-31')['standard'][0]);
		self::assertSame(20, ProfitAllowances::rates('2025-11-01')['standard'][0]);
		self::assertSame(22, ProfitAllowances::rates('2026-12-31')['eco'][0]);
		self::assertSame(15, ProfitAllowances::rates('2027-01-01')['eco'][0]);
	}

	public function testObstacles(): void {
		$check = static fn (string $date = '2026-03-01', int $life = 5, string $method = Depreciation::LINEAR, bool $used = false, string $type = CarRules::OTHER, int $private = 0): ?string => ProfitAllowances::obstacle($date, $life, $method, $used, $type, $private);
		self::assertNull($check());
		self::assertNull($check(type: CarRules::CAR_ZERO));
		self::assertNotNull($check(date: '2022-05-01'));
		self::assertNotNull($check(life: 3));
		self::assertNotNull($check(method: Depreciation::IMMEDIATE));
		self::assertNotNull($check(used: true));
		self::assertNotNull($check(type: CarRules::CAR));
		self::assertNull($check(private: 50_000_000), 'the user may count it as a business asset');
		self::assertNotNull($check(private: 50_000_001));
	}

	public function testFourYears(): void {
		self::assertTrue(ProfitAllowances::leftEarly('2026-03-10', '2030-03-09'));
		self::assertFalse(ProfitAllowances::leftEarly('2026-03-10', '2030-03-10'));
	}

	public function testBasicAllowance(): void {
		self::assertSame(300000, ProfitAllowances::basic(2_000_000, 2026));
		self::assertSame(495000, ProfitAllowances::basic(9_000_000, 2026));
		self::assertSame(450000, ProfitAllowances::basic(9_000_000, 2023));
		self::assertSame(0, ProfitAllowances::basic(-100, 2026));
	}

	#[DataProvider('owners')]
	public function testOwner(string $form, string $name, string $owner): void {
		self::assertSame($owner, ProfitAllowances::owner($form, $name));
	}

	public static function owners(): array {
		return [
			['', 'Anna Muster', 'person'],
			['Einzelunternehmen', 'Muster e.U.', 'person'],
			['', 'Agentur Muster', 'person'],
			['', 'Muster GmbH', 'corporation'],
			['Gesellschaft m.b.H.', 'Muster', 'corporation'],
			['FlexCo', 'Muster', 'corporation'],
			['', 'Muster GmbH & Co KG', 'partnership'],
			['OG', 'Muster', 'partnership'],
		];
	}
}

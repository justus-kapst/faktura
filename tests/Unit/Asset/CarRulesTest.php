<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Asset;

use OCA\Faktura\Asset\CarRules;
use OCA\Faktura\Country\At\AtCountryModule;
use PHPUnit\Framework\TestCase;

final class CarRulesTest extends TestCase {
	private function rules(): CarRules {
		return (new AtCountryModule())->getDepreciationRules()->cars;
	}

	public function testUsedCarsKeepTheRestOfEightYears(): void {
		self::assertSame(8, $this->rules()->minLifeYears('2026-04-10', null));
		// First registered in August 2023: 3 years are over
		self::assertSame(5, $this->rules()->minLifeYears('2026-04-10', '2023-08-15'));
		// January 2019: 7.5 years, the half year left is rounded up
		self::assertSame(1, $this->rules()->minLifeYears('2026-04-10', '2019-01-15'));
		self::assertSame(1, $this->rules()->minLifeYears('2026-04-10', '2001-01-15'));
	}

	public function testNewPriceIsNeededUpToFiveYears(): void {
		self::assertTrue(CarRules::needsNewPrice('2026-04-10', '2021-04-10'));
		self::assertFalse(CarRules::needsNewPrice('2026-04-11', '2021-04-10'));
	}

	public function testRecognizedCost(): void {
		self::assertSame(3000000, $this->rules()->recognizedCost(3000000, false, null));
		self::assertSame(4000000, $this->rules()->recognizedCost(6000000, false, null));
		self::assertSame(3333333, $this->rules()->recognizedCost(5000000, true, null));
		// 40,000 of 50,000 when new: 80 % of the price paid
		self::assertSame(2560000, $this->rules()->recognizedCost(3200000, false, 5000000));
	}
}

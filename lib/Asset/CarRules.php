<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Limits for passenger cars and station wagons (AT): a minimum useful life
 * (§ 8 Abs. 6 Z 1 EStG) and the part of the cost that is appropriate
 * (§ 20 Abs. 1 Z 2 lit. b EStG with the PKW-Angemessenheitsverordnung).
 * Not for driving schools and taxis: those are entered as another asset.
 */
final class CarRules {
	/** Kinds of assets */
	public const OTHER = 'other';
	/** Car with CO2 emissions, hybrids included */
	public const CAR = 'car';
	/** Car without CO2 emissions */
	public const CAR_ZERO = 'car_zero';
	public const TYPES = [self::OTHER, self::CAR, self::CAR_ZERO];

	/** Up to this age (years since the first registration) the original new price decides */
	public const NEW_PRICE_YEARS = 5;

	/**
	 * @param int $minLife years
	 * @param int $maxCost cents including VAT and registration tax
	 * @param int $maxCostNet the same limit when the VAT was deducted
	 */
	public function __construct(
		public readonly int $minLife,
		public readonly int $maxCost,
		public readonly int $maxCostNet,
		public readonly string $lifeLaw,
		public readonly string $costLaw,
	) {
	}

	/**
	 * Shortest useful life in whole years. For a used car the time with the
	 * previous owners counts, in steps of half a year like the depreciation;
	 * half a year left over is rounded up, the register knows whole years only.
	 */
	public function minLifeYears(string $acquiredOn, ?string $firstRegisteredOn): int {
		if ($firstRegisteredOn === null) {
			return $this->minLife;
		}
		$used = self::half($acquiredOn) - self::half($firstRegisteredOn) + 1;
		return max((int)ceil(($this->minLife * 2 - $used) / 2), 1);
	}

	/** Whether the new price is needed: the used car is not older than five years. */
	public static function needsNewPrice(string $acquiredOn, string $firstRegisteredOn): bool {
		return $acquiredOn <= ((int)substr($firstRegisteredOn, 0, 4) + self::NEW_PRICE_YEARS) . substr($firstRegisteredOn, 4);
	}

	/**
	 * The part of the cost that counts for tax.
	 *
	 * @param int $cost cents
	 * @param bool $net the cost is without VAT, because it was deducted
	 * @param ?int $newPrice original new price including VAT, for used cars up to five years old
	 */
	public function recognizedCost(int $cost, bool $net, ?int $newPrice): int {
		$recognized = min($cost, $net ? $this->maxCostNet : $this->maxCost);
		if ($newPrice !== null && $newPrice > $this->maxCost) {
			$share = BigDecimal::of($cost)->multipliedBy($this->maxCost)->dividedBy($newPrice, 0, RoundingMode::HALF_UP)->toInt();
			$recognized = min($recognized, $share);
		}
		return $recognized;
	}

	private static function half(string $date): int {
		return (int)substr($date, 0, 4) * 2 + ((int)substr($date, 5, 2) > 6 ? 1 : 0);
	}
}

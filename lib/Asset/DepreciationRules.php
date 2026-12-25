<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

/**
 * Depreciation rules of a country (CountryModule::getDepreciationRules()).
 */
final class DepreciationRules {
	/** AT: half a year's depreciation when put into service in the second half (§ 7 Abs. 2 EStG) */
	public const FIRST_YEAR_HALF = 'half_year';
	/** DE: by months, the month of acquisition counts (§ 7 Abs. 1 Satz 4 EStG) */
	public const FIRST_YEAR_MONTHS = 'months';

	/**
	 * @param int $lowValueLimit cents: assets up to this cost may be written off at once
	 * @param string $firstYear FIRST_YEAR_HALF or FIRST_YEAR_MONTHS
	 * @param list<array{from: string, to: ?string, maxPercent: int, maxFactor: ?float, law: string}> $declining
	 *                                                                                                           periods (by acquisition date) in which declining-balance depreciation is allowed
	 * @param string $lowValueLaw legal basis of the immediate write-off
	 * @param bool $lowValueNet the limit is meant without VAT, also when the VAT is part of the cost
	 * @param ?CarRules $cars limits for cars, null when the country has none
	 * @param bool $decliningNewOnly declining balance is not allowed for used assets
	 * @param ?array{from: string, to: string, law: string} $electric purchase dates for which Depreciation::ELECTRIC is allowed, null when the country has none
	 * @param ?int $privatePropertyFrom percent of private use from which an asset belongs to the private property, null when use alone does not decide
	 */
	public function __construct(
		public readonly int $lowValueLimit,
		public readonly string $firstYear,
		public readonly array $declining,
		public readonly string $lowValueLaw,
		public readonly string $linearLaw,
		public readonly bool $lowValueNet = false,
		public readonly ?CarRules $cars = null,
		public readonly bool $decliningNewOnly = false,
		public readonly ?array $electric = null,
		public readonly ?int $privatePropertyFrom = null,
	) {
	}

	public function allowsElectric(string $acquiredOn): bool {
		return $this->electric !== null && $acquiredOn >= $this->electric['from'] && $acquiredOn <= $this->electric['to'];
	}

	/**
	 * Highest declining-balance rate (percent) for an asset acquired on
	 * that date with that useful life, or null when not allowed.
	 */
	public function maxDecliningPercent(string $acquiredOn, int $usefulLifeYears): ?float {
		foreach ($this->declining as $period) {
			if ($acquiredOn >= $period['from'] && ($period['to'] === null || $acquiredOn <= $period['to'])) {
				$max = (float)$period['maxPercent'];
				if ($period['maxFactor'] !== null && $usefulLifeYears > 0) {
					$max = min($max, $period['maxFactor'] * 100 / $usefulLifeYears);
				}
				return round($max, 2);
			}
		}
		return null;
	}
}

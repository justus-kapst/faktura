<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country\De;

use Closure;
use OCA\Faktura\Asset\AssetInputTax;
use OCA\Faktura\Asset\Disposal;
use OCA\Faktura\Asset\InputTaxCorrection;

/**
 * § 15a Abs. 1, 5, 7, 8 and 9 UStG, §§ 44 and 45 UStDV, UStAE 15a.2 to 15a.11.
 *
 * Five years from the first use (land and buildings ten, a shorter useful life
 * counts), by months. A month in which the company changed counts by days.
 */
final class DeInputTaxCorrection implements InputTaxCorrection {
	/** § 44 Abs. 1 UStDV: nothing to correct up to this input tax of the asset, cents */
	private const MINIMUM = 100_000;
	/** § 44 Abs. 2 UStDV: a smaller change does not count up to this amount per year */
	private const SMALL_CHANGE = 0.1;
	private const SMALL_AMOUNT = 100_000;
	/** § 44 Abs. 3 UStDV: up to this amount per year only in the annual return */
	private const ANNUAL_ONLY = 600_000;

	public function inYear(AssetInputTax $asset, Closure $vat, array $changes, int $year): array {
		$left = $asset->leftOn;
		$leftYear = $left === null ? null : (int)substr($left, 0, 4);
		if ($asset->tax <= self::MINIMUM || $changes === [] || ($leftYear !== null && $leftYear < $year)) {
			return [];
		}
		$diff = $this->differences($asset, $vat, $changes);
		if ($leftYear === $year && !$asset->supplied()) {
			// The period ends early, so the years before have to be calculated again (UStAE 15a.11 Abs. 5)
			$used = array_filter($diff, static fn (float $d, string $month): bool => $d !== 0.0 && $month <= substr((string)$left, 0, 7), ARRAY_FILTER_USE_BOTH);
			return $used === [] ? [] : [self::item((string)$left, null, self::GONE, false)];
		}
		if ($leftYear === $year) {
			$total = 0;
			for ($y = $year; $y <= (int)substr((string)array_key_last($diff), 0, 4); $y++) {
				$total += self::ofYear($asset->tax, $diff, $y);
			}
			if ($total === 0) {
				return [];
			}
			$unclear = $asset->leftKind === Disposal::WITHDRAWN && !$asset->deducted && $vat((string)$left);
			return [self::item((string)$left, $unclear ? null : $total, $unclear ? self::WITHDRAWN : self::SUPPLY, false)];
		}
		$total = self::ofYear($asset->tax, $diff, $year);
		if ($total === 0) {
			return [];
		}
		if (abs($total) <= self::ANNUAL_ONLY) {
			return [self::item($year . '-12-31', $total, self::CHANGE, true)];
		}
		$out = [];
		$sum = 0.0;
		$done = 0;
		foreach (self::monthsOf($diff, $year) as $month => $d) {
			$sum += $asset->tax * $d / count($diff);
			$amount = (int)round($sum) - $done;
			$done += $amount;
			if ($amount !== 0) {
				$out[] = self::item($month . '-01', $amount, self::CHANGE, false);
			}
		}
		return $out;
	}

	/**
	 * Share of VAT turnover in each month of the period, less the share deducted at first.
	 *
	 * @param Closure(string): bool $vat
	 * @param list<string> $changes
	 * @return array<string, float> by "Y-m"
	 */
	private function differences(AssetInputTax $asset, Closure $vat, array $changes): array {
		$most = $asset->isProperty() ? 10 : 5;
		$months = 12 * ($asset->usefulLifeYears > 0 ? min($most, $asset->usefulLifeYears) : $most);
		[$y, $m, $d] = array_map(intval(...), explode('-', $asset->inServiceOn));
		// § 45 UStDV: up to the 15th the month counts, later it does not
		$first = $y * 12 + $m - 1 + ($d > 15 ? 1 : 0);
		$supplied = $asset->supplied() ? (string)$asset->leftOn : null;
		$out = [];
		for ($i = $first; $i < $first + $months; $i++) {
			$month = sprintf('%04d-%02d', intdiv($i, 12), $i % 12 + 1);
			if ($supplied !== null && $month >= substr($supplied, 0, 7)) {
				// As if used for the turnover of the sale until the end (§ 15a Abs. 9 UStG)
				$share = $vat($supplied) ? 1.0 : 0.0;
			} elseif (array_filter($changes, static fn (string $c): bool => substr($c, 0, 7) === $month) === []) {
				$share = $vat($month . '-01') ? 1.0 : 0.0;
			} else {
				$days = (int)date('t', (int)strtotime($month . '-01'));
				$share = count(array_filter(range(1, $days), static fn (int $day): bool => $vat(sprintf('%s-%02d', $month, $day)))) / $days;
			}
			$out[$month] = $share - ($asset->deducted ? 1.0 : 0.0);
		}
		return $out;
	}

	/** @param array<string, float> $diff */
	private static function ofYear(int $tax, array $diff, int $year): int {
		$months = self::monthsOf($diff, $year);
		if ($months === []) {
			return 0;
		}
		$amount = (int)round($tax * array_sum($months) / count($diff));
		return abs(array_sum($months)) / count($months) < self::SMALL_CHANGE && abs($amount) <= self::SMALL_AMOUNT ? 0 : $amount;
	}

	/**
	 * @param array<string, float> $diff
	 * @return array<string, float>
	 */
	private static function monthsOf(array $diff, int $year): array {
		return array_filter($diff, static fn (string $month): bool => (int)substr($month, 0, 4) === $year, ARRAY_FILTER_USE_KEY);
	}

	/** @return array{day: string, amount: ?int, reason: string, annualOnly: bool} */
	private static function item(string $day, ?int $amount, string $reason, bool $annualOnly): array {
		return ['day' => $day, 'amount' => $amount, 'reason' => $reason, 'annualOnly' => $annualOnly];
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country\At;

use Closure;
use OCA\Faktura\Asset\AssetInputTax;
use OCA\Faktura\Asset\Disposal;
use OCA\Faktura\Asset\InputTaxCorrection;

/**
 * § 12 Abs. 10, 11 and 13 UStG 1994, UStR 2000 Rz 2071 to 2121.
 *
 * One fifth of the input tax (land and buildings one twentieth) for each of
 * the years after the one of first use. What is not in use yet is corrected in
 * full. For a change within a year the UStR go by the use in that year, for a
 * small business by its turnover (Rz 2084 ex. 5): that is left to the user.
 */
final class AtInputTaxCorrection implements InputTaxCorrection {
	/** § 12 Abs. 13: nothing to correct up to this amount per asset and year, cents */
	private const MINIMUM = 6000;

	public function inYear(AssetInputTax $asset, Closure $vat, array $changes, int $year): array {
		$left = $asset->leftOn;
		$leftYear = $left === null ? null : (int)substr($left, 0, 4);
		if ($leftYear !== null && $leftYear < $year) {
			return [];
		}
		$first = (int)substr($asset->inServiceOn, 0, 4);
		$later = $asset->isProperty() ? 19 : 4;
		$out = [];
		$deducted = $asset->deducted;
		foreach ($changes as $day) {
			// Abs. 11: not in use yet, in full in the period of the change (Rz 2076, 2103)
			if ($day > $asset->acquiredOn && $day <= $asset->inServiceOn && $vat($day) !== $deducted) {
				$deducted = !$deducted;
				if ((int)substr($day, 0, 4) === $year) {
					$out[] = self::item($day, $deducted ? $asset->tax : -$asset->tax, self::UNUSED);
				}
			}
		}
		if ($year < $first || $year > $first + $later) {
			return $out;
		}
		$between = static fn (string $after, string $until): bool => array_filter($changes, static fn (string $c): bool => $c > $after && $c <= $until && ($left === null || $c <= $left)) !== [];
		$firstChanged = $between($asset->inServiceOn, $first . '-12-31');
		$end = $year . '-12-31';
		if ($leftYear === $year && $asset->supplied()) {
			$target = $vat((string)$left);
			if ($firstChanged && $year > $first) {
				return [...$out, self::item((string)$left, null, self::FIRST_YEAR)];
			}
			if ($target === $deducted) {
				return $out;
			}
			if ($target && $asset->leftKind === Disposal::WITHDRAWN) {
				return [...$out, self::item((string)$left, null, self::WITHDRAWN)];
			}
			// The rest of the period at once (Rz 2085); in the year of first use all of it (Rz 2075)
			$rest = $year === $first ? $asset->tax : self::share($asset->tax, $first + $later - $year + 1, $later + 1);
			return $year > $first && $rest <= self::MINIMUM ? $out : [...$out, self::item((string)$left, $target ? $rest : -$rest, self::SUPPLY)];
		}
		if ($year === $first) {
			return $firstChanged ? [...$out, self::item($end, null, self::WITHIN_YEAR)] : $out;
		}
		$yearly = self::share($asset->tax, 1, $later + 1);
		if ($yearly <= self::MINIMUM) {
			return $out;
		}
		if ($firstChanged) {
			return [...$out, self::item($end, null, self::FIRST_YEAR)];
		}
		if ($between($year . '-01-01', $end)) {
			return [...$out, self::item($end, null, self::WITHIN_YEAR)];
		}
		$target = $vat($year . '-01-01');
		if ($target === $deducted) {
			return $out;
		}
		// At the latest in the last advance return of the year (Rz 2084)
		return [...$out, self::item($end, $leftYear === $year && $asset->leftKind === null ? null : ($target ? $yearly : -$yearly),
			$leftYear === $year && $asset->leftKind === null ? self::GONE : self::CHANGE)];
	}

	private static function share(int $tax, int $years, int $of): int {
		return (int)round($tax * $years / $of);
	}

	/** @return array{day: string, amount: ?int, reason: string, annualOnly: bool} */
	private static function item(string $day, ?int $amount, string $reason): array {
		return ['day' => $day, 'amount' => $amount, 'reason' => $reason, 'annualOnly' => false];
	}
}

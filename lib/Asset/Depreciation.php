<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

use InvalidArgumentException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Depreciation schedule of one asset, in cents, year by year.
 *
 * - immediate: low-value asset, the whole cost in the year it is put into service
 * - linear: cost / useful life per year; the first year by the country rule
 *   (AT: full or half year, DE: by months)
 * - declining: a percentage of the remaining book value (first year by the
 *   same rule); switches to linear for the rest of the useful life as soon as
 *   that gives more (allowed in AT and DE)
 * - electric: fixed shares of the cost for electric vehicles (DE, § 7 Abs. 2a
 *   EStG), 75 % in the year of the purchase whatever the month; $inService is
 *   the day of the purchase then
 *
 * When the asset is sold or scrapped, the year still has its depreciation (AT:
 * half of it when used up to six months in that year, DE: by months, the month
 * of the disposal included). What is left of the book value then is the
 * "residual"; it is written off in that year as well.
 */
final class Depreciation {
	public const IMMEDIATE = 'immediate';
	public const LINEAR = 'linear';
	public const DECLINING = 'declining';
	public const ELECTRIC = 'electric';
	public const METHODS = [self::LINEAR, self::DECLINING, self::ELECTRIC, self::IMMEDIATE];

	/** Percent of the cost, from the year of the purchase on */
	public const ELECTRIC_SHARES = [75, 10, 5, 5, 3, 2];

	/**
	 * @param int $cost acquisition cost in cents
	 * @param string $inService date put into service, YYYY-MM-DD
	 * @param float $decliningPercent rate for the declining method
	 * @param ?string $disposedOn date sold or scrapped
	 * @return list<array{year: int, opening: int, amount: int, residual: int, closing: int, kind: string, declining: bool}>
	 *                                                                                                                       amount: all that is written off, the residual included; declining: by declining balance in that year;
	 *                                                                                                                       kind: first, regular, switch (first year linear after declining), last, disposal
	 */
	public static function schedule(int $cost, string $inService, int $usefulLifeYears, string $method, DepreciationRules $rules, float $decliningPercent = 0.0, ?string $disposedOn = null): array {
		if ($cost < 0 || !in_array($method, self::METHODS, true)) {
			throw new InvalidArgumentException('Invalid cost or method');
		}
		$startYear = (int)substr($inService, 0, 4);
		$disposalYear = $disposedOn !== null ? (int)substr($disposedOn, 0, 4) : null;
		if ($cost === 0) {
			return [];
		}
		if ($method === self::IMMEDIATE) {
			return [['year' => $startYear, 'opening' => $cost, 'amount' => $cost, 'residual' => 0, 'closing' => 0, 'kind' => 'first', 'declining' => false]];
		}
		if ($method === self::ELECTRIC) {
			return self::electric($cost, $inService, $disposedOn, $rules);
		}
		if ($usefulLifeYears < 1) {
			throw new InvalidArgumentException('Useful life must be at least one year');
		}
		$totalMonths = $usefulLifeYears * 12;
		$firstMonths = self::firstYearMonths($inService, $rules);

		$rows = [];
		$book = $cost;
		$used = 0;
		$linearMode = $method === self::LINEAR;
		for ($year = $startYear; $book > 0; $year++) {
			$months = $year === $startYear ? $firstMonths : 12;
			$disposal = $disposalYear !== null && $year >= $disposalYear;
			if ($disposal) {
				$months = self::lastYearMonths($year === $startYear ? (int)substr($inService, 5, 2) : 1, (int)substr((string)$disposedOn, 5, 2), $rules);
			}
			$remaining = max($totalMonths - $used, 0);
			$kind = $year === $startYear ? 'first' : 'regular';
			$byRate = false;
			if ($linearMode) {
				$amount = $method === self::LINEAR
					? self::part($cost, $months, $totalMonths)
					// after the switch: book value over the remaining months
					: ($remaining <= $months ? $book : self::part($book, $months, $remaining));
			} else {
				$declining = self::percent($book, $decliningPercent * $months / 12);
				$linear = $remaining <= $months ? $book : self::part($book, $months, $remaining);
				if ($linear > $declining && $year !== $startYear) {
					$linearMode = true;
					$kind = 'switch';
					$amount = $linear;
				} else {
					$amount = $declining;
					$byRate = true;
				}
			}
			// The last year takes the rest; never below zero
			if ($remaining <= $months || $amount >= $book) {
				$amount = $book;
				$kind = $year === $startYear ? 'first' : 'last';
			}
			if ($disposal) {
				$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $book, 'residual' => $book - $amount, 'closing' => 0, 'kind' => 'disposal', 'declining' => $byRate];
				break;
			}
			$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $amount, 'residual' => 0, 'closing' => $book - $amount, 'kind' => $kind, 'declining' => $byRate];
			$book -= $amount;
			$used += $months;
			if ($year > $startYear + $usefulLifeYears + 1) {
				break; // safety net, the rest is taken above
			}
		}
		return $rows;
	}

	/**
	 * Fixed shares by year. The year of the disposal counts by months like with
	 * the other methods (R 7.4 Abs. 8 EStR).
	 *
	 * @return list<array{year: int, opening: int, amount: int, residual: int, closing: int, kind: string, declining: bool}>
	 */
	private static function electric(int $cost, string $acquiredOn, ?string $disposedOn, DepreciationRules $rules): array {
		$startYear = (int)substr($acquiredOn, 0, 4);
		$disposalYear = $disposedOn !== null ? (int)substr($disposedOn, 0, 4) : null;
		$rows = [];
		$book = $cost;
		$last = count(self::ELECTRIC_SHARES) - 1;
		foreach (self::ELECTRIC_SHARES as $i => $share) {
			$year = $startYear + $i;
			$amount = $i === $last ? $book : min($book, self::percent($cost, $share));
			if ($disposalYear !== null && $year >= $disposalYear) {
				$fromMonth = $i === 0 ? (int)substr($acquiredOn, 5, 2) : 1;
				$possible = 13 - $fromMonth;
				$amount = self::part($amount, min(self::lastYearMonths($fromMonth, (int)substr((string)$disposedOn, 5, 2), $rules), $possible), $possible);
				$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $book, 'residual' => $book - $amount, 'closing' => 0, 'kind' => 'disposal', 'declining' => false];
				break;
			}
			$rows[] = ['year' => $year, 'opening' => $book, 'amount' => $amount, 'residual' => 0, 'closing' => $book - $amount, 'kind' => $i === 0 ? 'first' : ($i === $last ? 'last' : 'regular'), 'declining' => false];
			$book -= $amount;
		}
		return $rows;
	}

	/**
	 * One year: its regular depreciation, and the rest written off because the
	 * asset left (both 0 outside the schedule).
	 *
	 * @return array{planned: int, residual: int, declining: bool}
	 */
	public static function in(array $schedule, int $year): array {
		foreach ($schedule as $row) {
			if ($row['year'] === $year) {
				return ['planned' => $row['amount'] - $row['residual'], 'residual' => $row['residual'], 'declining' => $row['declining']];
			}
		}
		return ['planned' => 0, 'residual' => 0, 'declining' => false];
	}

	/** Book value at the end of a year. */
	public static function bookValueAt(int $cost, array $schedule, int $year): int {
		$value = $cost;
		foreach ($schedule as $row) {
			if ($row['year'] <= $year) {
				$value = $row['closing'];
			}
		}
		return $value;
	}

	/** Months counted in the first year. */
	public static function firstYearMonths(string $inService, DepreciationRules $rules): int {
		$month = (int)substr($inService, 5, 2);
		if ($rules->firstYear === DepreciationRules::FIRST_YEAR_HALF) {
			return $month <= 6 ? 12 : 6;
		}
		return 13 - $month;
	}

	/** Months counted in the year of the disposal, from the first month of use in that year. */
	private static function lastYearMonths(int $fromMonth, int $toMonth, DepreciationRules $rules): int {
		$months = max($toMonth - $fromMonth + 1, 1);
		if ($rules->firstYear === DepreciationRules::FIRST_YEAR_HALF) {
			return $months > 6 ? 12 : 6;
		}
		return $months;
	}

	private static function part(int $amount, int $months, int $ofMonths): int {
		return BigDecimal::of($amount)->multipliedBy($months)->dividedBy($ofMonths, 0, RoundingMode::HALF_UP)->toInt();
	}

	private static function percent(int $amount, float $percent): int {
		return BigDecimal::of($amount)->multipliedBy(BigDecimal::of((string)round($percent, 6)))->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt();
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

/**
 * Regularly recurring payments shortly before or after the turn of the year
 * may count in the other year (AT § 19 Abs. 1 and 2 EStG, DE § 11 Abs. 1 S. 2
 * and Abs. 2 S. 2 EStG). How long "shortly" is and what decides the year
 * differs by country, see CountryModule::getCashBasisRules().
 */
final class TurnOfYear {
	/** The other year a payment on this day may count in, null outside the window of $days around 1 January. */
	public static function otherYear(string $paidOn, int $days): ?int {
		$year = (int)substr($paidOn, 0, 4);
		$month = substr($paidOn, 5, 2);
		$day = (int)substr($paidOn, 8, 2);
		return match (true) {
			$month === '01' && $day <= $days => $year - 1,
			$month === '12' && $day > 31 - $days => $year + 1,
			default => null,
		};
	}

	/**
	 * First and last day of the window around 1 January of the year.
	 *
	 * @return array{string, string} Y-m-d
	 */
	public static function window(int $year, int $days): array {
		return [sprintf('%04d-12-%02d', $year - 1, 32 - $days), sprintf('%04d-01-%02d', $year, $days)];
	}
}

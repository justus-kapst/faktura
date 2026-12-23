<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\CashBook;

/**
 * VAT rates and amounts contained in a cash movement. They are stored with
 * the entry, so the book keeps showing what was recorded. A row of the zero
 * rate (DE § 12 Abs. 3 UStG) has the category ZERO_RATED; any other row with
 * 0 % is income without VAT.
 */
final class VatSplit {
	/** VAT category code of EN 16931 */
	public const ZERO_RATED = 'Z';

	/**
	 * Share of a payment in the VAT breakdown of its document. The parts add
	 * up to the payment exactly; rounding differences go to the last row.
	 *
	 * @param list<array{rate_e6: int, net: int, tax: int}> $breakdown of the whole document
	 * @param int $amount payment in cents, negative for money paid out
	 * @return list<array{rate_e6: int, net: int, tax: int}>
	 */
	public static function ofPayment(array $breakdown, int $amount): array {
		$gross = 0;
		foreach ($breakdown as $row) {
			$gross += $row['net'] + $row['tax'];
		}
		if ($gross === 0 || $amount === 0) {
			return [];
		}
		$rows = [];
		$left = $amount;
		$last = count($breakdown) - 1;
		foreach (array_values($breakdown) as $i => $row) {
			$rowGross = $row['net'] + $row['tax'];
			$share = $i === $last ? $left : self::round($rowGross * $amount, $gross);
			$left -= $share;
			// Rounded as in the VAT return, so both show the same tax
			$tax = self::round($row['tax'] * $amount, $gross);
			$rows[] = ['rate_e6' => $row['rate_e6'], 'net' => $share - $tax, 'tax' => $tax];
		}
		return $rows;
	}

	/**
	 * Sums rows of the same rate and category.
	 *
	 * @param list<array{rate_e6: int, net: int, tax: int, category?: string}> $rows
	 * @return list<array{rate_e6: int, net: int, tax: int, category?: string}> highest rate first
	 */
	public static function byRate(array $rows): array {
		$sums = [];
		foreach ($rows as $row) {
			$key = $row['rate_e6'] . ($row['category'] ?? '');
			$sums[$key] ??= array_replace($row, ['net' => 0, 'tax' => 0]);
			$sums[$key]['net'] += $row['net'];
			$sums[$key]['tax'] += $row['tax'];
		}
		usort($sums, static fn (array $a, array $b): int => [$b['rate_e6'], $b['category'] ?? ''] <=> [$a['rate_e6'], $a['category'] ?? '']);
		return $sums;
	}

	/**
	 * @param list<array{rate_e6: int, net: int, tax: int, category?: string}> $rows
	 * @return list<array{rate_e6: int, net: int, tax: int, category?: string}>
	 */
	public static function negate(array $rows): array {
		return array_map(static fn (array $r): array => array_replace($r, ['net' => -$r['net'], 'tax' => -$r['tax']]), $rows);
	}

	/** Integer division, half away from zero. */
	private static function round(int $numerator, int $denominator): int {
		if ($denominator < 0) {
			$numerator = -$numerator;
			$denominator = -$denominator;
		}
		$sign = $numerator < 0 ? -1 : 1;
		return $sign * intdiv(2 * abs($numerator) + $denominator, 2 * $denominator);
	}
}

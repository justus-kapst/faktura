<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\CashBook;

/**
 * VAT rates and amounts contained in a cash movement. They are stored with
 * the entry, so the book keeps showing what was recorded.
 */
final class VatSplit {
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
	 * Sums rows of the same rate.
	 *
	 * @param list<array{rate_e6: int, net: int, tax: int}> $rows
	 * @return list<array{rate_e6: int, net: int, tax: int}> highest rate first
	 */
	public static function byRate(array $rows): array {
		$sums = [];
		foreach ($rows as $row) {
			$sums[$row['rate_e6']] ??= ['rate_e6' => $row['rate_e6'], 'net' => 0, 'tax' => 0];
			$sums[$row['rate_e6']]['net'] += $row['net'];
			$sums[$row['rate_e6']]['tax'] += $row['tax'];
		}
		krsort($sums);
		return array_values($sums);
	}

	/**
	 * @param list<array{rate_e6: int, net: int, tax: int}> $rows
	 * @return list<array{rate_e6: int, net: int, tax: int}>
	 */
	public static function negate(array $rows): array {
		return array_map(static fn (array $r): array => ['rate_e6' => $r['rate_e6'], 'net' => -$r['net'], 'tax' => -$r['tax']], $rows);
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

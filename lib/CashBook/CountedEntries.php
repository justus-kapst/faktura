<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\CashBook;

use OCA\Faktura\Db\CashEntry;

/**
 * Tells what was missing in the book at a cash count from what moved after it.
 * Both are recorded after the count and dated on its day; only the open
 * difference of the count can tell them apart. See docs/cash-book.md.
 */
final class CountedEntries {
	/**
	 * @param int $open difference left open by the count, counted - book, in cents
	 * @param list<CashEntry> $later entries of the day recorded after the count, in that order
	 * @return list<CashEntry> those of them that moved cash after the count
	 */
	public static function movedAfter(int $open, array $later): array {
		$transfer = static fn (CashEntry $e): bool => isset(CashTypes::MANUAL[$e->getType()]);
		$others = array_filter($later, static fn (CashEntry $e): bool => !$transfer($e));
		// Together they are exactly what was missing. Also with nothing open: a corrected entry changes no cash
		if (self::sum($later) === $open) {
			return [];
		}
		if (self::sum($others) === $open) {
			return array_values(array_filter($later, $transfer));
		}
		// Otherwise a forgotten receipt or sale brings the book nearer to what was counted
		return array_values(array_filter($later, static function (CashEntry $e) use (&$open, $transfer): bool {
			if ($transfer($e) || abs($open - $e->getAmount()) >= abs($open)) {
				return true;
			}
			$open -= $e->getAmount();
			return false;
		}));
	}

	/** @param array<CashEntry> $entries */
	public static function sum(array $entries): int {
		return array_sum(array_map(static fn (CashEntry $e): int => $e->getAmount(), $entries));
	}
}

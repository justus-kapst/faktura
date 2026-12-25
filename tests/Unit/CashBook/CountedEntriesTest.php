<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\CashBook;

use OCA\Faktura\CashBook\CountedEntries;
use OCA\Faktura\Db\CashEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CountedEntriesTest extends TestCase {
	/**
	 * @param list<array{0: string, 1: int}> $later
	 * @param list<int> $after amounts moved after the count
	 */
	#[DataProvider('cases')]
	public function testMovedAfter(int $open, array $later, array $after): void {
		$entries = array_map(static function (array $row): CashEntry {
			$entry = new CashEntry();
			$entry->setType($row[0]);
			$entry->setAmount($row[1]);
			return $entry;
		}, $later);
		self::assertSame($after, array_map(static fn (CashEntry $e): int => $e->getAmount(), CountedEntries::movedAfter($open, $entries)));
	}

	/** @return array<string, array{0: int, 1: list<array{0: string, 1: int}>, 2: list<int>}> */
	public static function cases(): array {
		return [
			'nothing recorded' => [-500, [], []],
			'taken to the bank' => [0, [['to_bank', -9500]], [-9500]],
			'sold in the evening' => [0, [['income', 2000]], [2000]],
			'sold in the evening, small difference open' => [-150, [['income', 2000]], [2000]],
			'corrected without a change of cash' => [0, [['income', 9500], ['income', -9500], ['to_bank', -5000]], [-5000]],
			'forgotten receipt' => [-2000, [['expense', -2000]], []],
			'forgotten receipt after the way to the bank' => [-2000, [['to_bank', -5000], ['expense', -2000]], [-5000]],
			'forgotten receipt explains a part' => [-2150, [['expense', -2000]], []],
			'forgotten receipt and an evening sale' => [-2000, [['income', 5000], ['expense', -2000]], [5000]],
			'forgotten sale and purchase' => [2000, [['income', 10000], ['expense', -8000]], []],
			'forgotten way to the bank' => [-9500, [['to_bank', -9500]], []],
			'transfer that explains nothing exactly' => [-2000, [['private_withdrawal', -1500]], [-1500]],
			'corrected transfer' => [3600, [['to_bank', 9500], ['to_bank', -5900]], []],
		];
	}
}

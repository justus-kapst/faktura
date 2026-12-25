<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Expense\TurnOfYear;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TurnOfYearTest extends TestCase {
	/** @return list<array{string, int, ?int}> */
	public static function days(): array {
		return [
			['2026-12-21', 10, null], ['2026-12-22', 10, 2027], ['2027-01-10', 10, 2026], ['2027-01-11', 10, null],
			['2026-12-16', 15, null], ['2026-12-17', 15, 2027], ['2027-01-15', 15, 2026], ['2027-01-16', 15, null],
			['2026-06-05', 15, null],
		];
	}

	#[DataProvider('days')]
	public function testOtherYear(string $paidOn, int $days, ?int $expected): void {
		$this->assertSame($expected, TurnOfYear::otherYear($paidOn, $days));
	}

	public function testWindow(): void {
		$this->assertSame(['2026-12-22', '2027-01-10'], TurnOfYear::window(2027, 10));
		$this->assertSame(['2026-12-17', '2027-01-15'], TurnOfYear::window(2027, 15));
	}
}

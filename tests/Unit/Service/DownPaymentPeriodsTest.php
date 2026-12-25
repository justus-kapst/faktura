<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Service\DownPaymentPeriods;
use PHPUnit\Framework\TestCase;

final class DownPaymentPeriodsTest extends TestCase {
	public function testCountsWithTheFinalInvoice(): void {
		$final = static fn (string $date, ?string $reversedOn = null): array => ['date' => $date, 'reversedOn' => $reversedOn];
		$credit = static fn (string $date, int $base): array => ['date' => $date, 'base' => $base];
		self::assertSame([], DownPaymentPeriods::withFinalInvoice(30000, [], []));
		self::assertSame([['date' => '2026-05-04', 'base' => 30000]], DownPaymentPeriods::withFinalInvoice(30000, [], [$final('2026-05-04')]));
		// Taken back before the final invoice: never reported
		self::assertSame([], DownPaymentPeriods::withFinalInvoice(30000, [$credit('2026-04-01', 30000)], []));
		// Final invoice taken back and issued anew, also on one day
		foreach (['2026-07-01', '2026-06-02'] as $again) {
			self::assertSame([['date' => '2026-05-04', 'base' => 30000], ['date' => '2026-06-02', 'base' => -30000], ['date' => $again, 'base' => 30000]],
				DownPaymentPeriods::withFinalInvoice(30000, [], [$final('2026-05-04', '2026-06-02'), $final($again)]));
		}
		// Corrected in part after the final invoice: what is left is taken back with it
		self::assertSame([['date' => '2026-05-04', 'base' => 30000], ['date' => '2026-05-20', 'base' => -10000], ['date' => '2026-06-02', 'base' => -20000]],
			DownPaymentPeriods::withFinalInvoice(30000, [$credit('2026-05-20', 10000)], [$final('2026-05-04', '2026-06-02')]));
	}

	public function testCountsInTheChosenMonth(): void {
		self::assertSame([['date' => '2026-03-01', 'base' => 30000], ['date' => '2026-03-01', 'base' => -10000], ['date' => '2026-05-20', 'base' => -20000]],
			DownPaymentPeriods::inMonth(30000, [['date' => '2026-02-10', 'base' => 10000], ['date' => '2026-05-20', 'base' => 20000]], '2026-03'));
	}
}

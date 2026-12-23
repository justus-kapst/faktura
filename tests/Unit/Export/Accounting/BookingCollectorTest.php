<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Export\Accounting;

use OCA\Faktura\Export\Accounting\BookingCollector;
use PHPUnit\Framework\TestCase;

final class BookingCollectorTest extends TestCase {
	public function testALongSupplierNameDoesNotCutOffThePlate(): void {
		$name = 'Österreichische Kraftfahrzeug-Werkstätten Gesellschaft m.b.H.';
		self::assertSame($name, BookingCollector::expenseText($name, null));
		self::assertSame('Aral W-AB 12', BookingCollector::expenseText('Aral', 'W-AB 12'));
		foreach (['W-AB 12', str_repeat('A', 20)] as $plate) {
			$text = BookingCollector::expenseText($name, $plate);
			self::assertStringEndsWith(' ' . $plate, $text);
			self::assertLessThanOrEqual(40, mb_strlen($text), 'RZL allows 40 characters');
		}
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\FixedCost;

use OCA\Faktura\FixedCost\SuggestionFinder;
use PHPUnit\Framework\TestCase;

final class SuggestionFinderTest extends TestCase {
	private static function row(string $key, string $date, int $amount, string $name = 'A1 Telekom'): array {
		return ['key' => $key, 'name' => $name, 'date' => $date, 'amount' => $amount, 'source' => 'expense'];
	}

	public function testFindsMonthlyAndYearlyPayments(): void {
		$found = SuggestionFinder::find([
			self::row('vat:ATU1', '2026-10-05', 2990),
			self::row('vat:ATU1', '2026-11-05', 2990),
			self::row('vat:ATU1', '2026-12-04', 3050),
			self::row('name:domain', '2025-12-01', 1200, 'Domainhost'),
			self::row('name:domain', '2026-12-03', 1200, 'Domainhost'),
		]);
		self::assertCount(2, $found);
		self::assertSame(['monthly', 3050, 3], [$found[0]['frequency'], $found[0]['amount'], $found[0]['count']]);
		self::assertSame('yearly', $found[1]['frequency']);
	}

	public function testIgnoresOneOffsAndIrregularPayments(): void {
		self::assertSame([], SuggestionFinder::find([
			// once
			self::row('a', '2026-11-05', 2990),
			// twice in the same month
			self::row('b', '2026-11-05', 2990),
			self::row('b', '2026-11-20', 2990),
			// amounts far apart
			self::row('c', '2026-10-05', 2000),
			self::row('c', '2026-11-05', 9000),
			// no regular gap (two months)
			self::row('d', '2026-09-05', 2000),
			self::row('d', '2026-11-05', 2000),
		]));
	}

	public function testNameKeyDropsLegalForms(): void {
		self::assertSame('a1 telekom austria', SuggestionFinder::nameKey('A1 Telekom Austria AG'));
		self::assertSame('postwerkstatt', SuggestionFinder::nameKey('Postwerkstatt GmbH.'));
	}
}

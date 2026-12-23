<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Service\PaidTaxes;
use PHPUnit\Framework\TestCase;

final class PaidTaxesTest extends TestCase {
	/** @param list<array{string, int, int, int}> $taxes category, rate, base, tax */
	private static function document(int $id, string $date, array $taxes): array {
		return ['id' => $id, 'number' => 'D' . $id, 'date' => $date, 'buyer_country' => 'DE',
			'gross' => array_sum(array_map(static fn (array $t): int => $t[2] + $t[3], $taxes)),
			'taxes' => array_map(static fn (array $t): array => ['category' => $t[0], 'rate_e6' => $t[1] * 1000000, 'base' => $t[2], 'tax' => $t[3]], $taxes)];
	}

	/** @param list<array{int, int, string}> $payments document, amount, date */
	private static function rows(array $invoice, array $credits, array $payments): array {
		return PaidTaxes::rows($invoice, $credits, array_map(static fn (int $i, array $p): array => ['id' => $i + 1, 'document_id' => $p[0], 'amount' => $p[1], 'date' => $p[2]], array_keys($payments), $payments));
	}

	/** @return array<string, array{int, int}> base and tax per rate */
	private static function sums(array $rows): array {
		$sums = [];
		foreach ($rows as $r) {
			$key = $r['category'] === PaidTaxes::EXCESS ? 'excess' : (string)($r['rate_e6'] / 1000000);
			$sums[$key] = [($sums[$key][0] ?? 0) + $r['base'], ($sums[$key][1] ?? 0) + $r['tax']];
		}
		return array_filter($sums, static fn (array $s): bool => $s !== [0, 0]);
	}

	/** Invoice 119 (19 %) + 107 (7 %); the 7 % part is credited, so the payment of 119 has 19 VAT and not 13.69 */
	public function testCreditNoteSetOffChangesTheMix(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 10000, 1900], ['S', 7, 10000, 700]]);
		$credit = self::document(2, '2026-01-20', [['S', 7, 10000, 700]]);
		self::assertSame(['19' => [10000, 1900]], self::sums(self::rows($invoice, [$credit], [[1, 11900, '2026-02-01']])));

		// The same when the customer paid before the credit note was issued
		$rows = self::rows($invoice, [$credit], [[1, 11900, '2026-01-15']]);
		self::assertSame(['19' => [10000, 1900]], self::sums($rows));
		$later = array_values(array_filter($rows, static fn (array $r): bool => $r['payment_id'] === null));
		self::assertEqualsWithDelta(0, array_sum(array_column($later, 'base')) + array_sum(array_column($later, 'tax')), 2, 'no money moves with the credit note, apart from rounding');
	}

	public function testCreditNoteRefundedInMoney(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 10000, 1900], ['S', 7, 10000, 700]]);
		$credit = self::document(2, '2026-01-20', [['S', 7, 10000, 700]]);
		$rows = self::rows($invoice, [$credit], [[1, 22600, '2026-01-15'], [2, 10700, '2026-02-01']]);
		self::assertSame(['19' => [10000, 1900]], self::sums($rows));
		self::assertSame([-10000, -700], [end($rows)['base'], end($rows)['tax']]);
		self::assertCount(3, $rows, 'nothing changes on the day of the credit note');
	}

	public function testPartialPaymentsAddUpToTheInvoice(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 3333, 633]]);
		$rows = self::rows($invoice, [], [[1, 1322, '2026-01-11'], [1, 1322, '2026-01-12'], [1, 1322, '2026-01-13']]);
		self::assertSame(['19' => [3333, 633]], self::sums($rows));
	}

	/** Two payments of 700 on 1,190: 190 VAT in total, 210 without VAT */
	public function testOverpaymentHasNoVat(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000]]);
		$rows = self::rows($invoice, [], [[1, 70000, '2026-01-11'], [1, 70000, '2026-01-12']]);
		self::assertSame(['19' => [100000, 19000], 'excess' => [21000, 0]], self::sums($rows));
		// A returned direct debit takes the excess back first
		$rows = self::rows($invoice, [], [[1, 70000, '2026-01-11'], [1, 70000, '2026-01-12'], [1, -70000, '2026-01-13']]);
		self::assertSame(array_sum(array_column($rows, 'base')) + array_sum(array_column($rows, 'tax')), 70000);
		self::assertArrayNotHasKey('excess', self::sums($rows));
	}
}

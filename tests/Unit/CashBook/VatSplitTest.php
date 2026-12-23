<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\CashBook;

use OCA\Faktura\CashBook\VatSplit;
use PHPUnit\Framework\TestCase;

final class VatSplitTest extends TestCase {
	private const MIXED = [
		['rate_e6' => 19000000, 'net' => 10000, 'tax' => 1900],
		['rate_e6' => 7000000, 'net' => 5000, 'tax' => 350],
	];

	public function testFullPaymentGivesTheBreakdownOfTheDocument(): void {
		self::assertSame(self::MIXED, VatSplit::ofPayment(self::MIXED, 17250));
	}

	public function testPartsAlwaysAddUpToThePayment(): void {
		foreach ([1, 2, 3, 99, 3333, 9999, 17249] as $amount) {
			foreach ([$amount, -$amount] as $signed) {
				$rows = VatSplit::ofPayment(self::MIXED, $signed);
				self::assertSame($signed, array_sum(array_column($rows, 'net')) + array_sum(array_column($rows, 'tax')), (string)$signed);
			}
		}
	}

	public function testMoneyPaidOutMirrorsMoneyReceived(): void {
		self::assertSame(VatSplit::negate(VatSplit::ofPayment(self::MIXED, 3333)), VatSplit::ofPayment(self::MIXED, -3333));
	}

	public function testDocumentsWithoutAmountHaveNoVat(): void {
		self::assertSame([], VatSplit::ofPayment([], 100));
		self::assertSame([], VatSplit::ofPayment([['rate_e6' => 0, 'net' => 0, 'tax' => 0]], 100));
	}

	public function testByRateSumsAndSorts(): void {
		self::assertSame([
			['rate_e6' => 19000000, 'net' => 300, 'tax' => 57],
			['rate_e6' => 7000000, 'net' => 100, 'tax' => 7],
		], VatSplit::byRate([
			['rate_e6' => 7000000, 'net' => 100, 'tax' => 7],
			['rate_e6' => 19000000, 'net' => 100, 'tax' => 19],
			['rate_e6' => 19000000, 'net' => 200, 'tax' => 38],
		]));
	}

	public function testZeroRateStaysApartFromIncomeWithoutVat(): void {
		$zero = ['rate_e6' => 0, 'category' => 'Z', 'net' => 100, 'tax' => 0];
		$exempt = ['rate_e6' => 0, 'net' => 30, 'tax' => 0];
		$rows = VatSplit::byRate([$exempt, $zero, $zero]);
		self::assertSame([['net' => 200] + $zero, $exempt], [['net' => 200] + $rows[0], $rows[1]]);
		self::assertSame(200, $rows[0]['net']);
		self::assertSame(['rate_e6' => 0, 'category' => 'Z', 'net' => -200, 'tax' => 0], VatSplit::negate($rows)[0]);
	}
}

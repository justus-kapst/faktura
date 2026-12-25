<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Service\AnnualReportService;
use PHPUnit\Framework\TestCase;

final class AnnualReportServiceTest extends TestCase {
	/**
	 * @param array<string, int> $expenses amount by form field
	 * @return array<string, int> amount by form field
	 */
	private static function rows(string $method, int $net, int $taxFree, int $tax, array $expenses = [], int $inputTax = 0, int $assets = 0, int $paid = 0, int $refunded = 0, int $small = 0): array {
		return array_column(AnnualReportService::formRows([
			'vatMethod' => $method,
			'income' => ['field' => 'taxed', 'taxFreeField' => $method === 'gross' ? 'free' : '', 'net' => $net, 'taxFree' => $taxFree, 'smallField' => 'small', 'small' => $small, 'assetsField' => 'assets', 'assets' => $assets],
			'vat' => ['incomeField' => 'vat', 'received' => $tax, 'inputTaxField' => 'input tax', 'inputTax' => $inputTax],
			'vatPayments' => ['paidField' => $method === 'gross' ? 'paid' : '', 'refundField' => 'refund', 'paid' => $paid, 'refunded' => $refunded],
			'expenses' => array_map(static fn (string $field, int $amount): array => ['field' => $field, 'amount' => $amount], array_keys($expenses), $expenses),
		]), 'amount', 'field');
	}

	public function testRowsOfZeroAreLeftOut(): void {
		self::assertSame(['taxed' => 1000, 'free' => 500, 'vat' => 190, 'rent' => 300, 'input tax' => 57], self::rows('gross', 1500, 500, 190, ['rent' => 300], 57));
		self::assertSame(['free' => 500, 'rent' => 300], self::rows('gross', 500, 500, 0, ['gifts' => 0, 'rent' => 300]));
		self::assertSame(['taxed' => -1000, 'vat' => -190], self::rows('gross', -1000, 0, -190), 'a credit note counts');
		self::assertSame(['taxed' => 700, 'assets' => 300], self::rows('net', 1000, 0, 0, [], 0, 300), 'proceeds of an asset have a row of their own');
	}

	public function testIncomeAsASmallBusinessHasItsOwnRow(): void {
		self::assertSame(['taxed' => 1000, 'small' => 400, 'free' => 100, 'vat' => 190], self::rows('gross', 1500, 100, 190, small: 400));
	}

	public function testVatPaymentsAreRowsOnlyWhereTheyCount(): void {
		self::assertSame(['taxed' => 1000, 'refund' => 20, 'rent' => 300, 'paid' => 80], self::rows('gross', 1000, 0, 0, ['rent' => 300], 0, 0, 80, 20));
		self::assertSame(['taxed' => 1000], self::rows('net', 1000, 0, 0, [], 0, 0, 80, 20));
	}

	public function testAYearWithoutIncomeKeepsTheIncomeRow(): void {
		self::assertSame(['taxed' => 0], self::rows('gross', 0, 0, 0));
		self::assertSame(['taxed' => 0, 'rent' => 300], self::rows('net', 0, 0, 0, ['rent' => 300]));
	}

	public function testWithoutAFieldOfItsOwnTaxFreeIncomeStaysInTheIncomeRow(): void {
		self::assertSame(['taxed' => 500], self::rows('net', 500, 500, 0));
	}
}

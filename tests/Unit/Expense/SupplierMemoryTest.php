<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Expense\SupplierMemory;
use PHPUnit\Framework\TestCase;

final class SupplierMemoryTest extends TestCase {
	private static function checked(): Expense {
		$e = new Expense();
		$e->setSupplierName('Hutchison Drei Austria GmbH (Hörbi)');
		$e->setSupplierCountry('AT');
		$e->setPaymentMethod('card');
		return $e;
	}

	private static function line(string $category, int $net, int $tax, int $rateE6, int $privateE6 = 0, ?string $description = null): ExpenseLine {
		$l = new ExpenseLine();
		$l->setCategory($category);
		$l->setNet($net);
		$l->setTax($tax);
		$l->setVatRateE6($rateE6);
		$l->setPrivatePercentE6($privateE6);
		$l->setDeductible(true);
		$l->setDescription($description);
		return $l;
	}

	/** @return array<string, mixed> */
	private static function guessed(string $total, string $rate = '20'): array {
		return [
			'format' => 'pdf_text', 'supplierName' => 'Herr', 'supplierVatId' => 'ATU41029105', 'supplierCountry' => 'AT',
			'paymentMethod' => null, 'amountsAreGross' => true,
			'lines' => [['amount' => $total, 'vatRate' => $rate, 'category' => 'other', 'description' => '']],
			'warnings' => ['guessed'],
		];
	}

	public function testGuessedReceiptTakesNameCategoryAndShares(): void {
		$r = SupplierMemory::apply(self::guessed('4.99'), self::checked(), [self::line('telecom', 416, 83, 20000000, 25000000, 'Hörbi 60')]);
		$this->assertSame('Hutchison Drei Austria GmbH (Hörbi)', $r['supplierName']);
		$this->assertSame('card', $r['paymentMethod']);
		$this->assertSame([[
			'amount' => '4.99', 'vatRate' => '20', 'category' => 'telecom', 'description' => 'Hörbi 60', 'privatePercent' => '25', 'deductible' => true,
		]], $r['lines']);
		$this->assertSame(['guessed', 'learned'], $r['warnings']);
	}

	public function testSplitInTheProportionOfTheLastExpense(): void {
		$s = self::guessed('100.00', '0');
		$s['warnings'][] = 'several_rates';
		$r = SupplierMemory::apply($s, self::checked(), [
			self::line('telecom', 2500, 500, 20000000),
			self::line('goods', 1000, 100, 10000000),
			self::line('office', 900, 0, 0),
		]);
		// 30 : 11 : 9 of 100 €, the last line takes the rounding rest
		$this->assertSame(['60.00', '22.00', '18.00'], array_column($r['lines'], 'amount'));
		$this->assertSame(['20', '10', '0'], array_column($r['lines'], 'vatRate'));
		$this->assertNotContains('several_rates', $r['warnings']);
	}

	public function testWithoutTotalTheLinesStayEmptyAndRateIsLearned(): void {
		$s = self::guessed('x', '0');
		$s['lines'] = [];
		$r = SupplierMemory::apply($s, self::checked(), [self::line('telecom', 1000, 200, 20000000)]);
		$this->assertSame('', $r['lines'][0]['amount']);
		$this->assertSame('20', $r['lines'][0]['vatRate']);
	}

	public function testEInvoiceKeepsItsNameAndAmounts(): void {
		$s = [
			'format' => 'ubl', 'supplierName' => 'Bürobedarf Nord GmbH', 'supplierVatId' => 'DE811234567', 'supplierCountry' => 'DE',
			'paymentMethod' => 'transfer', 'amountsAreGross' => false,
			'lines' => [['amount' => '10.00', 'vatRate' => '19', 'category' => 'other', 'description' => 'Papier']],
			'warnings' => [],
		];
		$r = SupplierMemory::apply($s, self::checked(), [self::line('office', 100, 19, 19000000, 10000000)]);
		$this->assertSame('Bürobedarf Nord GmbH', $r['supplierName']);
		$this->assertSame('transfer', $r['paymentMethod']);
		$this->assertSame(['amount' => '10.00', 'vatRate' => '19', 'category' => 'office', 'description' => 'Papier', 'privatePercent' => '10', 'deductible' => true], $r['lines'][0]);
		$this->assertSame(['learned'], $r['warnings']);
	}
}

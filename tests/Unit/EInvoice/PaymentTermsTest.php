<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\Db\Document;
use OCA\Faktura\EInvoice\PaymentTerms;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\CashDiscount;
use PHPUnit\Framework\TestCase;

final class PaymentTermsTest extends TestCase {
	public function testCashDiscount(): void {
		$discount = ['percent' => '2.5', 'days' => 7, 'until' => new DateTimeImmutable('2026-12-16'), 'amount' => Money::of('49.50')];
		$net = 'Zahlbar innerhalb von 14 Tagen ohne Abzug (fällig am 23.12.2026).';
		$invoice = InvoiceFixtures::invoice('invoice', ['cashDiscount' => $discount]);
		self::assertSame('2,5 % Skonto bei Zahlung innerhalb von 7 Tagen (bis 16.12.2026). ' . $net, PaymentTerms::text($invoice));
		self::assertSame("#SKONTO#TAGE=7#PROZENT=2.50#\n" . $net, PaymentTerms::text($invoice, true));
		self::assertSame($net, PaymentTerms::text(InvoiceFixtures::invoice(), true));
		self::assertNull(PaymentTerms::text(InvoiceFixtures::invoice('credit_note')));
	}

	public function testAmountAndDeadline(): void {
		$d = new Document();
		$d->setType('invoice');
		$d->setIssueDate('2026-12-28');
		$d->setGrossTotal(33335);
		self::assertSame([0, null], [CashDiscount::amount($d), CashDiscount::until($d)]);
		$d->setDiscountPercentE6(3_000_000);
		$d->setDiscountDays(10);
		self::assertSame([1000, '2027-01-07'], [CashDiscount::amount($d), CashDiscount::until($d)]);
		$d->setType('credit_note');
		self::assertSame(0, CashDiscount::amount($d));
	}
}

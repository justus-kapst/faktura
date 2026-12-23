<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Matching;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Payment\Matching\AutoBookPolicy;
use OCA\Faktura\Payment\Matching\OpenItem;
use OCA\Faktura\Payment\Matching\PaymentMatcher;
use PHPUnit\Framework\TestCase;

final class AutoBookPolicyTest extends TestCase {
	private const IBAN = 'DE89370400440532013000';

	/** @param list<OpenItem> $items */
	private static function decide(BankTransaction $tx, array $items): ?array {
		$decision = AutoBookPolicy::decide((new PaymentMatcher())->match($tx, $items));
		return $decision === null ? null : [
			'rule' => $decision['rule'],
			'documents' => $decision['proposal']->documentIds(),
			'amounts' => array_map(static fn ($a) => $a->amount->getMinor(), $decision['proposal']->allocations),
		];
	}

	private static function tx(int $cents, string $text = '', ?string $name = null, ?string $iban = null): BankTransaction {
		return new BankTransaction('2026-12-12', Money::ofMinor($cents), counterpartyName: $name, counterpartyIban: $iban, remittanceInfo: $text, source: 'enablebanking');
	}

	private static function item(int $id, string $number, int $open, string $customer = 'Muster GmbH', array $ibans = []): OpenItem {
		return new OpenItem($id, $number, Money::ofMinor($open), customerNames: [$customer], customerIbans: $ibans);
	}

	public function testNumberAndExactAmountIsBooked(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900), self::item(2, 'RE-2026-0013', 11900)];
		self::assertSame(['rule' => 'number', 'documents' => [1], 'amounts' => [11900]], self::decide(self::tx(11900, 'Rechnung RE 2026 0012'), $items));
	}

	public function testNumberWithoutPrefixAndExactAmountIsBooked(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900)];
		self::assertSame('number', self::decide(self::tx(11900, 'Zahlung 2026-0012'), $items)['rule'] ?? null);
	}

	public function testPartialPaymentWithFullNumberIsBookedAsPartial(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900)];
		self::assertSame(['rule' => 'number_partial', 'documents' => [1], 'amounts' => [5000]], self::decide(self::tx(5000, 'Anzahlung RE-2026-0012'), $items));
		// Only the digits: not clear enough for a partial payment
		self::assertNull(self::decide(self::tx(5000, 'Anzahlung 2026-0012'), $items));
	}

	public function testOverpaymentIsLeftForReview(): void {
		self::assertNull(self::decide(self::tx(20000, 'RE-2026-0012'), [self::item(1, 'RE-2026-0012', 11900)]));
	}

	public function testSeveralNumbersAddingUpAreBookedTogether(): void {
		$items = [self::item(1, 'RE-2026-0012', 10000), self::item(2, 'RE-2026-0013', 5000), self::item(3, 'RE-2026-0014', 7000)];
		self::assertSame(['rule' => 'combined', 'documents' => [1, 2], 'amounts' => [10000, 5000]], self::decide(self::tx(15000, 'RE-2026-0012 und RE-2026-0013'), $items));
		// Same numbers, wrong sum: review
		self::assertNull(self::decide(self::tx(14000, 'RE-2026-0012 und RE-2026-0013'), $items));
	}

	public function testExactAmountOfTheOnlyInvoiceOfThePayerIsBooked(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN]), self::item(2, 'RE-2026-0013', 11900, 'Andere KG')];
		self::assertSame('customer_amount', self::decide(self::tx(11900, 'Danke', null, self::IBAN), $items)['rule'] ?? null);
		self::assertSame([1], self::decide(self::tx(11900, '', 'MUSTER GMBH'), $items)['documents'] ?? null);
	}

	public function testTwoInvoicesOfThePayerWithTheSameAmountAreLeftForReview(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN]), self::item(2, 'RE-2026-0013', 11900, 'Muster GmbH', [self::IBAN])];
		self::assertNull(self::decide(self::tx(11900, 'Danke', 'Muster GmbH', self::IBAN), $items));
	}

	public function testAmountAloneOrPayerAloneIsNotEnough(): void {
		$items = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN])];
		self::assertNull(self::decide(self::tx(11900, 'Danke', 'Jemand Anderes'), $items));
		self::assertNull(self::decide(self::tx(5000, 'Danke', 'Muster GmbH', self::IBAN), $items));
		// A merely similar name does not count
		self::assertNull(self::decide(self::tx(11900, '', 'Muster Handels GmbH'), [self::item(1, 'RE-2026-0012', 11900, 'Muster Bau GmbH')]));
	}

	public function testOutgoingMoneyIsNotBookedOnInvoices(): void {
		self::assertNull(self::decide(self::tx(-11900, 'RE-2026-0012'), [self::item(1, 'RE-2026-0012', 11900)]));
	}

	public function testPartialPaymentByAPlainNumberNeedsThePayer(): void {
		$items = [self::item(1, '1001', 50000, 'Meier AG', [self::IBAN])];
		self::assertNull(self::decide(self::tx(10000, 'Kundennummer 1001 Abschlag', 'Fremd GmbH'), $items));
		self::assertSame('number_partial', self::decide(self::tx(10000, 'Abschlag 1001', 'Meier AG'), $items)['rule'] ?? null);
		self::assertSame('number_partial', self::decide(self::tx(10000, 'Abschlag 1001', null, self::IBAN), $items)['rule'] ?? null);
		self::assertSame('number', self::decide(self::tx(50000, 'Rechnung 1001', 'Fremd GmbH'), $items)['rule'] ?? null);
	}
}

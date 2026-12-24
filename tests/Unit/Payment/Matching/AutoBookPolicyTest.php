<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Matching;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Payment\Matching\AutoBookPolicy;
use OCA\Faktura\Payment\Matching\MatchResult;
use OCA\Faktura\Payment\Matching\OpenItem;
use OCA\Faktura\Payment\Matching\PaymentMatcher;
use OCA\Faktura\Payment\Matching\SettledItems;
use PHPUnit\Framework\TestCase;

final class AutoBookPolicyTest extends TestCase {
	private const IBAN = 'DE89370400440532013000';

	/**
	 * @param list<OpenItem> $items
	 * @param list<OpenItem> $settled
	 */
	private static function decide(BankTransaction $tx, array $items, array $settled = []): ?array {
		$decision = AutoBookPolicy::decide((new PaymentMatcher())->match($tx, $items, new SettledItems($settled)));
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

	public function testANamedSettledInvoiceIsNoPaymentOfAnotherOne(): void {
		$items = [self::item(2, 'RE-2026-0013', 11900, 'Muster GmbH', [self::IBAN])];
		$settled = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN])];
		foreach (['RE-2026-0012', 'Rechnung re 2026 0012', '2026-0012 vielen Dank'] as $text) {
			self::assertNull(self::decide(self::tx(11900, $text, 'Muster GmbH', self::IBAN), $items, $settled), $text);
		}
		// Both named: only the exact amount of the open one is clear
		self::assertSame([2], self::decide(self::tx(11900, 'RE-2026-0012, RE-2026-0013', 'Muster GmbH', self::IBAN), $items, $settled)['documents'] ?? null);
		self::assertNull(self::decide(self::tx(5000, 'RE-2026-0012, RE-2026-0013', 'Muster GmbH', self::IBAN), $items, $settled));
		// Not this number, or money out: nothing to do with the settled invoice
		self::assertSame('customer_amount', self::decide(self::tx(11900, 'RE-2026-00123', 'Muster GmbH', self::IBAN), $items, $settled)['rule'] ?? null);
	}

	public function testAPlainNumberIsASettledInvoiceOnlyIfThePayerFits(): void {
		$items = [self::item(2, '1002', 11900, 'Muster GmbH', [self::IBAN])];
		$tx = self::tx(11900, 'Kunde 1001', 'Muster GmbH', self::IBAN);
		self::assertSame('customer_amount', self::decide($tx, $items, [self::item(1, '1001', 100, 'Andere KG')])['rule'] ?? null);
		self::assertNull(self::decide($tx, $items, [self::item(1, '1001', 100, 'Muster GmbH')]));
	}

	public function testASettledInvoiceNamedInShortIsNoPaymentOfAnotherOne(): void {
		$open = self::item(2, 'RE-2026-0013', 11900, 'Muster GmbH', [self::IBAN]);
		$settled = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN])];
		$rule = static fn (string $text, array $items, array $settled): ?string => self::decide(self::tx(11900, $text, 'Muster GmbH', self::IBAN), $items, $settled)['rule'] ?? null;
		foreach (['Rechnung 12', 'Rg 0012', 'RG20260012', 'Rechnungsnr. 12', 'Rechnungs-Nr. 12', 'Rechnungsnummer: 0012', 'Faktura 12', '0012', 'RE-Nr.: 12 Danke', 'Invoice no. 12', 'Rechnung 12 Maier', 'Rechnung 12 Jan Berger'] as $text) {
			self::assertNull($rule($text, [$open], $settled), $text);
		}
		// Dates, other numbers, another payer
		foreach (['Rechnung 12.11.2026', 'Rechnung vom 12.11.', 'Rechnung 12,50 EUR', 'Rechnung 13', 'Kunde 12', 'Rechnung 120', 'Tore 12'] as $text) {
			self::assertSame('customer_amount', $rule($text, [$open], $settled), $text);
		}
		self::assertSame('customer_amount', $rule('Rechnung 12', [$open], [self::item(1, 'RE-2026-0012', 11900, 'Andere KG')]));
		// Two-digit years and months in the number
		foreach ([['RE-12/26', 'RE-13/26'], ['RE-2026-11-12', 'RE-2026-11-13'], ['RE20260012', 'RE20260013'], ['RE-2026-12-12', 'RE-2026-12-13'], ['RE-2026-11-12', 'RE-2026-12-13'], ['RE-12/12', 'RE-13/12']] as [$paid, $other]) {
			$both = [[self::item(2, $other, 11900, 'Muster GmbH', [self::IBAN])], [self::item(1, $paid, 11900, 'Muster GmbH', [self::IBAN])]];
			self::assertSame([null, 'customer_amount'], [$rule('Rechnung 12', ...$both), $rule('Rechnung 13', ...$both)], $paid);
		}
		$bare = new BankTransaction('2026-12-12', Money::ofMinor(11900), counterpartyIban: self::IBAN, remittanceInfo: '0012', endToEndId: 'ZV-88', source: 'enablebanking');
		self::assertNull(self::decide($bare, [$open], $settled));
		// Another open invoice has the number, with or without a settled one
		$twelve = self::item(3, 'RE-2026-0012', 50000, 'Muster GmbH', [self::IBAN]);
		self::assertNull($rule('Rechnung 12', [$open, $twelve], [self::item(1, 'RE-2025-0012', 11900, 'Muster GmbH', [self::IBAN])]));
		self::assertNull($rule('Rechnung 12', [$open, $twelve], []));
		self::assertSame('customer_amount', $rule('Rechnung 13', [$open, $twelve], []));
		// Also if less is open on it than was paid, and only the name or the IBAN fits
		$twelve = self::item(3, 'RE-2026-0012', 5000, 'Muster GmbH', [self::IBAN]);
		foreach ([['Muster GmbH', null], ['Andere KG', self::IBAN]] as [$name, $iban]) {
			self::assertNull(self::decide(self::tx(11900, 'Rechnung 12', $name, $iban), [$open, $twelve]));
			self::assertSame('customer_amount', self::decide(self::tx(11900, 'Rechnung 13', $name, $iban), [$open, $twelve])['rule'] ?? null);
		}
		// The open invoice 12 of this year is meant, not the paid one of last year
		self::assertSame('customer_amount', $rule('Rechnung 12', [self::item(3, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN])], [self::item(1, 'RE-2025-0012', 500, 'Muster GmbH', [self::IBAN])]));
	}

	/** Money back that names the paid invoice: no other credit note of the amount is meant for sure. */
	public function testARefundThatNamesASettledInvoiceWaits(): void {
		$credit = new OpenItem(4, 'GS-2026-0002', Money::ofMinor(11900), OpenItem::TYPE_CREDIT_NOTE, ['Muster GmbH'], [self::IBAN]);
		$match = static fn (string $text): string => (new PaymentMatcher())->match(self::tx(-11900, $text, 'Muster GmbH', self::IBAN), [$credit], new SettledItems([self::item(1, 'RE-2026-0012', 11900)]))->status;
		self::assertSame([MatchResult::AUTO, MatchResult::CONFIRM], [$match('Danke'), $match('Erstattung RE-2026-0012')]);
	}

	/** Many suppliers number their invoices like Faktura does. */
	public function testAPurchaseWithANumberLikeOursIsNoHint(): void {
		$settled = new SettledItems([self::item(1, 'RE-2026-0012', 11900)]);
		self::assertSame([], (new PaymentMatcher())->match(self::tx(-5000, 'Rechnung RE-2026-0012', 'Papier AG'), [], $settled)->settled);
		self::assertCount(1, (new PaymentMatcher())->match(self::tx(-5000, 'Erstattung RE-2026-0012', 'Muster GmbH'), [], $settled)->settled);
	}

	/** The cash discount counts like the exact amount, also besides a settled invoice. */
	public function testCashDiscountBesidesASettledInvoice(): void {
		$open = new OpenItem(2, 'RE-2026-0013', Money::ofMinor(11900), customerNames: ['Muster GmbH'], customerIbans: [self::IBAN], discount: Money::ofMinor(238), discountUntil: '2026-12-20');
		$settled = [self::item(1, 'RE-2026-0012', 11900, 'Muster GmbH', [self::IBAN])];
		$both = self::tx(11662, 'RE-2026-0012, RE-2026-0013', 'Muster GmbH', self::IBAN);
		self::assertSame([2], self::decide($both, [$open], $settled)['documents'] ?? null);
		self::assertSame(MatchResult::AUTO, (new PaymentMatcher())->match($both, [$open], new SettledItems($settled))->status);
		// Only the paid invoice is named: may be its second payment
		self::assertNull(self::decide(self::tx(11662, 'RE-2026-0012', 'Muster GmbH', self::IBAN), [$open], $settled));
	}

	/** Only few settled documents are looked at in detail, whatever the numbers look like. */
	public function testSettledDocumentsAreFoundByTheirRunningNumber(): void {
		foreach (['RE-2026-%05d', '%05d/2026', 'RE-%d/2026', 'RE2026%05d', '%d', 'R%05d-26', 'RE-%d/26'] as $pattern) {
			$settled = new SettledItems(array_map(static fn (int $i): OpenItem => self::item($i, sprintf($pattern, $i), 100), range(1, 3000)));
			$near = $settled->near('Zahlung vom 03.02.2026 ' . sprintf($pattern, 2345) . ' Kunde 90001');
			self::assertContains(2345, array_map(static fn (OpenItem $i): int => $i->documentId, $near), $pattern);
			self::assertLessThan(100, count($near), $pattern);
		}
	}
}

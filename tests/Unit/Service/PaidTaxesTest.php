<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Service\PaidTaxes;
use PHPUnit\Framework\Attributes\DataProvider;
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

	/** @return iterable<string, array{int, int, list<array{string, int, int, int}>, int, array<string, array{int, int}>}> received, cash discount, credited, paid back, expected */
	public static function refundsThatAreTooHigh(): iterable {
		$standard = [['S', 19, 100000, 19000]];
		$reduced = [['S', 7, 100000, 7000]];
		yield 'the discount as well' => [221480, 4520, [...$standard, ...$reduced], 226000, ['excess' => [-4520, 0]]];
		yield 'never paid' => [0, 0, $standard, 119000, ['excess' => [-119000, 0]]];
		yield 'paid in part, more than received' => [116620, 0, $standard, 119000, ['excess' => [-2380, 0]]];
		yield 'paid in part, more than due' => [116620, 0, $standard, 50000, ['7' => [62262, 4358]]];
		yield 'more than the credit note' => [226000, 0, $standard, 119100, ['7' => [100000, 7000], 'excess' => [-100, 0]]];
		yield 'overpaid, the credit note only' => [230000, 0, $standard, 119000, ['7' => [101770, 7124], '19' => [1770, 336]]];
		yield 'overpaid, all of it' => [230000, 0, [...$standard, ...$reduced], 230000, []];
	}

	/**
	 * No rate can have negative VAT: the customer owes what was paid back too much, and what
	 * was never received has no VAT.
	 *
	 * @param list<array{string, int, int, int}> $credited
	 * @param array<string, array{int, int}> $expected
	 */
	#[DataProvider('refundsThatAreTooHigh')]
	public function testRefundsThatAreTooHigh(int $received, int $discount, array $credited, int $refund, array $expected): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000], ['S', 7, 100000, 7000]]);
		$payments = array_filter([
			['id' => 1, 'document_id' => 1, 'amount' => $received, 'date' => '2026-01-15'],
			['id' => 2, 'document_id' => 1, 'amount' => $discount, 'date' => '2026-01-15', 'discount' => true],
			['id' => 3, 'document_id' => 2, 'amount' => $refund, 'date' => '2026-02-15'],
		], static fn (array $p): bool => $p['amount'] !== 0);
		self::assertEquals($expected, self::sums(PaidTaxes::rows($invoice, [self::document(2, '2026-02-01', $credited)], $payments)));
	}

	public function testRefundsOfTwoCreditNotesThatAreTooHigh(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000]]);
		$credits = [self::document(2, '2026-02-01', [['S', 19, 50000, 9500]]), self::document(3, '2026-03-01', [['S', 19, 50000, 9500]])];
		$payments = [
			['id' => 1, 'document_id' => 1, 'amount' => 116620, 'date' => '2026-01-15'],
			['id' => 2, 'document_id' => 1, 'amount' => 2380, 'date' => '2026-01-15', 'discount' => true],
			['id' => 3, 'document_id' => 2, 'amount' => 59500, 'date' => '2026-02-02'],
			['id' => 4, 'document_id' => 3, 'amount' => 59500, 'date' => '2026-03-02'],
		];
		self::assertSame(['19' => [48000, 9120]], self::sums(PaidTaxes::rows($invoice, [$credits[0]], array_slice($payments, 0, 3))));
		$rows = PaidTaxes::rows($invoice, $credits, $payments);
		self::assertSame(['excess' => [-2380, 0]], self::sums($rows));
		self::assertSame(['excess' => [-2380, 0], '19' => [-48000, -9120]], self::sums(array_filter($rows, static fn (array $r): bool => $r['date'] > '2026-03')));

		// The debit is returned after the refund: nothing is left of the money
		$returned = [['id' => 5, 'document_id' => 1, 'amount' => -116620, 'date' => '2026-04-01'], ['id' => 6, 'document_id' => 1, 'amount' => -2380, 'date' => '2026-04-01', 'discount' => true]];
		self::assertSame(['excess' => [-119000, 0]], self::sums(PaidTaxes::rows($invoice, $credits, [...$payments, ...$returned])));
	}

	/** 226 with 3 % discount: 219.22 are paid, and the VAT of both rates shrinks with it */
	public function testCashDiscountLowersNetAndVat(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 10000, 1900], ['S', 7, 10000, 700]]);
		$payments = [
			['id' => 1, 'document_id' => 1, 'amount' => 21922, 'date' => '2026-01-15'],
			['id' => 2, 'document_id' => 1, 'amount' => 678, 'date' => '2026-01-15', 'discount' => true],
		];
		$rows = PaidTaxes::rows($invoice, [], $payments);
		$sums = self::sums($rows);
		self::assertSame(21922, array_sum(array_map('array_sum', $sums)));
		self::assertEqualsWithDelta(1843, $sums['19'][1], 1);
		self::assertEqualsWithDelta(679, $sums['7'][1], 1);
		self::assertArrayNotHasKey('excess', $sums);

		// The debit is returned: nothing is left of payment and discount
		$payments[] = ['id' => 3, 'document_id' => 1, 'amount' => -21922, 'date' => '2026-01-20'];
		$payments[] = ['id' => 4, 'document_id' => 1, 'amount' => -678, 'date' => '2026-01-20', 'discount' => true];
		self::assertSame([], self::sums(PaidTaxes::rows($invoice, [], $payments)));
		// Paid again in full: the whole invoice counts
		$payments[] = ['id' => 5, 'document_id' => 1, 'amount' => 22600, 'date' => '2026-02-01'];
		self::assertSame(['19' => [10000, 1900], '7' => [10000, 700]], self::sums(PaidTaxes::rows($invoice, [], $payments)));
	}

	/** @return list<array{string, string, int, int}> date, number, base, tax */
	private static function discounts(array $invoice, array $credits, array $payments): array {
		return array_map(static fn (array $r): array => [$r['date'], $r['number'], $r['base'], $r['tax']], PaidTaxes::discountRows($invoice, $credits, $payments));
	}

	/** 1,190 with 23.80 discount: the discount falls away with the credit note over everything, in the period of the credit note */
	public function testDiscountFallsAwayWithTheInvoice(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000]]);
		$payments = [
			['id' => 1, 'document_id' => 1, 'amount' => 116620, 'date' => '2026-01-15'],
			['id' => 2, 'document_id' => 1, 'amount' => 2380, 'date' => '2026-01-15', 'discount' => true],
		];
		$taken = ['2026-01-15', 'D1', 2000, 380];
		self::assertSame([$taken], self::discounts($invoice, [], $payments));
		$full = self::document(2, '2026-03-01', [['S', 19, 100000, 19000]]);
		self::assertSame([$taken, ['2026-03-01', 'D2', -2000, -380]], self::discounts($invoice, [$full], $payments));
		// Half of it: the discount stays. The second half takes it back.
		$half = self::document(2, '2026-02-01', [['S', 19, 50000, 9500]]);
		self::assertSame([$taken], self::discounts($invoice, [$half], $payments));
		self::assertSame([$taken, ['2026-03-01', 'D3', -2000, -380]], self::discounts($invoice, [$half, self::document(3, '2026-03-01', [['S', 19, 50000, 9500]])], $payments));
		// Only 11.90 are left of the invoice, so only that much of the discount
		self::assertSame([$taken, ['2026-03-01', 'D2', -1000, -190]], self::discounts($invoice, [self::document(2, '2026-03-01', [['S', 19, 99000, 18810]])], $payments));

		// The debit is returned after the credit note: both are open in full, in sum nothing changes
		$returned = [...$payments, ['id' => 3, 'document_id' => 1, 'amount' => -116620, 'date' => '2026-04-01'], ['id' => 4, 'document_id' => 1, 'amount' => -2380, 'date' => '2026-04-01', 'discount' => true]];
		self::assertSame([$taken, ['2026-03-01', 'D2', -2000, -380], ['2026-04-01', 'D1', -2000, -380], ['2026-04-01', 'D2', 2000, 380]], self::discounts($invoice, [$full], $returned));
		self::assertSame([$taken, ['2026-04-01', 'D1', -2000, -380]], self::discounts($invoice, [], $returned));

		// Credited on the same day, or with an earlier date: the open items of both need the discount
		foreach (['2026-01-15', '2026-01-12'] as $date) {
			self::assertSame([$taken, ['2026-01-15', 'D2', -2000, -380]], self::discounts($invoice, [self::document(2, $date, [['S', 19, 100000, 19000]])], $payments));
		}

		// By payment: nothing happens on the day of the credit note, the refund of what was received takes everything back
		$rows = PaidTaxes::rows($invoice, [$full], [...$payments, ['id' => 5, 'document_id' => 2, 'amount' => 60000, 'date' => '2026-03-02'], ['id' => 6, 'document_id' => 2, 'amount' => 56620, 'date' => '2026-04-02']]);
		self::assertSame([], self::sums($rows));
		self::assertNotContains('2026-03-01', array_column($rows, 'date'));
	}

	/** The credit note takes back all of one rate: what is kept is only of the other one, and so is the discount */
	public function testDiscountMovesToTheRateThatIsLeft(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000], ['S', 7, 100000, 7000]]);
		$credit = [self::document(2, '2026-02-01', [['S', 19, 100000, 19000]])];
		$payments = [
			['id' => 1, 'document_id' => 1, 'amount' => 221480, 'date' => '2026-01-15'],
			['id' => 2, 'document_id' => 1, 'amount' => 4520, 'date' => '2026-01-15', 'discount' => true],
		];
		$rows = PaidTaxes::discountRows($invoice, $credit, $payments);
		self::assertSame(['7' => [4224, 296]], self::sums($rows));
		self::assertSame(['2026-01-15', '2026-02-01'], array_values(array_unique(array_column($rows, 'date'))));
		// Received 2,214.80, paid back 1,190.00: 1,024.80 at 7 %
		$paid = PaidTaxes::rows($invoice, $credit, [...$payments, ['id' => 3, 'document_id' => 2, 'amount' => 119000, 'date' => '2026-02-05']]);
		self::assertSame(['7' => [95776, 6704]], self::sums($paid));

		// Credited before the payment: the discount is only taken on the rest
		$payments = [
			['id' => 1, 'document_id' => 1, 'amount' => 104860, 'date' => '2026-02-15'],
			['id' => 2, 'document_id' => 1, 'amount' => 2140, 'date' => '2026-02-15', 'discount' => true],
		];
		self::assertSame(['7' => [2000, 140]], self::sums(PaidTaxes::discountRows($invoice, $credit, $payments)));
		self::assertSame(['7' => [98000, 6860]], self::sums(PaidTaxes::rows($invoice, $credit, $payments)));
	}

	public function testDiscountTaxesAddUp(): void {
		$taxes = self::document(1, '2026-01-10', [['S', 20, 3333, 667], ['S', 10, 1111, 111], ['S', 13, 777, 101]])['taxes'];
		foreach ([1, 7, 183, 999] as $amount) {
			$parts = PaidTaxes::discountTaxes($taxes, $amount);
			self::assertSame($amount, array_sum(array_column($parts, 'base')) + array_sum(array_column($parts, 'tax')));
		}
		self::assertSame([], PaidTaxes::discountTaxes([], 5));
	}

	public function testPartialPaymentsAddUpToTheInvoice(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 3333, 633]]);
		$rows = self::rows($invoice, [], [[1, 1322, '2026-01-11'], [1, 1322, '2026-01-12'], [1, 1322, '2026-01-13']]);
		self::assertSame(['19' => [3333, 633]], self::sums($rows));
	}

	/** 1,190 paid with 12 of the 15 the reminders asked for, then 10 more: 3 of them are fees, 7 were paid by mistake */
	public function testReminderFeesHaveNoVat(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000]]) + ['charges' => null, 'claims' => [['date' => '2026-02-01', 'amount' => 500], ['date' => '2026-03-01', 'amount' => 1500]]];
		$payments = [[1, 120200, '2026-03-05'], [1, 1000, '2026-03-10']];
		self::assertSame(['excess' => [1500, 0], '19' => [100588, 19112]], self::sums(self::rows($invoice, [], $payments)));
		$all = array_map(static fn (int $i, array $p): array => ['id' => $i, 'document_id' => 1, 'amount' => $p[1], 'date' => $p[2]], [1, 2, 3], [...$payments, [1, -700, '2026-03-20']]);
		self::assertSame(['surplus' => 700, 'charges' => 1500], PaidTaxes::overpaid($invoice, [], array_slice($all, 0, 2)));
		self::assertSame(['surplus' => 0, 'charges' => 1500], PaidTaxes::overpaid($invoice, [], $all));
		self::assertSame(['2026-03-10' => 112, '2026-03-20' => -112], array_column(PaidTaxes::surplusRows($invoice, [], $all), 'tax', 'date'));
		// Paid before the second reminder: only the first one had asked
		self::assertSame(['surplus' => 700, 'charges' => 500], PaidTaxes::overpaid($invoice, [], [['id' => 1, 'document_id' => 1, 'amount' => 120200, 'date' => '2026-02-10']]));
		self::assertSame(['surplus' => 1200, 'charges' => 0], PaidTaxes::overpaid(['charges' => 0] + $invoice, [], array_slice($all, 0, 1)));
	}

	/** Nothing left to pay after the down payments, and paid all the same: there is no ratio, but a rate */
	public function testSurplusOfAnInvoiceOfNothing(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 20, 0, 0]]);
		self::assertSame(['20' => [10000, 2000]], self::sums(self::rows($invoice, [], [[1, 12000, '2026-01-11']])));
	}

	/** Two payments of 700 on 1,190: the surplus of 210 is turnover like the invoice */
	public function testOverpaymentIsTurnover(): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000]]);
		$rows = self::rows($invoice, [], [[1, 70000, '2026-01-11'], [1, 70000, '2026-01-12']]);
		self::assertSame(['19' => [117647, 22353]], self::sums($rows));
		// A returned direct debit takes the excess back first
		$rows = self::rows($invoice, [], [[1, 70000, '2026-01-11'], [1, 70000, '2026-01-12'], [1, -70000, '2026-01-13']]);
		self::assertSame(array_sum(array_column($rows, 'base')) + array_sum(array_column($rows, 'tax')), 70000);
		self::assertArrayNotHasKey('excess', self::sums($rows));
	}

	/**
	 * Invoice of 1,190 (19 %) from January, or 1,190 + 1,070 (7 %). Payments: document, amount, month, discount.
	 *
	 * @return iterable<string, array{bool, list<array{int, int, string}>, list<array{0: int, 1: int, 2: string, 3?: bool}>, array<string, array<int, array{int, int}>>}> both rates, credit notes (rate, net, month), payments, expected base and VAT by month and rate
	 */
	public static function creditNotesByRefund(): iterable {
		$full = [[19, 100000, '02']];
		yield 'not paid: with the credit note' => [false, $full, [], ['02' => [19 => [-100000, -19000]]]];
		yield 'paid and not paid back: nothing' => [false, $full, [[1, 119000, '01']], []];
		yield 'paid back in two parts' => [false, $full, [[1, 119000, '01'], [2, 59500, '03'], [2, 59500, '04']], ['03' => [19 => [-50000, -9500]], '04' => [19 => [-50000, -9500]]]];
		yield 'half paid: the open half at once' => [false, $full, [[1, 59500, '01'], [2, 59500, '03']], ['02' => [19 => [-50000, -9500]], '03' => [19 => [-50000, -9500]]]];
		yield 'the payment was returned' => [false, $full, [[1, 119000, '01'], [1, -119000, '03']], ['03' => [19 => [-100000, -19000]]]];
		yield 'price reduction set off' => [false, [[19, 10000, '02']], [[1, 107100, '03']], ['02' => [19 => [-10000, -1900]]]];
		yield 'price reduction after the payment' => [false, [[19, 10000, '02']], [[1, 119000, '01'], [2, 11900, '03']], ['03' => [19 => [-10000, -1900]]]];
		yield 'after a cash discount' => [false, $full, [[1, 116620, '01'], [1, 2380, '01', true], [2, 116620, '03']], ['01' => [19 => [-2000, -380]], '03' => [19 => [-98000, -18620]]]];
		yield 'more paid back than due' => [false, $full, [[1, 116620, '01'], [1, 2380, '01', true], [2, 119000, '03']], ['01' => [19 => [-2000, -380]], '03' => [19 => [-98000, -18620]]]];
		yield 'one rate' => [true, [[7, 100000, '02']], [[1, 226000, '01'], [2, 107000, '03']], ['03' => [7 => [-100000, -7000]]]];
		yield 'two credit notes, one paid back' => [true, [[7, 100000, '02'], [19, 100000, '02']], [[1, 226000, '01'], [3, 119000, '03']], ['03' => [19 => [-100000, -19000]]]];
		yield 'both paid back with one of them' => [true, [[7, 100000, '02'], [19, 100000, '02']], [[1, 226000, '01'], [3, 226000, '03']], ['03' => [7 => [-100000, -7000], 19 => [-100000, -19000]]]];
		yield 'the first one was set off' => [true, [[7, 100000, '02'], [19, 100000, '04']], [[1, 119000, '03'], [3, 119000, '05']], ['02' => [7 => [-100000, -7000]], '05' => [19 => [-100000, -19000]]]];
		yield 'paid by mistake after the credit note' => [false, $full, [[1, 119000, '03'], [2, 119000, '04']], ['02' => [19 => [-100000, -19000]], '03' => [19 => [100000, 19000]], '04' => [19 => [-100000, -19000]]]];
	}

	/**
	 * @param list<array{int, int, string}> $credits
	 * @param list<array{0: int, 1: int, 2: string, 3?: bool}> $payments
	 * @param array<string, array<int, array{int, int}>> $expected
	 */
	#[DataProvider('creditNotesByRefund')]
	public function testCreditNoteForAPaidInvoiceCountsWhenRefunded(bool $both, array $credits, array $payments, array $expected): void {
		$invoice = self::document(1, '2026-01-10', [['S', 19, 100000, 19000], ...($both ? [['S', 7, 100000, 7000]] : [])]);
		$credits = array_map(static fn (int $i, array $c): array => self::document($i + 2, "2026-$c[2]-20", [['S', $c[0], $c[1], intdiv($c[1] * $c[0], 100)]]), array_keys($credits), $credits);
		$payments = array_map(static fn (int $i, array $p): array => ['id' => $i + 1, 'document_id' => $p[0], 'amount' => $p[1], 'date' => "2026-$p[2]-25", 'discount' => $p[3] ?? false], array_keys($payments), $payments);
		$sums = [];
		foreach (PaidTaxes::correctionRows($invoice, $credits, $payments) as $r) {
			[$month, $rate] = [substr($r['date'], 5, 2), intdiv($r['rate_e6'], 1000000)];
			$sums[$month][$rate] = [($sums[$month][$rate][0] ?? 0) + $r['base'], ($sums[$month][$rate][1] ?? 0) + $r['tax']];
		}
		foreach ($sums as &$rates) {
			ksort($rates);
		}
		self::assertSame($expected, $sums);
	}

	/** Whatever happens: once everything is settled, it is the invoice less the credit notes and the discount. */
	public function testRefundsAddUpToTheCreditNotes(): void {
		mt_srand(17);
		for ($i = 0; $i < 300; $i++) {
			$invoice = self::document(1, '2026-01-01', [['S', 19, $a = mt_rand(1, 99999), (int)round($a * 0.19)], ['S', 7, $b = mt_rand(1, 99999), (int)round($b * 0.07)]]);
			$credit = self::document(2, '2026-02-01', [['S', 19, $c = mt_rand(0, $a), (int)round($c * 0.19)], ['S', 7, $d = mt_rand(0, $b), (int)round($d * 0.07)]]);
			$paid = mt_rand(0, $invoice['gross']);
			$payments = [['id' => 1, 'document_id' => 1, 'amount' => $paid, 'date' => '2026-01-15']];
			$due = max(0, $paid + $credit['gross'] - $invoice['gross']);
			for ($n = 2; $due > 0; $n++) {
				$part = mt_rand(1, $due);
				$payments[] = ['id' => $n, 'document_id' => 2, 'amount' => $part, 'date' => sprintf('2026-03-%02d', min(28, $n))];
				$due -= $part;
			}
			self::assertEquals(array_filter(['19' => [-$c, -(int)round($c * 0.19)], '7' => [-$d, -(int)round($d * 0.07)]], static fn (array $s): bool => $s !== [0, 0]),
				self::sums(PaidTaxes::correctionRows($invoice, [$credit], $payments)));
		}
	}
}

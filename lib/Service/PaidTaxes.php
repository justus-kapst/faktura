<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Net and VAT contained in the payments of a period, for everything that
 * counts by payment (cash-basis VAT, yearly summary).
 *
 * - A payment is split in the ratio of the invoice. A credit note set off
 *   against the open amount changes that ratio: what it took back is not paid.
 * - The parts are differences of the running total, so the payments of an
 *   invoice never add up to more or less than the invoice itself.
 * - A cash discount is no payment: like a credit note over all rates it lowers
 *   what the invoice is worth. It belongs to what is left of the invoice after
 *   its credit notes and falls away with it, see discountRows().
 * - What was paid beyond the total (dunning fee, overpayment) has no VAT, nor
 *   has what was paid back beyond the money received.
 */
class PaidTaxes {
	/** Category of an amount paid beyond the total of the document */
	public const EXCESS = 'excess';

	public function __construct(
		private DocumentTaxMapper $taxes,
	) {
	}

	/**
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @return list<array{number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, payment_id: ?int}>
	 *                                                                                                                                                 signed, refunds are negative; payment_id is null where a credit note
	 *                                                                                                                                                 changes what was paid before
	 */
	public function between(int $companyId, string $from, string $to): array {
		$rows = [];
		foreach ($this->taxes->findSettlements($companyId, $from, $to) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			foreach (self::rows($invoice, $credits, $payments) as $row) {
				if ($row['date'] >= $from && $row['date'] < $to) {
					$rows[] = $row;
				}
			}
		}
		usort($rows, static fn (array $a, array $b): int => [$a['date'], $a['payment_id'] ?? 0] <=> [$b['date'], $b['payment_id'] ?? 0]);
		return $rows;
	}

	/**
	 * Cash discounts of a period, for the VAT and bookings that go by the
	 * invoice.
	 *
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @return list<array{number: string, date: string, buyer_country: string, customer_id: ?int, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int, document_id: int, invoice_id: int}> see discountRows()
	 */
	public function discounts(int $companyId, string $from, string $to): array {
		$rows = [];
		foreach ($this->taxes->findSettlements($companyId, $from, $to) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			foreach (self::discountRows($invoice, $credits, $payments) as $row) {
				if ($row['date'] >= $from && $row['date'] < $to) {
					$rows[] = $row;
				}
			}
		}
		usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
		return $rows;
	}

	/**
	 * What the cash discounts of an invoice take off its net and VAT, on the
	 * day it changes: when a discount is granted, when it is taken back
	 * (negative), and when a credit note leaves less of the invoice than the
	 * discount. A credit note reports the full amount of what it takes back,
	 * so the discount on it has to be added again. That belongs to the period
	 * of the credit note, earlier ones stay as they were reported (DE § 17
	 * Abs. 1 S. 8, AT § 16 Abs. 1 UStG).
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool}> $payments
	 * @return list<array{number: string, date: string, buyer_country: string, customer_id: ?int, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int, document_id: int, invoice_id: int}> document_id: the credit note that takes the discount back, otherwise the invoice
	 */
	public static function discountRows(array $invoice, array $credits, array $payments): array {
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['id'], $c];
		}
		foreach ($payments as $p) {
			if ($p['discount'] ?? false) {
				// On the same day after the credit notes, as in rows()
				$events[] = [$p['date'], 2, $p['id'], $p];
			}
		}
		sort($events);
		$rows = [];
		$issued = [];
		$granted = 0;
		$before = [];
		foreach ($events as [$date, $kind, , $event]) {
			if ($kind === 0) {
				$issued[] = $event;
			} else {
				$granted += $event['amount'];
			}
			$now = self::discountParts($invoice, $issued, $granted, $before);
			$change = self::difference($now, $before);
			$parts = [[$kind === 0 ? $event : $invoice, $change]];
			if ($kind === 2 && $issued !== [] && array_sum(array_map(self::gross(...), $change)) !== $event['amount']) {
				// Credited already, at least in part. The open item of the invoice needs the whole
				// discount all the same, so the credit note takes it back at once.
				$whole = [];
				foreach (self::discountTaxes($invoice['taxes'], $event['amount']) as $t) {
					$whole[$t['category'] . '|' . $t['rate_e6']] = $t;
				}
				$parts = [[$invoice, $whole], [end($issued), self::difference($change, $whole)]];
			}
			foreach ($parts as [$document, $taxes]) {
				foreach ($taxes as $t) {
					if ($t['base'] !== 0 || $t['tax'] !== 0) {
						$rows[] = ['number' => $document['number'], 'date' => $date, 'buyer_country' => $invoice['buyer_country'],
							'customer_id' => $invoice['customer_id'] ?? null, 'customer' => $invoice['customer'] ?? [],
							'category' => $t['category'], 'rate_e6' => $t['rate_e6'], 'base' => $t['base'], 'tax' => $t['tax'],
							'document_id' => $document['id'], 'invoice_id' => $invoice['id']];
					}
				}
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * @param array<string, array{category: string, rate_e6: int, base: int, tax: int}> $a by category and rate
	 * @param array<string, array{category: string, rate_e6: int, base: int, tax: int}> $b
	 * @return array<string, array{category: string, rate_e6: int, base: int, tax: int}>
	 */
	private static function difference(array $a, array $b): array {
		$result = [];
		foreach ($a + $b as $key => $t) {
			$result[$key] = ['base' => ($a[$key]['base'] ?? 0) - ($b[$key]['base'] ?? 0), 'tax' => ($a[$key]['tax'] ?? 0) - ($b[$key]['tax'] ?? 0)] + $t;
		}
		return $result;
	}

	/** @param array{base: int, tax: int, ...} $t */
	private static function gross(array $t): int {
		return $t['base'] + $t['tax'];
	}

	/**
	 * Net and VAT per rate of the cash discounts that still count: at most what
	 * the credit notes leave of the invoice, and split like it.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits issued so far
	 * @param int $granted gross discounts so far in cents
	 * @param array<string, array{category: string, rate_e6: int, base: int, tax: int}> $before the parts until now
	 * @return array<string, array{category: string, rate_e6: int, base: int, tax: int}>
	 */
	private static function discountParts(array $invoice, array $credits, int $granted, array $before): array {
		$left = [];
		foreach ([$invoice, ...$credits] as $i => $document) {
			foreach ($document['taxes'] as $t) {
				$key = $t['category'] . '|' . $t['rate_e6'];
				$left[$key] ??= ['category' => $t['category'], 'rate_e6' => $t['rate_e6'], 'base' => 0, 'tax' => 0];
				$left[$key]['base'] += $i === 0 ? $t['base'] : -$t['base'];
				$left[$key]['tax'] += $i === 0 ? $t['tax'] : -$t['tax'];
			}
		}
		$amount = max(0, min($granted, array_sum(array_map(self::gross(...), $left))));
		$fits = array_sum(array_map(self::gross(...), $before)) === $amount;
		foreach ($before as $key => $part) {
			$fits = $fits && self::gross($part) * self::gross($left[$key]) >= 0 && abs(self::gross($part)) <= abs(self::gross($left[$key]));
		}
		// Not split anew without need: rounding would move single cents to a later period
		return $fits ? $before : array_combine(array_keys($left), self::discountTaxes(array_values($left), $amount));
	}

	/**
	 * All rows of one invoice with its credit notes.
	 *
	 * @param array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>} $invoice
	 * @param list<array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>}> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool}> $payments of all of them
	 * @return list<array{number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, payment_id: ?int}>
	 */
	public static function rows(array $invoice, array $credits, array $payments): array {
		$numbers = array_column([$invoice, ...$credits], 'number', 'id');
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['id'], $c['id'], 0];
		}
		foreach ($payments as $p) {
			// A discount is taken with the payment of the same day, not before it
			$events[] = [$p['date'], ($p['discount'] ?? false) ? 2 : 1, $p['id'], $p['document_id'], $p['amount']];
		}
		sort($events);

		$paid = [];
		$issued = [];
		$granted = 0;
		$discount = [];
		$before = [];
		$rows = [];
		foreach ($events as [$date, $kind, $id, $documentId, $amount]) {
			if ($kind === 1) {
				$paid[$documentId] = ($paid[$documentId] ?? 0) + $amount;
			} elseif ($kind === 2) {
				$granted += $amount;
			} else {
				$issued[$documentId] = true;
			}
			$discount = self::discountParts($invoice, array_values(array_filter($credits, static fn (array $c): bool => isset($issued[$c['id']]))), $granted, $discount);
			$now = self::settled($invoice, array_values(array_filter($credits, static fn (array $c): bool => isset($issued[$c['id']]) || isset($paid[$c['id']]))), $paid, array_values($discount));
			foreach ($now as $key => $sum) {
				[$base, $tax] = [$sum[0] - ($before[$key][0] ?? 0), $sum[1] - ($before[$key][1] ?? 0)];
				if ($base === 0 && $tax === 0) {
					continue;
				}
				[$category, $rate] = explode('|', $key);
				$rows[] = ['number' => $numbers[$documentId], 'date' => $date, 'buyer_country' => $invoice['buyer_country'], 'category' => $category,
					'rate_e6' => (int)$rate, 'base' => $base, 'tax' => $tax, 'payment_id' => $kind === 1 ? $id : null,
					'prepayment' => $invoice['prepayment'] ?? false, 'customer_id' => $invoice['customer_id'] ?? null, 'customer' => $invoice['customer'] ?? [], 'document_id' => $documentId, 'invoice_id' => $invoice['id']];
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * Net and VAT in a cash discount, per VAT line given. The parts
	 * add up to the discount: rounding differences go to the largest line.
	 *
	 * @param list<array{category: string, rate_e6: int, base: int, tax: int}> $taxes of the invoice, or of what is left of it
	 * @param int $amount gross discount in cents
	 * @return list<array{category: string, rate_e6: int, base: int, tax: int}>
	 */
	public static function discountTaxes(array $taxes, int $amount): array {
		$gross = array_sum(array_map(static fn (array $t): int => $t['base'] + $t['tax'], $taxes));
		$parts = [];
		$rest = $amount;
		$largest = 0;
		foreach ($taxes as $i => $t) {
			$tax = self::share($t['tax'], $amount, $gross);
			$base = self::share($t['base'] + $t['tax'], $amount, $gross) - $tax;
			$parts[$i] = ['category' => $t['category'], 'rate_e6' => $t['rate_e6'], 'base' => $base, 'tax' => $tax];
			$rest -= $base + $tax;
			if (abs($t['base']) > abs($taxes[$largest]['base'])) {
				$largest = $i;
			}
		}
		if ($parts !== []) {
			$parts[$largest]['base'] += $rest;
		}
		return $parts;
	}

	/**
	 * Net and VAT received so far, per category and rate.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits issued so far
	 * @param array<int, int> $paid by document id
	 * @param list<array{category: string, rate_e6: int, base: int, tax: int}> $discount see discountParts()
	 * @return array<string, array{int, int}>
	 */
	private static function settled(array $invoice, array $credits, array $paid, array $discount): array {
		$received = $paid[$invoice['id']] ?? 0;
		$sums = [self::EXCESS . '|0' => [max(0, $received - $invoice['gross']), 0]];
		$remaining = [];
		foreach ($invoice['taxes'] as $t) {
			$key = $t['category'] . '|' . $t['rate_e6'];
			$sums[$key] = [0, 0];
			$remaining[$key] = [$t['base'], $t['tax']];
		}
		$refunds = [];
		foreach ($credits as $c) {
			$refunds[$c['id']] = min($paid[$c['id']] ?? 0, $c['gross']);
			$sums[self::EXCESS . '|0'][0] -= ($paid[$c['id']] ?? 0) - $refunds[$c['id']];
		}
		$total = $invoice['gross'];
		// The discount first: a credit note is only set off against what the customer still owes
		$discount = ['id' => 0, 'gross' => array_sum(array_column($discount, 'base')) + array_sum(array_column($discount, 'tax')), 'taxes' => $discount];
		$kept = $received - array_sum($refunds);
		if ($kept < max(0, $total - $discount['gross'] - array_sum(array_column($credits, 'gross')))) {
			// Paid back more than was due: the customer owes that part again, so only the money kept
			// is split over what is left of the invoice. Beyond all that was received there is no VAT.
			$sums[self::EXCESS . '|0'][0] += min(0, $kept);
			$received = max(0, $kept);
			$refunds = [];
		}
		$open = max(0, $total - $received);
		foreach ([$discount, ...$credits] as $c) {
			$refunded = $refunds[$c['id']] ?? 0;
			// The part not paid back is set off against what is still open
			$setOff = min($open, $c['gross'] - $refunded);
			$open -= $setOff;
			$total -= $setOff;
			foreach ($c['taxes'] as $t) {
				$key = $t['category'] . '|' . $t['rate_e6'];
				foreach ([$t['base'], $t['tax']] as $i => $value) {
					$part = self::share($value, $setOff, $c['gross']);
					$remaining[$key][$i] = ($remaining[$key][$i] ?? 0) - $part;
					$sums[$key][$i] = ($sums[$key][$i] ?? 0) - (self::share($value, $setOff + $refunded, $c['gross']) - $part);
				}
			}
		}
		foreach ($remaining as $key => $amounts) {
			foreach ($amounts as $i => $value) {
				$sums[$key][$i] += self::share($value, min($received, $total), $total);
			}
		}
		return $sums;
	}

	private static function share(int $amount, int $part, int $whole): int {
		if ($whole === 0) {
			return 0;
		}
		return BigDecimal::of($amount)->multipliedBy($part)->dividedBy($whole, 0, RoundingMode::HALF_UP)->toInt();
	}
}

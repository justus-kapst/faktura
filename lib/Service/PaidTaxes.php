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
 * - What was written off as uncollectible is treated like a cash discount where
 *   the VAT goes by the invoice (DE § 17 Abs. 2 Nr. 1, AT § 16 Abs. 3 Z 1 UStG),
 *   and is taken back when the customer pays after all. Where it goes by the
 *   payment it changes nothing.
 * - What was paid beyond the total by mistake is turnover as well, at the rates
 *   of the invoice, until it is paid back (DE UStAE 10.1 Abs. 3 S. 6, AT UStR
 *   Rz 651). Reminder fees and default interest are damages without VAT. So is
 *   what was paid back beyond the money received.
 */
class PaidTaxes {
	/** Category of reminder fees and interest paid with the document, and of money paid back beyond what was received */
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
	 * @return list<array{number: string, date: string, buyer_country: string, customer_id: ?int, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int, document_id: int, invoice_id: int, write_off: bool}> see discountRows()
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
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @return list<array{number: string, date: string, buyer_country: string, customer_id: ?int, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int, document_id: int, invoice_id: int, write_off: bool}> document_id: the credit note that takes the discount back, otherwise the invoice; write_off: not a discount but uncollectible, negative when it is paid after all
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
		$granted = $lost = 0;
		$before = [];
		foreach ($events as [$date, $kind, , $event]) {
			if ($kind === 0) {
				$issued[] = $event;
			} else {
				$granted += $event['amount'];
				$lost += ($event['write_off'] ?? false) ? $event['amount'] : 0;
			}
			$writeOff = $kind === 0 ? $lost > 0 : ($event['write_off'] ?? false);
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
							'document_id' => $document['id'], 'invoice_id' => $invoice['id'], 'write_off' => $writeOff];
					}
				}
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * What invoices are still worth beyond what was paid, at the start of a
	 * day: the turnover that is left when their VAT stops to go by the payment.
	 *
	 * @param string $day Y-m-d
	 * @param callable(array<string, mixed>): bool $applies
	 * @return list<array{type: string, number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, prepayment: bool, document_id: int, invoice_id: int}>
	 */
	public function openOn(int $companyId, string $day, callable $applies): array {
		$rows = [];
		foreach ($this->taxes->findSettlementsBefore($companyId, $day) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			foreach (self::openRows($invoice, $credits, $payments, $day) as $row) {
				if ($applies($row)) {
					$rows[] = $row;
				}
			}
		}
		return $rows;
	}

	/**
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool}> $payments
	 * @return list<array{type: string, number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, prepayment: bool, document_id: int, invoice_id: int}>
	 */
	public static function openRows(array $invoice, array $credits, array $payments, string $day): array {
		$parts = array_map(static fn (array $t): array => [1, $t], $invoice['taxes']);
		foreach ($credits as $c) {
			foreach ($c['date'] < $day ? $c['taxes'] : [] as $t) {
				$parts[] = [-1, $t];
			}
		}
		foreach ([[-1, self::discountRows(...)], [1, self::surplusRows(...)], [-1, self::rows(...)]] as [$sign, $rowsOf]) {
			foreach ($rowsOf($invoice, $credits, $payments) as $t) {
				if ($t['date'] < $day && $t['category'] !== self::EXCESS) {
					$parts[] = [$sign, $t];
				}
			}
		}
		$open = [];
		foreach ($parts as [$sign, $t]) {
			$key = $t['category'] . '|' . $t['rate_e6'];
			$open[$key] ??= ['type' => 'open', 'number' => $invoice['number'], 'date' => $day, 'buyer_country' => $invoice['buyer_country'], 'category' => $t['category'],
				'rate_e6' => $t['rate_e6'], 'base' => 0, 'tax' => 0, 'prepayment' => false, 'document_id' => $invoice['id'], 'invoice_id' => $invoice['id']];
			$open[$key]['base'] += $sign * $t['base'];
			$open[$key]['tax'] += $sign * $t['tax'];
		}
		return array_values(array_filter($open, static fn (array $t): bool => $t['base'] !== 0 || $t['tax'] !== 0));
	}

	/**
	 * What was paid beyond the invoices, for the VAT that goes by the invoice.
	 *
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @return list<array<string, mixed>> see surplusRows()
	 */
	public function surplus(int $companyId, string $from, string $to): array {
		$rows = [];
		foreach ($this->taxes->findSettlements($companyId, $from, $to) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			foreach (self::surplusRows($invoice, $credits, $payments) as $row) {
				if ($row['date'] >= $from && $row['date'] < $to) {
					$rows[] = $row;
				}
			}
		}
		usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
		return $rows;
	}

	/**
	 * What was paid beyond an invoice until now, in cents.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @return array{surplus: int, charges: int} surplus: paid by mistake; charges: reminder fees and interest
	 */
	public static function overpaid(array $invoice, array $credits, array $payments): array {
		$steps = self::steps($invoice, $credits, $payments);
		$last = end($steps);
		return $last === false ? ['surplus' => 0, 'charges' => 0] : ['surplus' => $last['surplus'], 'charges' => $last['charges']];
	}

	/**
	 * Net and VAT of what was paid beyond the invoice, on the day it changes:
	 * with the payment, and negative when it is paid back.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @return list<array{type: string, number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, prepayment: bool, document_id: int, invoice_id: int}>
	 */
	public static function surplusRows(array $invoice, array $credits, array $payments): array {
		$rows = [];
		$before = [];
		foreach (self::steps($invoice, $credits, $payments) as $step) {
			$now = self::surplusTaxes($invoice['taxes'], $step['surplus']);
			foreach (self::difference($now, $before) as $t) {
				if ($t['base'] !== 0 || $t['tax'] !== 0) {
					$rows[] = ['type' => 'surplus', 'number' => $invoice['number'], 'date' => $step['date'], 'buyer_country' => $invoice['buyer_country'],
						'prepayment' => $invoice['prepayment'] ?? false, 'document_id' => $invoice['id'], 'invoice_id' => $invoice['id']] + $t;
				}
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * What was paid beyond the invoice after each event. Unlike in rows(), a
	 * cash discount counts as paid: here it has lowered the invoice already.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @return list<array{date: string, surplus: int, charges: int}>
	 */
	private static function steps(array $invoice, array $credits, array $payments): array {
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['id'], $c['id'], 0];
		}
		foreach (self::withoutWriteOffs($payments) as $p) {
			$events[] = [$p['date'], ($p['discount'] ?? false) ? 2 : 1, $p['id'], $p['document_id'], $p['amount']];
		}
		sort($events);
		$paid = $issued = $discount = $steps = [];
		$granted = 0;
		$over = ['excess' => 0, 'surplus' => 0, 'charges' => 0];
		foreach ($events as [$date, $kind, , $documentId, $amount]) {
			if ($kind === 0) {
				$issued[$documentId] = true;
			} elseif ($kind === 1) {
				$paid[$documentId] = ($paid[$documentId] ?? 0) + $amount;
			} else {
				$granted += $amount;
			}
			$discount = self::discountParts($invoice, array_values(array_filter($credits, static fn (array $c): bool => isset($issued[$c['id']]))), $granted, $discount);
			$excess = max(0, ($paid[$invoice['id']] ?? 0) + array_sum(array_map(self::gross(...), $discount)) - $invoice['gross']);
			foreach ($credits as $c) {
				$excess -= max(0, ($paid[$c['id']] ?? 0) - $c['gross']);
			}
			$over = self::withoutCharges($invoice, $excess, $over, $date);
			$steps[] = ['date' => $date, 'surplus' => $over['surplus'], 'charges' => $over['charges']];
		}
		return $steps;
	}

	/**
	 * Divides what was paid beyond the invoice into reminder fees and interest,
	 * and the rest. Without a choice of the user, the fees are what the
	 * reminders had asked for on the day of the payment. Money paid back lowers
	 * the rest first.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param int $excess paid beyond the invoice in all
	 * @param array{excess: int, surplus: int, charges: int} $before
	 * @return array{excess: int, surplus: int, charges: int}
	 */
	private static function withoutCharges(array $invoice, int $excess, array $before, string $date): array {
		$excess = max(0, $excess);
		if (($invoice['charges'] ?? null) !== null) {
			$charges = min($excess, $invoice['charges']);
		} else {
			$claimed = 0;
			foreach ($invoice['claims'] ?? [] as $claim) {
				if ($claim['date'] <= $date) {
					$claimed = $claim['amount'];
				}
			}
			$more = max(0, min($excess - $before['excess'], $claimed - $before['charges']));
			$charges = min($excess, $before['charges'] + $more);
		}
		return ['excess' => $excess, 'surplus' => $excess - $charges, 'charges' => $charges];
	}

	/**
	 * Net and VAT of a surplus, split like the invoice.
	 *
	 * @param list<array{category: string, rate_e6: int, base: int, tax: int}> $taxes of the invoice
	 * @return array<string, array{category: string, rate_e6: int, base: int, tax: int}> by category and rate
	 */
	private static function surplusTaxes(array $taxes, int $amount): array {
		if ($amount === 0 || $taxes === []) {
			return [];
		}
		if (array_sum(array_map(self::gross(...), $taxes)) > 0) {
			$parts = self::discountTaxes($taxes, $amount);
		} else {
			// Nothing left to pay after the down payments: there is no ratio, so the highest rate
			usort($taxes, static fn (array $a, array $b): int => $b['rate_e6'] <=> $a['rate_e6']);
			$tax = self::share($taxes[0]['rate_e6'], $amount, 100000000 + $taxes[0]['rate_e6']);
			$parts = [['base' => $amount - $tax, 'tax' => $tax] + $taxes[0]];
		}
		$result = [];
		foreach ($parts as $t) {
			$result[$t['category'] . '|' . $t['rate_e6']] = $t;
		}
		return $result;
	}

	/**
	 * Credit notes and cash discounts of a period where the VAT goes by the
	 * invoice, but what was paid already only counts when it is paid back, see
	 * correctionRows(). Without down payments, whose VAT goes by the payment.
	 *
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @param callable(array<string, mixed>): bool $applies see DownPaymentPeriods::countsWhenRefunded()
	 * @return array{rows: list<array<string, mixed>>, pending: list<array{number: string, date: string, amount: int, taxes: list<array<string, mixed>>}>} pending: credit notes of the period with the cents that were still to be paid back at its end and do not count yet
	 */
	public function corrections(int $companyId, string $from, string $to, callable $applies): array {
		$result = ['rows' => [], 'pending' => []];
		foreach ($this->taxes->findSettlements($companyId, $from, $to) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			if ($invoice['prepayment']) {
				continue;
			}
			foreach (self::correctionRows($invoice, $credits, $payments) as $row) {
				if ($row['date'] >= $from && $row['date'] < $to && $applies($row)) {
					$result['rows'][] = $row;
				}
			}
			$until = date('Y-m-d', (int)strtotime($to . ' -1 day'));
			$pending = self::corrected($invoice, $credits, $payments, self::discountRows($invoice, $credits, $payments), $until)['pending'];
			foreach ($credits as $c) {
				$taxes = array_values(array_filter(array_map(static fn (array $t): array => ['buyer_country' => $invoice['buyer_country'], 'invoice_id' => $invoice['id']] + $t, $c['taxes']), $applies));
				if ($c['date'] >= $from && ($pending[$c['id']] ?? 0) > 0 && $taxes !== []) {
					$result['pending'][] = ['number' => $c['number'], 'date' => $c['date'], 'amount' => $pending[$c['id']], 'taxes' => $taxes];
				}
			}
		}
		usort($result['rows'], static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
		usort($result['pending'], static fn (array $a, array $b): int => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
		return $result;
	}

	/**
	 * What credit notes and cash discounts change of the net and VAT of an
	 * invoice, with the day it counts: a credit note lowers what is still open
	 * at once, and what was paid already when it is paid back (DE, see
	 * CountryModule::correctsVatWhenRefunded()).
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @return list<array{type: string, number: string, date: string, issued: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, document_id: int, invoice_id: int}> signed: lower turnover is negative
	 */
	public static function correctionRows(array $invoice, array $credits, array $payments): array {
		$discounts = self::discountRows($invoice, $credits, $payments);
		$days = array_unique([...array_column($credits, 'date'), ...array_column($payments, 'date')]);
		sort($days);
		$documents = array_column([$invoice, ...$credits], null, 'id');
		$before = [];
		$rows = [];
		foreach ($days as $day) {
			$now = self::corrected($invoice, $credits, $payments, $discounts, $day)['parts'];
			foreach ($now as $id => $parts) {
				foreach (self::difference($before[$id] ?? [], $parts) as $t) {
					if ($t['base'] !== 0 || $t['tax'] !== 0) {
						$rows[] = ['type' => $id === $invoice['id'] ? 'discount' : 'credit_note', 'number' => $documents[$id]['number'], 'date' => $day, 'issued' => $documents[$id]['date'],
							'buyer_country' => $invoice['buyer_country'], 'document_id' => $id, 'invoice_id' => $invoice['id']] + $t;
					}
				}
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * What was taken off the invoice until the end of a day, per document that
	 * did it, and what of its credit notes is still to be paid back.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments
	 * @param list<array<string, mixed>> $discounts see discountRows()
	 * @return array{parts: array<int, array<string, array{category: string, rate_e6: int, base: int, tax: int}>>, pending: array<int, int>} by document id; parts by category and rate
	 */
	private static function corrected(array $invoice, array $credits, array $payments, array $discounts, string $day): array {
		$parts = [$invoice['id'] => []];
		foreach ($credits as $c) {
			if ($c['date'] <= $day) {
				$parts[$c['id']] = [];
				foreach ($c['taxes'] as $t) {
					$parts[$c['id']][$t['category'] . '|' . $t['rate_e6']] = $t;
				}
			}
		}
		foreach ($discounts as $t) {
			if ($t['date'] <= $day) {
				// Negative for the credit note that takes the discount back: it is worth less
				$key = $t['category'] . '|' . $t['rate_e6'];
				$part = $parts[$t['document_id']][$key] ?? ['category' => $t['category'], 'rate_e6' => $t['rate_e6'], 'base' => 0, 'tax' => 0];
				$parts[$t['document_id']][$key] = ['base' => $part['base'] + $t['base'], 'tax' => $part['tax'] + $t['tax']] + $part;
			}
		}
		$paid = [];
		foreach ($payments as $p) {
			if ($p['date'] <= $day && !($p['discount'] ?? false)) {
				$paid[$p['document_id']] = ($paid[$p['document_id']] ?? 0) + $p['amount'];
			}
		}
		$worth = array_map(static fn (array $taxes): int => array_sum(array_map(self::gross(...), $taxes)), $parts);
		$received = min($paid[$invoice['id']] ?? 0, $invoice['gross']);
		$left = $invoice['gross'] - $worth[$invoice['id']];
		$tooMuch = max(0, $received - max(0, $left));
		$pending = [];
		$surplus = 0;
		foreach ($worth as $id => $gross) {
			if ($id === $invoice['id']) {
				continue;
			}
			// To be paid back because of this credit note, less what was
			$left -= $gross;
			$now = max(0, $received - max(0, $left));
			$open = $now - $tooMuch - ($paid[$id] ?? 0);
			$tooMuch = $now;
			$pending[$id] = max(0, $open);
			$surplus += max(0, -$open);
		}
		foreach ($pending as $id => $amount) {
			// Paid back with another credit note of the same invoice
			$other = min($surplus, $amount);
			$surplus -= $other;
			$pending[$id] = $amount - $other;
			$waiting = [];
			foreach (self::discountTaxes(array_values($parts[$id]), $pending[$id]) as $t) {
				$waiting[$t['category'] . '|' . $t['rate_e6']] = $t;
			}
			$parts[$id] = self::difference($parts[$id], $waiting);
		}
		return ['parts' => $parts, 'pending' => $pending];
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
	 * @param array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>, charges?: ?int, claims?: list<array{date: string, amount: int}>} $invoice charges: reminder fees and interest among the money, null: as claimed; claims: fees and interest the reminders asked for in all, by their day
	 * @param list<array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>}> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount?: bool, write_off?: bool}> $payments of all of them
	 * @return list<array{number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, payment_id: ?int}>
	 */
	public static function rows(array $invoice, array $credits, array $payments): array {
		$numbers = array_column([$invoice, ...$credits], 'number', 'id');
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['id'], $c['id'], 0];
		}
		foreach (self::withoutWriteOffs($payments) as $p) {
			// A discount is taken with the payment of the same day, not before it
			$events[] = [$p['date'], ($p['discount'] ?? false) ? 2 : 1, $p['id'], $p['document_id'], $p['amount']];
		}
		sort($events);

		$paid = [];
		$issued = [];
		$granted = 0;
		$discount = [];
		$before = [];
		$over = ['excess' => 0, 'surplus' => 0, 'charges' => 0];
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
			$over = self::withoutCharges($invoice, $now[self::EXCESS . '|0'][0], $over, $date);
			foreach (self::surplusTaxes($invoice['taxes'], $over['surplus']) as $key => $t) {
				// Of its own, so that it is neither booked as revenue nor mixed with the invoice
				$now[$key . '|surplus'] = [$t['base'], $t['tax']];
				$now[self::EXCESS . '|0'][0] -= $t['base'] + $t['tax'];
			}
			foreach ($now + array_map(static fn (): array => [0, 0], $before) as $key => $sum) {
				[$base, $tax] = [$sum[0] - ($before[$key][0] ?? 0), $sum[1] - ($before[$key][1] ?? 0)];
				if ($base === 0 && $tax === 0) {
					continue;
				}
				[$category, $rate, $surplus] = [...explode('|', $key), ''];
				$rows[] = ['number' => $numbers[$documentId], 'date' => $date, 'buyer_country' => $invoice['buyer_country'], 'category' => $category,
					'rate_e6' => (int)$rate, 'base' => $base, 'tax' => $tax, 'surplus' => $surplus !== '', 'payment_id' => $kind === 1 ? $id : null,
					'prepayment' => $invoice['prepayment'] ?? false, 'customer_id' => $invoice['customer_id'] ?? null, 'customer' => $invoice['customer'] ?? [], 'document_id' => $documentId, 'invoice_id' => $invoice['id']];
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * What counts by payment does not know them: the money was never there.
	 *
	 * @param list<array<string, mixed>> $payments see rows()
	 * @return array<array<string, mixed>>
	 */
	private static function withoutWriteOffs(array $payments): array {
		return array_filter($payments, static fn (array $p): bool => !($p['write_off'] ?? false));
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

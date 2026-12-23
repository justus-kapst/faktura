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
 * - What was paid beyond the total (dunning fee, overpayment) has no VAT.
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
	 * All rows of one invoice with its credit notes.
	 *
	 * @param array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>} $invoice
	 * @param list<array{id: int, number: string, date: string, gross: int, buyer_country: string, taxes: list<array{category: string, rate_e6: int, base: int, tax: int}>}> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string}> $payments of all of them
	 * @return list<array{number: string, date: string, buyer_country: string, category: string, rate_e6: int, base: int, tax: int, payment_id: ?int}>
	 */
	public static function rows(array $invoice, array $credits, array $payments): array {
		$numbers = array_column([$invoice, ...$credits], 'number', 'id');
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['id'], $c['id'], 0];
		}
		foreach ($payments as $p) {
			$events[] = [$p['date'], 1, $p['id'], $p['document_id'], $p['amount']];
		}
		sort($events);

		$paid = [];
		$issued = [];
		$before = [];
		$rows = [];
		foreach ($events as [$date, $isPayment, $id, $documentId, $amount]) {
			if ($isPayment === 1) {
				$paid[$documentId] = ($paid[$documentId] ?? 0) + $amount;
			} else {
				$issued[$documentId] = true;
			}
			$now = self::settled($invoice, array_values(array_filter($credits, static fn (array $c): bool => isset($issued[$c['id']]) || isset($paid[$c['id']]))), $paid);
			foreach ($now as $key => $sum) {
				[$base, $tax] = [$sum[0] - ($before[$key][0] ?? 0), $sum[1] - ($before[$key][1] ?? 0)];
				if ($base === 0 && $tax === 0) {
					continue;
				}
				[$category, $rate] = explode('|', $key);
				$rows[] = ['number' => $numbers[$documentId], 'date' => $date, 'buyer_country' => $invoice['buyer_country'], 'category' => $category,
					'rate_e6' => (int)$rate, 'base' => $base, 'tax' => $tax, 'payment_id' => $isPayment === 1 ? $id : null];
			}
			$before = $now;
		}
		return $rows;
	}

	/**
	 * Net and VAT received so far, per category and rate.
	 *
	 * @param array<string, mixed> $invoice see rows()
	 * @param list<array<string, mixed>> $credits issued so far
	 * @param array<int, int> $paid by document id
	 * @return array<string, array{int, int}>
	 */
	private static function settled(array $invoice, array $credits, array $paid): array {
		$received = $paid[$invoice['id']] ?? 0;
		$sums = [self::EXCESS . '|0' => [max(0, $received - $invoice['gross']), 0]];
		$remaining = [];
		foreach ($invoice['taxes'] as $t) {
			$key = $t['category'] . '|' . $t['rate_e6'];
			$sums[$key] = [0, 0];
			$remaining[$key] = [$t['base'], $t['tax']];
		}
		$total = $invoice['gross'];
		$open = max(0, $total - $received);
		foreach ($credits as $c) {
			$refunded = $paid[$c['id']] ?? 0;
			$sums[self::EXCESS . '|0'][0] -= max(0, $refunded - $c['gross']);
			$refunded = min($refunded, $c['gross']);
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

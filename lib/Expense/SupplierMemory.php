<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;

/**
 * Applies what a person entered for the last receipt of the same supplier
 * to the suggestion for a new one ("learning per supplier").
 *
 * - Name, country and payment method: from the checked expense, because a
 *   guessed name from a PDF text is often wrong. An e-invoice keeps its own
 *   name (it is exact) and only gets empty fields filled.
 * - Lines of a guessed suggestion (one gross amount): category, VAT rate,
 *   private share, deductibility and description of the checked lines. With
 *   several checked lines the new total is split in their proportion, e.g.
 *   a phone bill split into "phone" and "internet" every month.
 * - Lines of an e-invoice: their amounts and rates stay; category, private
 *   share and deductibility are taken when the checked expense used one
 *   category only.
 *
 * The suggestion gets the warning "learned" so the editor can say where the
 * values come from.
 */
final class SupplierMemory {
	/**
	 * @param array<string, mixed> $suggestion of ReceiptTextParser or InboundInvoiceReader
	 * @param list<ExpenseLine> $lines of $checked
	 * @return array<string, mixed>
	 */
	public static function apply(array $suggestion, Expense $checked, array $lines): array {
		$guessed = in_array('guessed', $suggestion['warnings'] ?? [], true);
		if ($guessed || ($suggestion['supplierName'] ?? '') === '') {
			$suggestion['supplierName'] = $checked->getSupplierName() ?: ($suggestion['supplierName'] ?? null);
		}
		$suggestion['supplierCountry'] ??= $checked->getSupplierCountry();
		$suggestion['paymentMethod'] ??= $checked->getPaymentMethod();
		if ($lines === []) {
			$suggestion['warnings'][] = 'learned';
			return $suggestion;
		}

		$current = $suggestion['lines'] ?? [];
		if ($guessed && count($current) <= 1) {
			$total = $current[0]['amount'] ?? null;
			$guessedRate = $current[0]['vatRate'] ?? '0';
			$suggestion['lines'] = self::split($lines, is_string($total) ? $total : null, count($lines) === 1 && $guessedRate !== '0' ? $guessedRate : null);
			$suggestion['amountsAreGross'] = true;
			// A split by the checked lines covers the several rates
			if (count($lines) > 1) {
				$suggestion['warnings'] = array_values(array_diff($suggestion['warnings'] ?? [], ['several_rates']));
			}
		} else {
			$categories = array_unique(array_map(fn (ExpenseLine $l) => $l->getCategory(), $lines));
			if (count($categories) === 1) {
				$model = $lines[0];
				foreach ($current as $i => $line) {
					$current[$i] = $line + ['privatePercent' => self::decimal($model->getPrivatePercentE6()), 'deductible' => $model->getDeductible() ?? true];
					if (($line['category'] ?? 'other') === 'other') {
						$current[$i]['category'] = $model->getCategory();
					}
				}
				$suggestion['lines'] = $current;
			}
		}
		$suggestion['warnings'][] = 'learned';
		return $suggestion;
	}

	/**
	 * The checked lines with the new gross total split in their proportion;
	 * the last line takes the rounding rest. Without a total the amounts stay
	 * empty, so the editor shows the lines to fill in.
	 *
	 * @param list<ExpenseLine> $lines
	 * @return list<array<string, mixed>>
	 */
	private static function split(array $lines, ?string $total, ?string $rate): array {
		$cents = $total !== null ? (int)round((float)$total * 100) : null;
		$weights = array_map(fn (ExpenseLine $l) => max(0, $l->getNet() + $l->getTax()), $lines);
		$sum = array_sum($weights);
		$out = [];
		$left = $cents;
		foreach ($lines as $i => $line) {
			$amount = '';
			if ($cents !== null) {
				$part = $i === count($lines) - 1 ? $left : ($sum > 0 ? intdiv($cents * $weights[$i], $sum) : 0);
				$left -= $part;
				$amount = sprintf('%s%d.%02d', $part < 0 ? '-' : '', intdiv(abs($part), 100), abs($part) % 100);
			}
			$out[] = [
				'amount' => $amount,
				'vatRate' => $rate ?? self::decimal($line->getVatRateE6()),
				'category' => $line->getCategory(),
				'description' => (string)($line->getDescription() ?? ''),
				'privatePercent' => self::decimal($line->getPrivatePercentE6()),
				'deductible' => $line->getDeductible() ?? true,
			];
		}
		return $out;
	}

	/** 20000000 → "20", 5500000 → "5.5" */
	private static function decimal(int $e6): string {
		$value = sprintf('%s%d.%06d', $e6 < 0 ? '-' : '', intdiv(abs($e6), 1000000), abs($e6) % 1000000);
		return rtrim(rtrim($value, '0'), '.');
	}
}

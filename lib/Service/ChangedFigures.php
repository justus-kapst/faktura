<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\DocumentTaxMapper;

/**
 * Periods that were over before the update after release 0.12.0 and show
 * other figures since then, because credit notes, refunds and what was paid
 * beyond an invoice are calculated in another way. They may have been filed with the old figures.
 *
 * Only what was recorded before the update counts, so the old and the new
 * calculation are compared for the same documents and payments.
 */
class ChangedFigures {
	/**
	 * App config with the Unix time of the update, set by the migration. Every
	 * company has its own copy (Company::figuresChangedAt): one restored from
	 * a backup of version 0.12 brings its old figures along.
	 */
	public const SINCE = 'figures_changed_at';

	public function __construct(
		private DocumentTaxMapper $taxes,
		private CompanyMapper $companies,
	) {
	}

	/**
	 * @param string $from first day, Y-m-d
	 * @param string $until last day, Y-m-d
	 * @param ?callable(array<string, mixed>): bool $byInvoice whether the VAT of a row of PaidTaxes counts by the invoice; null for the yearly summary, where everything counts by payment
	 * @param ?callable(array<string, mixed>): bool $whenRefunded see DownPaymentPeriods::countsWhenRefunded(); null: never, as in the export
	 * @param ?callable(array<string, mixed>): bool $reported whether a row has a field in the return; null: all count
	 * @return ?array{since: int, documents: list<array{invoice: string, creditNotes: list<string>}>} null without a change
	 */
	public function find(int $companyId, string $from, string $until, ?callable $byInvoice, ?callable $whenRefunded = null, ?callable $reported = null): ?array {
		$whenRefunded ??= static fn (array $r): bool => false;
		$since = $this->companies->find($companyId)->getFiguresChangedAt() ?? 0;
		if ($since === 0 || $until >= LocalDate::ofTimestamp($since)) {
			return null;
		}
		$documents = [];
		$old = static fn (array $record): bool => $record['booked_at'] < $since;
		foreach ($this->taxes->findSettlements($companyId, $from, LocalDate::dayAfter($until)) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			// Without VAT the split does not matter for the yearly summary
			if (!$old($invoice) || ($byInvoice === null && array_filter(array_column($invoice['taxes'], 'tax')) === [])) {
				continue;
			}
			$credits = array_values(array_filter($credits, $old));
			$ids = [$invoice['id'], ...array_column($credits, 'id')];
			// Version 0.12 did not know write-offs, so nothing can have changed there
			$payments = array_values(array_filter($payments, static fn (array $p): bool => $old($p) && !($p['write_off'] ?? false) && in_array($p['document_id'], $ids, true)));
			$whenPaid = static fn (array $r): bool => $invoice['prepayment'] || $byInvoice === null || !$byInvoice($r);
			$before = [
				...array_filter(PaidTaxesUntil012::rows($invoice, $credits, $payments), $whenPaid),
				...array_filter(self::correctionsUntil012($invoice, $credits, $payments), static fn (array $r): bool => !$whenPaid($r)),
			];
			$now = [
				...array_filter(PaidTaxes::rows($invoice, $credits, $payments), $whenPaid),
				...array_filter(PaidTaxes::surplusRows($invoice, $credits, $payments), static fn (array $r): bool => !$whenPaid($r)),
				...array_filter(PaidTaxes::correctionRows($invoice, $credits, $payments), static fn (array $r): bool => !$whenPaid($r) && $whenRefunded($r)),
				...array_filter(self::corrections($invoice, $credits, PaidTaxes::discountRows($invoice, $credits, $payments)), static fn (array $r): bool => !$whenPaid($r) && !$whenRefunded($r)),
			];
			if ($reported !== null) {
				[$before, $now] = [array_filter($before, $reported), array_filter($now, $reported)];
			}
			if (self::differ($before, $now, $from, $until)) {
				$documents[] = ['invoice' => $invoice['number'], 'creditNotes' => array_column(array_filter($credits, static fn (array $c): bool => $c['date'] <= $until), 'number')];
			}
		}
		return $documents === [] ? null : ['since' => $since, 'documents' => $documents];
	}

	/**
	 * Credit notes in full on their day, and cash discounts.
	 *
	 * @param array<string, mixed> $invoice see PaidTaxes::rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array<string, mixed>> $discounts
	 * @return list<array<string, mixed>> signed: lower turnover is negative
	 */
	private static function corrections(array $invoice, array $credits, array $discounts): array {
		$rows = $discounts;
		foreach ($credits as $c) {
			foreach ($c['taxes'] as $t) {
				$rows[] = ['date' => $c['date'], 'buyer_country' => $invoice['buyer_country'], 'invoice_id' => $invoice['id']] + $t;
			}
		}
		return array_map(static fn (array $r): array => ['base' => -$r['base'], 'tax' => -$r['tax']] + $r, $rows);
	}

	/**
	 * Each discount lowered the invoice as a whole, whatever was credited.
	 *
	 * @param array<string, mixed> $invoice see PaidTaxes::rows()
	 * @param list<array<string, mixed>> $credits
	 * @param list<array{id: int, document_id: int, amount: int, date: string, discount: bool, ...}> $payments
	 * @return list<array<string, mixed>>
	 */
	private static function correctionsUntil012(array $invoice, array $credits, array $payments): array {
		$rows = [];
		foreach ($payments as $p) {
			foreach ($p['discount'] ? PaidTaxes::discountTaxes($invoice['taxes'], $p['amount']) : [] as $t) {
				$rows[] = ['date' => $p['date'], 'buyer_country' => $invoice['buyer_country'], 'invoice_id' => $invoice['id']] + $t;
			}
		}
		return self::corrections($invoice, $credits, $rows);
	}

	/**
	 * @param array<array<string, mixed>> $before
	 * @param array<array<string, mixed>> $now
	 */
	private static function differ(array $before, array $now, string $from, string $until): bool {
		$sums = [];
		foreach ([-1 => $before, 1 => $now] as $sign => $rows) {
			foreach ($rows as $r) {
				if ($r['date'] >= $from && $r['date'] <= $until && $r['category'] !== PaidTaxes::EXCESS) {
					foreach (['base', 'tax'] as $amount) {
						$key = $r['category'] . '|' . $r['rate_e6'] . '|' . $amount;
						$sums[$key] = ($sums[$key] ?? 0) + $sign * $r[$amount];
					}
				}
			}
		}
		// A single cent is only rounded in another way
		return array_filter($sums, static fn (int $sum): bool => abs($sum) > 1) !== [];
	}
}

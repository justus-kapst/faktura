<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryModule;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\PaymentMapper;

/**
 * Down payments that are not, or not necessarily, reported in the VAT return when they are paid
 * (see CountryModule::getDownPaymentTiming()):
 *
 * - "final": with the final invoice that deducts them. Together with the rest
 *   on that invoice, the return shows the total of the supply once.
 * - "ask": in the month the user chose. Without a choice they count when they
 *   are paid, like any other down payment, and are not among the rows here.
 */
class DownPaymentPeriods {
	public function __construct(
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private PaymentMapper $payments,
	) {
	}

	/**
	 * For which rows of PaidTaxes a credit note counts only when the money is
	 * paid back, see CountryModule::correctsVatWhenRefunded(). Not where the
	 * final invoice reports the down payments with it: the total is taken back
	 * in one return as well.
	 *
	 * @return callable(array<string, mixed>): bool
	 */
	public function countsWhenRefunded(CountryModule $country, int $companyId): callable {
		if (!$country->correctsVatWhenRefunded()) {
			return static fn (array $r): bool => false;
		}
		$deducting = $this->lines->findAllDeducting($companyId);
		return static fn (array $r): bool => !isset($deducting[$r['invoice_id']]) || $country->getDownPaymentTiming($r['category'], $r['buyer_country']) !== 'final';
	}

	/**
	 * Rows for the return, down payments that wait for their final invoice, and
	 * those whose month the user can choose.
	 *
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @return array{rows: list<array<string, mixed>>, waiting: list<array<string, mixed>>, choices: list<array<string, mixed>>}
	 */
	public function between(CountryModule $country, int $companyId, string $from, string $to): array {
		$result = ['rows' => [], 'waiting' => [], 'choices' => []];
		foreach ($this->documents->findDownPayments($companyId, $to) as $invoice) {
			$id = (int)$invoice->getId();
			$snapshot = json_decode((string)$invoice->getCustomerSnapshot(), true);
			$buyerCountry = is_array($snapshot) ? (string)($snapshot['country_code'] ?? '') : '';
			$timings = [];
			foreach ($this->taxes->findByDocument($companyId, $id) as $t) {
				$timings[$country->getDownPaymentTiming($t->getVatCategory(), $buyerCountry)][] = $t;
			}
			unset($timings['payment']);
			if ($timings === []) {
				continue;
			}
			$credits = $this->documents->findCorrections($companyId, $id);
			$payments = $this->payments->findByDocument($companyId, $id);
			$paid = array_sum(array_map(static fn ($p): int => $p->getAmount(), $payments)) >= $invoice->getGrossTotal();
			$paidDays = array_map(static fn ($p): string => substr($p->getPaidOn(), 0, 10), $payments);
			$paidOn = $paidDays === [] ? null : max($paidDays);
			$finals = $this->finals($invoice);
			$entry = ['id' => $id, 'number' => $invoice->getNumber(), 'issuedOn' => substr((string)$invoice->getIssueDate(), 0, 10), 'paidOn' => $paidOn,
				'finalOn' => $finals === [] ? null : $finals[0]['date'], 'paid' => $paid,
				'month' => $invoice->getVatMonth() ?? ($paidOn === null ? null : substr($paidOn, 0, 7)), 'chosen' => $invoice->getVatMonth() !== null];
			$inPeriod = static fn (string $day): bool => $day >= $from && $day < $to;
			foreach ($timings as $timing => $taxes) {
				$base = 0;
				$open = 0;
				$counted = [];
				// Not received in full: there is nothing to choose yet
				$chosen = $paid ? $invoice->getVatMonth() : null;
				foreach ($taxes as $t) {
					$creditRows = $this->creditRows($companyId, $credits, $t->getVatCategory(), $t->getVatRateE6());
					$changes = $timing === 'final'
						? self::withFinalInvoice($t->getBaseAmount(), $creditRows, $finals)
						: ($chosen === null ? [] : self::inMonth($t->getBaseAmount(), $creditRows, $chosen));
					$base += $t->getBaseAmount();
					$open += $t->getBaseAmount() - array_sum(array_column($creditRows, 'base'));
					foreach ($changes as ['date' => $date, 'base' => $amount]) {
						if ($date < $to) {
							$counted[] = $amount;
						}
						if ($inPeriod($date)) {
							$result['rows'][] = ['number' => (string)$invoice->getNumber(), 'type' => 'down_payment', 'date' => $date, 'category' => $t->getVatCategory(),
								'rate_e6' => $t->getVatRateE6(), 'base' => $amount, 'tax' => 0, 'buyer_country' => $buyerCountry];
						}
					}
				}
				if ($timing === 'final') {
					if ($open !== 0 && array_sum($counted) === 0) {
						$result['waiting'][] = ['base' => $open] + $entry;
					}
				} elseif ($entry['chosen'] ? $inPeriod($entry['month'] . '-01') : array_filter($paidDays, $inPeriod) !== []) {
					$result['choices'][] = ['base' => $base, 'field' => $country->getVatReturnField($taxes[0]->getVatCategory(), $taxes[0]->getVatRateE6(), $buyerCountry)] + $entry;
				}
			}
		}
		return $result;
	}

	/**
	 * Reported with the final invoice, taken back when that one is taken back.
	 *
	 * @param list<array{date: string, base: int}> $credits credit notes for the down payment
	 * @param list<array{date: string, reversedOn: ?string}> $finals invoices that deduct it
	 * @return list<array{date: string, base: int}>
	 */
	public static function withFinalInvoice(int $base, array $credits, array $finals): array {
		$events = [];
		foreach ($credits as $c) {
			$events[] = [$c['date'], 0, $c['base']];
		}
		foreach ($finals as $i => $f) {
			// Taken back and issued anew on one day: in the order of the invoices
			$events[] = [$f['date'], 1 + 2 * $i, 0];
			if ($f['reversedOn'] !== null) {
				$events[] = [max($f['date'], $f['reversedOn']), 2 + 2 * $i, 0];
			}
		}
		sort($events);
		$changes = [];
		$worth = $base;
		$reported = 0;
		foreach ($events as [$date, $kind, $credited]) {
			$worth -= $credited;
			$now = match (true) {
				$kind === 0 => $reported === 0 ? 0 : $worth,
				$kind % 2 === 1 => $worth,
				default => 0,
			};
			if ($now !== $reported) {
				$changes[] = ['date' => $date, 'base' => $now - $reported];
				$reported = $now;
			}
		}
		return $changes;
	}

	/**
	 * Reported in the chosen month, credit notes on their own date but never before.
	 *
	 * @param list<array{date: string, base: int}> $credits credit notes for the down payment
	 * @param string $month Y-m
	 * @return list<array{date: string, base: int}>
	 */
	public static function inMonth(int $base, array $credits, string $month): array {
		$changes = [['date' => $month . '-01', 'base' => $base]];
		foreach ($credits as $c) {
			$changes[] = ['date' => max($month . '-01', $c['date']), 'base' => -$c['base']];
		}
		return $changes;
	}

	/**
	 * @param list<Document> $credits
	 * @return list<array{date: string, base: int}> positive amounts
	 */
	private function creditRows(int $companyId, array $credits, string $category, int $rateE6): array {
		$rows = [];
		foreach ($credits as $c) {
			foreach ($this->taxes->findByDocument($companyId, (int)$c->getId()) as $t) {
				if ($t->getVatCategory() === $category && $t->getVatRateE6() === $rateE6) {
					$rows[] = ['date' => substr((string)$c->getIssueDate(), 0, 10), 'base' => $t->getBaseAmount()];
				}
			}
		}
		return $rows;
	}

	/** @return list<array{date: string, reversedOn: ?string}> issued invoices that deduct the down payment, and when they were taken back in full */
	private function finals(Document $invoice): array {
		$companyId = $invoice->getCompanyId();
		$finals = [];
		foreach ($this->lines->findDeducting($companyId, (int)$invoice->getId()) as $documentId) {
			/** @var Document $d */
			$d = $this->documents->findInCompany($companyId, $documentId);
			if ($d->getType() !== 'invoice' || $d->getStatus() !== 'final') {
				continue;
			}
			$credits = $this->documents->findCorrections($companyId, $documentId);
			$total = array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $credits));
			$finals[$documentId] = [
				'date' => substr((string)$d->getIssueDate(), 0, 10),
				// The same condition as for deducting the down payment again (DownPayments)
				'reversedOn' => $credits !== [] && $total >= $d->getGrossTotal()
					? max(array_map(static fn (Document $c): string => substr((string)$c->getIssueDate(), 0, 10), $credits)) : null,
			];
		}
		ksort($finals);
		return array_values($finals);
	}
}

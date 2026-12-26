<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\LateRecordMapper;
use OCA\Faktura\Db\VatPaymentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Advance VAT return figures (AT: UVA / U 30, DE: UStVA) for a month or a
 * quarter, or the figures of the annual return (AT: U 1, DE: USt 2 A), to be
 * transferred to FinanzOnline / ELSTER by hand. Output VAT
 * comes from final invoices and credit notes (by issue date, or by payment
 * with cash basis), input tax from booked expenses (by receipt date).
 * Not a filed return: the figures have to be checked.
 */
class VatReturnService {
	use TTransactional;

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private DocumentTaxMapper $taxes,
		private PaidTaxes $paidTaxes,
		private InputTax $inputTax,
		private SmallBusinessMonitor $smallBusiness,
		private InputTaxCorrections $inputTaxCorrections,
		private CountryRegistry $countries,
		private CashEntryMapper $cashEntries,
		private LateRecordMapper $late,
		private ChangedFigures $changed,
		private DownPaymentPeriods $downPayments,
		private OpenDrafts $drafts,
		private VatPaymentMapper $vatPayments,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * @param string $period "01".."12" for a month, "Q1".."Q4" for a quarter, "year" for the annual return
	 * @return array<string, mixed>
	 */
	public function report(string $userId, int $companyId, int $year, string $period): array {
		$this->access->requireMember($userId, $companyId);
		[$from, $to] = self::range($year, $period);
		$company = $this->companies->find($companyId);
		$country = $this->countries->get($company->getCountryCode());
		$annual = $period === 'year';
		$form = $annual ? $country->getVatAnnualForm($year) : $country->getVatReturnForm();
		$cash = TaxHistory::cashBasisOn($company, $from);
		$changes = TaxHistory::cashBasisChanges($company);
		$openFallsDue = $country->taxesOpenInvoicesOnChange();
		// By the method on the day of each invoice, not by the one of the period
		$whenPaid = TaxHistory::countsWhenPaid($company, $changes === [] ? [] : $this->documents->findSupplyDays($companyId), $openFallsDue);

		$fields = [];
		foreach ($form['fields'] as $key => $label) {
			// PHP turns keys like "66" into integers
			$fields[$key] = ['key' => (string)$key, 'label' => $label, 'base' => 0, 'tax' => 0];
		}
		$unreported = [];
		$outputTax = 0;
		$fieldOf = static fn (array $r): ?string => $country->getVatReturnField($r['category'], $r['rate_e6'], $r['buyer_country']);
		// Turnover of a small business is exempt. Not every form has a field for it.
		// Documents only have this category when they were issued as a small business.
		$keyOf = static function (array $r) use ($form, $fields, $fieldOf, $company): ?string {
			$small = ($r['type'] ?? '') !== CashTypes::INCOME || TaxHistory::smallBusinessOn($company, $r['date']);
			$key = $r['category'] === 'E' && $small ? $form['smallBusinessField'] ?? null : $fieldOf($r);
			return $key !== null && isset($fields[$key]) ? $key : null;
		};
		// Down payments that do not count when they are paid
		$chosen = array_flip($this->documents->findIdsWithVatMonth($companyId));
		$deferred = static fn (array $r): bool => ($r['prepayment'] ?? false) && match ($country->getDownPaymentTiming($r['category'], $r['buyer_country'])) {
			'payment' => false,
			'final' => true,
			'ask' => isset($chosen[$r['invoice_id']]),
		};
		// Some fields follow the invoice date, also when the VAT is due on payment. So does the rest
		// after a down payment that is reported with its final invoice: the total belongs in one return.
		$deducting = $cash || $changes !== [] ? $this->lines->findAllDeducting($companyId) : [];
		$byInvoiceDate = static fn (array $r): bool => in_array($fieldOf($r), $form['invoiceDateFields'], true)
			|| (isset($deducting[$r['invoice_id']]) && $country->getDownPaymentTiming($r['category'], $r['buyer_country']) === 'final');
		$byInvoice = static fn (array $r): bool => !$whenPaid($r) || $byInvoiceDate($r);
		$downPayments = $this->downPayments->between($country, $companyId, $from, $to);
		$rows = $downPayments['rows'];
		// What a credit note takes back of a paid invoice counts when it is paid back (DE)
		$whenRefunded = $this->downPayments->countsWhenRefunded($country, $companyId);
		foreach ($this->taxes->findIssuedForVatReturn($companyId, $from, $to) as $r) {
			if ($r['type'] === 'credit_note' && !$r['prepayment'] && $whenRefunded($r)) {
				continue; // among the corrections below
			}
			// The VAT of a down payment is always due when it is paid (AT § 19 Abs. 2, DE § 13 Abs. 1 Nr. 1a UStG).
			if (!$deferred($r) && ((!$whenPaid($r) && !$r['prepayment']) || $byInvoiceDate($r))) {
				$sign = $r['type'] === 'credit_note' ? -1 : 1;
				$rows[] = ['base' => $sign * $r['base'], 'tax' => $sign * $r['tax']] + $r;
			}
		}
		$corrections = $this->paidTaxes->corrections($companyId, $from, $to, static fn (array $r): bool => $whenRefunded($r) && $byInvoice($r));
		array_push($rows, ...$corrections['rows']);
		foreach ($this->paidTaxes->discounts($companyId, $from, $to) as $r) {
			// Lowers what the invoice reported, on the day the customer took it (AT § 16, DE § 17 UStG)
			if (!$whenRefunded($r) && $byInvoice($r)) {
				$rows[] = ['type' => 'discount', 'base' => -$r['base'], 'tax' => -$r['tax']] + $r;
			}
			if ($r['write_off'] && $r['base'] > 0 && $r['category'] === 'S' && $r['document_id'] === $r['invoice_id'] && $byInvoice($r)
				&& ($form['writeOffField'] ?? null) !== null) {
				// For information only, it is part of the fields above
				$fields[$form['writeOffField']]['base'] += $r['base'];
			}
		}
		foreach ($this->paidTaxes->between($companyId, $from, $to) as $r) {
			// Reminder fees and interest are no turnover, what was paid by mistake is
			if (!$deferred($r) && ($whenPaid($r) || $r['prepayment']) && $r['category'] !== PaidTaxes::EXCESS && !$byInvoiceDate($r)) {
				$rows[] = $r;
			}
		}
		foreach ($this->paidTaxes->surplus($companyId, $from, $to) as $r) {
			// Paid beyond the invoice by mistake: turnover on that day, until it is paid back
			if (!$r['prepayment'] && $byInvoice($r)) {
				$rows[] = $r;
			}
		}
		$openInvoices = [];
		foreach ($openFallsDue ? $changes : [] as $day) {
			if ($day >= $from && $day < $to && !TaxHistory::cashBasisOn($company, $day)) {
				// From VAT on payments to VAT on invoices: what is still unpaid is taxed now, once
				$before = date('Y-m-d', (int)strtotime($day . ' -1 day'));
				$openInvoices = $this->paidTaxes->openOn($companyId, $day, static fn (array $r): bool => $whenPaid(['date' => $before] + $r) && !$byInvoiceDate($r));
				array_push($rows, ...$openInvoices);
			}
		}
		// Cash income without an invoice is taxed on the day it was taken, with both methods
		foreach ($this->cashEntries->findProfitAndLoss($companyId, $from, $to) as $e) {
			foreach ($e->getType() === CashTypes::INCOME ? $e->taxRows() : [] as $t) {
				$rows[] = ['number' => $e->getNumber(), 'type' => CashTypes::INCOME, 'date' => $e->getEntryDate(), 'category' => $t['rate_e6'] > 0 ? 'S' : $t['category'] ?? 'E',
					'rate_e6' => $t['rate_e6'], 'base' => $t['net'], 'tax' => $t['tax'], 'buyer_country' => $company->getCountryCode()];
			}
		}
		// Per invoice and field: what the year took back beyond what it taxed itself
		$perInvoice = [];
		$surplus = [];
		foreach ($rows as $r) {
			[$base, $tax] = [$r['base'], $r['tax']];
			$key = $keyOf($r);
			if ($key !== null && (($r['surplus'] ?? false) || ($r['type'] ?? '') === 'surplus')) {
				$surplus[$r['number']] ??= ['number' => $r['number'], 'amount' => 0, 'tax' => 0];
				$surplus[$r['number']]['amount'] += $base + $tax;
				$surplus[$r['number']]['tax'] += $tax;
			}
			if ($key === null) {
				$unreported[] = ['document' => $r['number'], 'date' => $r['date'], 'category' => $r['category'], 'base' => $base];
				continue;
			}
			$fields[$key]['base'] += $base;
			$fields[$key]['tax'] += $tax;
			$outputTax += $tax;
			if ($form['totalField'] !== null) {
				$fields[$form['totalField']]['base'] += $base;
			}
			if (isset($r['invoice_id'])) {
				$sum = $perInvoice[$key . '|' . $r['invoice_id']] ?? ['base' => 0, 'tax' => 0];
				// The last document is the one that lowered it
				$perInvoice[$key . '|' . $r['invoice_id']] = ['base' => $sum['base'] + $base, 'tax' => $sum['tax'] + $tax, 'field' => (string)$key,
					'document' => $r['number'], 'date' => $r['date']];
			}
		}

		$earlierYears = [];
		if (($form['earlierYearsField'] ?? null) !== null) {
			foreach ($perInvoice as $sum) {
				if ($sum['tax'] >= 0) {
					continue;
				}
				$fields[$sum['field']]['base'] -= $sum['base'];
				$fields[$sum['field']]['tax'] -= $sum['tax'];
				if ($form['totalField'] !== null) {
					$fields[$form['totalField']]['base'] -= $sum['base'];
				}
				$fields[$form['earlierYearsField']]['tax'] += $sum['tax'];
				$earlierYears[] = ['document' => $sum['document'], 'date' => $sum['date'], 'base' => $sum['base'], 'tax' => $sum['tax']];
			}
		}

		if ($form['correctionField'] !== null) {
			// More discounts and credit notes than turnover at one rate: the field is 0 and only the VAT is corrected
			foreach (array_keys($fields) as $key) {
				if ((string)$key !== $form['totalField'] && $fields[$key]['base'] < 0) {
					// Named in the return, because without VAT nothing else would show it
					$fields[$key]['cut'] = $fields[$key]['base'];
					$fields[$form['correctionField']]['tax'] += $fields[$key]['tax'];
					if ($form['totalField'] !== null) {
						$fields[$form['totalField']]['base'] -= $fields[$key]['base'];
						$fields[$form['totalField']]['cut'] = 0;
					}
					$fields[$key]['base'] = $fields[$key]['tax'] = 0;
				}
			}
		}

		$until = date('Y-m-d', (int)strtotime($to . ' -1 day'));
		$inputTax = 0;
		$expenseCount = 0;
		$openExpenses = [];
		foreach ($this->inputTax->between($company, $from, $to) as $expense) {
			$inputTax += $expense->getDeductibleTax();
			$expenseCount++;
			if ($expense->getDeductibleTax() !== 0 && $this->inputTax->countsByChange($company, $expense)) {
				$openExpenses[] = ['id' => (int)$expense->getId(), 'number' => $expense->getNumber(), 'supplierName' => $expense->getSupplierName(), 'tax' => $expense->getDeductibleTax()];
			}
		}
		$fields[$form['inputTaxField']]['tax'] = $inputTax;
		// Assets bought before the company changed between small business and VAT
		$assetCorrections = $this->inputTaxCorrections->between($company, $from, $to, $annual);
		foreach ($assetCorrections as $c) {
			$repaid = ($c['amount'] ?? 0) < 0 ? $form['inputTaxRepaidField'] ?? null : null;
			$fields[$repaid ?? $form['inputTaxCorrectionField']]['tax'] += $repaid === null ? $c['amount'] ?? 0 : -$c['amount'];
		}
		$corrected = array_sum(array_map(intval(...), array_column($assetCorrections, 'amount')));
		$payable = $outputTax - $inputTax - $corrected;
		$fields[$form['payableField']]['tax'] = $payable;

		return [
			'form' => $form['form'],
			'year' => $year,
			'period' => $period,
			'from' => $from,
			'to' => $until,
			'cashBasis' => $cash,
			'smallBusiness' => TaxHistory::smallBusinessOn($company, $until),
			// Unpaid when the method changed: included in this return as a whole
			'openInvoices' => array_map(static fn (array $r): array => ['number' => $r['number'], 'base' => $r['base'], 'tax' => $r['tax']], $openInvoices),
			'openExpenses' => $openExpenses,
			// Received without VAT after the small business limit was exceeded: not taxed above
			'untaxed' => $this->smallBusiness->untaxedAboveLimit($company, $from, $to),
			'currency' => $company->getCurrency() ?: 'EUR',
			// "cut": the form takes no negative basis, so 0 has to be entered instead of this amount
			'fields' => array_values(array_filter($fields, static fn (array $f): bool => $f['base'] !== 0 || $f['tax'] !== 0 || isset($f['cut'])
				|| in_array($f['key'], [$form['inputTaxField'], $form['payableField']], true))),
			'payableField' => $form['payableField'],
			'outputTax' => $outputTax,
			'inputTax' => $inputTax,
			'payable' => $payable,
			// Positive: deducted in addition. Without an amount: the user has to calculate it
			'inputTaxCorrections' => ['country' => $company->getCountryCode(), 'assets' => $assetCorrections, 'amount' => $corrected, 'stock' => $this->inputTaxCorrections->changedTo($company, $from, $to)],
			'documentLines' => count($rows),
			'expenses' => $expenseCount,
			'inputTaxWhenPaid' => $this->inputTax->needsPayment($company, $from),
			// The receipt date may decide after all: the user has to say so in the company settings
			'turnoverByReceipt' => $this->inputTax->needsPayment($company, $from) && $this->smallBusiness->yearStatus($company, $year)['previousTurnover'] > InputTax::TURNOVER_BY_RECEIPT,
			// Their input tax counts once they are paid
			'unpaidExpenses' => array_map(static fn (Expense $e): array => [
				'id' => (int)$e->getId(), 'number' => $e->getNumber(), 'supplierName' => $e->getSupplierName(), 'tax' => $e->getDeductibleTax(),
				'paidOn' => $e->getPaidOn() === null ? null : substr($e->getPaidOn(), 0, 10),
			], $this->inputTax->waiting($company, $to)),
			'drafts' => $this->drafts->between($companyId, $from, $to, true),
			'unreported' => $unreported,
			'earlierYears' => $earlierYears,
			'annual' => $annual ? ['country' => $company->getCountryCode()] + $this->settlement($companyId, $year, $payable) : null,
			'downPayments' => ['waiting' => $downPayments['waiting'], 'choices' => $downPayments['choices']],
			// Without cash-basis VAT only payments of down payments, cash discounts and (DE) credited invoices change this return
			'late' => $this->late->find($companyId, $from, $until, allPayments: $cash && $changes === [], byPayment: false,
				byInvoice: $byInvoice, whenRefunded: $whenRefunded,
				inputTaxDay: fn (Expense $e): ?string => $this->inputTax->day($company, $e)),
			'pendingRefunds' => array_map(static fn (array $p): array => ['number' => $p['number'], 'date' => $p['date'], 'amount' => $p['amount']],
				array_values(array_filter($corrections['pending'], static fn (array $p): bool => array_filter($p['taxes'], static fn (array $t): bool => $keyOf($t) !== null) !== []))),
			// Paid too much and not paid back within the period, negative if it was paid too much before
			'overpaid' => array_values(array_filter($surplus, static fn (array $s): bool => $s['amount'] !== 0)),
			'changed' => $this->changed->find($companyId, $from, $until, $byInvoice, $whenRefunded, static fn (array $r): bool => $keyOf($r) !== null),
		];
	}

	/**
	 * What is left of the VAT of a year after the recorded payments to the tax
	 * office. Advance payments and payments for the annual return itself apart.
	 *
	 * @return array{advance: int, final: int, open: int, recorded: int}
	 */
	private function settlement(int $companyId, int $year, int $payable): array {
		$advance = $final = $recorded = 0;
		foreach ($this->vatPayments->findConcerning($companyId, $year) as $p) {
			if ($p->getVatYear() !== $year) {
				continue;
			}
			$recorded++;
			if ($p->getPeriod() === 'year') {
				$final += $p->getAmount();
			} else {
				$advance += $p->getAmount();
			}
		}
		return ['advance' => $advance, 'final' => $final, 'open' => $payable - $advance - $final, 'recorded' => $recorded];
	}

	/**
	 * The user chooses the month a down payment is reported in, or goes back to
	 * the month of the payment. Only where the country module cannot tell it.
	 *
	 * @param mixed $month "Y-m" or null
	 * @return array{documentId: int, month: ?string}
	 */
	public function chooseMonth(string $userId, int $companyId, int $documentId, mixed $month): array {
		$this->access->requireEditor($userId, $companyId);
		if ($month !== null && (!is_string($month) || preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month) !== 1)) {
			throw new ValidationException(['month' => 'Invalid value']);
		}
		return $this->atomic(function () use ($userId, $companyId, $documentId, $month): array {
			$this->audit->lock($companyId);
			$document = $this->documents->findInCompany($companyId, $documentId);
			$country = $this->countries->get($this->companies->find($companyId)->getCountryCode());
			$snapshot = json_decode((string)$document->getCustomerSnapshot(), true);
			$ask = array_filter($this->taxes->findByDocument($companyId, $documentId),
				static fn ($t): bool => $country->getDownPaymentTiming($t->getVatCategory(), (string)($snapshot['country_code'] ?? '')) === 'ask');
			if ($document->getType() !== 'invoice' || !$document->getPrepayment() || $document->getStatus() !== 'final' || $ask === []) {
				throw new FinalizationException('vat_month', 'The month can only be chosen for down payments whose period is not clear.');
			}
			if ($document->getVatMonth() !== $month) {
				$before = $document->getVatMonth();
				$document->setVatMonth($month);
				$document->setUpdatedAt($this->time->getTime());
				$this->documents->update($document);
				$this->audit->record($companyId, $userId, 'document', $documentId, 'vat_month', ['month' => $month, 'before' => $before]);
			}
			return ['documentId' => $documentId, 'month' => $month];
		}, $this->db);
	}

	/**
	 * @return array{string, string} [from, to) as Y-m-d
	 */
	public static function range(int $year, string $period): array {
		if ($year < 2000 || $year > 2100) {
			throw new ValidationException(['year' => 'Out of range']);
		}
		if (preg_match('/^Q([1-4])$/', $period, $m) === 1) {
			$start = ((int)$m[1] - 1) * 3 + 1;
			$months = 3;
		} elseif (preg_match('/^(0[1-9]|1[0-2])$/', $period) === 1) {
			$start = (int)$period;
			$months = 1;
		} elseif ($period === 'year') {
			$start = 1;
			$months = 12;
		} else {
			throw new ValidationException(['period' => 'Invalid value']);
		}
		$from = sprintf('%04d-%02d-01', $year, $start);
		$end = $start + $months;
		$to = $end > 12 ? sprintf('%04d-01-01', $year + 1) : sprintf('%04d-%02d-01', $year, $end);
		return [$from, $to];
	}
}

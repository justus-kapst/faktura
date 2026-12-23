<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Advance VAT return figures (AT: UVA / U 30, DE: UStVA) for a month or a
 * quarter, to be transferred to FinanzOnline / ELSTER by hand. Output VAT
 * comes from final invoices and credit notes (by issue date, or by payment
 * with cash basis), input tax from booked expenses (by receipt date).
 * Not a filed return: the figures have to be checked.
 */
class VatReturnService {
	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private DocumentTaxMapper $taxes,
		private ExpenseMapper $expenses,
		private CountryRegistry $countries,
		private CashEntryMapper $cashEntries,
	) {
	}

	/**
	 * @param string $period "01".."12" for a month, "Q1".."Q4" for a quarter
	 * @return array<string, mixed>
	 */
	public function report(string $userId, int $companyId, int $year, string $period): array {
		$this->access->requireMember($userId, $companyId);
		[$from, $to] = self::range($year, $period);
		$company = $this->companies->find($companyId);
		$country = $this->countries->get($company->getCountryCode());
		$form = $country->getVatReturnForm();
		$cash = (bool)$company->getVatCashBasis();

		$fields = [];
		foreach ($form['fields'] as $key => $label) {
			$fields[$key] = ['key' => $key, 'label' => $label, 'base' => 0, 'tax' => 0];
		}
		$unreported = [];
		$outputTax = 0;
		$rows = $cash ? $this->taxes->findPaidForVatReturn($companyId, $from, $to) : $this->taxes->findIssuedForVatReturn($companyId, $from, $to);
		// Cash income without an invoice is taxed on the day it was taken, with both methods
		foreach ($this->cashEntries->findProfitAndLoss($companyId, $from, $to) as $e) {
			foreach ($e->getType() === CashTypes::INCOME ? $e->taxRows() : [] as $t) {
				$rows[] = ['number' => $e->getNumber(), 'type' => CashTypes::INCOME, 'date' => $e->getEntryDate(), 'category' => $t['rate_e6'] > 0 ? 'S' : $t['category'] ?? 'E',
					'rate_e6' => $t['rate_e6'], 'base' => $t['net'], 'tax' => $t['tax'], 'paid' => null, 'gross_total' => 0, 'buyer_country' => $company->getCountryCode()];
			}
		}
		foreach ($rows as $r) {
			$sign = $r['type'] === 'credit_note' ? -1 : 1;
			[$base, $tax] = [$r['base'], $r['tax']];
			if ($r['paid'] !== null) {
				// Payment share of this tax line, in the ratio of the document
				[$base, $tax] = [self::share($base, $r['paid'], $r['gross_total']), self::share($tax, $r['paid'], $r['gross_total'])];
			}
			$base *= $sign;
			$tax *= $sign;
			// Turnover of a small business is exempt, but has no field of its own here
			$key = $r['category'] === 'E' && $company->getSmallBusiness() ? null : $country->getVatReturnField($r['category'], $r['rate_e6'], $r['buyer_country']);
			if ($key === null || !isset($fields[$key])) {
				$unreported[] = ['document' => $r['number'], 'date' => $r['date'], 'category' => $r['category'], 'base' => $base];
				continue;
			}
			$fields[$key]['base'] += $base;
			$fields[$key]['tax'] += $tax;
			$outputTax += $tax;
			if ($form['totalField'] !== null) {
				$fields[$form['totalField']]['base'] += $base;
			}
		}

		$inputTax = 0;
		$expenseCount = 0;
		foreach ($this->expenses->findForInputTax($companyId, $from, $to) as $expense) {
			$inputTax += $expense->getDeductibleTax();
			$expenseCount++;
		}
		$fields[$form['inputTaxField']]['tax'] = $inputTax;
		$payable = $outputTax - $inputTax;
		$fields[$form['payableField']]['tax'] = $payable;

		return [
			'form' => $form['form'],
			'year' => $year,
			'period' => $period,
			'from' => $from,
			'to' => date('Y-m-d', (int)strtotime($to . ' -1 day')),
			'cashBasis' => $cash,
			'smallBusiness' => (bool)$company->getSmallBusiness(),
			'currency' => $company->getCurrency() ?: 'EUR',
			'fields' => array_values(array_filter($fields, static fn (array $f): bool => $f['base'] !== 0 || $f['tax'] !== 0
				|| in_array($f['key'], [$form['inputTaxField'], $form['payableField']], true))),
			'outputTax' => $outputTax,
			'inputTax' => $inputTax,
			'payable' => $payable,
			'documentLines' => count($rows),
			'expenses' => $expenseCount,
			'unreported' => $unreported,
		];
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
		} else {
			throw new ValidationException(['period' => 'Invalid value']);
		}
		$from = sprintf('%04d-%02d-01', $year, $start);
		$end = $start + $months;
		$to = $end > 12 ? sprintf('%04d-01-01', $year + 1) : sprintf('%04d-%02d-01', $year, $end);
		return [$from, $to];
	}

	private static function share(int $amount, int $paid, int $gross): int {
		if ($gross === 0) {
			return 0;
		}
		return BigDecimal::of($amount)->multipliedBy($paid)->dividedBy($gross, 0, RoundingMode::HALF_UP)->toInt();
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Asset\AssetInputTax;
use OCA\Faktura\Asset\CarRules;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Asset;
use OCA\Faktura\Db\AssetMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Expense\ExpenseCalculator;

/**
 * Input tax of assets that has to be corrected because the company changed
 * between small business and VAT (AT § 12 Abs. 10 and 11, DE § 15a UStG).
 * Only assets in the register; goods in stock are not known to Faktura.
 */
class InputTaxCorrections {
	/** Not calculated: the VAT of the purchase was not entered */
	public const UNKNOWN_TAX = 'unknown_tax';
	/** Not calculated: land and buildings */
	public const PROPERTY = 'property';

	/** High enough for every minimum, to find out whether there would be something to correct */
	private const SAMPLE = 1_000_000;

	public function __construct(
		private AssetMapper $assets,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CountryRegistry $countries,
	) {
	}

	/**
	 * @param string $from [from, to) within one year
	 * @param bool $annual for the annual return
	 * @return list<array{asset: string, tax: ?int, amount: ?int, reason: string}> tax: of the purchase, null if not known; amount: null if the user has to calculate it
	 */
	public function between(Company $company, string $from, string $to, bool $annual): array {
		$changes = TaxHistory::smallBusinessChanges($company);
		$year = (int)substr($from, 0, 4);
		if ($changes === [] || $changes[0] >= $to) {
			return [];
		}
		$rules = $this->countries->get($company->getCountryCode())->getInputTaxCorrection();
		$vat = static fn (string $day): bool => !TaxHistory::smallBusinessOn($company, $day);
		$out = [];
		foreach ($this->assets->findByCompany((int)$company->getId()) as $asset) {
			$input = $this->inputTax($company, $asset);
			if ($input === null) {
				continue;
			}
			[$tax, $deducted] = $input;
			$known = new AssetInputTax($tax ?? self::SAMPLE, $deducted, $asset->getAcquiredOn(), $asset->getInServiceOn(), $asset->getUsefulLifeYears(), $asset->getDisposedOn(), $asset->getDisposalKind());
			$found = [];
			foreach ($rules->inYear($known, $vat, $changes, $year) as $item) {
				if ($item['day'] < $from || $item['day'] >= $to || ($item['annualOnly'] && !$annual)) {
					continue;
				}
				$reason = match (true) {
					$tax === null => self::UNKNOWN_TAX,
					$known->isProperty() => self::PROPERTY,
					default => $item['reason'],
				};
				$amount = $tax === null || $known->isProperty() ? null : $item['amount'];
				$sum = $found[$reason]['amount'] ?? 0;
				$found[$reason] = ['asset' => $asset->getName(), 'tax' => $tax, 'amount' => $amount === null ? null : $sum + $amount, 'reason' => $reason];
			}
			array_push($out, ...array_values($found));
		}
		return $out;
	}

	/**
	 * Goods in stock and unused services have to be corrected as well: how
	 * the company is taxed since a change in [from, to), null without one.
	 */
	public function changedTo(Company $company, string $from, string $to): ?string {
		$in = array_filter(TaxHistory::smallBusinessChanges($company), static fn (string $c): bool => $c >= $from && $c < $to);
		return $in === [] ? null : (TaxHistory::smallBusinessOn($company, max($in)) ? 'small' : 'vat');
	}

	/**
	 * @return ?array{?int, bool} input tax for the business share (null if not known) and whether it was deducted; null if there is none
	 */
	private function inputTax(Company $company, Asset $asset): ?array {
		$companyId = (int)$company->getId();
		if ($asset->getExpenseLineId() === null) {
			$tax = $asset->getInputTax();
			// No input tax for these cars in Austria, the only country with this kind (§ 12 Abs. 2 Z 2 lit. b UStG)
			if ($tax === 0 || $asset->getAssetType() === CarRules::CAR) {
				return null;
			}
			return [$tax === null ? null : ExpenseCalculator::businessShare($tax, $asset->getPrivatePercentE6()), !TaxHistory::smallBusinessOn($company, $asset->getAcquiredOn())];
		}
		/** @var ExpenseLine $line */
		$line = $this->lines->findInCompany($companyId, $asset->getExpenseLineId());
		$tax = ExpenseCalculator::deductibleTax($line->getTax(), (bool)$line->getDeductible(), $line->getPrivatePercentE6(), false);
		if ($tax <= 0 || $this->expenses->findReversalOf($companyId, $line->getExpenseId()) !== null) {
			return null;
		}
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $line->getExpenseId());
		$without = ExpenseCalculator::withoutInputTax($expense, $this->lines->findByExpense($companyId, $line->getExpenseId()), TaxHistory::smallBusinessOn($company, $expense->taxDate()));
		// The asset may be only a part of the line
		$cost = $line->getNet() + ($without || !$line->getDeductible() ? $line->getTax() : 0);
		if ($asset->getCost() < $cost) {
			$tax = (int)round($tax * $asset->getCost() / $cost);
		}
		return [$tax, !$without];
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCategories;

/**
 * Accounts and numbers for the booking export, stored per company as JSON.
 *
 * The defaults follow the usual standard charts (DATEV SKR03 / SKR04 for
 * Germany, the Austrian Einheitskontenrahmen for RZL). They are a starting
 * point only: every firm of tax advisors uses its own variants, so the
 * accounts have to be agreed with the advisor before the first export.
 *
 * DATEV: the revenue accounts of the defaults are "automatic accounts"
 * (Automatikkonten) with a fixed VAT rate, so revenue lines carry no
 * BU-Schlüssel. Expense accounts are plain accounts; the input tax comes
 * from the BU-Schlüssel (9 = 19 %, 8 = 7 %).
 */
final class AccountingSettings {
	public const CHARTS = ['DE' => ['SKR03', 'SKR04'], 'AT' => ['EKR']];

	/** Revenue cases besides the standard rates (see BookingCollector) */
	public const REVENUE_CASES = ['ic_supply', 'export', 'rc_eu', 'rc_domestic', 'small_business', 'exempt', 'zero_rate', 'not_taxable'];

	private const DEFAULTS = [
		'SKR03' => [
			'debtors' => '10000', 'creditors' => '70000', 'bank' => '1200', 'cash' => '1000', 'private' => '1800', 'fixed_assets' => '0490',
			'private_deposit' => '1890', 'cash_transit' => '1360', 'cash_surplus' => '2709', 'cash_shortage' => '2309',
			'revenue_19' => '8400', 'revenue_7' => '8300', 'revenue_ic_supply' => '8125', 'revenue_export' => '8120',
			'revenue_rc_eu' => '8336', 'revenue_rc_domestic' => '8337', 'revenue_small_business' => '8195',
			'revenue_exempt' => '8100', 'revenue_zero_rate' => '8290', 'revenue_not_taxable' => '8338',
			'bad_debts_19' => '2406', 'bad_debts_7' => '2401', 'bad_debts_0' => '2400',
			'expense_goods' => '3200', 'expense_subcontractors' => '3100', 'expense_staff' => '4100',
			'expense_depreciation' => '4830', 'expense_low_value_assets' => '4855', 'expense_maintenance' => '4260',
			'expense_travel' => '4670', 'expense_vehicle' => '4500', 'expense_rent' => '4210',
			'expense_commissions_licences' => '4760', 'expense_advertising' => '4600', 'expense_entertainment' => '4650',
			'expense_interest' => '2100', 'expense_social_insurance' => '1800', 'expense_office' => '4930',
			'expense_telecom' => '4920', 'expense_insurance' => '4360', 'expense_fees' => '4380', 'expense_other' => '4900',
			'bu_input_19' => '9', 'bu_input_7' => '8',
		],
		'SKR04' => [
			'debtors' => '10000', 'creditors' => '70000', 'bank' => '1800', 'cash' => '1600', 'private' => '2100', 'fixed_assets' => '0690',
			'private_deposit' => '2180', 'cash_transit' => '1460', 'cash_surplus' => '4839', 'cash_shortage' => '6969',
			'revenue_19' => '4400', 'revenue_7' => '4300', 'revenue_ic_supply' => '4125', 'revenue_export' => '4120',
			'revenue_rc_eu' => '4336', 'revenue_rc_domestic' => '4337', 'revenue_small_business' => '4185',
			'revenue_exempt' => '4100', 'revenue_zero_rate' => '4290', 'revenue_not_taxable' => '4338',
			'bad_debts_19' => '6936', 'bad_debts_7' => '6931', 'bad_debts_0' => '6930',
			'expense_goods' => '5200', 'expense_subcontractors' => '5900', 'expense_staff' => '6000',
			'expense_depreciation' => '6220', 'expense_low_value_assets' => '6260', 'expense_maintenance' => '6335',
			'expense_travel' => '6670', 'expense_vehicle' => '6500', 'expense_rent' => '6310',
			'expense_commissions_licences' => '6770', 'expense_advertising' => '6600', 'expense_entertainment' => '6640',
			'expense_interest' => '7300', 'expense_social_insurance' => '2100', 'expense_office' => '6815',
			'expense_telecom' => '6805', 'expense_insurance' => '6400', 'expense_fees' => '6420', 'expense_other' => '6300',
			'bu_input_19' => '9', 'bu_input_7' => '8',
		],
		'EKR' => [
			'debtors' => '20000', 'creditors' => '33000', 'bank' => '2800', 'cash' => '2700', 'private' => '9600', 'fixed_assets' => '0600',
			'private_deposit' => '9600', 'cash_transit' => '2880', 'cash_surplus' => '4880', 'cash_shortage' => '7890',
			'revenue_20' => '4000', 'revenue_13' => '4013', 'revenue_10' => '4010', 'revenue_4_9' => '4049', 'revenue_ic_supply' => '4150',
			'revenue_export' => '4100', 'revenue_rc_eu' => '4160', 'revenue_rc_domestic' => '4170',
			'revenue_small_business' => '4180', 'revenue_exempt' => '4190', 'revenue_not_taxable' => '4195',
			'bad_debts_20' => '7804', 'bad_debts_13' => '7806', 'bad_debts_10' => '7805', 'bad_debts_4_9' => '7803', 'bad_debts_0' => '7807',
			'expense_goods' => '5000', 'expense_subcontractors' => '5800', 'expense_staff' => '6000',
			'expense_depreciation' => '7000', 'expense_low_value_assets' => '7010', 'expense_maintenance' => '7200',
			'expense_travel' => '7360', 'expense_vehicle' => '7320', 'expense_rent' => '7400',
			'expense_commissions_licences' => '7790', 'expense_advertising' => '7650', 'expense_entertainment' => '7660',
			'expense_interest' => '8280', 'expense_social_insurance' => '6660', 'expense_office' => '7600',
			'expense_telecom' => '7380', 'expense_insurance' => '7700', 'expense_fees' => '7780', 'expense_other' => '7890',
		],
	];

	/**
	 * @return array{chart: string, consultantNumber: ?int, clientNumber: ?int, accountLength: int, fiscalYearStartMonth: int, accounts: array<string, string>, personalDebtors: bool, firstDebtorAccount: string, personalCreditors: bool, firstCreditorAccount: string}
	 */
	public static function defaults(string $countryCode): array {
		$chart = self::CHARTS[$countryCode][0] ?? 'SKR03';
		return [
			'chart' => $chart,
			'consultantNumber' => null,
			'clientNumber' => null,
			'accountLength' => 4,
			'fiscalYearStartMonth' => 1,
			'accounts' => self::DEFAULTS[$chart],
			'personalDebtors' => false,
			'firstDebtorAccount' => self::firstDebtor($chart),
			'personalCreditors' => false,
			'firstCreditorAccount' => self::firstCreditor($chart),
		];
	}

	/** @return array<string, string> default accounts of a chart */
	public static function chartAccounts(string $chart): array {
		return self::DEFAULTS[$chart] ?? [];
	}

	/** @return list<string> account keys of a chart, in display order */
	public static function accountKeys(string $chart): array {
		return array_keys(self::DEFAULTS[$chart] ?? []);
	}

	/** @return array{chart: string, consultantNumber: ?int, clientNumber: ?int, accountLength: int, fiscalYearStartMonth: int, accounts: array<string, string>, personalDebtors: bool, firstDebtorAccount: string, personalCreditors: bool, firstCreditorAccount: string} */
	public static function of(Company $company): array {
		$defaults = self::defaults($company->getCountryCode());
		$stored = json_decode((string)$company->getAccountingSettings(), true);
		if (!is_array($stored)) {
			return $defaults;
		}
		$chart = in_array($stored['chart'] ?? null, self::CHARTS[$company->getCountryCode()] ?? [], true) ? (string)$stored['chart'] : $defaults['chart'];
		$accounts = self::DEFAULTS[$chart];
		foreach ((array)($stored['accounts'] ?? []) as $key => $value) {
			if (isset($accounts[$key]) && is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1) {
				$accounts[$key] = $value;
			}
		}
		return [
			'chart' => $chart,
			'consultantNumber' => isset($stored['consultantNumber']) ? (int)$stored['consultantNumber'] : null,
			'clientNumber' => isset($stored['clientNumber']) ? (int)$stored['clientNumber'] : null,
			'accountLength' => (int)($stored['accountLength'] ?? 4),
			'fiscalYearStartMonth' => (int)($stored['fiscalYearStartMonth'] ?? 1),
			'accounts' => $accounts,
			'personalDebtors' => (bool)($stored['personalDebtors'] ?? false),
			'firstDebtorAccount' => is_string($stored['firstDebtorAccount'] ?? null) && preg_match('/^\d{1,9}$/', $stored['firstDebtorAccount']) === 1
				? $stored['firstDebtorAccount'] : $defaults['firstDebtorAccount'],
			'personalCreditors' => (bool)($stored['personalCreditors'] ?? false),
			'firstCreditorAccount' => is_string($stored['firstCreditorAccount'] ?? null) && preg_match('/^\d{1,9}$/', $stored['firstCreditorAccount']) === 1
				? $stored['firstCreditorAccount'] : self::firstCreditor($chart),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{chart: string, consultantNumber: ?int, clientNumber: ?int, accountLength: int, fiscalYearStartMonth: int, accounts: array<string, string>, personalDebtors: bool, firstDebtorAccount: string, personalCreditors: bool, firstCreditorAccount: string}
	 */
	public static function validate(string $countryCode, array $input): array {
		$errors = [];
		$charts = self::CHARTS[$countryCode] ?? [];
		$chart = (string)($input['chart'] ?? '');
		if (!in_array($chart, $charts, true)) {
			$errors['chart'] = 'Invalid value';
			$chart = $charts[0] ?? 'SKR03';
		}
		$number = static function (string $field, int $min, int $max) use ($input, &$errors): ?int {
			$value = $input[$field] ?? null;
			if ($value === null || $value === '') {
				return null;
			}
			if (!is_numeric($value) || (int)$value != $value || (int)$value < $min || (int)$value > $max) {
				$errors[$field] = 'Out of range';
				return null;
			}
			return (int)$value;
		};
		$consultant = $number('consultantNumber', 1001, 9999999);
		$client = $number('clientNumber', 1, 99999);
		$length = $number('accountLength', 4, 8) ?? 4;
		$month = $number('fiscalYearStartMonth', 1, 12) ?? 1;

		$accounts = self::DEFAULTS[$chart];
		$raw = is_array($input['accounts'] ?? null) ? $input['accounts'] : [];
		foreach ($accounts as $key => $default) {
			$value = trim((string)($raw[$key] ?? $default));
			if (preg_match('/^\d{1,9}$/', $value) !== 1 || (int)$value === 0) {
				$errors['accounts.' . $key] = 'Invalid account';
				continue;
			}
			$accounts[$key] = $value;
		}
		$personal = filter_var($input['personalDebtors'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$first = trim((string)($input['firstDebtorAccount'] ?? self::firstDebtor($chart)));
		if (preg_match('/^\d{1,9}$/', $first) !== 1 || (int)$first === 0) {
			$errors['firstDebtorAccount'] = 'Invalid account';
		}
		$personalCreditors = filter_var($input['personalCreditors'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$firstCreditor = trim((string)($input['firstCreditorAccount'] ?? self::firstCreditor($chart)));
		if (preg_match('/^\d{1,9}$/', $firstCreditor) !== 1 || (int)$firstCreditor === 0) {
			$errors['firstCreditorAccount'] = 'Invalid account';
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		return [
			'chart' => $chart, 'consultantNumber' => $consultant, 'clientNumber' => $client,
			'accountLength' => $length, 'fiscalYearStartMonth' => $month, 'accounts' => $accounts,
			'personalDebtors' => $personal, 'firstDebtorAccount' => $first,
			'personalCreditors' => $personalCreditors, 'firstCreditorAccount' => $firstCreditor,
		];
	}

	/**
	 * First personal debtor account given out automatically: the one after
	 * the collective account (DATEV 10001 for a G/L account length of 4,
	 * RZL 20001).
	 */
	public static function firstDebtor(string $chart): string {
		return (string)((int)(self::DEFAULTS[$chart]['debtors'] ?? '10000') + 1);
	}

	/**
	 * First personal creditor account given out automatically: DATEV 70001
	 * (creditor range 70000-99999 for a G/L account length of 4), RZL 33001.
	 */
	public static function firstCreditor(string $chart): string {
		return $chart === 'EKR' ? '33001' : '70001';
	}

	/** Account key of an expense category. */
	public static function expenseKey(string $category): string {
		return 'expense_' . (ExpenseCategories::has($category) ? $category : 'other');
	}
}

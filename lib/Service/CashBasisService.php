<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Asset\Disposal;
use OCA\Faktura\Asset\ProfitAllowances;
use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Db\VatPayment;
use OCA\Faktura\Db\VatPaymentMapper;
use OCA\Faktura\Db\VehicleMapper;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Yearly cash-basis summary (AT: Einnahmen-Ausgaben-Rechnung, DE: EÜR):
 * income from payments received, expenses from booked receipts by payment
 * date. All amounts in cents. Not a tax return; the result has to be
 * checked by the user or a tax advisor.
 */
class CashBasisService {
	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private PaymentMapper $payments,
		private ExpenseParts $parts,
		private CountryRegistry $countries,
		private AssetService $assets,
		private CashEntryMapper $cashEntries,
		private PaidTaxes $paidTaxes,
		private VehicleMapper $vehicles,
		private OpenDrafts $drafts,
		private VatPaymentMapper $vatPayments,
		private ChangedFigures $changed,
		private TurnOfYearService $turnOfYear,
		private IncomeTurnOfYearService $incomeTurn,
	) {
	}

	/**
	 * @return array{
	 *   year: int, currency: string, vatMethod: string,
	 *   income: array{field: string, net: int, tax: int, gross: int, count: int, taxFree: int, taxFreeField: string, small: int, smallField: string, assets: int, assetsField: string},
	 *   vat: array{incomeField: string, received: int, inputTaxField: string, inputTax: int},
	 *   vatPayments: array{paidField: string, paid: int, paidCount: int, refundField: string, refunded: int, refundCount: int},
	 *   expenses: list<array{category: string, label: string, field: string, amount: int, count: int}>,
	 *   expenseTotal: int, profit: int,
	 *   nonDeductible: list<array{category: string, label: string, percent: int, law: string, full: int, amount: int}>,
	 *   allowances: ?array<string, mixed>,
	 *   drafts: array{count: int, gross: int},
	 *   changed: ?array{since: int, documents: list<array{invoice: string, creditNotes: list<string>}>},
	 *   turnOfYear: array{days: int, byDueDate: bool, open: int, expenses: list<array<string, mixed>>, income: list<array<string, mixed>>},
	 *   unregisteredAssets: list<array<string, mixed>>,
	 *   assetWarnings: list<array{reason: string, asset: string}>,
	 *   assetProceeds: list<array{name: string, kind: string, date: string, amount: int, counted: int}>,
	 *   vehicles: list<array{plate: string, name: string, amount: int, count: int}>,
	 *   entries: list<array{date: string, kind: string, reference: string, category: string, field: string, net: int, tax: int, amount: int, vehicle?: string, depreciation?: true}>
	 * }
	 */
	public function year(string $userId, int $companyId, int $year): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		$country = $this->countries->get($company->getCountryCode());
		$countYears = $this->payments->findCountYears($companyId);
		// Payments for which the user chose the year before or after bring their VAT along
		$paid = array_values(array_filter(
			$this->paidTaxes->between($companyId, sprintf('%04d-%s', $countYears === [] ? $year : $year - 1, '01-01'), sprintf('%04d-01-01', $year + ($countYears === [] ? 1 : 2))),
			static fn (array $t): bool => ($countYears[$t['payment_id'] ?? 0] ?? (int)substr($t['date'], 0, 4)) === $year,
		));
		// VAT of invoices from before the company became a small business has its own fields
		$oldVat = TaxHistory::since($company, TaxHistory::SMALL_BUSINESS) !== null && array_filter(array_column($paid, 'tax')) !== [];
		$small = TaxHistory::smallBusinessAllYear($company, $year);
		$rules = $country->getCashBasisRules($small && !$oldVat);
		$assetFields = $country->getAssetFormFields();
		$fields = $country->getExpenseFormFields() + ['depreciation_declining' => (string)$assetFields['declining'], 'asset_book_value' => $assetFields['bookValue']];
		$limited = $country->getLimitedExpenseShares();
		$gross = $rules['vatMethod'] === 'gross';
		$entries = [];

		$income = ['field' => $rules['incomeField'], 'net' => 0, 'tax' => 0, 'gross' => 0, 'count' => 0, 'taxFree' => 0, 'taxFreeField' => $rules['taxFreeField'], 'small' => 0, 'smallField' => $rules['smallBusinessField'], 'assets' => 0, 'assetsField' => $assetFields['proceeds']];
		// The part of the income without VAT has a form field of its own (DE), and another one if it is from the time as a small business
		$add = static function (string $date, string $reference, int $taxed, int $taxFree, int $tax, bool $asSmall) use (&$income, &$entries, $rules, $gross): void {
			$asSmall = $asSmall && $rules['smallBusinessField'] !== '';
			$income['net'] += $taxed + $taxFree;
			$income[$asSmall ? 'small' : 'taxFree'] += $taxFree;
			$income['tax'] += $tax;
			$income['gross'] += $taxed + $taxFree + $tax;
			$income['count']++;
			$parts = $rules['taxFreeField'] === '' ? [[$rules['incomeField'], $taxed + $taxFree, $tax]]
				: array_filter([[$rules['incomeField'], $taxed, $tax], [$rules[$asSmall ? 'smallBusinessField' : 'taxFreeField'], $taxFree, 0]], static fn (array $p): bool => $p[1] !== 0 || $p[2] !== 0);
			foreach ($parts as [$field, $net, $vat]) {
				$entries[] = ['date' => $date, 'kind' => 'income', 'reference' => $reference, 'category' => '',
					'field' => $field, 'net' => $net, 'tax' => $vat, 'amount' => $gross ? $net + $vat : $net];
			}
		};
		$split = [];
		$shifted = [];
		$asSmall = [];
		foreach ($paid as $t) {
			$free = $t['rate_e6'] === 0;
			// Invoices only have this category when they were issued as a small business
			if ($t['category'] === 'E') {
				$asSmall[$t['payment_id'] ?? $t['number']] = true;
			}
			if ($t['payment_id'] === null) {
				$shifted[$t['number']] ??= ['date' => $t['date'], 'free' => 0, 'tax' => 0];
				$shifted[$t['number']][$free ? 'free' : 'tax'] += $free ? $t['base'] : $t['tax'];
				continue;
			}
			$split[$t['payment_id']][$free ? 'free' : 'tax'][] = $free ? $t['base'] : $t['tax'];
		}
		foreach ($shifted as $number => $s) {
			// A credit note set off later: no money, but other rates for what was paid before
			$add($s['date'], (string)$number, -$s['tax'] - $s['free'], $s['free'], $s['tax'], isset($asSmall[$number]));
		}
		foreach ($this->payments->findPaidInWithDocument($companyId, $year) as $p) {
			$sign = $p['type'] === 'credit_note' ? -1 : 1;
			$amount = $sign * $p['amount'];
			$tax = array_sum($split[$p['id']]['tax'] ?? []);
			// Without any VAT all of it is tax-free, whatever the rounding says
			$taxFree = isset($split[$p['id']]['tax']) ? array_sum($split[$p['id']]['free'] ?? []) : $amount;
			$reference = $p['number'] . ((int)substr($p['paid_on'], 0, 4) !== $year ? ' (zählt zu ' . $year . ')' : '');
			$add($p['paid_on'], $reference, $amount - $tax - $taxFree, $taxFree, $tax, isset($asSmall[$p['id']]));
		}

		// Cash book: income without an invoice, differences of cash counts
		$shortages = [];
		foreach ($this->cashEntries->findProfitAndLoss($companyId, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)) as $e) {
			$amount = $e->getAmount();
			$incoming = ($amount > 0) !== ($e->getReversesId() !== null);
			if ($e->getType() === CashTypes::DIFFERENCE && !$incoming) {
				$shortages[] = ['date' => $e->getEntryDate(), 'reference' => $e->getNumber() . ' ' . $e->getText(), 'amount' => -$amount];
				continue;
			}
			$tax = array_sum(array_column($e->taxRows(), 'tax'));
			$taxed = array_sum(array_column(array_filter($e->taxRows(), static fn (array $r): bool => $r['rate_e6'] > 0), 'net'));
			$add($e->getEntryDate(), $e->getNumber() . ' ' . $e->getText(), $taxed, $amount - $tax - $taxed, $tax, TaxHistory::smallBusinessOn($company, $e->getEntryDate()));
		}

		$depreciation = $this->assets->forCashBasis($companyId, $year);
		$assetLines = array_flip($depreciation['linkedLines']);
		$booked = $this->parts->countingIn($companyId, $year);
		$linesOf = $this->parts->linesOf($companyId, $booked);
		$categories = [];
		$perVehicle = [];
		$nonDeductible = [];
		$inputTax = 0;
		foreach ($booked as $expense) {
			$lines = $linesOf($expense);
			$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, (bool)$company->getSmallBusiness());
			$date = substr((string)$expense->getPaidOn(), 0, 10);
			$reference = trim($expense->getNumber() . ' ' . $expense->getSupplierName());
			if ((int)substr($date, 0, 4) !== $year) {
				// Chosen by the user, see TurnOfYearService
				$reference .= ' (zählt zu ' . $year . ')';
			}
			foreach ($lines as $line) {
				$private = $line->getPrivatePercentE6();
				$deductible = ExpenseCalculator::deductibleTax($line->getTax(), (bool)$line->getDeductible(), $private, $withoutInputTax);
				$inputTax += $deductible;
				$key = $line->getCategory();
				if (isset($assetLines[(int)$line->getId()])) {
					// Bought an asset: its depreciation counts instead (below); the input tax is deductible now
					if ($deductible !== 0) {
						$entries[] = ['date' => $date, 'kind' => 'expense', 'reference' => $reference . ', Vorsteuer', 'category' => $key,
							'field' => $rules['inputTaxField'], 'net' => 0, 'tax' => $deductible, 'amount' => $gross ? $deductible : 0];
					}
					continue;
				}
				// Business share of the gross amount without the deductible input tax
				$amount = ExpenseCalculator::businessShare($line->getNet() + $line->getTax(), $private) - $deductible;
				$plate = (string)$line->getVehicle();
				if ($plate !== '' || $key === 'vehicle') {
					$perVehicle[$plate] ??= ['amount' => 0, 'count' => 0];
					$perVehicle[$plate]['amount'] += $amount;
					$perVehicle[$plate]['count']++;
				}
				if (isset($limited[$key])) {
					// Only partly deductible (entertainment); the input tax stays deductible
					$full = $amount;
					$amount = self::percentOf($full, $limited[$key]['percent']);
					$nonDeductible[$key] ??= ['category' => $key, 'label' => ExpenseCategories::label($key), 'percent' => $limited[$key]['percent'], 'law' => $limited[$key]['law'], 'full' => 0, 'amount' => 0];
					$nonDeductible[$key]['full'] += $full;
					$nonDeductible[$key]['amount'] += $full - $amount;
				}
				$categories[$key] ??= ['category' => $key, 'label' => ExpenseCategories::label($key), 'field' => $fields[$key] ?? '', 'amount' => 0, 'count' => 0];
				$categories[$key]['amount'] += $amount;
				$categories[$key]['count']++;
				$entries[] = ['date' => $date, 'kind' => 'expense', 'reference' => $reference, 'category' => $key,
					'field' => $fields[$key] ?? '', 'net' => $amount, 'tax' => $deductible, 'amount' => $gross ? $amount + $deductible : $amount, 'vehicle' => $plate];
			}
		}
		foreach ($shortages as $s) {
			$categories['other'] ??= ['category' => 'other', 'label' => ExpenseCategories::label('other'), 'field' => $fields['other'] ?? '', 'amount' => 0, 'count' => 0];
			$categories['other']['amount'] += $s['amount'];
			$categories['other']['count']++;
			$entries[] = ['date' => $s['date'], 'kind' => 'expense', 'reference' => $s['reference'], 'category' => 'other',
				'field' => $fields['other'] ?? '', 'net' => $s['amount'], 'tax' => 0, 'amount' => $s['amount']];
		}
		foreach ($depreciation['entries'] as ['category' => $key, 'date' => $date, 'reference' => $reference, 'amount' => $amount]) {
			$categories[$key] ??= ['category' => $key, 'label' => ExpenseCategories::label($key), 'field' => $fields[$key] ?? '', 'amount' => 0, 'count' => 0];
			$categories[$key]['amount'] += $amount;
			$categories[$key]['count']++;
			$entries[] = ['date' => $date, 'kind' => 'expense', 'reference' => $reference,
				'category' => $key, 'field' => $fields[$key] ?? '', 'net' => $amount, 'tax' => 0, 'amount' => $amount, 'depreciation' => true];
		}
		$assetWarnings = $depreciation['warnings'];
		$assetProceeds = [];
		foreach ($depreciation['proceeds'] as $p) {
			$sold = $p['kind'] === Disposal::SOLD;
			// A sale is in the income already, with its invoice or in the cash book: it only moves to its own field.
			$soldAsSmall = $rules['smallBusinessField'] !== '' && TaxHistory::smallBusinessOn($company, $p['date']);
			$ordinary = $soldAsSmall ? $income['small'] : $income['net'] - $income['assets'] - $income['small'] - ($rules['taxFreeField'] !== '' ? $income['taxFree'] : 0);
			if ($sold && $p['amount'] > $ordinary) {
				$assetWarnings[] = ['reason' => 'income', 'asset' => $p['name']];
				continue;
			}
			$assetProceeds[] = $p;
			$income['assets'] += $p['counted'];
			$change = $sold ? $p['counted'] - $p['amount'] : $p['counted'];
			$income['net'] += $change;
			$income['gross'] += $change;
			if ($sold) {
				$income['small'] -= $soldAsSmall ? $p['amount'] : 0;
				$entries[] = ['date' => $p['date'], 'kind' => 'income', 'reference' => 'Umgliederung Verkauf ' . $p['name'], 'category' => '',
					'field' => $rules[$soldAsSmall ? 'smallBusinessField' : 'incomeField'], 'net' => -$p['amount'], 'tax' => 0, 'amount' => -$p['amount']];
			}
			$entries[] = ['date' => $p['date'], 'kind' => 'income', 'reference' => ($sold ? 'Verkauf ' : 'Entnahme ') . $p['name'], 'category' => '',
				'field' => $assetFields['proceeds'], 'net' => $p['counted'], 'tax' => 0, 'amount' => $p['counted']];
		}

		// VAT settled with the tax office: an expense or income where the form asks for it
		$settled = ['paidField' => $rules['vatPaidField'], 'paid' => 0, 'paidCount' => 0, 'refundField' => $rules['vatRefundField'], 'refunded' => 0, 'refundCount' => 0];
		$vatPayments = $this->vatPayments->findCountedIn($companyId, $year);
		$balance = array_sum(array_map(static fn (VatPayment $p): int => $p->getAmount(), $vatPayments));
		foreach ($vatPayments as $p) {
			// Netted: refunds lower the payments, or the other way round
			$refund = $rules['vatNetted'] ? $balance < 0 : $p->getAmount() < 0;
			$amount = $refund ? -$p->getAmount() : $p->getAmount();
			$settled[$refund ? 'refunded' : 'paid'] += $amount;
			$settled[$refund ? 'refundCount' : 'paidCount']++;
			$field = $settled[$refund ? 'refundField' : 'paidField'];
			if ($field !== '') {
				$entries[] = ['date' => $p->getPaidOn(), 'kind' => $refund ? 'income' : 'expense',
					'reference' => ($p->getAmount() < 0 ? 'USt-Erstattung ' : 'USt-Zahlung ') . self::vatPeriod($p->getPeriod(), $p->getVatYear()), 'category' => '',
					'field' => $field, 'net' => 0, 'tax' => $amount, 'amount' => $amount];
			}
		}

		$order = array_flip(array_keys(array_merge(array_slice(ExpenseCategories::LABELS, 0, 4), ['depreciation_declining' => 0, 'asset_book_value' => 0], ExpenseCategories::LABELS)));
		uasort($categories, static fn (array $a, array $b): int => ($order[$a['category']] ?? 99) <=> ($order[$b['category']] ?? 99));
		$expenseTotal = array_sum(array_column($categories, 'amount'));
		usort($entries, static fn (array $a, array $b): int => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

		$turn = $this->turnOfYear->forYear($companyId, $year);
		$turn['income'] = $this->incomeTurn->forYear($companyId, $year);
		$turn['open'] += count(array_filter($turn['income'], static fn (array $r): bool => $r['asked'] && $r['countYear'] === null));

		$profit = $income['net'] - $expenseTotal;
		if ($gross) {
			// Gross method: received VAT is income, paid input tax an expense
			$profit += $income['tax'] - $inputTax;
		}
		if ($settled['paidField'] !== '') {
			$profit += $settled['refunded'] - $settled['paid'];
		}
		return [
			'year' => $year,
			'currency' => $company->getCurrency() ?: 'EUR',
			'vatMethod' => $rules['vatMethod'],
			'income' => $income,
			'vat' => ['incomeField' => $rules['vatIncomeField'], 'received' => $income['tax'], 'inputTaxField' => $rules['inputTaxField'], 'inputTax' => $inputTax],
			'vatPayments' => $settled,
			'expenses' => array_values($categories),
			'expenseTotal' => $expenseTotal,
			'nonDeductible' => array_values($nonDeductible),
			'profit' => $profit,
			'allowances' => $this->allowances($company, $year, $profit),
			'drafts' => $this->drafts->between($companyId, sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1), false),
			'changed' => $this->changed->find($companyId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year), null),
			'turnOfYear' => $turn,
			'unregisteredAssets' => $depreciation['unregistered'],
			'assetWarnings' => $assetWarnings,
			'assetProceeds' => $assetProceeds,
			'vehicles' => $this->vehicleCosts($companyId, $perVehicle),
			'entries' => $entries,
		];
	}

	/**
	 * What the profit is lowered by in the Austrian tax return: investment
	 * allowance and Grundfreibetrag. "basic" is 0 for corporations and losses.
	 *
	 * @return ?array{claimed: list<array<string, mixed>>, addedBack: list<array<string, mixed>>, open: list<array<string, mixed>>, capped: bool, addBackField: string, basicField: string, basic: int, owner: string, profit: int}
	 */
	private function allowances(Company $company, int $year, int $profit): ?array {
		$investment = $this->assets->investmentAllowance((int)$company->getId(), $year);
		if ($investment === null) {
			return null;
		}
		$profit += array_sum(array_column($investment['addedBack'], 'amount')) - array_sum(array_column($investment['claimed'], 'amount'));
		$owner = ProfitAllowances::owner((string)$company->getLegalForm(), $company->getName());
		$basic = $owner === 'corporation' ? 0 : ProfitAllowances::basic($profit, $year);
		return $investment + [
			'addBackField' => ProfitAllowances::ADD_BACK_FIELD,
			'basicField' => ProfitAllowances::BASIC_FIELD,
			'basic' => $basic,
			'owner' => $owner,
			'profit' => $profit - $basic,
		];
	}

	/**
	 * @param array<string, array{amount: int, count: int}> $perVehicle by plate; "" = vehicle costs without one
	 * @return list<array{plate: string, name: string, amount: int, count: int}> costs without a plate last
	 */
	private function vehicleCosts(int $companyId, array $perVehicle): array {
		if ($perVehicle === []) {
			return [];
		}
		$names = [];
		foreach ($this->vehicles->search($companyId, null, true) as $vehicle) {
			$names[$vehicle->getPlate()] = (string)$vehicle->getName();
		}
		$costs = [];
		foreach ($perVehicle as $plate => $cost) {
			// A plate of digits only is an integer as array key
			$costs[] = ['plate' => (string)$plate, 'name' => $names[$plate] ?? ''] + $cost;
		}
		usort($costs, static fn (array $a, array $b): int => [$a['plate'] === '', $a['plate']] <=> [$b['plate'] === '', $b['plate']]);
		return $costs;
	}

	/** CSV (semicolon, decimal comma) of the single entries for the tax advisor. */
	public function csv(string $userId, int $companyId, int $year): string {
		$report = $this->year($userId, $companyId, $year);
		$out = fopen('php://temp', 'r+');
		fputcsv($out, ['Datum', 'Art', 'Beleg', 'Kategorie', 'Formularfeld', 'Netto', 'USt/Vorsteuer', 'Betrag', 'Kennzeichen'], ';', '"', '');
		foreach ($report['entries'] as $e) {
			fputcsv($out, [
				$e['date'], $e['kind'] === 'income' ? 'Einnahme' : 'Ausgabe', self::cell($e['reference']),
				$e['category'] !== '' ? ExpenseCategories::label($e['category']) : '', $e['field'],
				self::money($e['net']), self::money($e['tax']), self::money($e['amount']), self::cell($e['vehicle'] ?? ''),
			], ';', '"', '');
		}
		rewind($out);
		$csv = (string)stream_get_contents($out);
		fclose($out);
		return "\u{FEFF}" . $csv;
	}

	/** Period of a VAT payment for the German reports. */
	private static function vatPeriod(string $period, int $year): string {
		return match (true) {
			$period === 'year' => 'Jahreserklärung ' . $year,
			$period === 'special' => 'Sondervorauszahlung ' . $year,
			$period[0] === 'Q' => $period[1] . '. Quartal ' . $year,
			default => $period . '/' . $year,
		};
	}

	/** Share of an amount in whole percent, commercially rounded. */
	public static function percentOf(int $amount, int $percent): int {
		return BigDecimal::of($amount)->multipliedBy($percent)->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt();
	}

	private static function money(int $cents): string {
		return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . ',' . str_pad((string)(abs($cents) % 100), 2, '0', STR_PAD_LEFT);
	}

	/** Prevents formula injection in spreadsheet programs. */
	private static function cell(string $value): string {
		return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
	}
}

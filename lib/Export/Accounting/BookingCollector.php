<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Country\AbstractCountryModule;
use OCA\Faktura\Db\AssetMapper;
use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\CashBookMapper;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\ExpenseParts;
use OCA\Faktura\Service\InputTax;
use OCA\Faktura\Service\PaidTaxes;
use OCA\Faktura\Service\TaxHistory;

/**
 * Turns the finalized documents, booked expenses and payments of a period
 * into format-neutral bookings:
 *
 * - invoices and credit notes (by issue date): debtor account against the
 *   revenue account of the VAT case, one booking per VAT breakdown line
 * - expenses (on the day their input tax counts, see InputTax): expense account
 *   against bank or cash; the private share goes to the private account.
 *   With personal creditor accounts the expense is booked against the
 *   supplier's creditor account, and the payment (by payment date) as
 *   creditor against bank or cash. Without them this is only done for
 *   expenses that were booked before they were paid, on the collective
 *   creditors account
 * - payments (by payment date): bank or cash against the debtor account,
 *   with the invoice number for matching open items
 * - cash income without an invoice: cash against the revenue account, one
 *   booking per VAT rate
 * - cash book entries made by hand (private deposits and withdrawals, money
 *   from and to the bank, differences of a cash count). Cash payments and
 *   expenses are not exported again: they are the bookings above. An expense
 *   paid in cash on another day than its receipt date goes through the
 *   transit account, so the cash account matches the cash book every day.
 *   The reversal of one from before the cash book stays on that account: it
 *   moved no cash, the tax advisor clears it
 */
class BookingCollector {
	public function __construct(
		private DocumentTaxMapper $taxes,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $expenseLines,
		private ExpenseParts $expenseParts,
		private PaymentMapper $payments,
		private BankAccountMapper $bankAccounts,
		private CashBookMapper $cashBooks,
		private CashEntryMapper $cashEntries,
		private AssetMapper $assets,
		private PaidTaxes $paidTaxes,
		private InputTax $inputTax,
	) {
	}

	/**
	 * @param array{accounts: array<string, string>} $settings see AccountingSettings
	 * @param array<int, string> $debtorAccounts personal debtor account per customer id (empty: collective account)
	 * @param (callable(Expense): string)|null $creditor personal creditor account of an expense's supplier (null: book against bank or cash)
	 * @param string $from first day, Y-m-d
	 * @param string $to day after the last day, Y-m-d
	 * @return array{bookings: list<Booking>, warnings: list<array{code: string, document: string}>}
	 */
	public function collect(Company $company, array $settings, string $from, string $to, array $debtorAccounts = [], ?callable $creditor = null): array {
		$accounts = $settings['accounts'];
		// By the customer of the document, not of its snapshot: a restored backup has new ids
		$debtor = static fn (?int $customerId): string => $debtorAccounts[$customerId ?? 0] ?? $accounts['debtors'];
		$bookings = [];
		$warnings = [];
		$companyId = (int)$company->getId();

		// A down payment becomes revenue when it is paid, as its VAT is due then
		$paidDown = [];
		$paid = $this->paidTaxes->between($companyId, $from, $to);
		foreach ($paid as $t) {
			if ($t['prepayment'] && $t['category'] !== PaidTaxes::EXCESS && !$t['surplus']) {
				// Paid back with a credit note: negative here, but an open item of its own in RZL
				$credit = $t['document_id'] !== $t['invoice_id'];
				$sign = $credit ? -1 : 1;
				$paidDown[] = ['type' => $credit ? 'credit_note' : 'invoice', 'base' => $sign * $t['base'], 'tax' => $sign * $t['tax'], 'due_date' => null] + $t;
			}
		}
		$issued = array_filter($this->taxes->findIssuedForExport($companyId, $from, $to), static fn (array $row): bool => !$row['prepayment']);
		foreach ([...$issued, ...$paidDown] as $row) {
			// Documents are only exempt when they were issued as a small business, whatever the company is now
			$case = $row['category'] === 'E' ? 'small_business' : self::revenueCase($row['category'], (string)($row['customer']['country_code'] ?? ''), $company);
			$rate = ScaledDecimal::toString($row['rate_e6']);
			$key = $case === 'standard' ? 'revenue_' . str_replace('.', '_', $rate) : 'revenue_' . $case;
			if (!isset($accounts[$key])) {
				$warnings[] = ['code' => 'no_revenue_account', 'document' => $row['number'] . ' (' . $row['category'] . ' ' . $rate . ' %)'];
				continue;
			}
			$gross = $row['base'] + $row['tax'];
			if ($gross === 0) {
				continue;
			}
			$vatId = in_array($case, ['ic_supply', 'rc_eu', 'rc_domestic'], true) ? self::vatId($row['customer']['vat_id'] ?? null) : null;
			$bookings[] = new Booking(
				kind: $row['type'], date: $row['date'], number: $row['number'],
				account: $debtor($row['customer_id']), contraAccount: $accounts[$key],
				// A negative line (discount) of an invoice goes the other way
				debit: ($row['type'] !== 'credit_note') === ($gross > 0), amount: abs($gross), net: abs($row['base']), tax: abs($row['tax']),
				rateE6: $row['rate_e6'], taxType: $row['tax'] !== 0 ? Booking::OUTPUT_TAX : Booking::NO_TAX, vatCase: $case,
				text: (string)($row['customer']['name'] ?? ''), vatId: $vatId, reference: null, dueDate: $row['due_date'],
				receipt: 'document:' . $row['document_id'],
			);
		}

		// Cash discounts go back on the revenue account of the invoice, with their VAT. So does what
		// was written off without VAT, as the VAT return takes it off the same field.
		foreach ($this->paidTaxes->discounts($companyId, $from, $to) as $t) {
			$case = $t['category'] === 'E' ? 'small_business' : self::revenueCase($t['category'], $t['buyer_country'], $company);
			$key = $case === 'standard' ? 'revenue_' . str_replace('.', '_', ScaledDecimal::toString($t['rate_e6'])) : 'revenue_' . $case;
			if ($t['write_off']) {
				$loss = $case === 'standard' ? str_replace('revenue_', 'bad_debts_', $key) : ($t['category'] === 'E' ? 'bad_debts_0' : $key);
				$key = isset($accounts[$loss]) ? $loss : $key;
			}
			$gross = $t['base'] + $t['tax'];
			if ($gross === 0 || !isset($accounts[$key])) {
				continue; // a missing account is reported with the invoice
			}
			$bookings[] = new Booking(
				kind: $t['write_off'] ? 'write_off' : 'discount', date: $t['date'], number: $t['number'],
				account: $debtor($t['customer_id']), contraAccount: $accounts[$key],
				debit: $gross < 0, amount: abs($gross), net: abs($t['base']), tax: abs($t['tax']),
				rateE6: $t['rate_e6'], taxType: $t['tax'] !== 0 ? Booking::OUTPUT_TAX : Booking::NO_TAX, vatCase: $case,
				text: ($t['write_off'] ? 'Forderungsausfall ' : 'Skonto ') . ($t['customer']['name'] ?? ''),
				vatId: in_array($case, ['ic_supply', 'rc_eu', 'rc_domestic'], true) ? self::vatId($t['customer']['vat_id'] ?? null) : null,
				reference: $t['number'], creditNote: $t['document_id'] !== $t['invoice_id'],
			);
		}

		$expenses = $this->inputTax->between($company, $from, $to);
		$linesOf = $this->expenseParts->linesOf($companyId, $expenses);
		// Assets bought are written off in the asset register, not on the day of the purchase
		$assetLines = [];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			if ($asset->getExpenseLineId() !== null && ($asset->getCategory() !== 'low_value_assets' || $asset->getMethod() !== Depreciation::IMMEDIATE)) {
				$assetLines[$asset->getExpenseLineId()] = true;
			}
		}
		// A cash discount lowers their cost
		foreach (array_intersect_key($this->expenseLines->findDiscounts($companyId), $assetLines) as $discount) {
			$assetLines[(int)$discount->getId()] = true;
		}
		$cashStart = $this->cashBooks->findOfCompany($companyId)?->getStartDate();
		// Receipt and payment on different days, one of them since the cash book began
		$viaTransit = function (Expense $e) use ($company, $cashStart): bool {
			$day = (string)$this->inputTax->day($company, $e);
			return $cashStart !== null && $e->getPaymentMethod() === 'cash' && $e->getPaidOn() !== $day && max((string)$e->getPaidOn(), $day) >= $cashStart;
		};
		// Reversal of a purchase from before the cash book: moves no cash, see CashLedger::recordExpense()
		$outsideBook = fn (Expense $e): bool => $cashStart !== null && $e->getPaymentMethod() === 'cash' && $e->getReversesId() !== null
			&& (string)$e->getPaidOn() >= $cashStart && $this->cashEntries->findByExpense($companyId, (int)$e->getId()) === null;
		// Booked before it was paid: the debt stands on a creditors account until then
		$creditorOf = static fn (Expense $e): ?string => $creditor !== null ? $creditor($e) : ($e->isPaidLater() ? $accounts['creditors'] : null);
		// What clears another expense on the creditors account carries its number, so that the open item is closed
		$numberOf = function (Expense $e) use ($companyId): string {
			$other = match ($e->getPaymentMethod()) {
				Payment::DISCOUNT => $e->getDiscountOfId() ?? $e->getReversesId(),
				Payment::OFFSET => $e->getReversesId(),
				default => null,
			};
			return (string)($other !== null ? $this->expenses->findInCompany($companyId, $other) : $e)->getNumber();
		};
		$unclear = [];
		foreach ($expenses as $expense) {
			$date = (string)$this->inputTax->day($company, $expense);
			$money = $expense->getPaymentMethod() === 'cash' ? $accounts[$viaTransit($expense) || $outsideBook($expense) ? 'cash_transit' : 'cash'] : $accounts['bank'];
			$account = $creditorOf($expense);
			$contra = $account ?? $money;
			$number = $numberOf($expense);
			$lines = $linesOf($expense);
			$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, (bool)$company->getSmallBusiness());
			foreach ($lines as $line) {
				if (self::mayBeReverseCharge($expense, $line, $company)) {
					$unclear[$expense->getNumber() . ' (' . $expense->getSupplierName() . ')'] = true;
				}
				$net = $line->getNet();
				$tax = $line->getTax();
				$deductible = ExpenseCalculator::deductibleTax(abs($tax), (bool)$line->getDeductible(), $line->getPrivatePercentE6(), $withoutInputTax);
				if ($deductible > 0) {
					$business = ExpenseCalculator::businessShare(abs($net), $line->getPrivatePercentE6()) + $deductible;
					$taxType = Booking::INPUT_TAX;
					$case = 'standard';
				} else {
					$business = ExpenseCalculator::businessShare(abs($net + $tax), $line->getPrivatePercentE6());
					$taxType = Booking::NO_TAX;
					$case = $tax !== 0 ? 'non_deductible' : 'standard';
				}
				$private = abs($net + $tax) - $business;
				$text = self::expenseText($expense->getSupplierName(), $line->getVehicle());
				// Reversals and refunds of a supplier: money or debt goes the other way
				$negative = $net + $tax < 0;
				$common = [
					'date' => $date, 'number' => $number, 'contraAccount' => $contra, 'debit' => !$negative,
					'text' => $text, 'vatId' => self::vatId($expense->getSupplierVatId()),
					'reference' => $expense->getReceiptNumber(), 'reversal' => $negative, 'openItem' => $account !== null,
					'receipt' => 'expense:' . $expense->getId(),
				];
				if ($business !== 0) {
					$bookings[] = new Booking(
						...$common,
						kind: 'expense', account: (isset($assetLines[(int)$line->getId()]) ? $accounts['fixed_assets'] ?? null : null) ?? $accounts[AccountingSettings::expenseKey($line->getCategory())],
						amount: $business, net: $business - ($taxType === Booking::INPUT_TAX ? $deductible : 0),
						tax: $taxType === Booking::INPUT_TAX ? $deductible : 0, rateE6: $line->getVatRateE6(),
						taxType: $taxType, vatCase: $case,
					);
				}
				if ($private > 0) {
					$bookings[] = new Booking(
						...$common,
						kind: 'private', account: $accounts['private'], amount: $private, net: $private, tax: 0, rateE6: 0,
						taxType: Booking::NO_TAX, vatCase: 'standard',
					);
				}
			}
		}

		foreach (array_keys($unclear) as $document) {
			$warnings[] = ['code' => 'reverse_charge', 'document' => $document];
		}

		foreach ($this->expenseParts->paidBetween($companyId, $from, $to) as $expense) {
			if ($expense->getGrossTotal() === 0) {
				continue;
			}
			$account = $creditorOf($expense);
			if ($account !== null) {
				if (!$expense->movedMoney()) {
					continue;
				}
				// Payments clear the creditor; a reversal takes back the payment of the reversed expense
				$moved = $expense->getGrossTotal() + ($expense->isPaidLater() && !$expense->isPart ? $this->expenses->findDiscountOf($companyId, (int)$expense->getId())?->getGrossTotal() ?? 0 : 0);
				$reversal = $moved < 0;
				$bookings[] = new Booking(
					kind: 'expense_payment', date: (string)$expense->getPaidOn(), number: (string)$expense->getNumber(),
					account: $expense->getPaymentMethod() === 'cash' ? $accounts[$outsideBook($expense) ? 'cash_transit' : 'cash'] : $accounts['bank'], contraAccount: $account,
					debit: $reversal, amount: abs($moved), net: abs($moved), tax: 0, rateE6: 0,
					taxType: Booking::NO_TAX, vatCase: 'standard', text: $expense->getSupplierName(),
					reference: $expense->getReceiptNumber(), reversal: $reversal,
				);
			} elseif ($viaTransit($expense) && !$outsideBook($expense)) {
				$bookings[] = new Booking(
					kind: 'cash', date: (string)$expense->getPaidOn(), number: (string)$expense->getNumber(),
					account: $accounts['cash'], contraAccount: $accounts['cash_transit'], debit: $expense->getGrossTotal() < 0,
					amount: abs($expense->getGrossTotal()), net: abs($expense->getGrossTotal()), tax: 0, rateE6: 0,
					taxType: Booking::NO_TAX, vatCase: 'standard', text: $expense->getSupplierName(), reference: $expense->getReceiptNumber(),
				);
			}
		}

		foreach ($cashStart !== null ? $this->cashEntries->findBetween($companyId, $from, $to) : [] as $entry) {
			$receipt = $entry->getFileId() !== null ? 'cash:' . $entry->getId() : null;
			if ($entry->getType() === CashTypes::INCOME) {
				foreach ($entry->taxRows() as $t) {
					$rate = ScaledDecimal::toString($t['rate_e6']);
					$case = $t['rate_e6'] > 0 ? 'standard' : self::revenueCase($t['category'] ?? 'E', '', $company, $entry->getEntryDate());
					$key = $case === 'standard' ? 'revenue_' . str_replace('.', '_', $rate) : 'revenue_' . $case;
					$gross = $t['net'] + $t['tax'];
					if ($gross === 0) {
						continue;
					}
					if (!isset($accounts[$key])) {
						$warnings[] = ['code' => 'no_revenue_account', 'document' => $entry->getNumber() . ' (' . $rate . ' %)'];
						continue;
					}
					$bookings[] = new Booking(
						kind: 'cash', date: $entry->getEntryDate(), number: $entry->getNumber(), account: $accounts['cash'], contraAccount: $accounts[$key],
						debit: $gross > 0, amount: abs($gross), net: abs($t['net']), tax: abs($t['tax']), rateE6: $t['rate_e6'],
						taxType: $t['tax'] !== 0 ? Booking::OUTPUT_TAX : Booking::NO_TAX, vatCase: $case, text: $entry->getText(),
						reference: $entry->getReceiptNumber(), reversal: $entry->getReversesId() !== null, revenue: true, receipt: $receipt,
					);
				}
				continue;
			}
			// The original direction decides the account, also for a reversal
			$incoming = ($entry->getAmount() > 0) !== ($entry->getReversesId() !== null);
			$contra = match ($entry->getType()) {
				CashTypes::PRIVATE_DEPOSIT => $accounts['private_deposit'],
				CashTypes::PRIVATE_WITHDRAWAL => $accounts['private'],
				CashTypes::FROM_BANK, CashTypes::TO_BANK => $accounts['cash_transit'],
				CashTypes::DIFFERENCE => $accounts[$incoming ? 'cash_surplus' : 'cash_shortage'],
				default => null,
			};
			if ($contra === null) {
				continue;
			}
			$bookings[] = new Booking(
				kind: 'cash', date: $entry->getEntryDate(), number: $entry->getNumber(), account: $accounts['cash'], contraAccount: $contra,
				debit: $entry->getAmount() > 0, amount: abs($entry->getAmount()), net: abs($entry->getAmount()), tax: 0, rateE6: 0,
				taxType: Booking::NO_TAX, vatCase: 'standard', text: $entry->getText(), reference: $entry->getReceiptNumber(),
				reversal: $entry->getReversesId() !== null, receipt: $receipt,
			);
		}

		// Bank accounts with a G/L account of their own
		$ledger = [];
		foreach ($this->bankAccounts->findByCompany($companyId) as $bankAccount) {
			if ($bankAccount->getLedgerAccount() !== null) {
				$ledger[(int)$bankAccount->getId()] = $bankAccount->getLedgerAccount();
			}
		}
		foreach ($this->payments->findForExport($companyId, $from, $to) as $p) {
			if ($p['amount'] === 0 || in_array($p['method'], Payment::NO_MONEY, true)) {
				continue;
			}
			$bookings[] = new Booking(
				kind: $p['method'] === Payment::OFFSET ? 'offset' : 'payment', date: $p['paid_on'], number: (string)$p['number'],
				// Set off against another invoice: no money, both bookings cancel out on the transit account
				account: $p['method'] === Payment::OFFSET ? $accounts['cash_transit'] : ($p['method'] === 'cash' ? $accounts['cash'] : ($ledger[$p['bank_account_id'] ?? 0] ?? $accounts['bank'])), contraAccount: $debtor($p['customer_id']),
				// Return debits and reversed cash payments are negative: money out again
				debit: ($p['type'] !== 'credit_note') === ($p['amount'] > 0), amount: abs($p['amount']), net: abs($p['amount']), tax: 0, rateE6: 0,
				taxType: Booking::NO_TAX, vatCase: 'standard', text: (string)($p['customer']['name'] ?? ''),
				reference: $p['number'], creditNote: $p['type'] === 'credit_note',
			);
		}

		// Paid more than invoiced: stays open on the debtor until it is paid back or the tax advisor clears it
		$excess = $surplus = $vat = [];
		foreach ($paid as $t) {
			if ($t['category'] === PaidTaxes::EXCESS) {
				$excess[$t['number']] = ($excess[$t['number']] ?? 0) + $t['base'];
			} elseif ($t['surplus']) {
				$surplus[$t['number']] = ($surplus[$t['number']] ?? 0) + $t['base'] + $t['tax'];
				$vat[$t['number']] = ($vat[$t['number']] ?? 0) + $t['tax'];
			}
		}
		$euro = static fn (int $cents): string => number_format($cents / 100, 2, ',', '.') . ' EUR';
		foreach (array_filter($excess) as $number => $amount) {
			$warnings[] = ['code' => 'overpaid', 'document' => $number . ' (' . $euro($amount) . ')'];
		}
		foreach (array_filter($surplus) as $number => $amount) {
			$warnings[] = ['code' => 'overpaid_vat', 'document' => $number . ' (' . $euro($amount) . ', ' . $euro($vat[$number]) . ')'];
		}

		usort($bookings, static fn (Booking $a, Booking $b) => [$a->date, self::order($a->kind), $a->number] <=> [$b->date, self::order($b->kind), $b->number]);
		return ['bookings' => $bookings, 'warnings' => $warnings];
	}

	/** VAT case of a revenue line (EN 16931 VAT category); $day: whether the company was a small business then, null: now. */
	public static function revenueCase(string $category, string $buyerCountry, Company $company, ?string $day = null): string {
		return match ($category) {
			'S' => 'standard',
			'K' => 'ic_supply',
			'G' => 'export',
			'AE' => match (true) {
				$buyerCountry === $company->getCountryCode() => 'rc_domestic',
				// Services outside the EU are not in the EC sales list and have an account of their own
				!AbstractCountryModule::isEuCountry($buyerCountry) => 'not_taxable',
				default => 'rc_eu',
			},
			'E' => ($day === null ? $company->getSmallBusiness() : TaxHistory::smallBusinessOn($company, $day)) ? 'small_business' : 'exempt',
			'O' => 'not_taxable',
			'Z' => 'zero_rate',
			default => 'exempt',
		};
	}

	/**
	 * Supplier and licence plate. A long name is shortened, so that the plate
	 * is not cut off by the writers (RZL: 40 characters, DATEV: 60 with
	 * "Privatanteil" in front).
	 */
	public static function expenseText(string $supplier, ?string $plate): string {
		return $plate === null ? $supplier : trim(mb_substr($supplier, 0, 39 - mb_strlen($plate))) . ' ' . $plate;
	}

	/**
	 * Bought without VAT from abroad or from a subcontractor: the company may
	 * owe the VAT itself, which neither the booking nor the VAT return shows.
	 */
	private static function mayBeReverseCharge(Expense $expense, ExpenseLine $line, Company $company): bool {
		if ($line->getTax() !== 0 || $line->getNet() === 0) {
			return false;
		}
		$vatId = (string)self::vatId($expense->getSupplierVatId());
		$countries = array_filter([$expense->getSupplierCountry(), preg_match('/^[A-Z]{2}/', $vatId) === 1 ? substr($vatId, 0, 2) : null]);
		return array_diff($countries, [$company->getCountryCode()]) !== [] || $line->getCategory() === 'subcontractors';
	}

	private static function vatId(mixed $value): ?string {
		return is_string($value) && $value !== '' ? strtoupper((string)preg_replace('/\s+/', '', $value)) : null;
	}

	/** A cash discount comes before its payment: RZL only clears the invoice in this order. */
	private static function order(string $kind): int {
		return ['invoice' => 0, 'credit_note' => 1, 'expense' => 2, 'private' => 3, 'discount' => 4, 'write_off' => 4, 'payment' => 5, 'offset' => 5, 'expense_payment' => 6, 'cash' => 7][$kind] ?? 9;
	}
}

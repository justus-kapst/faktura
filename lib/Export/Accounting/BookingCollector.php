<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Money\ScaledDecimal;

/**
 * Turns the finalized documents, booked expenses and payments of a period
 * into format-neutral bookings:
 *
 * - invoices and credit notes (by issue date): debtor account against the
 *   revenue account of the VAT case, one booking per VAT breakdown line
 * - expenses (by receipt date, reversals by their date): expense account
 *   against bank or cash; the private share goes to the private account.
 *   With personal creditor accounts the expense is booked against the
 *   supplier's creditor account, and the payment (by payment date) as
 *   creditor against bank or cash
 * - payments (by payment date): bank or cash against the debtor account,
 *   with the invoice number for matching open items
 */
class BookingCollector {
	public function __construct(
		private DocumentTaxMapper $taxes,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $expenseLines,
		private PaymentMapper $payments,
		private BankAccountMapper $bankAccounts,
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
		$debtor = static fn (array $customer): string => $debtorAccounts[(int)($customer['id'] ?? 0)] ?? $accounts['debtors'];
		$bookings = [];
		$warnings = [];
		$companyId = (int)$company->getId();

		foreach ($this->taxes->findIssuedForExport($companyId, $from, $to) as $row) {
			$case = self::revenueCase($row['category'], (string)($row['customer']['country_code'] ?? ''), $company);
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
				account: $debtor($row['customer']), contraAccount: $accounts[$key],
				debit: $row['type'] !== 'credit_note', amount: abs($gross), net: abs($row['base']), tax: abs($row['tax']),
				rateE6: $row['rate_e6'], taxType: $row['tax'] !== 0 ? Booking::OUTPUT_TAX : Booking::NO_TAX, vatCase: $case,
				text: (string)($row['customer']['name'] ?? ''), vatId: $vatId, reference: null, dueDate: $row['due_date'],
				receipt: 'document:' . $row['document_id'],
			);
		}

		$expenses = $this->expenses->findForExport($companyId, $from, $to);
		$byExpense = $this->expenseLines->findByExpenses($companyId, array_map(fn ($e) => (int)$e->getId(), $expenses));
		$small = (bool)$company->getSmallBusiness();
		foreach ($expenses as $expense) {
			$reversal = $expense->getReversesId() !== null;
			$date = (string)($reversal ? $expense->getPaidOn() : $expense->getReceiptDate());
			$money = $expense->getPaymentMethod() === 'cash' ? $accounts['cash'] : $accounts['bank'];
			$contra = $creditor !== null ? $creditor($expense) : $money;
			foreach ($byExpense[$expense->getId()] ?? [] as $line) {
				$net = $line->getNet();
				$tax = $line->getTax();
				$deductible = ExpenseCalculator::deductibleTax(abs($tax), (bool)$line->getDeductible(), $line->getPrivatePercentE6(), $small);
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
				// The booking text is short: the plate must not be cut off by a long name
				$text = $line->getVehicle() !== null ? mb_substr($expense->getSupplierName(), 0, 35) . ' ' . $line->getVehicle() : $expense->getSupplierName();
				$common = [
					'date' => $date, 'number' => (string)$expense->getNumber(), 'contraAccount' => $contra, 'debit' => !$reversal,
					'text' => $text, 'vatId' => self::vatId($expense->getSupplierVatId()),
					'reference' => $expense->getReceiptNumber(), 'reversal' => $reversal, 'openItem' => $creditor !== null,
					'receipt' => 'expense:' . $expense->getId(),
				];
				if ($business !== 0) {
					$bookings[] = new Booking(
						...$common,
						kind: 'expense', account: $accounts[AccountingSettings::expenseKey($line->getCategory())],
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

		if ($creditor !== null) {
			// Payments clear the creditor; a reversal (dated like its payment)
			// takes back the payment of the reversed expense
			$reversals = array_filter($expenses, static fn ($e) => $e->getReversesId() !== null);
			foreach ([...$this->expenses->findPaidForExport($companyId, $from, $to), ...$reversals] as $expense) {
				if ($expense->getGrossTotal() === 0) {
					continue;
				}
				$reversal = $expense->getReversesId() !== null;
				$bookings[] = new Booking(
					kind: 'expense_payment', date: (string)$expense->getPaidOn(), number: (string)$expense->getNumber(),
					account: $expense->getPaymentMethod() === 'cash' ? $accounts['cash'] : $accounts['bank'], contraAccount: $creditor($expense),
					debit: $reversal, amount: abs($expense->getGrossTotal()), net: abs($expense->getGrossTotal()), tax: 0, rateE6: 0,
					taxType: Booking::NO_TAX, vatCase: 'standard', text: $expense->getSupplierName(),
					reference: $expense->getReceiptNumber(), reversal: $reversal,
				);
			}
		}

		// Bank accounts with a G/L account of their own
		$ledger = [];
		foreach ($this->bankAccounts->findByCompany($companyId) as $bankAccount) {
			if ($bankAccount->getLedgerAccount() !== null) {
				$ledger[(int)$bankAccount->getId()] = $bankAccount->getLedgerAccount();
			}
		}
		foreach ($this->payments->findForExport($companyId, $from, $to) as $p) {
			if ($p['amount'] === 0) {
				continue;
			}
			$bookings[] = new Booking(
				kind: 'payment', date: $p['paid_on'], number: (string)$p['number'],
				account: $p['method'] === 'cash' ? $accounts['cash'] : ($ledger[$p['bank_account_id'] ?? 0] ?? $accounts['bank']), contraAccount: $debtor($p['customer']),
				debit: $p['type'] !== 'credit_note', amount: abs($p['amount']), net: abs($p['amount']), tax: 0, rateE6: 0,
				taxType: Booking::NO_TAX, vatCase: 'standard', text: (string)($p['customer']['name'] ?? ''),
				reference: $p['number'],
			);
		}

		usort($bookings, static fn (Booking $a, Booking $b) => [$a->date, self::order($a->kind), $a->number] <=> [$b->date, self::order($b->kind), $b->number]);
		return ['bookings' => $bookings, 'warnings' => $warnings];
	}

	/** VAT case of a revenue line (EN 16931 VAT category). */
	public static function revenueCase(string $category, string $buyerCountry, Company $company): string {
		return match ($category) {
			'S' => 'standard',
			'K' => 'ic_supply',
			'G' => 'export',
			'AE' => $buyerCountry === $company->getCountryCode() ? 'rc_domestic' : 'rc_eu',
			'E' => $company->getSmallBusiness() ? 'small_business' : 'exempt',
			'O' => 'not_taxable',
			default => 'exempt',
		};
	}

	private static function vatId(mixed $value): ?string {
		return is_string($value) && $value !== '' ? strtoupper((string)preg_replace('/\s+/', '', $value)) : null;
	}

	private static function order(string $kind): int {
		return ['invoice' => 0, 'credit_note' => 1, 'expense' => 2, 'private' => 3, 'payment' => 4, 'expense_payment' => 5][$kind] ?? 9;
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

/**
 * One booking line, independent of the target format.
 *
 * The amount is the gross amount in cents and always positive; $debit says
 * whether $account is debited (Soll) and $contraAccount credited, or the
 * other way round. Net and tax are informational for formats that need them
 * (RZL); DATEV derives the tax from the account or the BU-Schlüssel.
 */
final class Booking {
	public const OUTPUT_TAX = 'output';
	public const INPUT_TAX = 'input';
	public const NO_TAX = 'none';

	/**
	 * @param string $kind invoice | credit_note | expense | private | payment | offset | expense_payment | cash | discount | write_off
	 * @param ?string $receipt source of the receipt image: "document:<id>" or "expense:<id>"
	 * @param bool $openItem the contra account is a personal account whose open item this booking creates (RZL OP number)
	 * @param bool $revenue the contra account is a revenue account (cash income)
	 * @param bool $creditNote the payment or discount belongs to a credit note (RZL: open item of its own)
	 * @param string $taxType output | input | none
	 * @param string $vatCase standard | ic_supply | export | rc_eu | rc_domestic | small_business | exempt | zero_rate | not_taxable | non_deductible
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $date,
		public readonly string $number,
		public readonly string $account,
		public readonly string $contraAccount,
		public readonly bool $debit,
		public readonly int $amount,
		public readonly int $net,
		public readonly int $tax,
		public readonly int $rateE6,
		public readonly string $taxType,
		public readonly string $vatCase,
		public readonly string $text,
		public readonly ?string $vatId = null,
		public readonly ?string $reference = null,
		public readonly ?string $dueDate = null,
		public readonly bool $reversal = false,
		public readonly bool $openItem = false,
		public readonly ?string $receipt = null,
		public readonly bool $revenue = false,
		public readonly bool $creditNote = false,
	) {
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use OCA\Faktura\Money\Money;

/**
 * One booked movement on a bank or PayPal account, normalized from any
 * import format (CAMT.053, bank CSV, PayPal CSV).
 *
 * Sign convention: a positive amount is money coming in (credit), a negative
 * amount is money going out (debit). Dates are "Y-m-d" strings.
 */
final class BankTransaction {
	public function __construct(
		public readonly string $bookingDate,
		public readonly Money $amount,
		public readonly ?string $valueDate = null,
		public readonly ?string $counterpartyName = null,
		public readonly ?string $counterpartyIban = null,
		public readonly ?string $counterpartyBic = null,
		/** Unstructured remittance information ("Verwendungszweck"), lines joined with a space. */
		public readonly string $remittanceInfo = '',
		/** Structured creditor reference (ISO 11649 "RF..." or bank specific). */
		public readonly ?string $creditorReference = null,
		public readonly ?string $endToEndId = null,
		/** Reference assigned by the bank or PayPal (AcctSvcrRef, transaction id). */
		public readonly ?string $bankReference = null,
		/** Fees charged on this movement (PayPal, CAMT charges), as a negative amount. */
		public readonly ?Money $fee = null,
		/** Format the transaction was imported from: camt053, csv, paypal. */
		public readonly string $source = 'csv',
		/** Own account the transaction was booked on, if the file says so (CAMT). */
		public readonly ?string $accountIban = null,
		/** ISO reason code of a returned direct debit or transfer (MD06, AM04, ...). */
		public readonly ?string $returnReason = null,
	) {
	}

	public function withAccountIban(?string $iban): self {
		return new self(
			$this->bookingDate, $this->amount, $this->valueDate, $this->counterpartyName, $this->counterpartyIban,
			$this->counterpartyBic, $this->remittanceInfo, $this->creditorReference, $this->endToEndId,
			$this->bankReference, $this->fee, $this->source, $iban, $this->returnReason,
		);
	}

	public function isIncoming(): bool {
		return $this->amount->getMinor() > 0;
	}

	/**
	 * Stable fingerprint for duplicate detection when the same period is
	 * imported twice (e.g. overlapping CSV exports). Uses the bank reference
	 * if there is one, otherwise the content. Placeholders some banks send
	 * instead of a reference (also numbered per batch part) are none.
	 */
	public function fingerprint(): string {
		if ($this->bankReference !== null && $this->bankReference !== '' && !preg_match('#^(NONREF|NOTPROVIDED)(/\d+)?$#i', $this->bankReference)) {
			return hash('sha256', $this->source . "\n" . $this->bankReference);
		}
		return hash('sha256', implode("\n", [
			$this->bookingDate,
			$this->amount->getCurrency(),
			(string)$this->amount->getMinor(),
			$this->counterpartyIban ?? '',
			$this->counterpartyName ?? '',
			$this->remittanceInfo,
			$this->endToEndId ?? '',
		]));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use InvalidArgumentException;
use OCA\Faktura\Money\Money;

/**
 * A finalized document that is not (fully) paid yet, as seen by the matcher.
 *
 * Invoices are paid by incoming money, correction documents (stored with
 * positive amounts, type 381) are paid out to the customer, so they match
 * outgoing transactions. So does what was paid too much on an invoice.
 */
final class OpenItem {
	public const TYPE_INVOICE = 'invoice';
	public const TYPE_CREDIT_NOTE = 'credit_note';
	/** Invoice on which the customer has paid too much: that is paid back */
	public const TYPE_OVERPAID = 'overpaid';

	/**
	 * @param list<string> $customerNames customer name, contact name, known alternative spellings
	 * @param list<string> $customerIbans IBANs this customer paid from before or has on file
	 * @param ?Money $discount cash discount the customer may deduct until $discountUntil (Y-m-d)
	 */
	public function __construct(
		public readonly int $documentId,
		public readonly string $documentNumber,
		public readonly Money $openAmount,
		public readonly string $type = self::TYPE_INVOICE,
		public readonly array $customerNames = [],
		public readonly array $customerIbans = [],
		public readonly ?string $dueDate = null,
		public readonly ?Money $discount = null,
		public readonly ?string $discountUntil = null,
	) {
		if ($openAmount->getMinor() <= 0) {
			throw new InvalidArgumentException('The open amount must be positive.');
		}
		if (!in_array($type, [self::TYPE_INVOICE, self::TYPE_CREDIT_NOTE, self::TYPE_OVERPAID], true)) {
			throw new InvalidArgumentException('Unknown document type: ' . $type);
		}
	}

	/** Whether an amount paid on that day is the open amount less the cash discount */
	public function paidWithDiscount(Money $paid, string $date): bool {
		return $this->discount !== null && $this->discount->getMinor() > 0 && $this->discountUntil !== null && $date <= $this->discountUntil
			&& $paid->getMinor() > 0 && $paid->equals($this->openAmount->minus($this->discount));
	}

	public function expectsIncoming(): bool {
		return $this->type === self::TYPE_INVOICE;
	}
}

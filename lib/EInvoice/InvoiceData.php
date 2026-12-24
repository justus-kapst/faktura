<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\Money\Money;

/**
 * Everything needed to render a finalized document as PDF and e-invoice XML.
 * Built from the frozen snapshots of a finalized document, never from live
 * master data. Plain values only, so renderers are testable without Nextcloud.
 */
final class InvoiceData {
	/**
	 * @param 'invoice'|'credit_note'|'quote'|'order_confirmation'|'delivery_note' $type
	 * @param array<string, mixed> $seller company snapshot
	 * @param array<string, mixed> $buyer customer snapshot
	 * @param list<InvoiceLine> $lines
	 * @param list<array{category: string, rate: string, base: Money, tax: Money, exemption?: ?string}> $taxes
	 * @param ?array{percent: string, days: int, until: DateTimeImmutable, amount: Money} $cashDiscount
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $number,
		public readonly DateTimeImmutable $issueDate,
		public readonly string $currency,
		public readonly string $language,
		public readonly array $seller,
		public readonly array $buyer,
		public readonly array $lines,
		public readonly array $taxes,
		public readonly Money $netTotal,
		public readonly Money $taxTotal,
		public readonly Money $grossTotal,
		public readonly bool $smallBusiness = false,
		public readonly ?string $smallBusinessNote = null,
		public readonly ?DateTimeImmutable $serviceDateFrom = null,
		public readonly ?DateTimeImmutable $serviceDateTo = null,
		public readonly ?DateTimeImmutable $dueDate = null,
		public readonly ?string $title = null,
		public readonly ?string $introText = null,
		public readonly ?string $outroText = null,
		public readonly ?string $buyerReference = null,
		public readonly ?string $referencedNumber = null,
		public readonly ?DateTimeImmutable $referencedIssueDate = null,
		public readonly ?DateTimeImmutable $validUntil = null,
		public readonly ?array $cashDiscount = null,
		public readonly bool $prepayment = false,
	) {
	}

	/** UNTDID 1001: 380 commercial invoice, 386 prepayment invoice, 381 credit note (positive amounts). XRechnung does not allow 386 (BR-DE-17). */
	public function typeCode(bool $xrechnung = false): string {
		return $this->type === 'credit_note' ? '381' : ($this->prepayment && !$xrechnung ? '386' : '380');
	}

	/**
	 * German authorities get an XRechnung, with its extra mandatory fields
	 * (Leitweg-ID, phone of the seller). Those rules do not apply to
	 * authorities elsewhere: they get the EN 16931 invoice.
	 */
	public function needsXrechnung(): bool {
		return ($this->buyer['kind'] ?? null) === 'public' && ($this->buyer['country_code'] ?? null) === 'DE';
	}
}

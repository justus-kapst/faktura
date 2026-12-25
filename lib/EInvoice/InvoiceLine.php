<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

final class InvoiceLine {
	/** 6 places of the price and 4 of a discount such as 12.25 %: with 10 the price is exact, so quantity times price is the amount of the line */
	private const NET_PRICE_SCALE = 10;

	public function __construct(
		public readonly int $position,
		public readonly string $name,
		public readonly ?string $description,
		/** decimal string */
		public readonly string $quantity,
		/** UN/ECE Rec 20 */
		public readonly string $unitCode,
		/** decimal string, before discount */
		public readonly string $unitPrice,
		/** decimal string, percent */
		public readonly string $discountPercent,
		public readonly string $vatCategory,
		/** decimal string, percent */
		public readonly string $vatRate,
		public readonly Money $netAmount,
	) {
	}

	/**
	 * The same line for e-invoices, where a price must not be negative
	 * (BR-27): a discount of -10 becomes -1 times 10.
	 */
	public function withPositivePrice(): self {
		if (!BigDecimal::of($this->unitPrice)->isNegative()) {
			return $this;
		}
		return new self($this->position, $this->name, $this->description, (string)BigDecimal::of($this->quantity)->negated(), $this->unitCode,
			(string)BigDecimal::of($this->unitPrice)->negated(), $this->discountPercent, $this->vatCategory, $this->vatRate, $this->netAmount);
	}

	/** Unit price after the line discount, as decimal string (BT-146). */
	public function netUnitPrice(): string {
		$factor = BigDecimal::one()->minus(BigDecimal::of($this->discountPercent)->dividedBy(100, 10, RoundingMode::UNNECESSARY));
		return (string)BigDecimal::of($this->unitPrice)->multipliedBy($factor)->toScale(self::NET_PRICE_SCALE, RoundingMode::HALF_UP)->strippedOfTrailingZeros();
	}
}

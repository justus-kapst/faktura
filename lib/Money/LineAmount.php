<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Money;

use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Line net amount (EN 16931 BT-131) = quantity * unit price * (1 - discount%).
 *
 * Unit prices may have up to 6 decimals (e.g. 0.0125 EUR per unit); the
 * product is calculated exactly and rounded to cents only once at the end.
 */
final class LineAmount {
	public const UNIT_PRICE_SCALE = 6;

	public static function net(
		string $quantity,
		string $unitPrice,
		string $discountPercent = '0',
		string $currency = 'EUR',
	): Money {
		return Money::of(self::exact($quantity, $unitPrice, $discountPercent), $currency);
	}

	/** Before rounding to cents */
	public static function exact(string $quantity, string $unitPrice, string $discountPercent = '0'): BigDecimal {
		$discountFactor = BigDecimal::one()->minus(
			BigDecimal::of($discountPercent)->dividedBy(100, 10, RoundingMode::UNNECESSARY),
		);
		return BigDecimal::of($quantity)
			->multipliedBy(BigDecimal::of($unitPrice))
			->multipliedBy($discountFactor);
	}
}

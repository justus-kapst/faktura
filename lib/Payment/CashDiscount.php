<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment;

use DateTimeImmutable;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Cash discount (Skonto) agreed on an invoice: a percentage of the gross
 * total, if it is paid within some days after the issue date.
 */
final class CashDiscount {
	/** Discount in cents; 0 = none agreed */
	public static function amount(Document $d): int {
		if ($d->getType() !== 'invoice' || ($d->getDiscountPercentE6() ?? 0) <= 0 || $d->getDiscountDays() === null) {
			return 0;
		}
		return self::of($d->getGrossTotal(), $d->getDiscountPercentE6());
	}

	public static function of(int $gross, int $percentE6): int {
		return BigDecimal::of($gross)->multipliedBy($percentE6)->dividedBy(100_000_000, 0, RoundingMode::HALF_UP)->toInt();
	}

	/** Last day (Y-m-d) on which the discount may be taken */
	public static function until(Document $d): ?string {
		if (self::amount($d) === 0 || $d->getIssueDate() === null) {
			return null;
		}
		return (new DateTimeImmutable(substr($d->getIssueDate(), 0, 10)))->modify('+' . $d->getDiscountDays() . ' days')->format('Y-m-d');
	}
}

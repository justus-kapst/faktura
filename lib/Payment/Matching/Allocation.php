<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use OCA\Faktura\Money\Money;

/** Part of a transaction assigned to one open item (always a positive amount). */
final class Allocation {
	public function __construct(
		public readonly OpenItem $item,
		public readonly Money $amount,
		/** Rest of the open amount that the customer kept as cash discount */
		public readonly ?Money $discount = null,
	) {
	}

	public function settlesItem(): bool {
		return $this->amount->equals($this->item->openAmount);
	}
}

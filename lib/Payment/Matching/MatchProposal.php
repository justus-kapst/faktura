<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

/**
 * One way to assign a transaction: usually to one open item, sometimes to
 * several (customer pays two invoices with one transfer).
 */
final class MatchProposal {
	/**
	 * @param list<Allocation> $allocations
	 * @param int $score confidence 0..100
	 * @param list<string> $reasons stable reason codes, e.g. "number", "amount_exact"
	 */
	public function __construct(
		public readonly array $allocations,
		public readonly int $score,
		public readonly array $reasons,
	) {
	}

	/** The number, and the open amount or what is left of it with the cash discount */
	public function isNumberAndAmount(): bool {
		return array_intersect(['amount_exact', 'amount_discount'], $this->reasons) !== [] && array_intersect(['number', 'number_digits'], $this->reasons) !== [];
	}

	/** @return list<int> */
	public function documentIds(): array {
		return array_map(static fn (Allocation $a) => $a->item->documentId, $this->allocations);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use OCA\Faktura\Payment\Import\BankTransaction;

final class MatchResult {
	/** Best proposal is safe enough to be booked without asking. */
	public const AUTO = 'auto';
	/** There are proposals, but the user must confirm one. */
	public const CONFIRM = 'confirm';
	/** Nothing plausible found. */
	public const NONE = 'none';

	/**
	 * @param list<MatchProposal> $proposals best first
	 * @param list<OpenItem> $settled documents named in the transaction that have nothing left to pay
	 * @param bool $namesOther the text seems to mean another document than the best proposal, open or settled
	 */
	public function __construct(
		public readonly BankTransaction $transaction,
		public readonly string $status,
		public readonly array $proposals,
		public readonly array $settled = [],
		public readonly bool $namesOther = false,
	) {
	}

	public function best(): ?MatchProposal {
		return $this->proposals[0] ?? null;
	}
}

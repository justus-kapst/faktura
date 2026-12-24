<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Dunning;

use DateTimeImmutable;

/**
 * Decides whether the automatic run may issue the next reminder of an
 * overdue invoice. The rules are stricter than for a manual reminder:
 *
 * - never for an invoice kept out of automation ("dunning blocked"),
 * - never for invoices paid by SEPA direct debit (they are collected),
 * - not for a small rest after a payment (cash discount taken too late, rounding, bank fee); down payment invoices excepted,
 * - only up to the configured highest level, and the highest level is
 *   never repeated automatically,
 * - not while the last reminder has not been sent (it needs a look),
 * - only when the waiting days of the level have passed AND the payment
 *   deadline of the previous reminder is over,
 * - not while an incoming bank transaction that may pay the invoice waits
 *   to be assigned (looked up by DunningService only for invoices that
 *   would be reminded otherwise),
 * - only when the customer has an e-mail address.
 */
final class AutoPolicy {
	public const MODES = ['off', 'approve', 'send'];

	/** Reasons in the order they are checked. */
	public const BLOCKED = 'blocked';
	public const DIRECT_DEBIT = 'direct_debit';
	public const SMALL_REST = 'small_rest';
	public const MAX_LEVEL = 'max_level';
	public const LAST_UNSENT = 'last_unsent';
	public const NOT_DUE = 'not_due';
	public const DEADLINE_OPEN = 'deadline_open';
	public const PAYMENT_TO_ASSIGN = 'payment_to_assign';
	public const NO_EMAIL = 'no_email';

	/** Default of the setting: a rest below this amount is not worth a reminder if the customer has paid more than that. */
	public const SMALL_REST_BELOW = '5';

	/** At most this many reminders are sent per company and run; the rest follow the next day. */
	public const MAX_PER_RUN = 20;

	/**
	 * @param int $lastLevel level of the last reminder, 0 if none
	 * @param ?string $lastDeadline Y-m-d payment deadline of the last reminder
	 * @return ?string null when the reminder may be issued automatically, otherwise the reason
	 */
	public static function reason(
		bool $blocked,
		bool $directDebit,
		bool $smallRest,
		int $lastLevel,
		bool $lastSent,
		?string $lastDeadline,
		bool $reminderDue,
		bool $hasEmail,
		int $maxLevel,
		DateTimeImmutable $today,
	): ?string {
		if ($blocked) {
			return self::BLOCKED;
		}
		if ($directDebit) {
			return self::DIRECT_DEBIT;
		}
		if ($smallRest) {
			return self::SMALL_REST;
		}
		if ($lastLevel >= $maxLevel) {
			return self::MAX_LEVEL;
		}
		if ($lastLevel > 0 && !$lastSent) {
			return self::LAST_UNSENT;
		}
		if (!$reminderDue) {
			return self::NOT_DUE;
		}
		if ($lastDeadline !== null && $lastDeadline >= $today->format('Y-m-d')) {
			return self::DEADLINE_OPEN;
		}
		if (!$hasEmail) {
			return self::NO_EMAIL;
		}
		return null;
	}

	/** Reasons that need someone to act (shown in the summary notification). */
	public static function needsAttention(?string $reason): bool {
		return in_array($reason, [self::LAST_UNSENT, self::PAYMENT_TO_ASSIGN, self::NO_EMAIL], true);
	}
}

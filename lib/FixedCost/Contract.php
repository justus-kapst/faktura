<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\FixedCost;

use DateTimeImmutable;
use OCA\Faktura\Recurring\Schedule;

/**
 * Contract arithmetic of a fixed cost, independent of Nextcloud: the last
 * day to cancel, automatic renewal and the cost per year.
 */
final class Contract {
	public const NOTICE_UNITS = ['days', 'weeks', 'months'];
	/** Reminders before the last day to cancel, in days */
	public const REMINDER_DAYS = [30, 7];

	/**
	 * Last day the cancellation must arrive: the contract end minus the
	 * notice period (months keep the day where possible, 31 → 30/28).
	 */
	public static function cancelBy(?string $contractEnd, ?int $noticeValue, ?string $noticeUnit): ?string {
		if ($contractEnd === null || $contractEnd === '') {
			return null;
		}
		$end = new DateTimeImmutable(substr($contractEnd, 0, 10));
		$value = max(0, (int)$noticeValue);
		if ($value === 0 || !in_array($noticeUnit, self::NOTICE_UNITS, true)) {
			return $end->format('Y-m-d');
		}
		if ($noticeUnit === 'days' || $noticeUnit === 'weeks') {
			return $end->modify(sprintf('-%d days', $value * ($noticeUnit === 'weeks' ? 7 : 1)))->format('Y-m-d');
		}
		return self::addMonths($end, -$value)->format('Y-m-d');
	}

	/**
	 * The contract end after automatic renewals up to $today: a term that
	 * ended without cancellation is extended by $renewalMonths.
	 */
	public static function currentEnd(?string $contractEnd, ?int $renewalMonths, DateTimeImmutable $today): ?string {
		if ($contractEnd === null || $contractEnd === '') {
			return null;
		}
		$first = new DateTimeImmutable(substr($contractEnd, 0, 10));
		$months = (int)$renewalMonths;
		if ($months <= 0) {
			return $first->format('Y-m-d');
		}
		$day = $today->setTime(0, 0);
		// Counted from the first end, so that 31 January stays the end of a month
		$end = $first;
		for ($i = 1; $i < 1000 && $end < $day; $i++) {
			$end = self::addMonths($first, $months * $i);
		}
		return $end->format('Y-m-d');
	}

	/** Which reminder is due today (30 or 7 days before), or null. */
	public static function dueReminder(?string $cancelBy, DateTimeImmutable $today): ?int {
		if ($cancelBy === null) {
			return null;
		}
		$days = (int)$today->setTime(0, 0)->diff(new DateTimeImmutable($cancelBy))->format('%r%a');
		foreach (self::REMINDER_DAYS as $before) {
			if ($days >= 0 && $days <= $before) {
				$smallest = $before;
			}
		}
		return $smallest ?? null;
	}

	/** Periods per year of a frequency (weekly = 52). */
	public static function perYear(string $frequency): int {
		[$months, $weeks] = Schedule::FREQUENCIES[$frequency] ?? [1, 0];
		return $weeks > 0 ? intdiv(52, $weeks) : intdiv(12, max(1, $months));
	}

	private static function addMonths(DateTimeImmutable $date, int $months): DateTimeImmutable {
		$total = (int)$date->format('Y') * 12 + (int)$date->format('n') - 1 + $months;
		$year = intdiv($total, 12);
		$month = $total % 12 + 1;
		$first = $date->setDate($year, $month, 1);
		return $date->setDate($year, $month, min((int)$date->format('j'), (int)$first->format('t')));
	}
}

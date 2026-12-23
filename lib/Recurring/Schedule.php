<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Recurring;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Date arithmetic for recurring invoices, independent of Nextcloud.
 *
 * Month based periods keep the day of the start date where possible: a
 * schedule starting on 31 January runs on 28/29 February, 31 March, 30 April.
 */
final class Schedule {
	/** frequency => [months, weeks] */
	public const FREQUENCIES = [
		'weekly' => [0, 1],
		'monthly' => [1, 0],
		'quarterly' => [3, 0],
		'halfyearly' => [6, 0],
		'yearly' => [12, 0],
	];

	private const MONTHS = [
		'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
		'de_AT' => ['Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
		'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
	];

	/** The n-th date of the schedule (0 = start). */
	public static function occurrence(DateTimeImmutable $start, string $frequency, int $n): DateTimeImmutable {
		[$months, $weeks] = self::FREQUENCIES[$frequency] ?? throw new InvalidArgumentException('Unknown frequency ' . $frequency);
		if ($weeks > 0) {
			return $start->modify(sprintf('+%d days', 7 * $weeks * $n));
		}
		$total = (int)$start->format('n') - 1 + $months * $n;
		$year = (int)$start->format('Y') + intdiv($total, 12);
		$month = $total % 12 + 1;
		$first = $start->setDate($year, $month, 1);
		$day = min((int)$start->format('j'), (int)$first->format('t'));
		return $start->setDate($year, $month, $day);
	}

	/** Next date after $current, keeping the rhythm of $start. */
	public static function next(DateTimeImmutable $start, string $frequency, DateTimeImmutable $current): DateTimeImmutable {
		for ($n = 1; $n < 10000; $n++) {
			$date = self::occurrence($start, $frequency, $n);
			if ($date > $current) {
				return $date;
			}
		}
		throw new InvalidArgumentException('Schedule out of range');
	}

	/**
	 * First date on or after $from (the start itself, if that is still ahead):
	 * where a schedule goes on after a pause or a change.
	 */
	public static function firstFrom(DateTimeImmutable $start, string $frequency, DateTimeImmutable $from): DateTimeImmutable {
		return $start >= $from ? $start : self::next($start, $frequency, $from->modify('-1 day'));
	}

	/**
	 * Where a schedule goes on after it was changed, resumed or extended. The
	 * old next date is the first day nothing was created for, also when it is
	 * after the end. So nothing before it is billed again and nothing after
	 * it is left out:
	 * - Changed: goes on from that day. When the frequency is changed and the
	 *   rhythm of the old start would leave a gap, the new rhythm starts there.
	 * - Resumed after a pause, or extended after its end: from today at the
	 *   earliest, the time in between is not made up for.
	 *
	 * @param array{start: string, frequency: string, end: ?string, next: ?string, last: ?string}|null $old null for a new schedule; dates as Y-m-d, last: everything due until then was created
	 * @return array{start: string, next: string, skipped: ?array{from: string, to: string}} skipped: days nothing is created for
	 */
	public static function goOn(?array $old, string $start, string $frequency, ?string $end, bool $resumed, string $today): array {
		if ($old === null) {
			return ['start' => $start, 'next' => $start, 'skipped' => null];
		}
		$sameStart = $old['start'] === $start;
		$changed = !$sameStart || $old['frequency'] !== $frequency;
		$open = $old['next'];
		if ($open === null) {
			// Ended before the next date was kept: the first one after the end
			$covered = new DateTimeImmutable(max((string)$old['end'], (string)$old['last']) ?: $old['start']);
			$open = self::firstFrom(new DateTimeImmutable($old['start']), $old['frequency'], $covered->modify('+1 day'))->format('Y-m-d');
		}
		$ended = $old['next'] === null || ($old['end'] !== null && $open > $old['end']);
		if ($old['last'] === null && $open === $old['start']) {
			// Nothing was created or left out yet: the first one is the one on the start date
			$open = $start;
		}
		if ($end !== null && $open > $end) {
			// Nothing more is created; if it is extended later, it goes on from here
			return ['start' => $start, 'next' => $open, 'skipped' => null];
		}
		$late = ($resumed || $ended) && $open < $today;
		if (!$changed && !$late && !$ended) {
			return ['start' => $start, 'next' => $open, 'skipped' => null];
		}
		$from = $late ? $today : $open;
		$next = self::firstFrom(new DateTimeImmutable($start), $frequency, new DateTimeImmutable($from))->format('Y-m-d');
		if ($sameStart && !$late && $next > $from) {
			$start = $next = $from;
		}
		if ($next <= $open) {
			return ['start' => $start, 'next' => $next, 'skipped' => null];
		}
		$until = (new DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d');
		return ['start' => $start, 'next' => $next, 'skipped' => ['from' => $open, 'to' => $until]];
	}

	/**
	 * Service period that starts on $date and ends the day before the next one.
	 *
	 * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
	 */
	public static function period(DateTimeImmutable $start, string $frequency, DateTimeImmutable $date): array {
		return [$date, self::next($start, $frequency, $date)->modify('-1 day')];
	}

	/**
	 * Replaces {period}, {month}, {quarter} and {year} in a text with values
	 * of the service period, e.g. "Wartung {month}" -> "Wartung Jänner 2027".
	 */
	public static function fill(?string $text, DateTimeImmutable $from, DateTimeImmutable $to, string $language, string $country): ?string {
		if ($text === null || !str_contains($text, '{')) {
			return $text;
		}
		$names = self::MONTHS[$language === 'en' ? 'en' : ($country === 'AT' ? 'de_AT' : 'de')];
		$format = $language === 'en' ? 'Y-m-d' : 'd.m.Y';
		return strtr($text, [
			'{period}' => $from->format($format) . ' – ' . $to->format($format),
			'{month}' => $names[(int)$from->format('n') - 1] . ' ' . $from->format('Y'),
			'{quarter}' => 'Q' . (intdiv((int)$from->format('n') - 1, 3) + 1) . ' ' . $from->format('Y'),
			'{year}' => $from->format('Y'),
		]);
	}
}

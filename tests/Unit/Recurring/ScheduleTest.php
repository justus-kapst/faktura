<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Recurring;

use DateTimeImmutable;
use OCA\Faktura\Recurring\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleTest extends TestCase {
	private static function d(string $date): DateTimeImmutable {
		return new DateTimeImmutable($date);
	}

	public function testMonthEndIsKeptWithoutDrifting(): void {
		$start = self::d('2027-01-31');
		$dates = array_map(static fn (int $n) => Schedule::occurrence($start, 'monthly', $n)->format('Y-m-d'), range(0, 4));
		self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'], $dates);
		self::assertSame('2028-02-29', Schedule::occurrence($start, 'monthly', 13)->format('Y-m-d'));
	}

	public function testOtherFrequencies(): void {
		$start = self::d('2026-12-15');
		self::assertSame('2026-12-22', Schedule::occurrence($start, 'weekly', 1)->format('Y-m-d'));
		self::assertSame('2027-03-15', Schedule::occurrence($start, 'quarterly', 1)->format('Y-m-d'));
		self::assertSame('2027-06-15', Schedule::occurrence($start, 'halfyearly', 1)->format('Y-m-d'));
		self::assertSame('2027-12-15', Schedule::occurrence($start, 'yearly', 1)->format('Y-m-d'));
	}

	public function testNextAndPeriod(): void {
		$start = self::d('2027-01-01');
		self::assertSame('2027-02-01', Schedule::next($start, 'monthly', self::d('2027-01-01'))->format('Y-m-d'));
		self::assertSame('2027-02-01', Schedule::next($start, 'monthly', self::d('2027-01-20'))->format('Y-m-d'));
		[$from, $to] = Schedule::period($start, 'quarterly', self::d('2027-04-01'));
		self::assertSame(['2027-04-01', '2027-06-30'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);
	}

	/** @return array<string, array{?array<string, ?string>, string, string, bool, string, array{string, string, ?string}, 6?: ?string}> old, new start, new frequency, resumed, today, expected start, next and skipped days, new end */
	public static function changes(): array {
		$old = static fn (string $frequency, ?string $next, ?string $last = '2026-01-01', ?string $end = null, string $start = '2026-01-01'): array
			=> ['start' => $start, 'frequency' => $frequency, 'end' => $end, 'next' => $next, 'last' => $last];
		return [
			'new' => [null, '2026-01-01', 'monthly', false, '2026-03-15', ['2026-01-01', '2026-01-01', null]],
			'changed before the first run' => [$old('monthly', '2026-01-01', null), '2026-02-01', 'yearly', false, '2025-12-01', ['2026-02-01', '2026-02-01', null]],
			'earlier start before the first run' => [$old('monthly', '2026-03-01', null, null, '2026-03-01'), '2026-02-01', 'monthly', true, '2026-01-10', ['2026-02-01', '2026-02-01', null]],
			'paused before the first run, then changed' => [$old('monthly', '2027-01-15', null, null, '2026-10-15'), '2026-10-15', 'quarterly', false, '2026-12-24', ['2026-10-15', '2027-01-15', null]],
			'nothing changed, period still due' => [$old('monthly', '2026-03-01'), '2026-01-01', 'monthly', false, '2026-03-15', ['2026-01-01', '2026-03-01', null]],
			'yearly to monthly: the year is billed' => [$old('yearly', '2027-01-01'), '2026-01-01', 'monthly', false, '2026-03-15', ['2026-01-01', '2027-01-01', null]],
			'monthly to quarterly: no gap' => [$old('monthly', '2026-02-01'), '2026-01-01', 'quarterly', false, '2026-01-15', ['2026-02-01', '2026-02-01', null]],
			'monthly to quarterly: rhythm fits' => [$old('monthly', '2026-04-01'), '2026-01-01', 'quarterly', false, '2026-03-15', ['2026-01-01', '2026-04-01', null]],
			'changed while a period is due' => [$old('monthly', '2026-03-01'), '2026-01-01', 'weekly', false, '2026-03-15', ['2026-03-01', '2026-03-01', null]],
			'later start on purpose' => [$old('monthly', '2026-02-01'), '2026-04-01', 'quarterly', false, '2026-01-15', ['2026-04-01', '2026-04-01', '2026-02-01..2026-03-31']],
			'earlier start bills nothing again' => [$old('monthly', '2026-04-01'), '2025-12-15', 'monthly', false, '2026-03-15', ['2025-12-15', '2026-04-15', '2026-04-01..2026-04-14']],
			'resumed' => [$old('monthly', '2026-02-01'), '2026-01-01', 'monthly', true, '2026-06-15', ['2026-01-01', '2026-07-01', '2026-02-01..2026-06-30']],
			'resumed on a due day' => [$old('monthly', '2026-02-01'), '2026-01-01', 'monthly', true, '2026-06-01', ['2026-01-01', '2026-06-01', '2026-02-01..2026-05-31']],
			'resumed on the day it was due' => [$old('monthly', '2026-02-01'), '2026-01-01', 'monthly', true, '2026-02-01', ['2026-01-01', '2026-02-01', null]],
			'resumed before the next one' => [$old('yearly', '2027-01-01'), '2026-01-01', 'yearly', true, '2026-06-15', ['2026-01-01', '2027-01-01', null]],
			'resumed and more often' => [$old('yearly', '2027-01-01'), '2026-01-01', 'monthly', true, '2026-06-15', ['2026-01-01', '2027-01-01', null]],
			'resumed in time and less often' => [$old('monthly', '2026-06-01'), '2026-01-01', 'quarterly', true, '2026-05-15', ['2026-06-01', '2026-06-01', null]],
			'extended after the end' => [$old('monthly', null, '2026-02-01', '2026-02-28'), '2026-01-01', 'monthly', false, '2026-06-15', ['2026-01-01', '2026-07-01', '2026-03-01..2026-06-30']],
			'extended, last period not over' => [$old('yearly', null, '2026-01-01', '2026-06-30'), '2026-01-01', 'monthly', false, '2026-08-15', ['2026-01-01', '2027-01-01', null]],
			'extended, never ran' => [$old('monthly', null, null, '2025-12-31'), '2026-01-01', 'monthly', false, '2026-01-15', ['2026-01-01', '2026-02-01', '2026-01-01..2026-01-31']],
			'extended, last one created early' => [$old('monthly', null, '2027-01-14', '2027-01-13', '2026-12-14'), '2026-12-14', 'monthly', false, '2026-12-24', ['2026-12-14', '2027-02-14', null]],
			// The first open day is kept behind the end
			'ends' => [$old('monthly', '2026-06-01'), '2026-01-01', 'quarterly', false, '2026-05-20', ['2026-01-01', '2026-06-01', null], '2026-05-31'],
			'extended with a changed rhythm' => [$old('quarterly', '2026-06-01', '2026-05-01', '2026-05-31'), '2026-01-01', 'quarterly', false, '2026-05-20', ['2026-06-01', '2026-06-01', null]],
			'yearly, ended as monthly, extended' => [$old('monthly', '2027-01-01', '2026-01-01', '2026-03-31'), '2026-01-01', 'monthly', false, '2026-03-15', ['2026-01-01', '2027-01-01', null]],
			'resumed just before the end' => [$old('monthly', '2026-02-01', '2026-01-01', '2026-06-17'), '2026-01-01', 'monthly', true, '2026-06-15', ['2026-01-01', '2026-07-01', '2026-02-01..2026-06-30'], '2026-06-17'],
		];
	}

	/**
	 * @param array{start: string, frequency: string, end: ?string, next: ?string, last: ?string}|null $old
	 * @param array{string, string, ?string} $expected
	 */
	#[DataProvider('changes')]
	public function testGoOn(?array $old, string $start, string $frequency, bool $resumed, string $today, array $expected, ?string $end = null): void {
		['start' => $newStart, 'next' => $next, 'skipped' => $skipped] = Schedule::goOn($old, $start, $frequency, $end, $resumed, $today);
		self::assertSame($expected, [$newStart, $next, $skipped === null ? null : implode('..', $skipped)]);
	}

	/**
	 * Any order of runs, pauses and changes: no day is billed twice, a pause
	 * is not billed afterwards, and days left out are always reported.
	 */
	public function testNoDayIsBilledTwiceOrLeftOutSilently(): void {
		$add = static fn (string $day, int $days): string => self::d($day)->modify($days . ' days')->format('Y-m-d');
		$frequencies = array_keys(Schedule::FREQUENCIES);
		for ($seed = 0; $seed < 1500; $seed++) {
			mt_srand($seed);
			$today = '2026-01-10';
			$start = $add($today, mt_rand(-20, 20));
			$s = ['start' => $start, 'frequency' => $frequencies[mt_rand(0, 4)], 'end' => null, 'next' => $start, 'last' => null];
			$active = true;
			$billed = $reported = [];
			$log = $start . ' ' . $s['frequency'];
			$run = static function () use (&$s, &$billed, &$today, &$active, &$log): void {
				while ($active && $s['next'] <= $today && ($s['end'] === null || $s['next'] <= $s['end'])) {
					$billed[] = array_map(static fn ($d) => $d->format('Y-m-d'), Schedule::period(self::d($s['start']), $s['frequency'], self::d($s['next'])));
					$s['next'] = Schedule::next(self::d($s['start']), $s['frequency'], self::d($s['next']))->format('Y-m-d');
					$s['last'] = $today;
					$log .= "\n" . $today . ' bills ' . implode('..', $billed[count($billed) - 1]);
				}
			};
			$run();
			for ($step = 0; $step < 6; $step++) {
				for ($days = [0, 3, 20, 45, 100][mt_rand(0, 4)]; $days > 0; $days--) {
					$today = $add($today, 1);
					$run();
				}
				[$start, $frequency, $end, $on] = [$s['start'], $s['frequency'], $s['end'], $active];
				switch (mt_rand(0, 5)) {
					case 0: $on = !$active;
						break;
					case 1: $frequency = $frequencies[mt_rand(0, 4)];
						break;
					case 2: $start = $s['last'] === null ? $start : $add($start, mt_rand(-40, 60));
						break;
					case 3: $end = $add($today, mt_rand(-10, 90));
						break;
					case 4: $end = null;
						break;
					default: [$frequency, $end, $on] = [$frequencies[mt_rand(0, 4)], mt_rand(0, 1) === 1 ? null : $end, true];
				}
				if ($end !== null && $end < $start) {
					continue;
				}
				// What lies between an end and its extension is left out on purpose, and reported
				$new = Schedule::goOn($s, $start, $frequency, $end, !$active && $on, $today);
				$log .= "\n" . $today . ' ' . json_encode([$start, $frequency, $end, $on]) . ' => ' . json_encode($new);
				if ($new['skipped'] !== null) {
					$reported[] = array_values($new['skipped']);
				}
				$s = ['start' => $new['start'], 'frequency' => $frequency, 'end' => $end, 'next' => $new['next']] + $s;
				$active = $on;
				$run();
			}
			for ($i = 1; $i < count($billed); $i++) {
				self::assertGreaterThan($billed[$i - 1][1], $billed[$i][0], $log);
				for ($day = $add($billed[$i - 1][1], 1); $day < $billed[$i][0]; $day = $add($day, 1)) {
					self::assertNotSame([], array_filter($reported, static fn (array $r): bool => $r[0] <= $day && $day <= $r[1]), $day . " left out\n" . $log);
				}
			}
		}
	}

	public function testPlaceholders(): void {
		$from = self::d('2027-01-01');
		$to = self::d('2027-01-31');
		self::assertSame('Wartung Jänner 2027 (01.01.2027 – 31.01.2027)', Schedule::fill('Wartung {month} ({period})', $from, $to, 'de', 'AT'));
		self::assertSame('Wartung Januar 2027', Schedule::fill('Wartung {month}', $from, $to, 'de', 'DE'));
		self::assertSame('Hosting Q1 2027, January 2027', Schedule::fill('Hosting {quarter}, {month}', $from, $to, 'en', 'AT'));
		self::assertSame('no {unknown} change', Schedule::fill('no {unknown} change', $from, $to, 'de', 'AT'));
		self::assertNull(Schedule::fill(null, $from, $to, 'de', 'AT'));
	}
}

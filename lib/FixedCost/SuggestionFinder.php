<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\FixedCost;

use DateTimeImmutable;

/**
 * Spots payments that look like a contract: the same supplier (by VAT ID,
 * IBAN or name) at least twice, in different months, with amounts within
 * 10 % of each other and a regular gap (about a month, a quarter, half a
 * year or a year). Independent of Nextcloud.
 */
final class SuggestionFinder {
	private const MAX_SPREAD_PERCENT = 10;
	/** frequency => [min, max] days between two payments */
	private const GAPS = [
		'monthly' => [25, 36],
		'quarterly' => [80, 100],
		'halfyearly' => [170, 195],
		'yearly' => [350, 380],
	];

	/**
	 * @param list<array{key: string, name: string, date: string, amount: int, vatId?: ?string, iban?: ?string, source: string, expenseId?: ?int}> $rows amount = money out in cents
	 * @return list<array{key: string, name: string, frequency: string, amount: int, count: int, last: string, vatId: ?string, iban: ?string, source: string, expenseId: ?int}>
	 */
	public static function find(array $rows): array {
		$groups = [];
		foreach ($rows as $row) {
			if ($row['amount'] <= 0 || $row['key'] === '') {
				continue;
			}
			$groups[$row['key']][] = $row;
		}
		$out = [];
		foreach ($groups as $key => $group) {
			usort($group, static fn (array $a, array $b) => strcmp($a['date'], $b['date']));
			$months = array_unique(array_map(static fn (array $r) => substr($r['date'], 0, 7), $group));
			if (count($months) < 2) {
				continue;
			}
			$amounts = array_map(static fn (array $r) => $r['amount'], $group);
			sort($amounts);
			$median = $amounts[intdiv(count($amounts), 2)];
			if ((max($amounts) - min($amounts)) * 100 > $median * self::MAX_SPREAD_PERCENT) {
				continue;
			}
			$frequency = self::frequency($group);
			if ($frequency === null) {
				continue;
			}
			$last = $group[count($group) - 1];
			$out[] = [
				'key' => (string)$key, 'name' => $last['name'], 'frequency' => $frequency, 'amount' => $last['amount'],
				'count' => count($group), 'last' => $last['date'], 'vatId' => $last['vatId'] ?? null, 'iban' => $last['iban'] ?? null,
				'source' => $last['source'], 'expenseId' => $last['expenseId'] ?? null,
			];
		}
		usort($out, static fn (array $a, array $b) => strcmp($b['last'], $a['last']));
		return $out;
	}

	/** Normalized supplier name for grouping: "A1 Telekom Austria AG" → "a1 telekom austria". */
	public static function nameKey(?string $name): string {
		$name = mb_strtolower(trim((string)$name));
		$name = (string)preg_replace('/\b(gmbh|ag|kg|og|e\.?u\.?|e\.?k\.?|ug|se|ltd|inc|co|haftungsbeschränkt)\b\.?/u', '', $name);
		$name = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
		return trim($name);
	}

	/** @param non-empty-list<array{date: string}> $group sorted by date */
	private static function frequency(array $group): ?string {
		$gaps = [];
		for ($i = 1; $i < count($group); $i++) {
			$gaps[] = (int)(new DateTimeImmutable(substr($group[$i - 1]['date'], 0, 10)))->diff(new DateTimeImmutable(substr($group[$i]['date'], 0, 10)))->format('%a');
		}
		// Two receipts of the same month (e.g. a correction) do not break the rhythm
		$gaps = array_values(array_filter($gaps, static fn (int $g) => $g >= 20));
		if ($gaps === []) {
			return null;
		}
		foreach (self::GAPS as $frequency => [$min, $max]) {
			if (count(array_filter($gaps, static fn (int $g) => $g >= $min && $g <= $max)) === count($gaps)) {
				return $frequency;
			}
		}
		return null;
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

/**
 * Documents with nothing left to pay. A transaction that names one of them
 * is probably a second payment of it, not the payment of another invoice.
 */
final class SettledItems {
	/** "Rechnung 12", "Rechnungs-Nr. 0012", "RG20260012"; no dates or amounts in figures ("Rechnung 12.11.", "Rechnung 12,50") */
	private const SHORT = '/(?<![A-Za-z0-9])(?:rechnung(?:s?[\s\-]*(?:nr|nummer))?|rechn|faktura|rnr|rn|rg|re|inv(?:oice)?|gutschrift|gs)[\s.:#\/\-]*(?:(?:nr|no|nummer|number)[\s.:#\-]*)?(\d{1,12})(?!\d|[.,]\d)/i';

	/** @var list<OpenItem> not in $byGroup yet */
	private array $new = [];

	/** @var array<string, int> how many items have the group of digits in their number */
	private array $groups = [];

	/** @var array<string, list<OpenItem>> by the rarest group of digits: the year is in thousands of numbers */
	private array $byGroup = [];

	/** @var array<string, list<OpenItem>> by each group of digits that is no year */
	private array $byShort = [];

	/** @param iterable<OpenItem> $items */
	public function __construct(iterable $items = []) {
		foreach ($items as $item) {
			$this->add($item);
		}
	}

	public function add(OpenItem $item): void {
		$this->new[] = $item;
		foreach (array_unique(self::groups($item->documentNumber)) as $group) {
			$this->groups[$group] = ($this->groups[$group] ?? 0) + 1;
		}
		foreach (array_unique(self::shortForms($item->documentNumber)) as $short) {
			$this->byShort[$short][] = $item;
		}
	}

	/** @return list<OpenItem> items whose number may be in the text: few, whatever the pattern of the numbers */
	public function near(string $text): array {
		foreach ($this->new as $item) {
			$groups = self::groups($item->documentNumber);
			usort($groups, fn (string $a, string $b): int => $this->groups[$a] <=> $this->groups[$b]);
			if ($groups !== []) {
				$this->byGroup[$groups[0]][] = $item;
			}
		}
		$this->new = [];
		preg_match_all('/\d+/', $text, $m);
		$parts = [];
		foreach (array_unique($m[0]) as $run) {
			// Year and running number may be written as one: "20260012", "00122026"
			for ($i = 0, $length = min(40, strlen($run)); $i < $length; $i++) {
				for ($n = min(12, $length - $i); $n > 0; $n--) {
					$parts[ltrim(substr($run, $i, $n), '0')] = true;
				}
			}
		}
		return array_merge(...array_values(array_intersect_key($this->byGroup, $parts)));
	}

	/**
	 * @param array<string, true> $numbers from shortNumbers()
	 * @return list<OpenItem>
	 */
	public function named(array $numbers): array {
		return array_merge(...array_values(array_intersect_key($this->byShort, $numbers)));
	}

	/** @return array<string, true> numbers the text gives in short, like "Rechnung 12", or as its only content */
	public static function shortNumbers(string $text): array {
		preg_match_all(self::SHORT, $text, $m);
		if (preg_match('/^\s*(\d{1,12})\s*$/', $text, $only) === 1) {
			$m[1][] = $only[1];
		}
		$numbers = [];
		foreach ($m[1] as $run) {
			$numbers[ltrim($run, '0')] = true;
			if (preg_match('/^20\d\d(\d{2,})$/', $run, $year) === 1) {
				$numbers[ltrim($year[1], '0')] = true;
			}
		}
		return $numbers;
	}

	/** @return array<int, string> what may stand for the document number in short: its groups of digits except the year */
	public static function shortForms(string $number): array {
		$forms = array_filter(self::groups($number), static fn (string $g): bool => preg_match('/^(19|20)\d\d$/', $g) !== 1);
		return array_map(static fn (string $g): string => preg_match('/^20\d\d(\d{3,})$/', $g, $year) === 1 ? ltrim($year[1], '0') : $g, $forms);
	}

	/** @return list<string> groups of digits without leading zeros */
	private static function groups(string $number): array {
		preg_match_all('/\d+/', $number, $m);
		return array_map(static fn (string $g): string => ltrim($g, '0'), $m[0]);
	}
}

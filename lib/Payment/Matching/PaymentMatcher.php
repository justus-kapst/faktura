<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;

/**
 * Suggests which open invoices (or correction documents) a bank transaction
 * pays, with a confidence score from 0 to 100.
 *
 * Signals and weights (sum capped at 100):
 *
 * | Signal                                              | Points |
 * |-----------------------------------------------------|--------|
 * | full document number in remittance / references     | 50     |
 * | only the numeric part of the number (prefix missing) | 35     |
 * | amount equals open amount                           | 35     |
 * | amount equals open amount less the cash discount,   | 35     |
 * | paid in time                                        |        |
 * | amount lower than open amount (partial payment)     | 10     |
 * | payer IBAN known for this customer                  | 25     |
 * | payer name matches customer (similarity >= 0.9)     | 20     |
 * | payer name similar (similarity >= 0.7)              | 10     |
 *
 * A result is AUTO only if the best proposal reaches the auto threshold, is
 * not a partial payment, and no other proposal comes within AMBIGUITY_GAP
 * points; otherwise the user has to confirm (CONFIRM). Proposals below the
 * suggestion threshold are dropped.
 *
 * A transaction that names a settled document (paid or corrected), also in
 * short like "Rechnung 12", is only AUTO for the exact amount of an open
 * document it names as well. The same goes for one that names another open
 * document in short.
 *
 * The matcher is a pure function of its inputs; booking the payment and
 * changing the document status is up to the caller.
 */
final class PaymentMatcher {
	public const AMBIGUITY_GAP = 10;
	/** Maximum number of invoices considered for one combined payment. */
	public const MAX_COMBINED = 6;

	private const SEP = '[\s\-_\/.:#]*';

	/** @var array<string, array{0: string, 1: list<string>}> parts of the customer names seen so far: the bank view compares thousands of pairs */
	private array $nameParts = [];

	/** @var array<string, string> normalized IBANs of the customers seen so far */
	private array $ibans = [];

	/** @var array<string, array{0: string, 1: string, 2: ?string}|null> patterns of the document numbers seen so far, see numberPatterns() */
	private array $numberPatterns = [];

	public function __construct(
		private readonly int $autoThreshold = 80,
		private readonly int $suggestThreshold = 30,
	) {
	}

	/**
	 * @param list<OpenItem> $openItems
	 */
	public function match(BankTransaction $tx, array $openItems, ?SettledItems $settled = null): MatchResult {
		if ($tx->amount->isZero()) {
			return new MatchResult($tx, MatchResult::NONE, []);
		}
		$incoming = $tx->isIncoming();
		$paid = $incoming ? $tx->amount : $tx->amount->negated();
		$text = implode(' ', array_filter([$tx->remittanceInfo, $tx->creditorReference, $tx->endToEndId]));

		$payer = $tx->counterpartyName !== null ? self::nameParts($tx->counterpartyName) : null;

		$short = SettledItems::shortNumbers($text) + SettledItems::shortNumbers((string)$tx->remittanceInfo);
		$proposals = [];
		$numberHits = [];
		$named = [];
		foreach ($openItems as $item) {
			if ($item->expectsIncoming() !== $incoming || $item->openAmount->getCurrency() !== $paid->getCurrency()) {
				continue;
			}
			$score = 0;
			$reasons = [];

			$number = $this->numberMatch($item->documentNumber, $text);
			if ($number === 'full') {
				$score += 50;
				$reasons[] = 'number';
				$numberHits[] = $item;
			} elseif ($number === 'digits') {
				$score += 35;
				$reasons[] = 'number_digits';
				$numberHits[] = $item;
			}

			$cmp = $paid->compareTo($item->openAmount);
			$discounted = $item->paidWithDiscount($paid, $tx->bookingDate);
			if ($cmp === 0) {
				$score += 35;
				$reasons[] = 'amount_exact';
			} elseif ($discounted) {
				$score += 35;
				$reasons[] = 'amount_discount';
			} elseif ($cmp < 0) {
				$score += 10;
				$reasons[] = 'amount_partial';
			} else {
				$reasons[] = 'amount_over';
			}

			$isNamed = $short !== [] && self::places($item, $short) !== [];
			[$partyScore, $partyReasons] = $this->partyScore($tx, $payer, $item, $isNamed ? 0 : $this->suggestThreshold - $score);
			if ($isNamed && array_intersect(['iban', 'name'], $partyReasons) !== []) {
				$named[] = $item;
			}
			$score += $partyScore;
			$reasons = array_merge($reasons, $partyReasons);

			// Amount alone (e.g. two customers with a 100 EUR invoice) is no evidence.
			if ($reasons === ['amount_exact'] || $reasons === ['amount_discount'] || $reasons === ['amount_partial'] || $reasons === ['amount_over']) {
				$score = min($score, $this->suggestThreshold);
			}
			if ($score < $this->suggestThreshold) {
				continue;
			}

			$allocated = $cmp <= 0 ? $paid : $item->openAmount;
			$proposals[] = new MatchProposal([new Allocation($item, $allocated, $discounted ? $item->discount : null)], min(100, $score), $reasons);
		}

		$combined = $this->combinedProposal($tx, $payer, $paid, $numberHits);
		if ($combined !== null) {
			$proposals[] = $combined;
		}

		usort($proposals, static fn (MatchProposal $a, MatchProposal $b) => $b->score <=> $a->score);

		$settledHits = $settled === null ? [] : $this->settledHits($tx, $payer, $text, $short, $settled, $proposals[0] ?? null);
		// Paid too much and now paid back: settled, but meant all the same
		$proposed = array_merge(...array_map(static fn (MatchProposal $p): array => array_map(static fn (Allocation $a): int => $a->item->documentId, $p->allocations), $proposals));
		$settledHits = array_values(array_filter($settledHits, static fn (OpenItem $i): bool => !in_array($i->documentId, $proposed, true)));
		if ($proposals === []) {
			return new MatchResult($tx, MatchResult::NONE, [], $settledHits, $settledHits !== []);
		}
		$namesOther = $settledHits !== [] || array_filter($named, static fn (OpenItem $i): bool => self::namedInstead($i, $proposals[0], $short)) !== [];
		$status = $namesOther && !$proposals[0]->isNumberAndAmount() ? MatchResult::CONFIRM : $this->status($proposals);
		return new MatchResult($tx, $status, $proposals, $settledHits, $namesOther);
	}

	/**
	 * Settled documents whose number is in the text. The payer has to fit as
	 * well if the number has no letters ("1001"), is given in short ("Rechnung
	 * 12", unless the best proposal has it too), or if the money moves the
	 * other way: suppliers have numbers like ours, but a refund names the invoice.
	 *
	 * @param array{0: string, 1: list<string>}|null $payer
	 * @param array<string, true> $short
	 * @return list<OpenItem>
	 */
	private function settledHits(BankTransaction $tx, ?array $payer, string $text, array $short, SettledItems $settled, ?MatchProposal $best): array {
		$fits = fn (OpenItem $item): bool => array_intersect(['iban', 'name'], $this->partyScore($tx, $payer, $item, 0)[1]) !== [];
		$hits = [];
		foreach ($settled->near($text) as $item) {
			$number = $this->numberMatch($item->documentNumber, $text);
			$clear = $number === 'full' && preg_match('/\pL/u', $item->documentNumber) === 1 && $item->expectsIncoming() === $tx->isIncoming();
			if ($clear || ($number !== null && $fits($item))) {
				$hits[$item->documentId] = $item;
			}
		}
		foreach ($settled->named($short) as $item) {
			if (self::namedInstead($item, $best, $short) && $fits($item)) {
				$hits[$item->documentId] = $item;
			}
		}
		return array_values($hits);
	}

	/**
	 * @param array<string, true> $short
	 * @return array<int, string> numbers of the text by their place in the document number
	 */
	private static function places(OpenItem $item, array $short): array {
		return array_intersect(SettledItems::shortForms($item->documentNumber), array_keys($short));
	}

	/**
	 * Whether a number in short ("Rechnung 12") means this document rather
	 * than the best proposal. If both have it, the proposal is as likely: this
	 * year's invoice 12, not last year's. The place counts, 12 may also be the month.
	 *
	 * @param array<string, true> $short
	 */
	private static function namedInstead(OpenItem $item, ?MatchProposal $best, array $short): bool {
		$own = self::places($item, $short);
		foreach ($best?->allocations ?? [] as $allocation) {
			if (array_diff_assoc($own, self::places($allocation->item, $short)) === []) {
				return false;
			}
		}
		return $own !== [];
	}

	/** @param non-empty-list<MatchProposal> $proposals */
	private function status(array $proposals): string {
		$best = $proposals[0];
		if ($best->score < $this->autoThreshold) {
			return MatchResult::CONFIRM;
		}
		if (in_array('amount_partial', $best->reasons, true) || in_array('amount_over', $best->reasons, true)) {
			return MatchResult::CONFIRM;
		}
		$second = $proposals[1] ?? null;
		if ($second !== null && $best->score - $second->score < self::AMBIGUITY_GAP) {
			return MatchResult::CONFIRM;
		}
		return MatchResult::AUTO;
	}

	/**
	 * One transfer paying several invoices whose numbers all appear in the
	 * remittance text and whose open amounts add up exactly.
	 *
	 * @param array{0: string, 1: list<string>}|null $payer
	 * @param list<OpenItem> $hits
	 */
	private function combinedProposal(BankTransaction $tx, ?array $payer, Money $paid, array $hits): ?MatchProposal {
		if (count($hits) < 2 || count($hits) > self::MAX_COMBINED) {
			return null;
		}
		$sum = Money::zero($paid->getCurrency());
		foreach ($hits as $item) {
			$sum = $sum->plus($item->openAmount);
		}
		if (!$sum->equals($paid)) {
			return null;
		}
		$score = 50 + 35;
		$reasons = ['number', 'amount_exact', 'combined'];
		[$partyScore, $partyReasons] = $this->partyScore($tx, $payer, $hits[0], 0);
		$score += $partyScore;
		$reasons = array_merge($reasons, $partyReasons);
		return new MatchProposal(
			array_map(static fn (OpenItem $i) => new Allocation($i, $i->openAmount), $hits),
			min(100, $score),
			$reasons,
		);
	}

	/**
	 * @param array{0: string, 1: list<string>}|null $payer
	 * @param int $needed points still missing for a suggestion; names that cannot give them are not compared in full
	 * @return array{0: int, 1: list<string>}
	 */
	private function partyScore(BankTransaction $tx, ?array $payer, OpenItem $item, int $needed): array {
		$score = 0;
		$reasons = [];
		if ($tx->counterpartyIban !== null && $item->customerIbans !== []) {
			$iban = self::normalizeIban($tx->counterpartyIban);
			foreach ($item->customerIbans as $known) {
				if (($this->ibans[$known] ??= self::normalizeIban($known)) === $iban) {
					$score += 25;
					$reasons[] = 'iban';
					break;
				}
			}
		}
		$needed -= $score;
		if ($payer !== null && $needed <= 20) {
			$min = $needed > 10 ? 0.9 : 0.7;
			$best = 0.0;
			foreach ($item->customerNames as $name) {
				$best = max($best, self::similarity($payer, $this->nameParts[$name] ??= self::nameParts($name), $min));
			}
			if ($best >= 0.9) {
				$score += 20;
				$reasons[] = 'name';
			} elseif ($best >= 0.7) {
				$score += 10;
				$reasons[] = 'name_similar';
			}
		}
		return [$score, $reasons];
	}

	/**
	 * Finds a document number in free text, tolerating the separators people
	 * and banks add or drop ("RE-2026-0012", "RE 2026 0012", "re20260012").
	 * A longer number containing it ("RE-2026-00123") does not count.
	 *
	 * @return 'full'|'digits'|null
	 */
	private function numberMatch(string $number, string $text): ?string {
		if (!array_key_exists($number, $this->numberPatterns)) {
			$this->numberPatterns[$number] = self::numberPatterns($number);
		}
		$patterns = $this->numberPatterns[$number];
		// The digits are part of every spelling; looking for them first rules out most pairs quickly
		if ($text === '' || $patterns === null || !str_contains($text, $patterns[0])) {
			return null;
		}
		if (preg_match($patterns[1], $text)) {
			return 'full';
		}
		return $patterns[2] !== null && preg_match($patterns[2], $text) ? 'digits' : null;
	}

	/** @return array{0: string, 1: string, 2: ?string}|null last group of digits, pattern of the full number and of its digits */
	private static function numberPatterns(string $number): ?array {
		preg_match_all('/[A-Za-z]+|\d+/', $number, $m);
		$chunks = $m[0];
		if ($chunks === []) {
			return null;
		}
		$digits = array_values(array_filter($chunks, static fn ($c) => ctype_digit($c)));
		$full = '/(?<![A-Za-z0-9])' . implode(self::SEP, array_map(static fn ($c) => preg_quote($c, '/'), $chunks)) . '(?![0-9])/i';
		// Only meaningful if the prefix was letters and enough digits remain.
		$short = $digits !== $chunks && strlen(implode('', $digits)) >= 6
			? '/(?<![A-Za-z0-9])' . implode(self::SEP, $digits) . '(?![0-9])/' : null;
		return [$digits === [] ? '' : $digits[count($digits) - 1], $full, $short];
	}

	private static function normalizeIban(string $iban): string {
		return strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
	}

	/** Similarity 0..1 of two party names, ignoring case, umlaut spelling and legal forms. */
	public static function nameSimilarity(string $a, string $b): float {
		return self::similarity(self::nameParts($a), self::nameParts($b));
	}

	/** @return array{0: string, 1: list<string>} normalized name and its sorted words */
	private static function nameParts(string $name): array {
		$name = self::normalizeName($name);
		$words = explode(' ', $name);
		sort($words);
		return [$name, $words];
	}

	/**
	 * @param array{0: string, 1: list<string>} $first from nameParts()
	 * @param array{0: string, 1: list<string>} $second
	 * @param float $min lower similarities are of no interest and may come back as 0
	 */
	private static function similarity(array $first, array $second, float $min = 0.0): float {
		[$a, $ta] = $first;
		[$b, $tb] = $second;
		if ($a === '' || $b === '') {
			return 0.0;
		}
		// "Max Mustermann" vs "Mustermann Max" or "Mustermann, Max e.U."
		if ($a === $b || $ta === $tb) {
			return 1.0;
		}
		// All words of the shorter name are contained in the longer one.
		[$short, $long] = count($ta) <= count($tb) ? [$ta, $tb] : [$tb, $ta];
		if (array_diff($short, $long) === [] && strlen(implode('', $short)) >= 4) {
			return 0.9;
		}
		$lengths = [strlen($a), strlen($b)];
		if (2 * min($lengths) / array_sum($lengths) < $min) {
			return 0.0;
		}
		similar_text($a, $b, $percent);
		return $percent / 100;
	}

	private static function normalizeName(string $name): string {
		$name = mb_strtolower($name);
		$name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '&' => ' und ', '+' => ' und ']);
		$name = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
		// Legal forms (AT/DE) and filler words carry no identity.
		$noise = ['gmbh', 'co', 'kg', 'og', 'ag', 'eu', 'e', 'u', 'ug', 'haftungsbeschraenkt', 'gbr', 'ohg', 'kgaa', 'se', 'ev', 'v', 'mbh', 'und', 'firma', 'fa', 'herr', 'frau', 'dr', 'mag', 'ing', 'dipl'];
		$words = array_filter(explode(' ', $name), static fn ($w) => $w !== '' && !in_array($w, $noise, true));
		return implode(' ', $words);
	}
}

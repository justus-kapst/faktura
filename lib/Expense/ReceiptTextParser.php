<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Expense;

/**
 * Guesses expense fields from the plain text of a receipt (text layer of a
 * PDF, or OCR output of a scan or photo).
 *
 * This is a heuristic for convenience only: it finds the gross total, the
 * VAT rate, the date, a receipt number, a VAT ID and the supplier's name.
 *
 * - The supplier is the company name with a legal form (GmbH, AG, e.U., …)
 *   that stands nearest to the supplier's VAT ID, which is usually in the
 *   letterhead or the footer. Lines of the recipient's address block
 *   ("Herr …", "Firma …" up to the postal code line) and the buyer's own
 *   company are never taken.
 * - Labels may come before or after their value: report generators such as
 *   JasperReports often write the value first into the text layer
 *   ("81654058Rechnungsnummer:"). A value never spans two lines.
 *
 * The result has the same shape as InboundInvoiceReader's, with format
 * "text", one gross line and the warning "guessed" so the editor asks the
 * user to check everything.
 */
class ReceiptTextParser {
	private const TOTAL_WORDS = '(?:gesamtbetrag|rechnungsbetrag|endbetrag|bruttobetrag|zu\s+zahlen|zahlbetrag|summe|gesamt|total|betrag)';
	/** Words that name the amount to pay, not just any sum */
	private const STRONG_TOTAL_WORDS = '(?:gesamtbetrag|rechnungsbetrag|endbetrag|bruttobetrag|zu\s+zahlen|zahlbetrag)';
	private const NUMBER_WORDS = '(?:^nummer|rechnungs?\s*-?\s*(?:nr|nummer|no)|re\s*-?\s*nr|beleg\s*-?\s*(?:nr|nummer)|bon\s*-?\s*(?:nr|nummer)|invoice\s*(?:no|number|\#))';
	private const DATE_WORDS = '(?:rechnungs\s*-?\s*datum|beleg\s*-?\s*datum|ausstellungs\s*-?\s*datum|invoice\s+date|datum|date)';
	/** EU VAT ID prefixes (incl. XI for Northern Ireland, EL for Greece) */
	private const VAT_PREFIXES = 'AT|BE|BG|CY|CZ|DE|DK|EE|EL|ES|FI|FR|HR|HU|IE|IT|LT|LU|LV|MT|NL|PL|PT|RO|SE|SI|SK|XI';
	/** Legal forms that end a company name (AT, DE, CH and common foreign ones) */
	private const LEGAL_FORMS = 'gmbh\s*&\s*co\.?\s*kg|ges\.?\s*m\.?\s*b\.?\s*h\.?|gesmbh|gmbh|mbh|ag|kg|og|ohg|keg|gbr|ug(?:\s*\(haftungsbeschränkt\))?|e\.\s?u\.|e\.\s?k\.|e\.\s?v\.|se|ltd\.?|limited|inc\.?|llc|plc|s\.\s?a\.?|s\.\s?r\.\s?l\.?|sarl|b\.\s?v\.?|n\.\s?v\.?|aps|a\/s|ab|oy|sp\.\s?z\s?o\.\s?o\.?|s\.\s?r\.\s?o\.?';
	/** First line of a recipient address block */
	private const SALUTATION = '/^(?:herrn?|frau|firma|familie|fam\.|z\.?\s?h(?:d)?\.?|zu\s+handen|an|mr\.?|mrs\.?|ms\.?|to)(?:\s|$)/iu';
	/** Lines of an address, a country or the document title: never a supplier name */
	private const NOT_A_NAME = '/^(?:rechnung|invoice|gutschrift|beleg|quittung|kassenbon|lieferschein|seite|page)\b|^(?:österreich|deutschland|germany|austria|schweiz|switzerland)$|^\d{4,5}\s+\p{L}|(?:straße|strasse|str\.|gasse|weg|platz|allee)\s*\d/iu';
	/** Separators between the parts of a letterhead or footer line */
	private const PARTS = '/\s+[·•|]\s+|,\s+|\t/u';
	private const MAX_TEXT = 200000;

	/**
	 * @param list<string> $knownRates VAT rates that may occur, e.g. ['20', '13', '10'] or ['19', '7']
	 * @param ?string $ownVatId the company's VAT ID, never suggested as supplier's
	 * @param list<string> $ownNames the company's names, never suggested as supplier
	 * @return array<string, mixed>|null null when nothing useful was found
	 */
	public function parse(string $text, array $knownRates, ?string $ownVatId, string $format = 'text', array $ownNames = []): ?array {
		$text = mb_substr(str_replace("\r", '', $text), 0, self::MAX_TEXT);
		$lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $l) => $l !== ''));
		if ($lines === []) {
			return null;
		}

		[$cents, $ambiguous, $negative] = $this->total($lines, $knownRates);
		$credit = $negative || $this->isCreditNote($lines);
		$total = $cents !== null ? ($credit ? '-' : '') . intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT) : null;
		$currency = $this->foreignCurrency($lines);
		$date = $this->labelledDate($lines) ?? $this->date($text);
		$vatId = $this->vatId($text, $ownVatId);
		$number = $this->number($lines);
		[$rate, $severalRates] = $this->rate($text, $knownRates);
		if ($total === null && $date === null && $vatId === null && $number === null) {
			return null;
		}

		$warnings = ['guessed'];
		if ($severalRates) {
			$warnings[] = 'several_rates';
		}
		if ($total === null) {
			$warnings[] = 'no_total';
		}
		if ($ambiguous) {
			$warnings[] = 'ambiguous_total';
		}
		if ($currency !== null) {
			$warnings[] = 'currency';
		}
		if ($credit) {
			$warnings[] = 'credit_note';
		}
		return [
			'format' => $format,
			'invoiceNumber' => $number,
			'issueDate' => $date,
			'dueDate' => null,
			'supplierName' => $this->supplierName($lines, $vatId, $ownNames),
			'supplierVatId' => $vatId,
			'supplierCountry' => $vatId !== null ? (substr($vatId, 0, 2) === 'EL' ? 'GR' : substr($vatId, 0, 2)) : null,
			'currency' => $currency,
			'creditNote' => $credit,
			'paymentMethod' => null,
			'total' => $total,
			'amountsAreGross' => true,
			'lines' => $total === null ? [] : [[
				'amount' => $total,
				'vatRate' => $rate ?? '0',
				'category' => 'other',
				'description' => '',
			]],
			'warnings' => $warnings,
		];
	}

	/**
	 * The largest amount on a line with a total keyword; amounts on such
	 * lines are usually the gross total (the net or VAT sums are smaller).
	 * A line about VAT counts only when it says that the VAT is included.
	 *
	 * The total is ambiguous when lines of the same weight name different
	 * amounts (unless one is the other plus a known VAT rate), e.g. the
	 * invoice total and the balance of older invoices.
	 *
	 * @param list<string> $lines
	 * @param list<string> $knownRates
	 * @return array{0: ?int, 1: bool, 2: bool} cents, ambiguous, printed as a negative amount
	 */
	private function total(array $lines, array $knownRates): array {
		$strong = $weak = $all = $gross = [];
		/** @var array<int, bool> $negative amount => whether every line prints it with a minus */
		$negative = [];
		$unclear = false;
		foreach ($lines as $i => $line) {
			$included = preg_match('/\b(?:inkl|incl|enth)\p{L}*\b/iu', $line) === 1;
			$vat = preg_match('/\b(?:mwst|ust|vat|steuer)\b/iu', $line) === 1;
			if (preg_match('/\bnetto\b/iu', $line) === 1 || ($vat && !$included)) {
				continue;
			}
			$amounts = $this->amounts($line);
			if (preg_match('/\b' . self::TOTAL_WORDS . '\b/iu', $line) !== 1) {
				if ($vat && $amounts !== []) {
					$amount = max($amounts);
					$gross[] = $amount;
					$negative[$amount] = ($negative[$amount] ?? true) && $this->isNegative($line, $amount);
				}
				continue;
			}
			// The amount may be on the next line in column layouts
			if ($amounts === [] && isset($lines[$i + 1])) {
				$line .= ' ' . $lines[$i + 1];
				$amounts = $this->amounts($lines[$i + 1]);
			}
			if ($amounts === []) {
				continue;
			}
			$amount = max($amounts);
			$all[] = $amount;
			if (preg_match('/\b' . self::STRONG_TOTAL_WORDS . '\b/iu', $line) === 1) {
				$strong[] = $amount;
			} elseif (preg_match('/\b(?:summe|gesamt|total)\b/iu', $line) === 1) {
				$weak[] = $amount;
			}
			$negative[$amount] = ($negative[$amount] ?? true) && $this->isNegative($line, $amount);
			// "3 149,90": one amount or a quantity and an amount?
			$unclear = $unclear || preg_match('/(?<![\d.,])\d{1,3} \d{3}[.,]\d{2}(?!\d)/', self::withoutDates($line)) === 1;
		}
		if ($all === [] || max($all) === 0) {
			return [null, false, false];
		}
		// "Summe 100,00" followed by "inkl. MwSt. 119,00"; the VAT contained in the total is smaller
		$best = max([...$all, ...$gross]);
		foreach ($strong !== [] ? $strong : $weak as $amount) {
			$unclear = $unclear || !self::sameTotal($amount, $best, $knownRates);
		}
		// Only the sign of the total counts: "Summe Rabatte -3,20" does not make the receipt a credit note
		return [$best, $unclear, $negative[$best] ?? false];
	}

	/** Whether the line prints the amount as "-29,90", but not "EUR - 29,90" or "2026-29,90" */
	private function isNegative(string $line, int $cents): bool {
		preg_match_all('/(?<![\p{L}\d])[-−](?:€|EUR)?\s?(\d[\d.,\' ]*[.,]\d{2})(?!\d)/u', self::withoutDates($line), $m);
		foreach ($m[1] as $printed) {
			if (in_array($cents, $this->amounts($printed), true)) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $knownRates */
	private static function sameTotal(int $amount, int $best, array $knownRates): bool {
		foreach (['0', ...$knownRates] as $rate) {
			if (abs((int)round($amount * (100 + (float)$rate) / 100) - $best) <= ($rate === '0' ? 0 : 1)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The foreign currency of the total: named on a total line, or anywhere
	 * on a receipt that does not mention euros at all.
	 *
	 * @param list<string> $lines
	 */
	private function foreignCurrency(array $lines): ?string {
		$totals = implode("\n", array_filter($lines, fn (string $l) => preg_match('/\b' . self::TOTAL_WORDS . '\b/iu', $l) === 1 && $this->amounts($l) !== []));
		foreach ([$totals, implode("\n", $lines)] as $text) {
			if (preg_match('/€|\b(?:EUR|Euro)/iu', $text) === 1) {
				return null;
			}
			if (preg_match('/(\$|£|(?<!\p{L})(?:USD|GBP|CHF)(?!\p{L}))/u', $text, $m) === 1) {
				return ['$' => 'USD', '£' => 'GBP'][$m[1]] ?? $m[1];
			}
		}
		return null;
	}

	/**
	 * Whether the document is titled as a credit note or cancellation; a
	 * credited amount ("Gutschrift 5,00") or a cancelled item ("Storno 2 x
	 * Kaffee") on a normal invoice is no title.
	 *
	 * @param list<string> $lines
	 */
	private function isCreditNote(array $lines): bool {
		$title = '/^(?:gutschrift|storno(?:rechnung)?|rechnungskorrektur|korrekturrechnung|credit\s+note)';
		if (preg_grep($title . '(?:\s*(?:nr|nummer|no|number|zu|zur|vom|for|[#:]).*)?$/iu', $lines) !== []) {
			return true;
		}
		$numbered = preg_grep($title . '\s*\d(?!\d*\s*(?:(?:x|stk|stück)\b|×)).*$/iu', $lines) ?: [];
		return array_filter($numbered, fn (string $l): bool => $this->amounts($l) === []) !== [];
	}

	/** Dates (also ranges, "31.12." and times) are never amounts */
	private static function withoutDates(string $line): string {
		$day = '(?:0?[1-9]|[12]\d|3[01])\.(?:0?[1-9]|1[0-2])';
		return (string)preg_replace([
			'/(?<![\d.,])' . $day . '\.?\s*(?:-|–|bis)\s*(?=' . $day . '\.)/u',
			'/(?<![\d.,])' . $day . '\.(?:\d{4}|\d{2})?(?!\d)/',
			'/(?<!\d)\d{1,2}\.\s\d{1,2}\.\s?\d{4}(?!\d)/',
			'/(?<![\d.,])\d{1,2}[.:]\d{2}\s*Uhr\b/iu',
		], ' ', $line);
	}

	/** @return list<int> amounts in cents: 1.234,56 / 1 234,56 / 1234,56 / 1234.56 / 1,234.56 */
	private function amounts(string $line): array {
		preg_match_all('/(?<![\d.,])(\d{1,3}(?:[.\' ]\d{3})+(?=[.,]\d{2}(?!\d))|\d{1,3}(?:,\d{3})+(?=\.)|\d+)[.,](\d{2})(?!\d|\s?%|[.,]\d)/u', self::withoutDates($line), $m, PREG_SET_ORDER);
		$out = [];
		foreach ($m as $match) {
			$int = (string)preg_replace('/[.,\' ]/', '', $match[1]);
			// "01.11" is what is left of a date
			if (strlen($int) > 9 || preg_match('/^0\d/', $int) === 1) {
				continue;
			}
			$out[] = (int)$int * 100 + (int)$match[2];
		}
		return $out;
	}

	/** The first plausible date anywhere in the text */
	private function date(string $text): ?string {
		if (preg_match_all('/(?<!\d)(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})(?!\d)|(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', $text, $m, PREG_SET_ORDER) === false) {
			return null;
		}
		foreach ($m as $match) {
			if (($match[4] ?? '') !== '') {
				[$y, $mo, $d] = [(int)$match[4], (int)$match[5], (int)$match[6]];
			} else {
				[$d, $mo, $y] = [(int)$match[1], (int)$match[2], (int)$match[3]];
				if ($y < 100) {
					$y += 2000;
				}
			}
			if ($y >= 2000 && $y <= 2099 && checkdate($mo, $d, $y)) {
				return sprintf('%04d-%02d-%02d', $y, $mo, $d);
			}
		}
		return null;
	}

	/**
	 * The date beside a date label ("Rechnungsdatum: 11.12.2026" or
	 * "11.12.2026Rechnungsdatum:"), so a delivery or due date printed
	 * earlier is not taken.
	 *
	 * @param list<string> $lines
	 */
	private function labelledDate(array $lines): ?string {
		$date = '(\d{1,2}\.\s?\d{1,2}\.\s?(?:\d{4}|\d{2})|\d{4}-\d{2}-\d{2})';
		foreach ($lines as $line) {
			if (preg_match('/' . self::DATE_WORDS . '[ \t]*:?[ \t]*' . $date . '(?!\d)/iu', $line, $m) === 1
				|| preg_match('/(?<!\d)' . $date . '[ \t]*' . self::DATE_WORDS . '[ \t]*:?[ \t]*$/iu', $line, $m) === 1) {
				$found = $this->date($m[1]);
				if ($found !== null) {
					return $found;
				}
			}
		}
		return null;
	}

	/** The first VAT ID that is neither the company's own nor on a line about the recipient */
	private function vatId(string $text, ?string $own): ?string {
		$own = $own !== null ? strtoupper((string)preg_replace('/\s+/', '', $own)) : null;
		$text = (string)preg_replace('/^.*(?:empfänger|kunde|customer|buyer|recipient|client).*$/imu', '', $text);
		preg_match_all('/\b(' . self::VAT_PREFIXES . ')\s?((?:U\s?)?[0-9][0-9A-Z ]{6,13}[0-9A-Z])\b/', strtoupper($text), $m, PREG_SET_ORDER);
		foreach ($m as $match) {
			$id = $match[1] . preg_replace('/\s+/', '', $match[2]);
			if ($id === $own || !self::plausibleVatId($id)) {
				continue;
			}
			return $id;
		}
		return null;
	}

	private static function plausibleVatId(string $id): bool {
		return match (substr($id, 0, 2)) {
			'AT' => preg_match('/^ATU\d{8}$/', $id) === 1,
			'DE' => preg_match('/^DE\d{9}$/', $id) === 1,
			default => preg_match('/^[A-Z]{2}[0-9A-Z]{8,12}$/', $id) === 1,
		};
	}

	/**
	 * The value beside a receipt number label: after it on the same line,
	 * before it ("81654058Rechnungsnummer:"), or alone on the next line.
	 * The value is never a date.
	 *
	 * @param list<string> $lines
	 */
	private function number(array $lines): ?string {
		$value = '([A-Z0-9][A-Z0-9\-\/.]{0,30}[A-Z0-9]|[0-9])';
		$label = self::NUMBER_WORDS . '\.?';
		foreach ($lines as $i => $line) {
			$candidates = [];
			if (preg_match('/' . $label . '[ \t]*[:#]?[ \t]*' . $value . '/iu', $line, $m) === 1) {
				$candidates[] = $m[1];
			}
			if (preg_match('/^' . $value . '[ \t]*' . $label . '[ \t]*:?[ \t]*$/iu', $line, $m) === 1) {
				$candidates[] = $m[1];
			}
			if (preg_match('/^' . $label . '[ \t]*[:#]?$/iu', $line) === 1 && isset($lines[$i + 1])
				&& preg_match('/^' . $value . '$/iu', $lines[$i + 1], $m) === 1) {
				$candidates[] = $m[1];
			}
			foreach ($candidates as $candidate) {
				if (preg_match('/\d/', $candidate) === 1 && !self::isDate($candidate)) {
					return mb_substr($candidate, 0, 64);
				}
			}
		}
		return null;
	}

	private static function isDate(string $value): bool {
		return preg_match('/^\d{1,2}\.\d{1,2}\.(?:\d{4}|\d{2})$|^\d{4}-\d{2}-\d{2}$/', $value) === 1;
	}

	/**
	 * @param list<string> $known
	 * @return array{0: ?string, 1: bool} the rate seen most often, and whether several known rates occur
	 */
	private function rate(string $text, array $known): array {
		preg_match_all('/(?<![\d,.])(\d{1,2})(?:[.,](\d{1,2}))?\s?%/', $text, $m, PREG_SET_ORDER);
		$seen = [];
		foreach ($m as $match) {
			$rate = $match[1] . (isset($match[2]) && trim($match[2], '0') !== '' ? '.' . rtrim($match[2], '0') : '');
			if (in_array($rate, $known, true)) {
				$seen[$rate] = ($seen[$rate] ?? 0) + 1;
			}
		}
		if ($seen === []) {
			return [null, false];
		}
		arsort($seen);
		return [(string)array_key_first($seen), count($seen) > 1];
	}

	/**
	 * The company name with a legal form nearest to the VAT ID (else nearest
	 * to the top), or the first letterhead line outside the recipient's
	 * address.
	 *
	 * @param list<string> $lines
	 * @param list<string> $ownNames
	 */
	private function supplierName(array $lines, ?string $vatId, array $ownNames): ?string {
		$own = array_values(array_filter(array_map(fn (string $n) => self::fold($n), $ownNames), fn (string $n) => mb_strlen($n) >= 3));
		$recipient = $this->recipientLines($lines);
		$vatLine = null;
		if ($vatId !== null) {
			$digits = substr($vatId, 2);
			foreach ($lines as $i => $line) {
				if (str_contains(strtoupper((string)preg_replace('/\s+/', '', $line)), $digits)) {
					$vatLine = $i;
					break;
				}
			}
		}

		$best = null;
		$bestDistance = PHP_INT_MAX;
		foreach ($lines as $i => $line) {
			if (isset($recipient[$i])) {
				continue;
			}
			foreach (preg_split(self::PARTS, $line) ?: [] as $part) {
				$name = $this->legalName($part);
				if ($name === null || self::isOwn($name, $own)) {
					continue;
				}
				$distance = $vatLine !== null ? abs($vatLine - $i) : $i;
				if ($distance < $bestDistance) {
					[$best, $bestDistance] = [$name, $distance];
				}
			}
		}
		if ($best !== null) {
			return $best;
		}

		foreach (array_slice($lines, 0, 8, true) as $i => $line) {
			if (isset($recipient[$i])) {
				continue;
			}
			$part = trim((string)((preg_split(self::PARTS, $line) ?: [$line])[0]));
			if (preg_match('/\p{L}{3}/u', $part) === 1
				&& preg_match('/\d{2}[.\/-]\d{2}|rechnung|invoice|beleg|quittung|kassenbon|:\s*$/iu', $part) !== 1
				&& preg_match(self::NOT_A_NAME, $part) !== 1
				&& !self::isOwn($part, $own)) {
				return mb_substr($part, 0, 255);
			}
		}
		return null;
	}

	/** "Hutchison Drei Austria GmbH" from one part of a letterhead or footer line */
	private function legalName(string $part): ?string {
		if (preg_match('/^(.{2,120}?\s(?:' . self::LEGAL_FORMS . '))(?=$|[\s,;()])/iu', trim($part), $m) !== 1) {
			return null;
		}
		$name = trim($m[1]);
		// No label, sentence or address
		if (preg_match('/\p{L}{2}/u', $name) !== 1 || preg_match('/[:!?]|\b(?:von|der|die|das|bei|mit|für|und|an)\s/iu', $name) === 1
			|| preg_match(self::NOT_A_NAME, $name) === 1) {
			return null;
		}
		return mb_substr($name, 0, 255);
	}

	/**
	 * Indexes of the recipient's address block: the first salutation line
	 * ("Herr", "Firma …") and the lines after it up to the postal code line
	 * (at most six lines).
	 *
	 * @param list<string> $lines
	 * @return array<int, true>
	 */
	private function recipientLines(array $lines): array {
		$out = [];
		foreach ($lines as $i => $line) {
			if (preg_match(self::SALUTATION, $line) !== 1) {
				continue;
			}
			for ($j = $i; $j < min(count($lines), $i + 6); $j++) {
				$out[$j] = true;
				if ($j > $i && preg_match('/(?:^|\s)\d{4,5}\s+\p{L}/u', $lines[$j]) === 1) {
					break;
				}
			}
			break;
		}
		return $out;
	}

	/** @param list<string> $own folded own names */
	private static function isOwn(string $name, array $own): bool {
		$name = self::fold($name);
		foreach ($own as $o) {
			if ($name !== '' && (str_contains($name, $o) || str_contains($o, $name))) {
				return true;
			}
		}
		return false;
	}

	private static function fold(string $value): string {
		return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)));
	}
}

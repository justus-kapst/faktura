<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Dunning;

/**
 * Default dunning levels and letter texts (document language).
 *
 * Placeholders: {number}, {date} (invoice date), {amount} (invoice total),
 * {open} (open amount), {total} (open amount plus fees and interest),
 * {deadline}.
 */
final class DunningTexts {
	/** @return list<array{name: string, days: int, fee: string, deadlineDays: int, text: ?string}> */
	public static function defaultLevels(): array {
		return [
			['name' => 'Zahlungserinnerung', 'days' => 7, 'fee' => '0', 'deadlineDays' => 7, 'text' => null],
			['name' => '1. Mahnung', 'days' => 14, 'fee' => '0', 'deadlineDays' => 7, 'text' => null],
			['name' => '2. Mahnung', 'days' => 14, 'fee' => '0', 'deadlineDays' => 7, 'text' => null],
		];
	}

	/** The letters go on after the comma of the greeting, so the German ones start in lower case. */
	private const TEXTS = [
		'de' => [
			1 => "sicher ist es Ihrer Aufmerksamkeit entgangen: Für unsere Rechnung {number} vom {date} über {amount} konnten wir bisher keinen Zahlungseingang feststellen.\n\nWir bitten Sie, den offenen Betrag von {total} bis {deadline} zu überweisen. Sollten Sie die Zahlung bereits veranlasst haben, betrachten Sie dieses Schreiben bitte als gegenstandslos.",
			2 => "leider konnten wir trotz unserer Zahlungserinnerung bisher keinen Zahlungseingang für unsere Rechnung {number} vom {date} feststellen.\n\nBitte überweisen Sie den Gesamtbetrag von {total} bis spätestens {deadline}.",
			3 => "trotz mehrfacher Erinnerung ist unsere Rechnung {number} vom {date} weiterhin offen.\n\nWir fordern Sie letztmalig auf, den Gesamtbetrag von {total} bis spätestens {deadline} zu begleichen. Nach Ablauf dieser Frist behalten wir uns weitere Schritte vor.",
			'greeting' => 'Sehr geehrte Damen und Herren,',
			'closing' => 'Mit freundlichen Grüßen',
			'invoice' => 'Rechnung',
			'invoice_date' => 'Rechnungsdatum',
			'due_date' => 'Fällig seit',
			'open' => 'Offener Betrag',
			'fees' => 'Mahnspesen',
			'interest' => 'Verzugszinsen %s %% p. a. für %d Tage',
			'total' => 'Zu zahlen',
			'deadline' => 'Zahlbar bis',
			'payment' => 'Bitte überweisen Sie den Betrag auf das unten angeführte Konto. Verwendungszweck: %s',
			'subject' => '%s zu Rechnung %s',
		],
		'en' => [
			1 => "Perhaps this has escaped your attention: we have not yet received payment for our invoice {number} of {date} for {amount}.\n\nPlease transfer the open amount of {total} by {deadline}. If you have already paid, please disregard this letter.",
			2 => "Despite our reminder, we have not yet received payment for our invoice {number} of {date}.\n\nPlease transfer the total of {total} by {deadline} at the latest.",
			3 => "Despite several reminders, our invoice {number} of {date} is still unpaid.\n\nThis is our final request to pay the total of {total} by {deadline}. After this date we reserve the right to take further steps.",
			'greeting' => 'Dear Sir or Madam,',
			'closing' => 'Kind regards',
			'invoice' => 'Invoice',
			'invoice_date' => 'Invoice date',
			'due_date' => 'Due since',
			'open' => 'Open amount',
			'fees' => 'Reminder fees',
			'interest' => 'Interest %s %% p.a. for %d days',
			'total' => 'Amount due',
			'deadline' => 'Payable by',
			'payment' => 'Please transfer the amount to the account below, quoting: %s',
			'subject' => '%s for invoice %s',
		],
	];

	/** @return array<string|int, string> */
	public static function texts(string $language): array {
		return self::TEXTS[$language === 'en' ? 'en' : 'de'];
	}

	/** Default letter text of a level; levels above 3 use the text of level 3. */
	public static function letter(int $level, string $language): string {
		return self::texts($language)[min(3, max(1, $level))];
	}

	/** @param array<string, string> $values */
	public static function fill(string $text, array $values): string {
		$pairs = [];
		foreach ($values as $key => $value) {
			$pairs['{' . $key . '}'] = $value;
		}
		return strtr($text, $pairs);
	}
}

<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

use DateTimeImmutable;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;

/**
 * DATEV-Format "Buchungsstapel" (EXTF, header version 700, format
 * version 13), see developer.datev.de › Dateiformate › DATEV-Format.
 *
 * - line 1: header with consultant / client number, fiscal year, period
 * - line 2: column headings, line 3+: bookings (125 columns)
 * - Windows-1252, ";" separated, CRLF, texts in double quotes
 *
 * The batch is exported without Festschreibung (header field 21 = 0) so the
 * tax advisor can check it before it is fixed.
 */
final class DatevWriter {
	public const COLUMNS = [
		'Umsatz (ohne Soll/Haben-Kz)', 'Soll/Haben-Kennzeichen', 'WKZ Umsatz', 'Kurs', 'Basis-Umsatz', 'WKZ Basis-Umsatz', 'Konto',
		'Gegenkonto (ohne BU-Schlüssel)', 'BU-Schlüssel', 'Belegdatum', 'Belegfeld 1', 'Belegfeld 2', 'Skonto', 'Buchungstext',
		'Postensperre', 'Diverse Adressnummer', 'Geschäftspartnerbank', 'Sachverhalt', 'Zinssperre', 'Beleglink',
		'Beleginfo - Art 1', 'Beleginfo - Inhalt 1', 'Beleginfo - Art 2', 'Beleginfo - Inhalt 2', 'Beleginfo - Art 3', 'Beleginfo - Inhalt 3',
		'Beleginfo - Art 4', 'Beleginfo - Inhalt 4', 'Beleginfo - Art 5', 'Beleginfo - Inhalt 5', 'Beleginfo - Art 6', 'Beleginfo - Inhalt 6',
		'Beleginfo - Art 7', 'Beleginfo - Inhalt 7', 'Beleginfo - Art 8', 'Beleginfo - Inhalt 8', 'KOST1 - Kostenstelle', 'KOST2 - Kostenstelle',
		'Kost-Menge', 'EU-Land u. UStID (Bestimmung)', 'EU-Steuersatz (Bestimmung)', 'Abw. Versteuerungsart', 'Sachverhalt L+L',
		'Funktionsergänzung L+L', 'BU 49 Hauptfunktionstyp', 'BU 49 Hauptfunktionsnummer', 'BU 49 Funktionsergänzung',
		// 48–87: Zusatzinformation Art/Inhalt 1–20
		...self::EXTRA_INFO,
		'Stück', 'Gewicht', 'Zahlweise', 'Forderungsart', 'Veranlagungsjahr', 'Zugeordnete Fälligkeit', 'Skontotyp', 'Auftragsnummer',
		'Buchungstyp', 'USt-Schlüssel (Anzahlungen)', 'EU-Land (Anzahlungen)', 'Sachverhalt L+L (Anzahlungen)', 'EU-Steuersatz (Anzahlungen)',
		'Erlöskonto (Anzahlungen)', 'Herkunft-Kz', 'Buchungs GUID', 'KOST-Datum', 'SEPA-Mandatsreferenz', 'Skontosperre',
		'Gesellschaftername', 'Beteiligtennummer', 'Identifikationsnummer', 'Zeichnernummer', 'Postensperre bis',
		'Bezeichnung SoBil-Sachverhalt', 'Kennzeichen SoBil-Buchung', 'Festschreibung', 'Leistungsdatum', 'Datum Zuord. Steuerperiode',
		'Fälligkeit', 'Generalumkehr (GU)', 'Steuersatz', 'Land', 'Abrechnungsreferenz', 'BVV-Position',
		'EU-Land u. UStID (Ursprung)', 'EU-Steuersatz (Ursprung)', 'Abw. Skontokonto',
	];

	private const EXTRA_INFO = [
		'Zusatzinformation - Art 1', 'Zusatzinformation- Inhalt 1', 'Zusatzinformation - Art 2', 'Zusatzinformation- Inhalt 2',
		'Zusatzinformation - Art 3', 'Zusatzinformation- Inhalt 3', 'Zusatzinformation - Art 4', 'Zusatzinformation- Inhalt 4',
		'Zusatzinformation - Art 5', 'Zusatzinformation- Inhalt 5', 'Zusatzinformation - Art 6', 'Zusatzinformation- Inhalt 6',
		'Zusatzinformation - Art 7', 'Zusatzinformation- Inhalt 7', 'Zusatzinformation - Art 8', 'Zusatzinformation- Inhalt 8',
		'Zusatzinformation - Art 9', 'Zusatzinformation- Inhalt 9', 'Zusatzinformation - Art 10', 'Zusatzinformation- Inhalt 10',
		'Zusatzinformation - Art 11', 'Zusatzinformation- Inhalt 11', 'Zusatzinformation - Art 12', 'Zusatzinformation- Inhalt 12',
		'Zusatzinformation - Art 13', 'Zusatzinformation- Inhalt 13', 'Zusatzinformation - Art 14', 'Zusatzinformation- Inhalt 14',
		'Zusatzinformation - Art 15', 'Zusatzinformation- Inhalt 15', 'Zusatzinformation - Art 16', 'Zusatzinformation- Inhalt 16',
		'Zusatzinformation - Art 17', 'Zusatzinformation- Inhalt 17', 'Zusatzinformation - Art 18', 'Zusatzinformation- Inhalt 18',
		'Zusatzinformation - Art 19', 'Zusatzinformation- Inhalt 19', 'Zusatzinformation - Art 20', 'Zusatzinformation- Inhalt 20',
	];

	/**
	 * @param list<Booking> $bookings
	 * @param array{chart: string, consultantNumber: ?int, clientNumber: ?int, accountLength: int, fiscalYearStartMonth: int, accounts: array<string, string>} $settings
	 * @param string $from first day of the period, Y-m-d
	 * @param string $until last day of the period, Y-m-d
	 * @param array<string, string> $links GUID of the receipt image per Booking::$receipt (DATEV Beleglink)
	 * @return string file content in Windows-1252
	 */
	public function write(array $bookings, array $settings, string $from, string $until, string $label, DateTimeImmutable $now, array $links = []): string {
		if ($settings['consultantNumber'] === null || $settings['clientNumber'] === null) {
			throw new ValidationException(['consultantNumber' => 'DATEV consultant and client number are required']);
		}
		$fiscalStart = self::fiscalYearStart($from, $settings['fiscalYearStartMonth']);
		if ($until >= $fiscalStart->modify('+1 year')->format('Y-m-d')) {
			throw new ValidationException(['period' => 'The period must lie within one fiscal year']);
		}
		$header = [
			'"EXTF"', '700', '21', '"Buchungsstapel"', '13', $now->format('YmdHis') . substr($now->format('u'), 0, 3),
			'', '"RE"', '""', '""', (string)$settings['consultantNumber'], (string)$settings['clientNumber'],
			$fiscalStart->format('Ymd'), (string)$settings['accountLength'], str_replace('-', '', $from), str_replace('-', '', $until),
			self::text(self::label($label), 30), '""', '1', '0', '0', '"EUR"', '', '""', '', '',
			'"' . ($settings['chart'] === 'SKR04' ? '04' : '03') . '"', '', '', '""', '""',
		];
		$lines = [implode(';', $header), implode(';', self::COLUMNS)];
		$keys = $settings['accounts'];
		foreach ($bookings as $b) {
			$row = array_fill(0, count(self::COLUMNS), '');
			$row[0] = self::amount($b->amount);
			$row[1] = $b->debit ? '"S"' : '"H"';
			$row[2] = '"EUR"';
			$row[6] = $b->account;
			$row[7] = $b->contraAccount;
			$row[8] = self::text(self::taxKey($b, $keys), 4);
			$row[9] = substr($b->date, 8, 2) . substr($b->date, 5, 2);
			$row[10] = self::text(self::documentField($b->number), 36);
			$row[13] = self::text(self::bookingText($b), 60);
			if ($b->receipt !== null && isset($links[$b->receipt])) {
				$row[19] = self::text('BEDI "' . $links[$b->receipt] . '"', 210);
			}
			if ($b->vatId !== null && in_array($b->vatCase, ['ic_supply', 'rc_eu'], true)) {
				$row[39] = self::text($b->vatId, 15);
			}
			$lines[] = implode(';', $row);
		}
		$content = implode("\r\n", $lines) . "\r\n";
		return (string)mb_convert_encoding($content, 'Windows-1252', 'UTF-8');
	}

	/** First day of the fiscal year that contains $date. */
	public static function fiscalYearStart(string $date, int $startMonth): DateTimeImmutable {
		$d = new DateTimeImmutable($date);
		$year = (int)$d->format('Y');
		if ((int)$d->format('n') < $startMonth) {
			$year--;
		}
		return new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $startMonth));
	}

	/**
	 * BU-Schlüssel: input tax on expense accounts; revenue accounts are
	 * automatic accounts and get none.
	 *
	 * @param array<string, string> $keys
	 */
	public static function taxKey(Booking $b, array $keys): string {
		if ($b->taxType !== Booking::INPUT_TAX) {
			return '';
		}
		return $keys['bu_input_' . str_replace('.', '_', ScaledDecimal::toString($b->rateE6))] ?? '';
	}

	private static function bookingText(Booking $b): string {
		return match ($b->kind) {
			'payment' => 'Zahlung ' . $b->number . ' ' . $b->text,
			'offset' => 'Verrechnung ' . $b->number . ' ' . $b->text,
			'expense_payment' => 'Zahlung ' . $b->text . ($b->reference !== null && $b->reference !== '' ? ' ' . $b->reference : ''),
			'private' => 'Privatanteil ' . $b->text,
			'cash' => 'Kasse ' . $b->text,
			'expense' => $b->text . ($b->reference !== null && $b->reference !== '' ? ' ' . $b->reference : ''),
			default => $b->text,
		};
	}

	/** Belegfeld 1 allows letters, digits and $ & % * + - / only. */
	private static function documentField(string $number): string {
		return mb_substr((string)preg_replace('/[^A-Za-z0-9_$&%*+\-\/]/', '', $number), 0, 36);
	}

	private static function label(string $label): string {
		return (string)preg_replace('/[^A-Za-z0-9_.\-\/ ]/', '', $label);
	}

	private static function amount(int $cents): string {
		return intdiv($cents, 100) . ',' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
	}

	private static function text(string $value, int $max): string {
		$value = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
		return '"' . str_replace('"', '""', mb_substr(trim($value), 0, $max)) . '"';
	}
}

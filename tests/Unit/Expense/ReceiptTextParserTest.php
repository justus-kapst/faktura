<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Expense\ReceiptTextParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReceiptTextParserTest extends TestCase {
	private const AT_RATES = ['20', '13', '10', '0'];

	public function testAustrianReceipt(): void {
		$text = <<<TXT
			Elektro Huber GmbH
			Mariahilfer Straße 12, 1060 Wien
			UID: ATU 87654321
			Rechnung Nr.: 2026/0815
			Datum: 03.11.2026
			Kunde: Muster IT e.U., ATU12345678

			USB-C Kabel          2 x 9,90     19,80
			Monitor 27"                     1.249,00
			Nettobetrag                     1.057,33
			USt 20 %                          211,47
			Gesamtbetrag EUR                1.268,80
			TXT;
		$r = (new ReceiptTextParser())->parse($text, self::AT_RATES, 'ATU12345678');
		$this->assertNotNull($r);
		$this->assertSame('Elektro Huber GmbH', $r['supplierName']);
		$this->assertSame('ATU87654321', $r['supplierVatId']);
		$this->assertSame('AT', $r['supplierCountry']);
		$this->assertSame('2026/0815', $r['invoiceNumber']);
		$this->assertSame('2026-11-03', $r['issueDate']);
		$this->assertSame('1268.80', $r['total']);
		$this->assertTrue($r['amountsAreGross']);
		$this->assertSame([['amount' => '1268.80', 'vatRate' => '20', 'category' => 'other', 'description' => '']], $r['lines']);
		$this->assertSame(['guessed'], $r['warnings']);
	}

	public function testGermanTillReceiptWithTwoRates(): void {
		$text = "Bäckerei Krume\nKassenbon 4711\n12.11.26 08:14\nBrötchen 7%   3,20\nKaffee 19%   2,80\nSUMME\n6,00\nMwSt 7% 0,21 19% 0,45\nDE 811 234 567";
		$r = (new ReceiptTextParser())->parse($text, ['19', '7', '0'], null);
		$this->assertNotNull($r);
		$this->assertSame('6.00', $r['total']);
		$this->assertSame('2026-11-12', $r['issueDate']);
		$this->assertSame('DE811234567', $r['supplierVatId']);
		$this->assertContains('several_rates', $r['warnings']);
	}

	public function testOwnVatIdIsSkippedAndNothingFound(): void {
		$parser = new ReceiptTextParser();
		$this->assertNull($parser->parse('', self::AT_RATES, null));
		$this->assertNull($parser->parse("Hello\nworld", self::AT_RATES, null));
		$r = $parser->parse("Muster IT e.U.\nATU12345678\nSumme 10,00", self::AT_RATES, 'ATU 12345678');
		$this->assertNotNull($r);
		$this->assertNull($r['supplierVatId']);
		$this->assertSame('10.00', $r['total']);
		$this->assertSame('0', $r['lines'][0]['vatRate']);
	}

	/**
	 * Text layer of a real JasperReports invoice (Hörbi), recipient
	 * anonymised: labels follow their values, the recipient block comes
	 * first and the supplier only appears in the footer.
	 */
	public function testValueBeforeLabelAndSupplierInFooter(): void {
		$text = "Herr\nMax Muster\nMusterstraße 1-3 2/1\nÖsterreich\n1130 Wien\nRECHNUNG\nLeistungszeitraum/Lieferdatum:\n12/2026\n"
			. "Netto USt % USt Brutto\n714908Kundennummer:\n81654058Rechnungsnummer:\n11.12.2026Rechnungsdatum:\n"
			. "Hörbi 60 - 4366567218883\t4,16 €     20%0,83 € 4,99 €\nGesamtbetrag\t4,99 €0,83 €4,16 €\nZahlungsmethode\n"
			. "XXXX XXXX XXXX 1234 - 4,99 €\nBetrag bereits dankend erhalten!\n"
			. "Hutchison Drei Austria GmbH, Brünner Straße 52, 1210 Wien, Österreich\n"
			. "service@hoerbi.at, +43 (0) 665 67 9999 10, www.hörbi.at,\nHandelsgericht Wien, FN 140132b, DVR 0908177, UID ATU 41029105";
		$r = (new ReceiptTextParser())->parse($text, self::AT_RATES, null, 'pdf_text', ['Max Muster']);
		$this->assertNotNull($r);
		$this->assertSame('Hutchison Drei Austria GmbH', $r['supplierName']);
		$this->assertSame('ATU41029105', $r['supplierVatId']);
		$this->assertSame('81654058', $r['invoiceNumber']);
		$this->assertSame('2026-12-11', $r['issueDate']);
		$this->assertSame('4.99', $r['total']);
		$this->assertSame('20', $r['lines'][0]['vatRate']);
	}

	public function testRecipientBlockAndOwnCompanyAreNeverTheSupplier(): void {
		$text = "Firma\nMuster IT e.U.\nHauptstraße 1\n1010 Wien\nRechnung\nRechnungsnummer:\n2026-77\nDatum 05.12.2026\nSumme 12,00\nATU12345678";
		$r = (new ReceiptTextParser())->parse($text, self::AT_RATES, null, 'text', ['Muster IT e.U.']);
		$this->assertNotNull($r);
		$this->assertNull($r['supplierName']);
		$this->assertSame('2026-77', $r['invoiceNumber']);

		// Letterhead with separators: only the company name
		$r = (new ReceiptTextParser())->parse("Muster IT e.U. · Hauptstraße 1 · 1010 Wien\nRechnung Nr. 5\nSumme 1,00", self::AT_RATES, null);
		$this->assertSame('Muster IT e.U.', $r['supplierName']);
	}

	public function testNumberLabelDoesNotTakeTheNextLinesDate(): void {
		$r = (new ReceiptTextParser())->parse("Shop\nRechnungsnummer:\n11.12.2026Rechnungsdatum:\nSumme 3,00", self::AT_RATES, null);
		$this->assertNotNull($r);
		$this->assertNull($r['invoiceNumber']);
		$this->assertSame('2026-12-11', $r['issueDate']);
	}

	public function testLabelledDateWinsOverEarlierDates(): void {
		$r = (new ReceiptTextParser())->parse("Shop GmbH\nLieferung 01.12.2026\nRechnungsdatum: 03.12.2026\nSumme 3,00", self::AT_RATES, null);
		$this->assertSame('2026-12-03', $r['issueDate']);
		$this->assertSame('Shop GmbH', $r['supplierName']);
	}

	/** @return array<string, array{string, ?string, list<string>}> text, total, warnings besides "guessed" */
	public static function totals(): array {
		return [
			'debit date' => ["Rechnungsbetrag 9,99\nDer Rechnungsbetrag wird am 15.12.2026 abgebucht", '9.99', []],
			'pay until' => ['Zu zahlen bis 31.12.2026: 29,90', '29.90', []],
			'date without a year' => ['Zu zahlen bis 31.12.: 29,90', '29.90', []],
			'service period' => ["Gesamtbetrag für November (01.11.2026 - 30.11.2026)\n9,99", '9.99', []],
			'short service period' => ['Gesamtbetrag 15.11 - 14.12.2026 9,99', '9.99', []],
			'ISO and slashed dates' => ['Summe 2026-12-31 31/12/2026 12.12.26 9,99', '9.99', []],
			'only a date' => ['Der Betrag wird am 15.12.2026 abgebucht', null, ['no_total']],
			'net sum, then gross' => ["Summe 100,00\ninkl. MwSt. 119,00", '119.00', []],
			'contained VAT is no total' => ["Summe 100,00\ninkl. 19 % MwSt 15,97", '100.00', []],
			'total that names its VAT' => ['Gesamtbetrag inkl. 19 % MwSt 119,00 EUR', '119.00', []],
			'VAT sum' => ["Summe MwSt 19,00\nGesamtbetrag 119,00", '119.00', []],
			'subtotal' => ["Summe 100,00\nVersand 5,00\nGesamtbetrag 105,00", '105.00', []],
			'English thousands' => ["Tax 200.00\nTotal €1,234.56", '1234.56', []],
			'Swiss thousands' => ["Total 1'234.50 EUR", '1234.50', []],
			'quantity before the amount' => ['Gesamt 3 149,90', '3149.90', ['ambiguous_total']],
			'balance of older invoices' => ["Gesamtbetrag 29,90\nBisher offener Gesamtbetrag 89,70", '89.70', ['ambiguous_total']],
			'unequal sums' => ["Summe 100,00\nGesamt 130,00", '130.00', ['ambiguous_total']],
			'dollar' => ['Total $20.00', '20.00', ['currency']],
			'pound' => ['Total GBP 20.00', '20.00', ['currency']],
			'euro total beside a foreign price' => ["Preis 21.00 USD\nGesamtbetrag 20,00 €", '20.00', []],
			'credit note' => ["Gutschrift Nr. 12\nGesamtbetrag 29,90", '-29.90', ['credit_note']],
			'negative total' => ['Gesamtbetrag -29,90', '-29.90', ['credit_note']],
			'cancellation' => ["Stornorechnung\nGesamtbetrag 29,90", '-29.90', ['credit_note']],
			'numbered credit note' => ["Gutschrift 4712\nGesamtbetrag 29,90", '-29.90', ['credit_note']],
			'sum of the discounts' => ["Summe Rabatte -3,20\nGesamtbetrag 24,90", '24.90', []],
			'discount on the line of the total' => ['Gesamtbetrag 100,00 abzgl. Skonto -3,00', '100.00', []],
			'negative total with a smaller sum' => ["Summe Versand 5,00\nGesamtbetrag -29,90", '-29.90', ['credit_note']],
			'cancelled item' => ["Storno 2 x Semmel 1,20\nGesamtbetrag 24,90", '24.90', []],
			'cancelled item, amount in another column' => ["Storno 12 x Semmel\nGesamtbetrag 24,90", '24.90', []],
			'credited amount' => ["Gutschrift 5,00\nGesamtbetrag 24,90", '24.90', []],
			'credited part of an invoice' => ["Gutschrift aus dem Vormonat -5,00\nGesamtbetrag 24,90", '24.90', []],
		];
	}

	/** @param list<string> $warnings */
	#[DataProvider('totals')]
	public function testTotal(string $text, ?string $total, array $warnings): void {
		$r = (new ReceiptTextParser())->parse("Rechnung Nr. 4711\nDatum: 01.12.2026\n" . $text, ['19', '7', '0'], null);
		$this->assertNotNull($r);
		$this->assertSame($total, $r['total']);
		$this->assertSame($total === null ? [] : [$total], array_column($r['lines'], 'amount'));
		$this->assertSame(['guessed', ...$warnings], $r['warnings']);
	}
}

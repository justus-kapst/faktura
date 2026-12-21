<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\Expense\ReceiptTextParser;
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
}

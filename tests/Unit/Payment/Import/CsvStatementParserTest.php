<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use InvalidArgumentException;
use OCA\Faktura\Payment\Import\CsvColumnMapping;
use OCA\Faktura\Payment\Import\CsvStatementParser;
use OCA\Faktura\Payment\Import\CsvValueParser;
use OCA\Faktura\Payment\Import\ImportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvStatementParserTest extends TestCase {
	public static function amountProvider(): array {
		return [
			'german' => ['1.234,56', ',', '.', 123456],
			'german negative' => ['-1.234,56', ',', '.', -123456],
			'trailing minus' => ['1.234,56-', ',', '.', -123456],
			'plus sign' => ['+12,00', ',', '.', 1200],
			'currency prefix' => ['EUR 12,30', ',', '.', 1230],
			'euro sign' => ['12,30 €', ',', '.', 1230],
			'english' => ['1,234.56', '.', ',', 123456],
			'parentheses' => ['(5.00)', '.', ',', -500],
			'no decimals' => ['7', ',', '.', 700],
			'nbsp thousands' => ["1\u{00A0}000,00", ',', '.', 100000],
		];
	}

	#[DataProvider('amountProvider')]
	public function testParsesAmounts(string $raw, string $dec, string $thousands, int $expected): void {
		self::assertSame($expected, CsvValueParser::amount($raw, 'EUR', $dec, $thousands)->getMinor());
	}

	/** The mapping has the wrong separators: refused instead of 100 times too much. */
	#[DataProvider('otherSeparatorsProvider')]
	public function testRejectsAmountsOfAnotherFormat(string $raw, string $dec, string $thousands): void {
		$this->expectException(InvalidArgumentException::class);
		CsvValueParser::amount($raw, 'EUR', $dec, $thousands);
	}

	/** @return array<string, array{string, string, string}> */
	public static function otherSeparatorsProvider(): array {
		return [
			'decimal point' => ['1234.56', ',', '.'],
			'decimal comma' => ['12,50', '.', ','],
			'english thousands' => ['1,234.56', ',', '.'],
			'group too short' => ['1.23,45', ',', '.'],
		];
	}

	public function testRejectsTwoDigitYearInAFourDigitFormat(): void {
		$this->expectException(InvalidArgumentException::class);
		CsvValueParser::date('01.02.26', 'd.m.Y');
	}

	public function testRejectsGarbageAmount(): void {
		$this->expectException(InvalidArgumentException::class);
		CsvValueParser::amount('12,3,4', 'EUR', ',', '.');
	}

	public function testRejectsImpossibleDate(): void {
		$this->expectException(InvalidArgumentException::class);
		CsvValueParser::date('31.02.2026', 'd.m.Y');
	}

	public function testParsesWithHeaderNamesAndJoinedRemittance(): void {
		$csv = "Kontoauszug AT61 1904 3002 3457 3201\n"
			. "Buchungsdatum;Valuta;Betrag;Währung;Auftraggeber;IBAN;Text 1;Text 2\n"
			. "09.12.2026;10.12.2026;1.200,00;EUR;Müller GmbH;AT02 2050 3021 0102 3600;Rechnung;RE-2026-0012\n"
			. "\n"
			. "09.12.2026;09.12.2026;-51,60;EUR;Telekom;;Abbuchung;\n";
		$mapping = new CsvColumnMapping(
			columns: [
				'bookingDate' => 'Buchungsdatum',
				'valueDate' => 'valuta',
				'amount' => 'Betrag',
				'currency' => 'Währung',
				'counterpartyName' => 'Auftraggeber',
				'counterpartyIban' => 'IBAN',
				'remittance' => ['Text 1', 'Text 2'],
			],
			skipLines: 1,
		);

		$statement = (new CsvStatementParser())->parse($csv, $mapping);

		self::assertSame([], $statement->warnings);
		self::assertCount(2, $statement->transactions);
		$tx = $statement->transactions[0];
		self::assertSame('2026-12-09', $tx->bookingDate);
		self::assertSame('2026-12-10', $tx->valueDate);
		self::assertSame(120000, $tx->amount->getMinor());
		self::assertSame('AT022050302101023600', $tx->counterpartyIban);
		self::assertSame('Rechnung RE-2026-0012', $tx->remittanceInfo);
		self::assertSame(-5160, $statement->transactions[1]->amount->getMinor());
		self::assertSame('Abbuchung', $statement->transactions[1]->remittanceInfo);
	}

	public function testCreditAndDebitColumnsByIndexWithoutHeader(): void {
		$csv = "2026-12-01,100.00,,Kunde A\n2026-12-02,,25.00,Lieferant\n";
		$mapping = new CsvColumnMapping(
			columns: ['bookingDate' => 0, 'credit' => 1, 'debit' => 2, 'counterpartyName' => 3],
			delimiter: ',',
			hasHeader: false,
			dateFormat: 'Y-m-d',
			decimalSeparator: '.',
			thousandsSeparator: ',',
		);
		$statement = (new CsvStatementParser())->parse($csv, $mapping);
		self::assertSame(10000, $statement->transactions[0]->amount->getMinor());
		self::assertSame(-2500, $statement->transactions[1]->amount->getMinor());
	}

	public function testConvertsWindows1252(): void {
		$csv = mb_convert_encoding("Datum;Betrag;Name\n01.12.2026;5,00;Jürgen Öztürk\n", 'Windows-1252', 'UTF-8');
		$mapping = new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag', 'counterpartyName' => 'Name'], encoding: 'Windows-1252');
		$statement = (new CsvStatementParser())->parse($csv, $mapping);
		self::assertSame('Jürgen Öztürk', $statement->transactions[0]->counterpartyName);
	}

	public function testFallsBackToWindows1252WithWarning(): void {
		$csv = mb_convert_encoding("Datum;Betrag;Name\n01.12.2026;5,00;Jürgen\n", 'Windows-1252', 'UTF-8');
		$mapping = new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag', 'counterpartyName' => 'Name']);
		$statement = (new CsvStatementParser())->parse($csv, $mapping);
		self::assertSame('Jürgen', $statement->transactions[0]->counterpartyName);
		self::assertCount(1, $statement->warnings);
	}

	public function testStripsBom(): void {
		$csv = "\xEF\xBB\xBFDatum;Betrag\n01.12.2026;5,00\n";
		$statement = (new CsvStatementParser())->parse($csv, new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag']));
		self::assertCount(1, $statement->transactions);
	}

	public function testSkipsBadRowsWithWarning(): void {
		$csv = "Datum;Betrag\n01.12.2026;5,00\nSumme;5,00\n";
		$statement = (new CsvStatementParser())->parse($csv, new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag']));
		self::assertCount(1, $statement->transactions);
		self::assertStringStartsWith('Line 3 skipped', (string)$statement->warnings[0]);
	}

	public function testFailsWhenNoRowIsReadable(): void {
		$this->expectException(ImportException::class);
		$csv = "Datum;Betrag\n2026-12-01;5,00\n";
		(new CsvStatementParser())->parse($csv, new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Betrag']));
	}

	public function testFailsOnUnknownColumn(): void {
		$this->expectException(ImportException::class);
		$this->expectExceptionMessage('"Wert"');
		(new CsvStatementParser())->parse("Datum;Betrag\n", new CsvColumnMapping(['bookingDate' => 'Datum', 'amount' => 'Wert']));
	}

	public function testMappingRoundTripsThroughArray(): void {
		$mapping = new CsvColumnMapping(['bookingDate' => 'A', 'credit' => 'B', 'debit' => 'C', 'remittance' => ['D', 'E']], skipLines: 2, encoding: 'ISO-8859-15');
		self::assertEquals($mapping, CsvColumnMapping::fromArray(json_decode(json_encode($mapping->toArray()), true)));
	}

	public function testMappingRequiresAmount(): void {
		$this->expectException(InvalidArgumentException::class);
		new CsvColumnMapping(['bookingDate' => 'A', 'credit' => 'B']);
	}

	public function testMappingRejectsUnknownField(): void {
		$this->expectException(InvalidArgumentException::class);
		new CsvColumnMapping(['bookingDate' => 'A', 'amount' => 'B', 'foo' => 'C']);
	}
}

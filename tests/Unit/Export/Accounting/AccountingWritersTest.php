<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Export\Accounting;

use DateTimeImmutable;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\Accounting\AccountingSettings;
use OCA\Faktura\Export\Accounting\Booking;
use OCA\Faktura\Export\Accounting\DatevWriter;
use OCA\Faktura\Export\Accounting\RzlWriter;
use PHPUnit\Framework\TestCase;

final class AccountingWritersTest extends TestCase {
	private static function revenue(string $kind, string $number, int $net, int $tax, int $rate, string $case = 'standard', string $revenue = '4000', ?string $vatId = null, bool $creditNote = false): Booking {
		return new Booking($kind, '2026-03-05', $number, '20000', $revenue, $kind === 'invoice', $net + $tax, $net, $tax,
			$rate * 1000000, $tax > 0 ? Booking::OUTPUT_TAX : Booking::NO_TAX, $case, 'Kunde Müller GmbH', $vatId, null, '2026-03-19', creditNote: $creditNote);
	}

	/** @return array<string, mixed> */
	private static function datevSettings(): array {
		return ['consultantNumber' => 1234567, 'clientNumber' => 42] + AccountingSettings::defaults('DE');
	}

	public function testDatevHeaderColumnsAndRows(): void {
		$bookings = [
			new Booking('invoice', '2026-03-05', 'RE-2026/0001', '10000', '8400', true, 11900, 10000, 1900, 19000000,
				Booking::OUTPUT_TAX, 'standard', 'Kunde "Groß"', null, null, '2026-03-19'),
			new Booking('invoice', '2026-03-06', 'RE-2026/0002', '10000', '8125', true, 50000, 50000, 0, 0,
				Booking::NO_TAX, 'ic_supply', 'EU-Kunde', 'ATU12345678'),
			new Booking('expense', '2026-03-07', 'E-17', '4930', '1200', true, 10700, 10000, 700, 7000000,
				Booking::INPUT_TAX, 'standard', 'Bürobedarf', null, 'R 4711'),
			new Booking('payment', '2026-03-20', 'RE-2026/0001', '1200', '10000', true, 11900, 0, 0, 0,
				Booking::NO_TAX, 'standard', 'Kunde'),
		];
		$out = (new DatevWriter())->write($bookings, self::datevSettings(), '2026-03-01', '2026-03-31', 'Faktura 2026-03',
			new DateTimeImmutable('2026-04-02 10:11:12.345'));
		$lines = explode("\r\n", $out);
		$this->assertSame('', array_pop($lines));
		$header = explode(';', $lines[0]);
		$this->assertCount(31, $header);
		$this->assertSame(['"EXTF"', '700', '21', '"Buchungsstapel"', '13', '20260402101112345'], array_slice($header, 0, 6));
		$this->assertSame(['1234567', '42', '20260101', '4', '20260301', '20260331', '"Faktura 2026-03"'], array_slice($header, 10, 7));
		$this->assertSame('"03"', $header[26]);
		$this->assertCount(125, explode(';', $lines[1]));
		$this->assertCount(6, $lines);

		$row = str_getcsv(mb_convert_encoding($lines[2], 'UTF-8', 'Windows-1252'), ';', '"', '');
		$this->assertCount(125, $row);
		$this->assertSame(['119,00', 'S', 'EUR'], array_slice($row, 0, 3));
		$this->assertSame(['10000', '8400', '', '0503', 'RE-2026/0001'], array_slice($row, 6, 5));
		$this->assertSame('Kunde "Groß"', $row[13]);

		$row = str_getcsv($lines[3], ';', '"', '');
		$this->assertSame('ATU12345678', $row[39]);
		$row = str_getcsv(mb_convert_encoding($lines[4], 'UTF-8', 'Windows-1252'), ';', '"', '');
		$this->assertSame('8', $row[8]);
		$this->assertSame('Bürobedarf R 4711', $row[13]);
		$row = str_getcsv($lines[5], ';', '"', '');
		$this->assertSame(['1200', '10000'], array_slice($row, 6, 2));
		$this->assertStringStartsWith('Zahlung RE-2026/0001', $row[13]);
		// Windows-1252: ü is one byte
		$this->assertStringContainsString("B\xFCrobedarf", $out);
	}

	public function testDatevNeedsNumbersAndOneFiscalYear(): void {
		$writer = new DatevWriter();
		try {
			$writer->write([], AccountingSettings::defaults('DE'), '2026-01-01', '2026-12-31', 'x', new DateTimeImmutable());
			$this->fail('expected validation error');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('consultantNumber', $e->errors);
		}
		$settings = ['fiscalYearStartMonth' => 7] + self::datevSettings();
		$this->expectException(ValidationException::class);
		$writer->write([], $settings, '2026-01-01', '2026-12-31', 'x', new DateTimeImmutable());
	}

	public function testFiscalYearStart(): void {
		$this->assertSame('2025-07-01', DatevWriter::fiscalYearStart('2026-03-15', 7)->format('Y-m-d'));
		$this->assertSame('2026-07-01', DatevWriter::fiscalYearStart('2026-07-01', 7)->format('Y-m-d'));
		$this->assertSame('2026-01-01', DatevWriter::fiscalYearStart('2026-12-31', 1)->format('Y-m-d'));
	}

	public function testRzlSimpleInvoiceAndSplit(): void {
		$out = (new RzlWriter())->write([
			self::revenue('invoice', 'RE-2026-0007', 10000, 2000, 20),
			self::revenue('invoice', 'RE-2026-0008', 10000, 2000, 20),
			self::revenue('invoice', 'RE-2026-0008', 5000, 500, 10, 'standard', '4010'),
		]);
		$lines = array_map(fn ($l) => explode(';', $l), explode("\r\n", rtrim($out, "\r\n")));
		$this->assertCount(5, $lines);
		foreach ($lines as $l) {
			$this->assertCount(41, $l);
		}
		// Simple: debtor Soll gross, revenue Haben net + tax, Buchungsart 1
		$this->assertSame(['20000', '4000', '20260007', '05032026', '19032026', 'EUR', '120,00', '0,00', '0,00'], array_slice($lines[0], 0, 9));
		$this->assertSame(['20', '2', '0', '1'], array_slice($lines[0], 16, 4));
		$this->assertSame(['4000', '20000'], array_slice($lines[1], 0, 2));
		$this->assertSame(['0,00', '100,00', '20,00'], array_slice($lines[1], 6, 3));
		$this->assertSame('AR', $lines[1][13]);
		// Split: debtor with contra 0 and type 4, mixed keys 0/0/0, then type 3 lines
		$this->assertSame(['20000', '0'], array_slice($lines[2], 0, 2));
		$this->assertSame(['175,00', '0,00'], array_slice($lines[2], 6, 2));
		$this->assertSame(['0', '0', '0', '4'], array_slice($lines[2], 16, 4));
		$this->assertSame(['20', '2', '0', '3'], array_slice($lines[3], 16, 4));
		$this->assertSame(['10', '2', '0', '3'], array_slice($lines[4], 16, 4));
		$this->assertSame(['0,00', '50,00', '5,00'], array_slice($lines[4], 6, 3));
	}

	public function testRzlCreditNoteSpecialCasesExpenseAndPayment(): void {
		$expense = new Booking('expense', '2026-03-07', 'E-3', '7600', '2800', true, 1200, 1000, 200, 20000000,
			Booking::INPUT_TAX, 'standard', 'Büromaterial; Papier', null, 'R1');
		$reversal = new Booking('expense', '2026-03-08', 'E-3', '7600', '2800', false, 1200, 1000, 200, 20000000,
			Booking::INPUT_TAX, 'standard', 'Storno', null, null, null, true);
		$payment = new Booking('payment', '2026-03-20', 'RE-2026-0007', '2800', '20000', true, 12000, 0, 0, 0,
			Booking::NO_TAX, 'standard', 'Kunde');
		$out = (new RzlWriter())->write([
			self::revenue('credit_note', 'GS-2026-0001', 1000, 200, 20),
			self::revenue('invoice', 'RE-2026-0009', 40000, 0, 0, 'ic_supply', '4100', 'DE123456789'),
			self::revenue('invoice', 'RE-2026-0010', 3000, 0, 0, 'small_business', '4020'),
			$expense, $reversal, $payment,
		]);
		$this->assertStringContainsString("B\xFCromaterial Papier", $out);
		$lines = array_map(fn ($l) => explode(';', $l), explode("\r\n", rtrim($out, "\r\n")));
		$this->assertCount(12, $lines);
		// Credit note: debtor Haben, revenue Soll with negative tax
		$this->assertSame(['0,00', '12,00'], array_slice($lines[0], 6, 2));
		$this->assertSame(['10,00', '0,00', '-2,00'], array_slice($lines[1], 6, 3));
		// Intra-community supply with VAT ID, small business special code
		$this->assertSame(['02', '2', '0'], array_slice($lines[2], 16, 3));
		$this->assertSame('DE123456789', $lines[2][25]);
		$this->assertSame(['01', '2', '22'], array_slice($lines[4], 16, 3));
		// Expense: expense Soll net + tax, bank Haben gross; reversal negative
		$this->assertSame(['7600', '2800'], array_slice($lines[6], 0, 2));
		$this->assertSame(['10,00', '0,00', '2,00', '', '0,00', '0,00', '0', 'ER'], array_slice($lines[6], 6, 8));
		$this->assertSame(['20', '1', '0'], array_slice($lines[6], 16, 3));
		$this->assertSame(['0,00', '12,00'], array_slice($lines[7], 6, 2));
		$this->assertSame(['-10,00', '0,00', '-2,00'], array_slice($lines[8], 6, 3));
		$this->assertSame(['0,00', '-12,00'], array_slice($lines[9], 6, 2));
		// Payment clears the open item via special code 99
		$this->assertSame(['2800', '20000', '0'], array_slice($lines[10], 0, 3));
		$this->assertSame(['20000', '2800', '20260007'], array_slice($lines[11], 0, 3));
		$this->assertSame(['0,00', '120,00'], array_slice($lines[11], 6, 2));
		$this->assertSame(['', '', '99', '1'], array_slice($lines[11], 16, 4));
		$this->assertSame('BA', $lines[11][13]);
	}

	/** 1,190 at 19 % less a discount of 107 at 7 %: the customer owes 1,083 */
	public function testRzlNegativeLineReducesTheReceivable(): void {
		$booking = static fn (string $kind, bool $debit, int $net, int $tax, int $rate): Booking => new Booking($kind, '2026-03-05', 'RE-1', '20000', '4000', $debit,
			$net + $tax, $net, $tax, $rate, Booking::OUTPUT_TAX, 'standard', 'Kunde');
		foreach (['invoice' => true, 'credit_note' => false] as $kind => $debit) {
			$out = (new RzlWriter())->write([$booking($kind, $debit, 100000, 19000, 19000000), $booking($kind, !$debit, 10000, 700, 7000000)]);
			$rows = array_map(static fn (string $l): array => explode(';', $l), explode("\r\n", trim($out)));
			$this->assertSame($debit ? ['1083,00', '0,00'] : ['0,00', '1083,00'], array_slice($rows[0], 6, 2));
			$this->assertSame($debit ? ['0,00', '1000,00', '190,00'] : ['1000,00', '0,00', '-190,00'], array_slice($rows[1], 6, 3));
			$this->assertSame($debit ? ['0,00', '-100,00', '-7,00'] : ['-100,00', '0,00', '7,00'], array_slice($rows[2], 6, 3));
		}
	}

	/** Manual, example 12: special code 99 on the discount, unless the invoice has one of its own */
	public function testRzlDiscountClearsTheOpenItem(): void {
		$rows = static fn (Booking ...$b): array => array_map(static fn (string $l): array => explode(';', $l), explode("\r\n", trim((new RzlWriter())->write($b))));
		$simple = $rows(self::revenue('discount', 'RE-2026-0003', 4000, 800, 20));
		$this->assertSame([['20', '2', '99'], ['20', '2', '99']], array_map(static fn (array $l): array => array_slice($l, 16, 3), $simple));
		$this->assertSame(['20260003', '20260003'], array_column($simple, 2));
		$this->assertSame(['40,00', '0,00', '-8,00'], array_slice($simple[1], 6, 3));

		$split = $rows(self::revenue('discount', 'RE-2026-0004', 1000, 200, 20), self::revenue('discount', 'RE-2026-0004', 500, 50, 10, 'standard', '4010'));
		$this->assertSame([['0', '0', '99', '4'], ['20', '2', '99', '3'], ['10', '2', '99', '3']], array_map(static fn (array $l): array => array_slice($l, 16, 4), $split));

		$this->assertSame(['01', '2', '14'], array_slice($rows(self::revenue('discount', 'RE-2026-0005', 1000, 0, 0, 'rc_domestic'))[0], 16, 3));
		$this->assertSame(['', '', '99'], array_slice($rows(self::revenue('discount', 'RE-2026-0006', 1000, 0, 0, 'not_taxable'))[0], 16, 3));
	}

	/** RE-2026-0001 and RK-2026-0001 have the same digits */
	public function testRzlCreditNoteHasAnOpenItemOfItsOwn(): void {
		$payment = static fn (string $number, bool $creditNote): Booking => new Booking('payment', '2026-03-20', $number, '2800', '20000', !$creditNote, 1200, 1200, 0, 0,
			Booking::NO_TAX, 'standard', 'Kunde', creditNote: $creditNote);
		$out = (new RzlWriter())->write([
			self::revenue('invoice', 'RE-2026-0001', 1000, 200, 20), self::revenue('credit_note', 'RK-2026-0001', 1000, 200, 20),
			$payment('RE-2026-0001', false), $payment('RK-2026-0001', true), self::revenue('discount', 'RK-2026-0001', 20, 4, 20, creditNote: true),
		]);
		$op = array_column(array_map(static fn (string $l): array => explode(';', $l), explode("\r\n", trim($out))), 2);
		$this->assertSame(['20260001', '20260001', '9000000020260001', '9000000020260001', '0', '20260001', '0', '9000000020260001', '9000000020260001', '9000000020260001'], $op);
	}

	public function testSettingsValidationAndStoredValues(): void {
		$settings = AccountingSettings::validate('AT', ['chart' => 'EKR', 'accounts' => ['bank' => ' 2810 ']]);
		$this->assertSame('2810', $settings['accounts']['bank']);
		$this->assertSame('20000', $settings['accounts']['debtors']);
		$this->assertNull($settings['consultantNumber']);
		try {
			AccountingSettings::validate('DE', ['chart' => 'EKR', 'consultantNumber' => 99, 'accountLength' => 9, 'accounts' => ['bank' => '12a']]);
			$this->fail('expected validation error');
		} catch (ValidationException $e) {
			$this->assertSame(['chart', 'consultantNumber', 'accountLength', 'accounts.bank'], array_keys($e->errors));
		}
		$company = new Company();
		$company->setCountryCode('DE');
		$this->assertSame('SKR03', AccountingSettings::of($company)['chart']);
		$company->setAccountingSettings(json_encode(['chart' => 'SKR04', 'clientNumber' => 7, 'accounts' => ['bank' => '1810', 'bogus' => '1', 'cash' => 'x']]));
		$stored = AccountingSettings::of($company);
		$this->assertSame('SKR04', $stored['chart']);
		$this->assertSame(7, $stored['clientNumber']);
		$this->assertSame('1810', $stored['accounts']['bank']);
		$this->assertArrayNotHasKey('bogus', $stored['accounts']);
		$this->assertSame(AccountingSettings::chartAccounts('SKR04')['cash'], $stored['accounts']['cash']);
		$this->assertSame('expense_other', AccountingSettings::expenseKey('nonsense'));
	}
}

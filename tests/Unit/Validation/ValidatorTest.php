<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Validation;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase {
	public function testStringTrimsAndRequires(): void {
		$v = new Validator(['name' => '  Muster  ', 'empty' => '   ']);
		$this->assertSame('Muster', $v->string('name', true));
		$this->assertNull($v->string('empty'));
		$this->assertNull($v->string('missing', true));
		$this->assertSame(['missing' => 'Required'], $v->errors());
	}

	public function testRejectsArraysAndTooLong(): void {
		$v = new Validator(['a' => ['x'], 'b' => str_repeat('x', 11)]);
		$v->string('a');
		$v->string('b', false, 10);
		$this->assertSame(['a', 'b'], array_keys($v->errors()));
	}

	public static function vatIds(): iterable {
		yield ['ATU12345678', 'ATU12345678'];
		yield ['atu 1234 5678', 'ATU12345678'];
		yield ['DE 123 456 789', 'DE123456789'];
		yield ['CHE-123.456.789 MWST', 'CHE123456789MWST'];
		yield ['FR12345678901', 'FR12345678901'];
		// Pasted from a PDF or website: no-break, narrow and zero-width spaces, direction marks, other hyphens
		yield ["DE\u{a0}123\u{202f}456\u{a0}789", 'DE123456789'];
		yield ["\u{200b}DE123456789\u{200e}", 'DE123456789'];
		yield ["ATU\u{a0}1234\u{2011}5678", 'ATU12345678'];
		yield ['ATU1234567', null];
		yield ['DE12345678', null];
		yield ['12345678', null];
		yield ["DE123456789\xff", null];
	}

	#[DataProvider('vatIds')]
	public function testVatId(string $input, ?string $expected): void {
		$v = new Validator(['vat' => $input]);
		$this->assertSame($expected, $v->vatId('vat'));
		$this->assertSame($expected === null, $v->errors() !== []);
	}

	public static function vatIdErrors(): iterable {
		yield ['DE12345678', 'A German VAT ID has 9 digits after DE, e.g. DE123456788'];
		yield ['DE1234567890', 'A German VAT ID has 9 digits after DE, e.g. DE123456788'];
		yield ['ATU1234567', 'An Austrian VAT ID has 8 digits after ATU, e.g. ATU12345675'];
		yield ['AT12345678', 'An Austrian VAT ID has 8 digits after ATU, e.g. ATU12345675'];
		yield ['123456789', 'The VAT ID starts with the country code, e.g. DE123456788 or ATU12345675'];
		yield ['12/345/67890', 'The VAT ID starts with the country code, e.g. DE123456788 or ATU12345675'];
		yield ['CHE1', 'Invalid VAT ID'];
	}

	#[DataProvider('vatIdErrors')]
	public function testVatIdErrorNamesTheExpectedFormat(string $input, string $message): void {
		$v = new Validator(['vat' => $input]);
		$this->assertNull($v->vatId('vat'));
		$this->assertSame(['vat' => $message], $v->errors());
	}

	public static function ibans(): iterable {
		yield ['AT61 1904 3002 3457 3201', 'AT611904300234573201'];
		yield ['DE89 3704 0044 0532 0130 00', 'DE89370400440532013000'];
		yield ['CH93 0076 2011 6238 5295 7', 'CH9300762011623852957'];
		yield ['AT62 1904 3002 3457 3201', null];
		yield ['DE89 3704 0044 0532 0130 01', null];
		yield ['XX', null];
	}

	#[DataProvider('ibans')]
	public function testIban(string $input, ?string $expected): void {
		$v = new Validator(['iban' => $input]);
		$this->assertSame($expected, $v->iban('iban'));
	}

	public function testBicAndEmailAndCountry(): void {
		$v = new Validator(['bic' => 'bkauatww', 'bic2' => 'BKAU', 'mail' => 'a@b.example', 'mail2' => 'nope', 'c' => 'at', 'c2' => 'AUT']);
		$this->assertSame('BKAUATWW', $v->bic('bic'));
		$this->assertNull($v->bic('bic2'));
		$this->assertSame('a@b.example', $v->email('mail'));
		$this->assertNull($v->email('mail2'));
		$this->assertSame('AT', $v->country('c'));
		$this->assertNull($v->country('c2'));
		$this->assertSame(['bic2', 'mail2', 'c2'], array_keys($v->errors()));
	}

	public function testDate(): void {
		$v = new Validator([
			'old' => '1900-01-01', 'far' => '2100-12-31', 'empty' => ' ', 'open' => '9999-12-31',
			'typo' => '0026-12-24', 'late' => '2101-01-01', 'openTypo' => '0026-12-31', 'none' => '2026-02-30', 'text' => '24.12.2026',
		]);
		self::assertSame(['1900-01-01', '2100-12-31', null, '9999-12-31'], [$v->date('old'), $v->date('far'), $v->date('empty'), $v->date('open', openEnd: true)]);
		self::assertSame([], $v->errors());
		self::assertSame([null, null, null, null, null, null], [
			$v->date('typo'), $v->date('late'), $v->date('openTypo', openEnd: true), $v->date('none'), $v->date('text'), $v->date('empty', true),
		]);
		$year = 'The year must be between 1900 and 2100';
		self::assertSame(['typo' => $year, 'late' => $year, 'openTypo' => $year, 'none' => 'Invalid date', 'text' => 'Invalid date', 'empty' => 'Required'], $v->errors());
	}

	public function testDecimalE6(): void {
		$v = new Validator(['p' => '12,50', 'q' => '0.000001', 'neg' => '-1', 'float' => 1.5, 'bad' => '1.2.3', 'many' => '1.1234567']);
		$this->assertSame(12_500_000, $v->decimalE6('p'));
		$this->assertSame(1, $v->decimalE6('q'));
		$this->assertNull($v->decimalE6('neg'));
		$this->assertNull($v->decimalE6('float'));
		$this->assertNull($v->decimalE6('bad'));
		$this->assertNull($v->decimalE6('many'));
		$this->assertSame(['neg', 'float', 'bad', 'many'], array_keys($v->errors()));
		$this->assertSame(-1_000_000, (new Validator(['n' => '-1']))->decimalE6('n', allowNegative: true));
	}

	public function testIntBoolOneOf(): void {
		$v = new Validator(['days' => '14', 'big' => '999', 'flag' => 'true', 'kind' => 'public', 'kind2' => 'alien']);
		$this->assertSame(14, $v->int('days', 0, 365));
		$this->assertNull($v->int('big', 0, 365));
		$this->assertTrue($v->bool('flag'));
		$this->assertFalse($v->bool('missing'));
		$this->assertSame('public', $v->oneOf('kind', ['business', 'consumer', 'public']));
		$this->assertNull($v->oneOf('kind2', ['business']));
		$this->assertSame('business', $v->oneOf('missing', ['business'], 'business'));
	}

	public function testThrowIfInvalid(): void {
		$v = new Validator([]);
		$v->string('name', true);
		try {
			$v->throwIfInvalid();
			$this->fail('expected exception');
		} catch (ValidationException $e) {
			$this->assertSame(['name' => 'Required'], $e->errors);
		}
	}
}

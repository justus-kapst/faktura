<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\De\DeCountryModule;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceLine;
use OCA\Faktura\Money\Money;

/** Sample documents shared by the XML and PDF tests. */
final class InvoiceFixtures {
	public static function countries(): CountryRegistry {
		return new CountryRegistry([new AtCountryModule(), new DeCountryModule()]);
	}

	public static function seller(array $overrides = []): array {
		return array_merge([
			'name' => 'Muster IT e.U.',
			'street' => 'Hauptstraße 1',
			'postal_code' => '1010',
			'city' => 'Wien',
			'country_code' => 'AT',
			'vat_id' => 'ATU12345678',
			'tax_number' => null,
			'email' => 'office@muster.example',
			'phone' => '+43 1 234567',
			'iban' => 'AT61 1904 3002 3457 3201',
			'bic' => 'BKAUATWW',
		], $overrides);
	}

	public static function buyer(array $overrides = []): array {
		return array_merge([
			'name' => 'Kunde GmbH',
			'customer_number' => 'K-1001',
			'street' => 'Ring 5',
			'postal_code' => '80331',
			'city' => 'München',
			'country_code' => 'DE',
			'vat_id' => 'DE123456789',
			'email' => 'buchhaltung@kunde.example',
		], $overrides);
	}

	/** Two lines at 20 %, one with 10 % discount: 1200.00 + 450.00 net. */
	public static function invoice(string $type = 'invoice', array $overrides = []): InvoiceData {
		$lines = [
			new InvoiceLine(1, 'Beratung', 'Projektworkshop', '8', 'HUR', '150', '0', 'S', '20', Money::of('1200.00')),
			new InvoiceLine(2, 'Lizenz', null, '5', 'C62', '100', '10', 'S', '20', Money::of('450.00')),
		];
		$args = array_merge([
			'type' => $type,
			'number' => $type === 'credit_note' ? 'RK-2026-0001' : 'RE-2026-0001',
			'issueDate' => new DateTimeImmutable('2026-12-09'),
			'currency' => 'EUR',
			'language' => 'de',
			'seller' => self::seller(),
			'buyer' => self::buyer(),
			'lines' => $lines,
			'taxes' => [['category' => 'S', 'rate' => '20', 'base' => Money::of('1650.00'), 'tax' => Money::of('330.00')]],
			'netTotal' => Money::of('1650.00'),
			'taxTotal' => Money::of('330.00'),
			'grossTotal' => Money::of('1980.00'),
			'serviceDateFrom' => new DateTimeImmutable('2026-11-01'),
			'serviceDateTo' => new DateTimeImmutable('2026-11-30'),
			'dueDate' => $type === 'invoice' ? new DateTimeImmutable('2026-12-23') : null,
			'introText' => 'Vielen Dank für Ihren Auftrag.',
			'referencedNumber' => $type === 'credit_note' ? 'RE-2026-0001' : null,
			'referencedIssueDate' => $type === 'credit_note' ? new DateTimeImmutable('2026-12-01') : null,
		], $overrides);
		return new InvoiceData(...$args);
	}

	/** Like invoice(), with a discount of 50.00 entered as a negative price. */
	public static function withDiscountLine(string $type = 'invoice', array $overrides = []): InvoiceData {
		return self::invoice($type, $overrides + [
			'lines' => [
				new InvoiceLine(1, 'Beratung', null, '8', 'HUR', '150', '0', 'S', '20', Money::of('1200.00')),
				new InvoiceLine(2, 'Rabatt', null, '2', 'C62', '-25', '0', 'S', '20', Money::of('-50.00')),
			],
			'taxes' => [['category' => 'S', 'rate' => '20', 'base' => Money::of('1150.00'), 'tax' => Money::of('230.00')]],
			'netTotal' => Money::of('1150.00'),
			'taxTotal' => Money::of('230.00'),
			'grossTotal' => Money::of('1380.00'),
		]);
	}

	/** Quantities and prices with more than two decimals, also after a discount */
	public static function manyDecimals(array $overrides = []): InvoiceData {
		return self::invoice('invoice', $overrides + [
			'lines' => [
				new InvoiceLine(1, 'Beratung', null, '0.125', 'HUR', '95', '0', 'S', '20', Money::of('11.88')),
				new InvoiceLine(2, 'Schrauben', null, '10000', 'C62', '0.004', '0', 'S', '20', Money::of('40.00')),
				new InvoiceLine(3, 'Kabel', null, '12.345', 'MTR', '1.2345', '0', 'S', '20', Money::of('15.24')),
				new InvoiceLine(4, 'Etiketten', null, '1000', 'C62', '0.055', '2.5', 'S', '20', Money::of('53.63')),
				new InvoiceLine(5, 'Dichtung', null, '3', 'C62', '1.123456', '0', 'S', '20', Money::of('3.37')),
				new InvoiceLine(6, 'Unterlegscheiben', null, '100000', 'C62', '0.0125', '2.5', 'S', '20', Money::of('1218.75')),
			],
			'taxes' => [['category' => 'S', 'rate' => '20', 'base' => Money::of('1342.87'), 'tax' => Money::of('268.57'), 'exemption' => null]],
			'netTotal' => Money::of('1342.87'),
			'taxTotal' => Money::of('268.57'),
			'grossTotal' => Money::of('1611.44'),
		]);
	}

	public static function smallBusiness(): InvoiceData {
		$note = 'Umsatzsteuerfrei aufgrund der Kleinunternehmerregelung gemäß § 6 Abs. 1 Z 27 UStG.';
		return new InvoiceData(
			type: 'invoice',
			number: 'RE-2026-0002',
			issueDate: new DateTimeImmutable('2026-12-09'),
			currency: 'EUR',
			language: 'de',
			seller: self::seller(['vat_id' => null, 'tax_number' => '12 345/6789']),
			buyer: self::buyer(['vat_id' => null, 'country_code' => 'AT', 'postal_code' => '4020', 'city' => 'Linz']),
			lines: [new InvoiceLine(1, 'Webdesign', null, '1', 'C62', '890.50', '0', 'E', '0', Money::of('890.50'))],
			taxes: [['category' => 'E', 'rate' => '0', 'base' => Money::of('890.50'), 'tax' => Money::of('0'), 'exemption' => $note]],
			netTotal: Money::of('890.50'),
			taxTotal: Money::of('0'),
			grossTotal: Money::of('890.50'),
			smallBusiness: true,
			smallBusinessNote: $note,
			serviceDateFrom: new DateTimeImmutable('2026-12-05'),
			serviceDateTo: new DateTimeImmutable('2026-12-05'),
			dueDate: new DateTimeImmutable('2026-12-23'),
		);
	}

	/** A single 0 % line in a cross-border category (AE, K or G). */
	public static function crossBorder(string $category, array $overrides = []): InvoiceData {
		$notes = [
			'AE' => 'Übergang der Steuerschuld auf den Leistungsempfänger (Reverse Charge).',
			'K' => 'Steuerfreie innergemeinschaftliche Lieferung.',
			'G' => 'Steuerfreie Ausfuhrlieferung.',
		];
		$buyer = $category === 'G'
			? self::buyer(['vat_id' => null, 'country_code' => 'CH', 'postal_code' => '8001', 'city' => 'Zürich'])
			: self::buyer();
		return new InvoiceData(...array_merge([
			'type' => 'invoice',
			'number' => 'RE-2026-0003',
			'issueDate' => new DateTimeImmutable('2026-12-09'),
			'currency' => 'EUR',
			'language' => 'de',
			'seller' => self::seller(),
			'buyer' => $buyer,
			'lines' => [new InvoiceLine(1, 'Beratung', null, '10', 'HUR', '120', '0', $category, '0', Money::of('1200.00'))],
			'taxes' => [['category' => $category, 'rate' => '0', 'base' => Money::of('1200.00'), 'tax' => Money::of('0'), 'exemption' => $notes[$category]]],
			'netTotal' => Money::of('1200.00'),
			'taxTotal' => Money::of('0'),
			'grossTotal' => Money::of('1200.00'),
			'serviceDateFrom' => new DateTimeImmutable('2026-12-01'),
			'serviceDateTo' => new DateTimeImmutable('2026-12-01'),
			'dueDate' => new DateTimeImmutable('2026-12-23'),
		], $overrides));
	}

	/** Invoice with a cash discount, and a down payment invoice without a service date */
	public static function terms(string $variant, array $overrides = []): InvoiceData {
		return self::invoice('invoice', $overrides + ($variant === 'skonto'
			? ['cashDiscount' => ['percent' => '3', 'days' => 7, 'until' => new DateTimeImmutable('2026-12-16'), 'amount' => Money::ofMinor(5940, 'EUR')]]
			: ['prepayment' => true, 'serviceDateFrom' => null, 'serviceDateTo' => null]));
	}
}

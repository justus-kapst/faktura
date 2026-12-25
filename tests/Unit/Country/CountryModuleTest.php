<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Country;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\De\DeCountryModule;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Tests\Unit\EInvoice\InvoiceFixtures;
use PHPUnit\Framework\TestCase;

final class CountryModuleTest extends TestCase {
	/** Domestic (standard category) rates only */
	private static function rates(array $rates): array {
		$domestic = array_filter($rates, static fn (VatRate $r): bool => $r->category === 'S');
		return array_values(array_map(static fn (VatRate $r): string => $r->rate, $domestic));
	}

	public function testAustrianRatesBeforeStapleFoodReduction(): void {
		$rates = (new AtCountryModule())->getVatRates(new DateTimeImmutable('2026-06-30'));
		self::assertSame(['20', '13', '10'], self::rates($rates));
	}

	public function testAustrianRatesFromJuly2026(): void {
		$rates = (new AtCountryModule())->getVatRates(new DateTimeImmutable('2026-07-01'));
		self::assertSame(['20', '13', '10', '4.9'], self::rates($rates));
	}

	public function testGermanRates(): void {
		$rates = (new DeCountryModule())->getVatRates(new DateTimeImmutable('2026-12-09'));
		self::assertSame(['19', '7'], self::rates($rates));
	}

	public function testCrossBorderRatesAreAppendedWithZeroRate(): void {
		foreach ([new AtCountryModule(), new DeCountryModule()] as $module) {
			$rates = $module->getVatRates(new DateTimeImmutable('2026-12-09'));
			$crossBorder = array_values(array_filter($rates, static fn (VatRate $r): bool => $r->category !== 'S'));
			self::assertSame(['AE', 'K', 'G'], array_map(static fn (VatRate $r): string => $r->category, $crossBorder));
			self::assertSame(['reverse_charge', 'intra_community', 'export'], array_map(static fn (VatRate $r): string => $r->key, $crossBorder));
			foreach ($crossBorder as $rate) {
				self::assertSame('0', $rate->rate);
			}
		}
	}

	public function testExemptionNotes(): void {
		$at = new AtCountryModule();
		$de = new DeCountryModule();
		self::assertStringContainsString('Übergang der Steuerschuld', $at->getExemptionNote('AE'));
		self::assertStringContainsString('Steuerschuldnerschaft des Leistungsempfängers', $de->getExemptionNote('AE'));
		self::assertStringContainsString('innergemeinschaftliche', $de->getExemptionNote('K'));
		self::assertStringContainsString('Ausfuhr', $at->getExemptionNote('G'));
		self::assertStringContainsString('reverse', strtolower($de->getExemptionNote('AE', 'en')));
		self::assertSame($at->getSmallBusinessNote(), $at->getExemptionNote('E'));
		self::assertNull($at->getExemptionNote('S'));
	}

	public function testEntertainmentIsPartlyDeductible(): void {
		self::assertSame(50, (new AtCountryModule())->getLimitedExpenseShares()['entertainment']['percent']);
		self::assertSame(70, (new DeCountryModule())->getLimitedExpenseShares()['entertainment']['percent']);
		self::assertSame(['entertainment'], array_keys((new AtCountryModule())->getLimitedExpenseShares()));
	}

	public function testVatIdLabel(): void {
		self::assertSame('UID', (new AtCountryModule())->getVatIdLabel());
		self::assertSame('USt-IdNr.', (new DeCountryModule())->getVatIdLabel());
		self::assertSame('VAT ID', (new DeCountryModule())->getVatIdLabel('en'));
	}

	public function testRetentionYears(): void {
		self::assertSame(7, (new AtCountryModule())->getRetentionYears());
		self::assertSame(10, (new DeCountryModule())->getRetentionYears());
	}

	public function testSmallBusinessNotesReferToCorrectLaw(): void {
		self::assertStringContainsString('§ 6 Abs. 1 Z 27 UStG', (new AtCountryModule())->getSmallBusinessNote());
		self::assertStringContainsString('§ 19 UStG', (new DeCountryModule())->getSmallBusinessNote());
		self::assertStringContainsString('§ 19', (new DeCountryModule())->getSmallBusinessNote('en'));
	}

	public function testRegistry(): void {
		$registry = new CountryRegistry([new AtCountryModule(), new DeCountryModule()]);
		self::assertSame(['AT', 'DE'], $registry->getCodes());
		self::assertSame('AT', $registry->get('at')->getCode());
		self::assertFalse($registry->has('CH'));

		$this->expectException(InvalidArgumentException::class);
		$registry->get('CH');
	}

	public function testAustrianBuyerVatIdAboveTenThousand(): void {
		$at = new AtCountryModule();
		$big = ['grossTotal' => Money::of('10000.01'), 'buyer' => InvoiceFixtures::buyer(['vat_id' => null, 'kind' => 'business'])];
		self::assertSame(['buyer.vat_id'], array_keys($at->checkInvoice(InvoiceFixtures::invoice('invoice', $big))));
		// exactly 10,000 is not "above"
		self::assertSame([], $at->checkInvoice(InvoiceFixtures::invoice('invoice', ['grossTotal' => Money::of('10000.00')] + $big)));
		// consumers have no UID
		self::assertSame([], $at->checkInvoice(InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['vat_id' => null, 'kind' => 'consumer'])] + $big)));
		// with UID
		self::assertSame([], $at->checkInvoice(InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['vat_id' => 'ATU87654321'])] + $big)));
		// no Austrian VAT charged (e.g. reverse charge): not this rule
		self::assertSame([], $at->checkInvoice(InvoiceFixtures::crossBorder('G', $big)));
		self::assertSame([], (new DeCountryModule())->checkInvoice(InvoiceFixtures::invoice('invoice', $big)));
	}

	public function testReverseChargeFieldDependsOnTheCustomersCountry(): void {
		$de = new DeCountryModule();
		self::assertSame(['60', '21', '45', '45'], array_map(static fn (string $c): ?string => $de->getVatReturnField('AE', 0, $c), ['DE', 'FR', 'CH', 'GB']));
		self::assertArrayHasKey('45', $de->getVatReturnForm()['fields']);
		$at = new AtCountryModule();
		self::assertNull($at->getVatReturnField('AE', 0, 'CH'));
	}

	public function testAnnualVatFormsCoverEveryFieldOfTheAdvanceReturn(): void {
		foreach ([new AtCountryModule(), new DeCountryModule()] as $module) {
			$advance = $module->getVatReturnForm();
			foreach ([2024, 2025, 2026, 2027] as $year) {
				$annual = $module->getVatAnnualForm($year);
				self::assertSame([], array_diff_key($advance['fields'], $annual['fields']));
				self::assertArrayHasKey($annual['smallBusinessField'], $annual['fields']);
				// Only additional information comes after what is to be paid
				self::assertSame([$annual['payableField'], ...(array)($annual['writeOffField'] ?? [])],
					array_map(strval(...), array_slice(array_keys($annual['fields']), array_search($annual['payableField'], array_map(strval(...), array_keys($annual['fields'])), true))));
			}
		}
		$de = new DeCountryModule();
		self::assertStringStartsWith('Zeile 22, Kz 177 ', $de->getVatAnnualForm(2025)['fields']['81']);
		self::assertStringStartsWith('Zeile 24, Kz 177 ', $de->getVatAnnualForm(2026)['fields']['81']);
		self::assertStringStartsWith('Kz 177 ', $de->getVatAnnualForm(2024)['fields']['81'], 'lines of that year not checked');
	}

	public function testPeriodOfDownPayments(): void {
		$timings = static fn ($module): array => array_map(static fn (array $c): string => $module->getDownPaymentTiming(...$c),
			[['S', 'DE'], ['AE', 'AT'], ['AE', 'DE'], ['AE', 'FR'], ['AE', 'CH'], ['K', 'FR'], ['G', 'CH'], ['E', 'DE']]);
		self::assertSame(['payment', 'payment', 'final', 'final', 'final', 'final', 'ask', 'payment'], $timings(new AtCountryModule()));
		self::assertSame(['payment', 'final', 'payment', 'final', 'final', 'final', 'final', 'payment'], $timings(new DeCountryModule()));
	}

	public function testKnownRatesIncludeFormerOnes(): void {
		self::assertSame(['19', '7', '16', '5'], (new DeCountryModule())->getKnownVatRates());
		self::assertSame(['20', '13', '10', '4.9', '5'], (new AtCountryModule())->getKnownVatRates());
	}

	public function testGermanInvoiceNeedsTheAddressAbove250Euro(): void {
		$de = new DeCountryModule();
		$noAddress = ['grossTotal' => Money::of('250.01'), 'buyer' => InvoiceFixtures::buyer(['street' => null, 'city' => ' '])];
		self::assertSame(['buyer.street', 'buyer.city'], array_keys($de->checkInvoice(InvoiceFixtures::invoice('invoice', $noAddress))));
		self::assertSame([], $de->checkInvoice(InvoiceFixtures::invoice('invoice', ['grossTotal' => Money::of('250.00')] + $noAddress)));
		self::assertSame([], $de->checkInvoice(InvoiceFixtures::invoice('credit_note', $noAddress)));

		$missing = static fn (array $buyer): array => array_keys($de->checkInvoice(InvoiceFixtures::invoice('invoice', ['grossTotal' => Money::of('1000'), 'buyer' => InvoiceFixtures::buyer($buyer)])));
		self::assertSame(['buyer.street'], $missing(['street' => null, 'postal_code' => '11011', 'city' => 'Berlin']));
		self::assertSame([], $missing(['country_code' => 'AE', 'postal_code' => null, 'city' => 'Dubai']));
		self::assertSame(['buyer.street'], $missing(['country_code' => 'AE', 'street' => null, 'postal_code' => null, 'city' => 'Dubai']));
		foreach (['DE', 'AT', 'CH', 'FR'] as $country) {
			self::assertSame(['buyer.postal_code'], $missing(['country_code' => $country, 'postal_code' => '']));
		}
	}

	public function testAustrianInvoiceNeedsTheAddressAbove400Euro(): void {
		$at = new AtCountryModule();
		$check = static fn (array $data, array $buyer = [], string $type = 'invoice'): array => array_keys($at->checkInvoice(InvoiceFixtures::invoice(
			$type, $data + ['grossTotal' => Money::of('400.01'), 'buyer' => InvoiceFixtures::buyer($buyer + ['street' => null, 'city' => ' '])],
		)));
		self::assertSame(['buyer.street', 'buyer.city'], $check([]));
		self::assertSame(['buyer.street', 'buyer.city'], $check([], ['kind' => 'public']));
		self::assertSame([], $check(['grossTotal' => Money::of('400.00')]));
		self::assertSame([], $check(['smallBusiness' => true]));
		self::assertSame([], $check([], ['kind' => 'consumer']));
		self::assertSame([], $check([], [], 'credit_note'));
		// Together with the VAT ID
		self::assertSame(['buyer.street', 'buyer.city', 'buyer.vat_id'], $check(['grossTotal' => Money::of('10000.01')], ['vat_id' => null]));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceLine;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\FontLib\Font;
use OCA\Faktura\Vendor\Smalot\PdfParser\Page;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where things end up on the page, read back from the finished PDF. */
final class PdfLayoutTest extends TestCase {
	private const MM = 72 / 25.4;
	private const WORD = 'Donaudampfschifffahrtselektrizitätenhauptbetriebswerkbauunterbeamtengesellschaft';
	private const GERMAN = [
		'name' => 'Bergmann Gebäudetechnik GmbH', 'country_code' => 'DE', 'vat_id' => 'DE111222333', 'tax_number' => '231/108/12345',
		'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'bank_name' => 'Musterbank Leipzig', 'email' => 'buchhaltung@bergmann-gebaeudetechnik.example',
	];

	/** 2x2 red PNG */
	private const LOGO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAAAABJRU5ErkJggg==';

	private InvoicePdfRenderer $renderer;

	protected function setUp(): void {
		$this->renderer = new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries());
	}

	/** @return iterable<string, array{string, string}> */
	public static function designs(): iterable {
		foreach (InvoicePdfRenderer::LAYOUTS as $layout) {
			foreach (InvoicePdfRenderer::FONTS as $font) {
				yield $layout . ' ' . $font => [$layout, $font];
			}
		}
	}

	/** @param array<string, mixed> $overrides */
	private static function invoice(int $lines, array $overrides = [], string $name = 'Position', ?string $description = null): InvoiceData {
		return InvoiceFixtures::invoice('invoice', $overrides + [
			'seller' => InvoiceFixtures::seller(self::GERMAN),
			'lines' => array_map(static fn (int $i): InvoiceLine => new InvoiceLine($i, $name . ' ' . $i, $description, '1', 'C62', '10', '0', 'S', '20', Money::of('10.00')), range(1, $lines)),
		]);
	}

	/** @return list<Page> */
	private function pages(InvoiceData $data, string $layout, string $font = 'lato', array $design = []): array {
		return array_values((new Parser())->parseContent($this->renderer->render($data, ['layout' => $layout, 'font' => $font] + $design))->getPages());
	}

	/** @return list<array{x: float, y: float, text: string}> texts in the order they are painted, y from the bottom of the page */
	private static function texts(Page $page): array {
		return array_map(static fn (array $t): array => ['x' => (float)$t[0][4], 'y' => (float)$t[0][5], 'text' => str_replace("\u{a0}", ' ', $t[1])], $page->getDataTm());
	}

	/** Printed width in points */
	private static function width(string $text, string $font, float $size): float {
		$file = dirname(__DIR__, 3) . match ($font) {
			'lato' => '/resources/fonts/Lato-Regular.ttf',
			'lato-bold' => '/resources/fonts/Lato-Bold.ttf',
			'dejavu' => '/vendor-scoped/dompdf/dompdf/lib/fonts/DejaVuSans.ttf',
			'dejavu-bold' => '/vendor-scoped/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf',
		};
		$ttf = Font::load($file);
		$ttf->parse();
		$glyphs = $ttf->getUnicodeCharMap();
		$widths = $ttf->getData('hmtx');
		$units = array_sum(array_map(static fn (int $c): int => $widths[$glyphs[$c] ?? 0][0], array_map('mb_ord', mb_str_split($text))));
		$ttf->close();
		return $units * $size / $ttf->getData('head', 'unitsPerEm');
	}

	private static function rightMargin(string $layout): float {
		return 595.28 - ['klar' => 20, 'akzent' => 18, 'classic' => 18, 'modern' => 18, 'compact' => 14][$layout] * self::MM;
	}

	/** @return iterable<string, array{string, int}> layout and the number of items that nearly fills a page */
	public static function fullPages(): iterable {
		yield 'klar' => ['klar', 10];
		yield 'akzent' => ['akzent', 9];
		yield 'classic' => ['classic', 12];
		yield 'modern' => ['modern', 12];
		yield 'compact' => ['compact', 21];
	}

	#[DataProvider('fullPages')]
	public function testTotalsStayWithTheLastItem(string $layout, int $full): void {
		$broken = 0;
		for ($lines = $full - 4; $lines < $full + 6; $lines++) {
			$pages = $this->pages(self::invoice($lines), $layout);
			$last = null;
			$seen = [];
			foreach ($pages as $page) {
				$text = implode("\n", array_column(self::texts($page), 'text'));
				preg_match_all('/Position (\d+)/', $text, $m);
				self::assertTrue($seen !== [] || $m[1] !== [], $lines . ' items: the first page has no item');
				array_push($seen, ...$m[1]);
				if (str_contains($text, 'Summe netto')) {
					$last = $text;
				}
			}
			self::assertSame(array_map('strval', range(1, $lines)), $seen, 'every item is printed once');
			self::assertStringContainsString('Position ' . $lines, (string)$last, $lines . ' items');
			self::assertStringContainsString('Gesamtbetrag', (string)$last, $lines . ' items');
			$broken += count($pages) > 1 ? 1 : 0;
		}
		self::assertGreaterThan(0, $broken, 'the range covers a page break');
	}

	/** @return iterable<string, array{string}> */
	public static function layouts(): iterable {
		foreach (InvoicePdfRenderer::LAYOUTS as $layout) {
			yield $layout => [$layout];
		}
	}

	private static function pageText(Page $page): string {
		return implode("\n", array_column(self::texts($page), 'text'));
	}

	/** An item that nearly fills a page: the totals stay in one piece, and no page is left nearly empty. */
	#[DataProvider('layouts')]
	public function testTotalsStayTogetherAfterAVeryLongItem(string $layout): void {
		foreach ([24, 38, 44, 56] as $height) {
			$text = implode("\n", array_map(static fn (int $i): string => 'Zeile ' . $i . '.', range(1, $height)));
			$item = static fn (int $i, ?string $description): InvoiceLine => new InvoiceLine($i, 'Position ' . $i, $description, '1', 'C62', '10', '0', 'S', '20', Money::of('10.00'));
			foreach ([[$item(1, $text)], [$item(1, null), $item(2, null), $item(3, $text)]] as $lines) {
				$pages = array_map(self::pageText(...), $this->pages(self::invoice(1, ['lines' => $lines]), $layout));
				$totals = array_values(array_filter($pages, static fn (string $p): bool => str_contains($p, 'Summe netto') || str_contains($p, 'Gesamtbetrag')));
				self::assertCount(1, $totals, $height . ' lines');
				self::assertStringContainsString('Summe netto', $totals[0]);
				self::assertLessThanOrEqual($height > 50 ? 4 : 3, count($pages), $height . ' lines');
				foreach ($pages as $page) {
					// An item longer than a page has no better place to break
					if ($height <= 40 && stripos($page, 'bezeichnung') !== false) {
						self::assertMatchesRegularExpression('/Position \d|Zeile \d/', $page, 'no table header without an item');
					}
				}
			}
		}
	}

	/** A template of the company may have fixed page margins from before the footer grew with its text. */
	public function testOwnTemplateWithItsOwnMarginsKeepsTheFooterOnThePage(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}@page { margin: 18mm 18mm 30mm 22mm; }{% endblock %}";
		$design = ['customTemplate' => $template, 'footerText' => str_repeat('Geschäftsführer Karl Bergmann, ', 9)];
		$texts = self::texts($this->pages(self::invoice(1), InvoicePdfRenderer::CUSTOM, 'lato', $design)[0]);
		foreach (['Geschäftsführer', 'USt-IdNr.:', 'IBAN DE89', 'BIC'] as $needle) {
			$found = array_filter($texts, static fn (array $t): bool => str_starts_with($t['text'], $needle));
			self::assertNotEmpty($found, $needle);
			self::assertGreaterThan(3 * self::MM, min(array_column($found, 'y')), $needle);
		}
	}

	/** The server stopped while dompdf copied the fonts, or another request is copying them. */
	public function testFontThatWasCopiedHalfIsCopiedAgain(): void {
		$dir = sys_get_temp_dir() . '/faktura-test-fonts-' . bin2hex(random_bytes(4));
		$text = static fn (): string => (new Parser())->parseContent((new InvoicePdfRenderer($dir, InvoiceFixtures::countries()))->render(self::invoice(1), ['font' => 'lato']))->getText();
		try {
			$expected = $text();
			array_map('unlink', [...glob($dir . '/ready'), ...glob($dir . '/*.ufm.json')]);
			foreach (glob($dir . '/*.ufm') as $file) {
				file_put_contents($file, substr((string)file_get_contents($file), 0, 1000));
			}
			self::assertSame($expected, $text());
		} finally {
			array_map('unlink', glob($dir . '/*'));
			rmdir($dir);
		}
	}

	public function testUsualReferenceIsNotSplit(): void {
		foreach (['klar', 'akzent'] as $layout) {
			foreach (InvoicePdfRenderer::FONTS as $font) {
				$texts = array_column(self::texts($this->pages(self::invoice(1, ['number' => 'RE-2026-12-0001']), $layout, $font)[0]), 'text');
				// In the head of the letter and in the payment box
				self::assertGreaterThanOrEqual(2, count(array_keys($texts, 'RE-2026-12-0001', true)), $layout . ' ' . $font . ': ' . implode(' | ', $texts));
			}
		}
	}

	/** Long company name and footer text: everything is on the page, in "akzent" on the grey band. */
	#[DataProvider('designs')]
	public function testLongNameAndFooterTextStayOnThePage(string $layout, string $font): void {
		$seller = InvoiceFixtures::seller(['name' => 'Vereinigte Wohnungsbaugenossenschaft Mecklenburg-Vorpommern Verwaltungs- und Beteiligungsgesellschaft mbH & Co. KG', 'postal_code' => '18055', 'city' => 'Rostock'] + self::GERMAN);
		$page = $this->pages(self::invoice(1, ['seller' => $seller]), $layout, $font, ['footerText' => 'Geschäftsführer Karl Bergmann'])[0];
		foreach (['Geschäftsführer', '18055 Rostock'] as $needle) {
			$found = array_filter(self::texts($page), static fn (array $t): bool => $t['y'] < 200 && str_starts_with($t['text'], $needle));
			self::assertCount(1, $found, $needle);
			self::assertGreaterThan(3 * self::MM, reset($found)['y'], $needle);
		}
		foreach ($layout === 'akzent' ? self::texts($page) : [] as $t) {
			if ($t['y'] > 715) {
				self::assertGreaterThan(841.89 - 28.5 * self::MM, $t['y'], $t['text'] . ' is inside the band');
			}
		}
	}

	/** An introduction or closing text longer than a page must not lose anything. */
	#[DataProvider('designs')]
	public function testLongTextsAreNotLost(string $layout, string $font): void {
		$long = implode("\n", array_map(static fn (int $i): string => 'Zeile ' . $i . '.', range(1, 90)));
		foreach ([self::invoice(1, ['introText' => $long]), self::invoice(3, ['outroText' => $long])] as $data) {
			$text = implode("\n", array_map(static fn (Page $p): string => implode("\n", array_column(self::texts($p), 'text')), $this->pages($data, $layout, $font)));
			self::assertSame(90, preg_match_all('/Zeile \d+\./', $text));
			self::assertSame(1, substr_count($text, 'Gesamtbetrag'));
			self::assertSame(1, substr_count($text, 'Position 1'));
		}
	}

	#[DataProvider('designs')]
	public function testLongWordKeepsPricesOnThePage(string $layout, string $font): void {
		$data = self::invoice(1, [], self::WORD, self::WORD . self::WORD);
		$amounts = array_filter(self::texts($this->pages($data, $layout, $font)[0]), static fn (array $t): bool => $t['text'] === '10,00 €');
		self::assertCount(1, $amounts);
		self::assertLessThan(self::rightMargin($layout) - 8 * self::MM, reset($amounts)['x']);
	}

	/** The largest title is the one of "Akzent". */
	public function testLongTitlesEndAtTheMargin(): void {
		foreach (['lato' => 24, 'dejavu' => 18] as $font => $size) {
			foreach (['order_confirmation' => 'Auftragsbestätigung', 'credit_note' => 'Rechnungskorrektur'] as $type => $title) {
				$data = InvoiceFixtures::invoice($type, ['seller' => InvoiceFixtures::seller(self::GERMAN)]);
				$texts = array_column(self::texts($this->pages($data, 'akzent', $font)[0]), 'x', 'text');
				self::assertArrayHasKey($title, $texts);
				self::assertEqualsWithDelta(self::rightMargin('akzent'), $texts[$title] + self::width($title, $font . '-bold', $size), 2, $font . ' ' . $title);
			}
		}
	}

	#[DataProvider('designs')]
	public function testIbanIsNotSplit(string $layout, string $font): void {
		$texts = array_column(self::texts($this->pages(self::invoice(1), $layout, $font)[0]), 'text');
		self::assertContains('IBAN DE89 3704 0044 0532 0130 00', $texts, implode(' | ', $texts));
	}

	#[DataProvider('designs')]
	public function testPaymentBoxEndsAtTheMargin(string $layout, string $font): void {
		if (!in_array($layout, ['klar', 'akzent'], true)) {
			self::assertStringNotContainsString('class="pay"', $this->renderer->renderHtml(self::invoice(1), ['layout' => $layout]));
			return;
		}
		foreach (['RE-2026-0001', 'RECHNUNG-2026-12-000001'] as $number) {
			$page = $this->pages(self::invoice(1, ['number' => $number]), $layout, $font)[0];
			$content = (string)$page->get('Contents')->getContent();
			self::assertSame(1, preg_match('/([\d.]+) 0 0 [\d.]+ ([\d.]+) [\d.]+ cm\s+\/I\d+ Do/', $content, $m), 'the QR code');
			self::assertLessThanOrEqual(self::rightMargin($layout), (float)$m[2] + (float)$m[1]);
			// Frame of the box (thin rectangles or lines): nothing right of the margin
			preg_match_all('/^([\d.]+) [\d.]+ ([\d.]+) -?[\d.]+ re/m', $content, $rects, PREG_SET_ORDER);
			foreach ($layout === 'klar' ? $rects : [] as $r) {
				self::assertLessThanOrEqual(self::rightMargin($layout) + 0.5, (float)$r[1] + (float)$r[2]);
			}
		}
	}

	#[DataProvider('designs')]
	public function testTableHeaderOnLaterPagesIsBelowTheTopMargin(string $layout, string $font): void {
		$pages = $this->pages(self::invoice($layout === 'compact' ? 32 : 25), $layout, $font);
		self::assertGreaterThan(1, count($pages));
		foreach (array_slice($pages, 1) as $page) {
			$texts = self::texts($page);
			if (!str_contains(implode(' ', array_column($texts, 'text')), 'Position ')) {
				continue;
			}
			$headers = array_filter($texts, static fn (array $t): bool => mb_strtolower($t['text']) === 'bezeichnung');
			self::assertCount(1, $headers);
			self::assertLessThan(841.89 - 12 * self::MM, reset($headers)['y']);
		}
	}

	#[DataProvider('designs')]
	public function testPageContentEndsAboveTheFooter(string $layout, string $font): void {
		$full = ['klar' => 6, 'akzent' => 6, 'classic' => 10, 'modern' => 10, 'compact' => 18][$layout];
		foreach ([null, str_repeat('Geschäftsführer Karl Bergmann, ', 9)] as $footerText) {
			for ($lines = $full; $lines < $full + 5; $lines += 2) {
				foreach ($this->pages(self::invoice($lines, ['outroText' => 'Vielen Dank.']), $layout, $font, ['footerText' => $footerText]) as $page) {
					$texts = self::texts($page);
					$body = array_filter($texts, static fn (array $t): bool => preg_match('/^(Position|Summe|Gesamt|Empfänger|BIC$|Mit Banking|scannen|Bitte|Vielen|Verwendung)/', $t['text']) === 1);
					$footer = array_filter($texts, static fn (array $t): bool => preg_match('/^(IBAN DE|Musterbank|Steuernummer|USt-IdNr\.:|Geschäftsführer)/', $t['text']) === 1);
					self::assertGreaterThan(max(array_column($footer, 'y')) + 7, min(array_column($body, 'y')), $lines . ' items');
					self::assertGreaterThan(3 * self::MM, min(array_column($footer, 'y')));
				}
			}
		}
	}

	public function testPageNumbersAreGrey(): void {
		foreach ($this->pages(self::invoice(30), 'akzent') as $page) {
			// The page number is painted last
			$content = (string)$page->get('Contents')->getContent();
			self::assertMatchesRegularExpression('/(0\.4\d*) \1 \1 rg\s+(\/GS\d+ gs\s+)?$/', substr($content, 0, (int)strrpos($content, "\nBT ") + 1));
		}
	}

	#[DataProvider('designs')]
	public function testLongContactDataStaysInside(string $layout, string $font): void {
		$web = 'www.' . str_repeat('bergmann', 6) . '.example';
		$tax = str_repeat('2893081508152', 4);
		$seller = InvoiceFixtures::seller(['website' => $web, 'tax_number' => $tax] + self::GERMAN);
		foreach ([null, 'left', 'right'] as $logo) {
			$design = $logo === null ? [] : ['logo' => self::LOGO, 'logoPosition' => $logo];
			$page = $this->pages(self::invoice(1, ['seller' => $seller]), $layout, $font, $design)[0];
			foreach (self::texts($page) as $t) {
				if (preg_match('/^(www|[bergman]{4,}|2893|\d{6,}|Steuernummer|USt-IdNr\.:)/', $t['text']) === 1) {
					$size = $t['y'] > 600 && !($layout === 'akzent' && $font === 'dejavu') ? 7.5 : 7;
					self::assertLessThan(self::rightMargin($layout) + 1, $t['x'] + self::width($t['text'], $font, $size), $t['text']);
				}
				if ($layout === 'akzent' && $t['y'] > 715) {
					self::assertGreaterThan(841.89 - 28.5 * self::MM, $t['y'], $t['text'] . ' is inside the band');
				}
			}
		}
	}

	public function testWatermarkIsBelowTheText(): void {
		foreach (['klar', 'akzent'] as $layout) {
			foreach ($this->pages(self::invoice(30, ['number' => 'ENTWURF']), $layout) as $page) {
				self::assertSame('ENTWURF', self::texts($page)[0]['text'], $layout);
			}
		}
	}

	#[DataProvider('designs')]
	public function testVatIdIsCalledAsInTheCountryOfTheCompany(string $layout, string $font): void {
		$html = $this->renderer->renderHtml(self::invoice(1), ['layout' => $layout, 'font' => $font]);
		self::assertStringContainsString('USt-IdNr.: DE111222333', $html);
		self::assertStringContainsString('USt-IdNr. des Leistungsempfängers: DE123456789', $html);
		self::assertStringNotContainsString('UID', $html);
		$html = $this->renderer->renderHtml(InvoiceFixtures::invoice(), ['layout' => $layout, 'font' => $font]);
		self::assertStringContainsString('UID: ATU12345678', $html);
		self::assertStringContainsString('UID des Leistungsempfängers: DE123456789', $html);
		self::assertStringNotContainsString('USt-IdNr', $html);
		$html = $this->renderer->renderHtml(self::invoice(1, ['language' => 'en']), ['layout' => $layout, 'font' => $font]);
		self::assertStringContainsString('Customer VAT ID: DE123456789', $html);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\CiiXmlBuilder;
use OCA\Faktura\EInvoice\EInvoiceRenderer;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;

final class EInvoiceRendererTest extends TestCase {
	private InvoicePdfRenderer $pdf;
	private EInvoiceRenderer $renderer;

	protected function setUp(): void {
		$this->pdf = new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries());
		$this->renderer = new EInvoiceRenderer(new CiiXmlBuilder(), $this->pdf);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('layouts')]
	public function testHtmlContainsMandatoryFields(string $layout): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice(), ['layout' => $layout]);
		$this->assertMatchesRegularExpression('#Rechnung(</div>\s*<div class="no">| <span class="no">| )RE-2026-0001#', $html);
		foreach ([
			'Muster IT e.U.', 'Kunde GmbH', 'UID: ATU12345678',
			'UID des Leistungsempfängers: DE123456789', 'Deutschland', '09.12.2026', '01.11.2026 – 30.11.2026',
			'Beratung', '8 Std.', '150,00', '10 %', '450,00 €', 'USt 20 % auf 1.650,00 €', '330,00 €',
			'1.980,00 €', 'AT61 1904 3002 3457 3201', '23.12.2026',
		] as $expected) {
			$this->assertStringContainsString(htmlspecialchars($expected, ENT_NOQUOTES), $html, $expected);
		}
	}

	public function testDirectDebitPreNotification(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['sepa_direct_debit' => ['mandate_reference' => 'K-1001-1', 'debtor_iban' => 'DE89370400440532013000', 'debtor_name' => 'Kunde GmbH', 'scheme' => 'CORE', 'creditor_id' => 'DE98ZZZ09999999999', 'collection_date' => '2026-12-23']])]));
		$this->assertStringContainsString('Den Betrag von 1.980,00 € ziehen wir am 23.12.2026 per SEPA-Lastschrift von Ihrem Konto DE89 **** 3000 ein. Mandatsreferenz: K-1001-1, Gläubiger-ID: DE98ZZZ09999999999.', $html);
		$this->assertStringNotContainsString('Bitte überweisen', $html);
	}

	public function testCreditNoteIsNotCalledGutschrift(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('credit_note'));
		$this->assertStringContainsString('Rechnungskorrektur RK-2026-0001', $html);
		$this->assertStringContainsString('Korrektur zu Rechnung RE-2026-0001 vom 01.12.2026', $html);
		$this->assertStringContainsString('Korrekturbetrag', $html);
		$this->assertStringNotContainsString('Gutschrift', $html);
		$this->assertStringNotContainsString('Fällig am', $html);
	}

	public function testSmallBusinessNoteAndNoVatLine(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::smallBusiness());
		$this->assertSame(1, substr_count($html, 'Kleinunternehmerregelung'));
		$this->assertStringNotContainsString('USt 0', $html);
		$this->assertStringContainsString('Steuernummer: 12 345/6789', $html);
		$this->assertStringContainsString('Leistungsdatum', $html);
	}

	public function testReverseChargeShowsNoteAndBothVatIds(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::crossBorder('AE'));
		$this->assertStringContainsString('Übergang der Steuerschuld', $html);
		$this->assertStringContainsString('ATU12345678', $html);
		$this->assertStringContainsString('DE123456789', $html);
		$this->assertStringNotContainsString('USt 0', $html);
	}

	/** 2x2 red PNG */
	private const LOGO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAAAABJRU5ErkJggg==';

	public static function layouts(): iterable {
		foreach (InvoicePdfRenderer::LAYOUTS as $layout) {
			yield $layout => [$layout];
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('layouts')]
	public function testEveryLayoutRendersPdfA3WithLogo(string $layout): void {
		$design = ['layout' => $layout, 'accent' => '#aa3300', 'logo' => self::LOGO, 'footerText' => 'Geschäftsführer: Max Muster'];
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice(), $design);
		$this->assertStringContainsString('#aa3300', $html);
		$this->assertStringContainsString('Geschäftsführer: Max Muster', $html);
		$this->assertStringContainsString(self::LOGO, $html);

		$rendered = $this->renderer->render(InvoiceFixtures::invoice(), $design);
		$this->assertStringContainsString('/Subtype /Image', $rendered->pdf);
		$this->assertStringContainsString('pdfaid:part', $rendered->pdf);
		$this->writeSample('layout-' . $layout . '.pdf', $rendered->pdf);
		$this->writeSample('layout-' . $layout . '-credit-note.pdf', $this->renderer->render(InvoiceFixtures::invoice('credit_note'), $design)->pdf);
	}

	public function testCreditNoteShowsMinusAmounts(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('credit_note'));
		foreach (["\u{2212}150,00", "\u{2212}1.200,00 €", "\u{2212}1.650,00 €", "USt 20 % auf \u{2212}1.650,00 €", "\u{2212}330,00 €", "\u{2212}1.980,00 €"] as $expected) {
			$this->assertStringContainsString($expected, $html);
		}
		// No payment box and no QR code on a credit note
		$this->assertStringNotContainsString('class="pay"', $html);
		// Quantities and rates stay positive
		$this->assertStringContainsString('>8 Std.<', $html);
		$this->assertStringNotContainsString("\u{2212}20 %", $html);
	}

	public function testDiscountOnACreditNoteIsPositive(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::withDiscountLine('credit_note'));
		$this->assertStringContainsString("\u{2212}1.200,00 €", $html);
		$this->assertMatchesRegularExpression('/>\s*25,00/', $html);
		$this->assertMatchesRegularExpression('/>\s*50,00 €/', $html);
		$this->assertStringNotContainsString("\u{2212}50,00", $html);
		$this->assertStringNotContainsString('-50,00', $html);
		$html = $this->pdf->renderHtml(InvoiceFixtures::withDiscountLine('credit_note', ['language' => 'en']));
		$this->assertStringContainsString("\u{2212}€ 1,200.00", $html);
		$this->assertMatchesRegularExpression('/>\s*€ 50.00/', $html);
	}

	public function testInvoiceAmountsHaveNoMinus(): void {
		$this->assertStringNotContainsString("\u{2212}", $this->pdf->renderHtml(InvoiceFixtures::invoice()));
	}

	public function testPaymentBoxWithQrCode(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice());
		$this->assertStringContainsString('class="pay"', $html);
		$this->assertStringContainsString('Verwendungszweck', $html);
		$this->assertStringContainsString('src="data:image/png;base64,', $html);
		$this->assertStringContainsString('Mit Banking-App scannen', $html);

		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice(), ['qrCode' => false]);
		$this->assertStringContainsString('class="pay"', $html);
		$this->assertStringNotContainsString('data:image/png', $html);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('layouts')]
	public function testCashDiscountIsPrintedInEveryLayout(string $layout): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::terms('skonto'), ['layout' => $layout]);
		$this->assertStringContainsString('Bei Zahlung bis 16.12.2026 können Sie 3 % Skonto', $html);
	}

	public function testNoPaymentBoxForDirectDebitOrWithoutIban(): void {
		$debit = InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['sepa_direct_debit' => ['mandate_reference' => 'K-1', 'debtor_iban' => 'DE89370400440532013000', 'creditor_id' => 'DE98ZZZ09999999999']])]);
		$this->assertStringNotContainsString('class="pay"', $this->pdf->renderHtml($debit));
		$noIban = InvoiceFixtures::invoice('invoice', ['seller' => InvoiceFixtures::seller(['iban' => null])]);
		$html = $this->pdf->renderHtml($noIban);
		$this->assertStringNotContainsString('class="pay"', $html);
		$this->assertStringContainsString('Bitte überweisen Sie den Betrag bis 23.12.2026', $html);
		$this->assertStringNotContainsString('unten angeführte Konto', $html);
	}

	public function testDraftShowsWatermarkInsteadOfNumber(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('invoice', ['number' => 'ENTWURF']));
		$this->assertStringContainsString('<div class="watermark">ENTWURF</div>', $html);
		$this->assertStringNotContainsString('class="no">ENTWURF', $html);
		$this->assertStringNotContainsString('class="watermark"', $this->pdf->renderHtml(InvoiceFixtures::invoice()));
	}

	public function testTaglineAndFoldMarks(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice(), ['tagline' => 'IT-Beratung & Software']);
		$this->assertStringContainsString('IT-Beratung &amp; Software', $html);
		$this->assertStringContainsString('class="marks"', $html);
		$this->assertStringNotContainsString('class="marks"', $this->pdf->renderHtml(InvoiceFixtures::invoice(), ['foldMarks' => false]));
	}

	public function testFontIsEmbedded(): void {
		$pdf = $this->pdf->render(InvoiceFixtures::invoice());
		$this->assertMatchesRegularExpression('#/BaseFont /[A-Z]{6}\+Lato#', $pdf);
		$pdf = $this->pdf->render(InvoiceFixtures::invoice(), ['font' => 'dejavu']);
		$this->assertDoesNotMatchRegularExpression('#/BaseFont /[A-Z]{6}\+Lato#', $pdf);
	}

	public function testLongInvoiceRendersOnSeveralPages(): void {
		$lines = [];
		for ($i = 1; $i <= 60; $i++) {
			$lines[] = new \OCA\Faktura\EInvoice\InvoiceLine($i, 'Position ' . $i, 'Beschreibung', '1', 'C62', '10', '0', 'S', '20', \OCA\Faktura\Money\Money::of('10.00'));
		}
		$data = InvoiceFixtures::invoice('invoice', [
			'lines' => $lines,
			'taxes' => [['category' => 'S', 'rate' => '20', 'base' => \OCA\Faktura\Money\Money::of('600.00'), 'tax' => \OCA\Faktura\Money\Money::of('120.00')]],
			'netTotal' => \OCA\Faktura\Money\Money::of('600.00'), 'taxTotal' => \OCA\Faktura\Money\Money::of('120.00'), 'grossTotal' => \OCA\Faktura\Money\Money::of('720.00'),
		]);
		foreach (['klar', 'akzent'] as $layout) {
			$result = $this->renderer->render($data, ['layout' => $layout]);
			$this->assertGreaterThan(1, preg_match_all('#/Type\s*/Page\b#', $result->pdf), $layout);
			$this->writeSample('long-' . $layout . '.pdf', $result->pdf);
		}
	}

	public function testUnsafeDesignValuesAreIgnored(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice(), [
			'layout' => '../../etc/passwd', 'accent' => 'red; } body { display: none', 'logo' => 'http://evil.example/x.png',
			'footerText' => '<b>x</b>',
		]);
		$this->assertStringContainsString('#1d4f91', $html);
		$this->assertStringNotContainsString('evil.example', $html);
		$this->assertStringNotContainsString('display: none', $html);
		$this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
	}

	public function testUserTextIsEscaped(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('invoice', ['introText' => '<img src="http://evil">']));
		$this->assertStringNotContainsString('<img src="http://evil"', $html);
		$this->assertStringContainsString('&lt;img src=&quot;http://evil&quot;&gt;', $html);
	}

	public function testEnglishTexts(): void {
		$html = $this->pdf->renderHtml(InvoiceFixtures::invoice('invoice', ['language' => 'en']));
		$this->assertStringContainsString('Invoice RE-2026-0001', $html);
		$this->assertStringContainsString('€ 1,980.00', $html);
	}

	public function testHybridPdfEmbedsXml(): void {
		$result = $this->renderer->render(InvoiceFixtures::invoice());
		$this->assertStringStartsWith('%PDF-', $result->pdf);
		$this->assertNull($result->xrechnungXml);

		$embedded = ZugferdDocumentPdfReader::getXmlFromContent($result->pdf);
		$this->assertSame($result->xml, $embedded);
		$this->writeSample('invoice.pdf', $result->pdf);
	}

	public function testDeterministicOutput(): void {
		$a = $this->renderer->render(InvoiceFixtures::smallBusiness());
		$b = $this->renderer->render(InvoiceFixtures::smallBusiness());
		$this->assertSame(hash('sha256', $a->pdf), hash('sha256', $b->pdf));
		$this->writeSample('small-business.pdf', $a->pdf);
	}

	public function testPublicBuyerGetsXrechnung(): void {
		$data = InvoiceFixtures::invoice('invoice', [
			'buyer' => InvoiceFixtures::buyer(['kind' => 'public']),
			'buyerReference' => '04011000-12345-67',
		]);
		$result = $this->renderer->render($data);
		$this->assertNotNull($result->xrechnungXml);
		$this->assertStringContainsString('xrechnung_3', $result->xrechnungXml);
		$this->writeSample('credit-note.pdf', $this->renderer->render(InvoiceFixtures::invoice('credit_note'))->pdf);
	}

	public function testAuthorityOutsideGermanyGetsNoXrechnung(): void {
		$data = InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['kind' => 'public', 'country_code' => 'AT'])]);
		$this->assertNull($this->renderer->render($data)->xrechnungXml);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('layouts')]
	public function testQuoteShowsTheServiceDateOnlyIfEntered(string $layout): void {
		$quote = InvoiceFixtures::invoice('quote', ['serviceDateFrom' => null, 'serviceDateTo' => null, 'dueDate' => null]);
		$this->assertStringNotContainsString('Leistungsdatum', $this->pdf->renderHtml($quote, ['layout' => $layout]));
		$dated = InvoiceFixtures::invoice('quote', ['serviceDateTo' => null, 'dueDate' => null]);
		$this->assertStringContainsString('Leistungsdatum', $this->pdf->renderHtml($dated, ['layout' => $layout]));
		// An invoice always says when; without a date it is the invoice date
		$invoice = InvoiceFixtures::invoice('invoice', ['serviceDateFrom' => null, 'serviceDateTo' => null]);
		$this->assertStringContainsString('Leistungsdatum', $this->pdf->renderHtml($invoice, ['layout' => $layout]));
	}

	private function writeSample(string $name, string $content): void {
		$dir = dirname(__DIR__, 3) . '/build/samples';
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		@file_put_contents($dir . '/' . $name, $content);
	}
}

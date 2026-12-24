<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

use OCA\Faktura\EInvoice\CiiXmlBuilder;
use OCA\Faktura\EInvoice\EInvoiceRenderer;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Tests\Unit\EInvoice\InvoiceFixtures;
use OCA\Faktura\Vendor\Dompdf\Dompdf;
use PHPUnit\Framework\TestCase;

final class InboundInvoiceReaderTest extends TestCase {
	private InboundInvoiceReader $reader;
	private EInvoiceRenderer $renderer;

	protected function setUp(): void {
		$this->reader = new InboundInvoiceReader();
		$this->renderer = new EInvoiceRenderer(new CiiXmlBuilder(), new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries()));
	}

	public function testZugferdPdf(): void {
		$pdf = $this->renderer->render(InvoiceFixtures::invoice())->pdf;
		$r = $this->reader->read($pdf);
		$this->assertNotNull($r);
		$this->assertSame('zugferd', $r['format']);
		$this->assertSame('RE-2026-0001', $r['invoiceNumber']);
		$this->assertSame('2026-12-09', $r['issueDate']);
		$this->assertSame('2026-12-23', $r['dueDate']);
		$this->assertSame('Muster IT e.U.', $r['supplierName']);
		$this->assertSame('ATU12345678', $r['supplierVatId']);
		$this->assertSame('AT', $r['supplierCountry']);
		$this->assertSame('transfer', $r['paymentMethod']);
		$this->assertSame('1980.00', $r['total']);
		$this->assertFalse($r['creditNote']);
		$this->assertSame([['amount' => '1650.00', 'vatRate' => '20', 'category' => 'other', 'description' => 'Beratung, Lizenz']], $r['lines']);
		$this->assertSame([], $r['warnings']);
	}

	public function testCiiXmlCreditNoteIsNegative(): void {
		$xml = $this->renderer->render(InvoiceFixtures::invoice('credit_note'))->xml;
		$r = $this->reader->read($xml);
		$this->assertNotNull($r);
		$this->assertSame('cii', $r['format']);
		$this->assertTrue($r['creditNote']);
		$this->assertSame('-1650.00', $r['lines'][0]['amount']);
		$this->assertSame('-1980.00', $r['total']);
		$this->assertSame(['credit_note'], $r['warnings']);
	}

	public function testReverseChargeIsFlagged(): void {
		$xml = $this->renderer->render(InvoiceFixtures::crossBorder('AE'))->xml;
		$r = $this->reader->read($xml);
		$this->assertNotNull($r);
		$this->assertSame('0', $r['lines'][0]['vatRate']);
		$this->assertSame('1200.00', $r['lines'][0]['amount']);
		$this->assertContains('reverse_charge', $r['warnings']);
	}

	public function testUbl(): void {
		$r = $this->reader->read((string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertNotNull($r);
		$this->assertSame('ubl', $r['format']);
		$this->assertSame('2026-4711', $r['invoiceNumber']);
		$this->assertSame('2026-11-28', $r['issueDate']);
		$this->assertSame('2026-12-12', $r['dueDate']);
		$this->assertSame('Bürobedarf Nord GmbH', $r['supplierName']);
		$this->assertSame('DE123456789', $r['supplierVatId']);
		$this->assertSame('DE', $r['supplierCountry']);
		$this->assertSame('206.13', $r['total']);
		$this->assertSame([
			['amount' => '100.00', 'vatRate' => '19', 'category' => 'other', 'description' => 'Toner schwarz, Fachbuch Steuerrecht'],
			['amount' => '81.43', 'vatRate' => '7', 'category' => 'other', 'description' => 'Toner schwarz, Fachbuch Steuerrecht'],
		], $r['lines']);
		$this->assertSame([], $r['warnings']);
	}

	public function testTotalMismatchIsReported(): void {
		$xml = str_replace('206.13', '207.13', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertSame(['total_mismatch'], $this->reader->read($xml)['warnings'] ?? null);
	}

	public function testOtherContentIsIgnored(): void {
		$this->assertNull($this->reader->read(''));
		$this->assertNull($this->reader->read('just text'));
		$this->assertNull($this->reader->read('<?xml version="1.0"?><note>hi</note>'));
		$this->assertNull($this->reader->read("%PDF-1.4\n%%EOF"));
		// Plain PDF without embedded invoice
		$dompdf = new Dompdf();
		$dompdf->loadHtml('<p>Kassenbon</p>');
		$dompdf->render();
		$this->assertNull($this->reader->read((string)$dompdf->output()));
	}

	public function testDoctypeIsRejected(): void {
		$xml = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'
			. '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100">&e;</rsm:CrossIndustryInvoice>';
		$this->assertNull($this->reader->read($xml));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mail;

use OCA\Faktura\Mail\MailTexts;
use OCA\Faktura\Tests\Unit\EInvoice\InvoiceFixtures;
use PHPUnit\Framework\TestCase;

final class MailTextsTest extends TestCase {
	public function testInvoice(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice());
		self::assertSame('Rechnung RE-2026-0001 von Muster IT e.U.', $texts['subject']);
		self::assertStringContainsString('unsere Rechnung RE-2026-0001 vom 09.12.2026 über 1.980,00 €.', $texts['body']);
		self::assertStringContainsString('bis 23.12.2026', $texts['body']);
		self::assertStringContainsString('ZUGFeRD', $texts['body']);
		self::assertStringEndsWith("Mit freundlichen Grüßen\nMuster IT e.U.", $texts['body']);
	}

	public function testCreditNoteIsNoGutschriftAndReferencesInvoice(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice('credit_note'));
		self::assertStringStartsWith('Rechnungskorrektur RK-2026-0001', $texts['subject']);
		self::assertStringContainsString('Rechnung RE-2026-0001', $texts['body']);
		self::assertStringNotContainsString('Gutschrift', $texts['subject'] . $texts['body']);
	}

	public function testXrechnungAndEnglish(): void {
		self::assertStringContainsString('XRechnung', MailTexts::suggest(InvoiceFixtures::invoice(), true)['body']);
		$en = MailTexts::suggest(InvoiceFixtures::invoice('invoice', ['language' => 'en']));
		self::assertSame('Invoice RE-2026-0001 from Muster IT e.U.', $en['subject']);
		self::assertStringContainsString('€ 1,980.00', $en['body']);
	}

	public function testOwnTextReplacesTheGermanOneOnly(): void {
		$own = "Hallo {customer},\n\nRechnung {number} vom {date} über {amount}, fällig {due}.\n{company}";
		self::assertSame("Hallo Kunde GmbH,\n\nRechnung RE-2026-0001 vom 09.12.2026 über 1.980,00 €, fällig 23.12.2026.\nMuster IT e.U.", MailTexts::suggest(InvoiceFixtures::invoice(), false, $own)['body']);
		self::assertStringContainsString('please find attached', MailTexts::suggest(InvoiceFixtures::invoice('invoice', ['language' => 'en']), false, $own)['body']);
		$quote = InvoiceFixtures::invoice('quote', ['number' => '', 'dueDate' => null, 'validUntil' => new \DateTimeImmutable('2027-01-08')]);
		self::assertSame('unser Angebot vom 09.12.2026, gültig bis 08.01.2027', MailTexts::suggest($quote, false, 'unser Angebot {number} vom {date}, gültig bis {valid}')['body']);
		self::assertStringContainsString('Es ist gültig bis 08.01.2027.', MailTexts::suggest($quote)['body']);
	}

	public function testExampleHasNoEmptyPlaceholders(): void {
		self::assertStringContainsString('unsere Rechnung {number} vom {date} über {amount}. Bitte überweisen Sie den Betrag bis {due}.', MailTexts::example('invoice'));
		self::assertStringNotContainsString('%', MailTexts::example('invoice') . MailTexts::example('quote'));
	}

	public function testQuoteWithoutNumberYet(): void {
		$texts = MailTexts::suggest(InvoiceFixtures::invoice('quote', ['number' => '', 'dueDate' => null]));
		self::assertSame('Angebot von Muster IT e.U.', $texts['subject']);
		self::assertStringContainsString('unser Angebot vom 09.12.2026', $texts['body']);
		self::assertStringNotContainsString('ZUGFeRD', $texts['body']);
	}
}

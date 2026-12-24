<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\PdfTexts;

/**
 * Suggested subject and body for sending a document, in the document's
 * language. The user can edit both before sending.
 */
final class MailTexts {
	private const TEXTS = [
		'de' => [
			'subject' => '%s von %s',
			'greeting' => 'Sehr geehrte Damen und Herren,',
			'invoice' => 'anbei erhalten Sie unsere Rechnung%s vom %s über %s.',
			'invoice_due' => 'Bitte überweisen Sie den Betrag bis %s.',
			'credit_note' => 'anbei erhalten Sie unsere Rechnungskorrektur%s vom %s über %s.',
			'credit_note_ref' => 'Sie bezieht sich auf die Rechnung %s.',
			'quote' => 'anbei erhalten Sie unser Angebot%s vom %s über %s.',
			'order_confirmation' => 'vielen Dank für Ihren Auftrag. Anbei erhalten Sie unsere Auftragsbestätigung%s vom %s über %s.',
			'delivery_note' => 'anbei erhalten Sie unseren Lieferschein%s vom %s.',
			'prepayment' => 'anbei erhalten Sie unsere Anzahlungsrechnung%s vom %s über %s.',
			'quote_valid' => 'Es ist gültig bis %s.',
			'einvoice' => 'Die Rechnung ist eine elektronische Rechnung: Die strukturierten Daten (%s) sind in der PDF-Datei enthalten bzw. beigefügt.',
			'questions' => 'Bei Fragen stehen wir Ihnen gerne zur Verfügung.',
			'closing' => 'Mit freundlichen Grüßen',
		],
		'en' => [
			'subject' => '%s from %s',
			'greeting' => 'Dear Sir or Madam,',
			'invoice' => 'please find attached our invoice%s of %s for %s.',
			'invoice_due' => 'Please transfer the amount by %s.',
			'credit_note' => 'please find attached our credit note%s of %s for %s.',
			'credit_note_ref' => 'It refers to invoice %s.',
			'quote' => 'please find attached our quote%s of %s for %s.',
			'order_confirmation' => 'thank you for your order. Please find attached our order confirmation%s of %s for %s.',
			'delivery_note' => 'please find attached our delivery note%s of %s.',
			'prepayment' => 'please find attached our down payment invoice%s of %s for %s.',
			'quote_valid' => 'It is valid until %s.',
			'einvoice' => 'This is an electronic invoice: the structured data (%s) is embedded in the PDF file or attached.',
			'questions' => 'Please do not hesitate to contact us if you have any questions.',
			'closing' => 'Kind regards',
		],
	];

	/** Placeholders of a text entered by the company */
	private const PLACEHOLDERS = ['{number}', '{date}', '{amount}', '{due}', '{valid}', '{customer}', '{company}'];

	/** The built-in German text with placeholders, as a start for an own one */
	public static function example(string $type): string {
		$t = self::TEXTS['de'];
		$paragraph = sprintf($t[$type], ' {number}', '{date}', '{amount}');
		if ($type === 'invoice') {
			$paragraph .= ' ' . sprintf($t['invoice_due'], '{due}');
		}
		return implode("\n", [$t['greeting'], '', $paragraph, '', $t['questions'], '', $t['closing'], '{company}']);
	}

	/**
	 * @param string $own text of the company for this type of document, replaces the built-in German one
	 * @return array{subject: string, body: string}
	 */
	public static function suggest(InvoiceData $d, bool $xrechnung = false, string $own = ''): array {
		$language = $d->language === 'en' ? 'en' : 'de';
		$t = self::TEXTS[$language];
		$titles = PdfTexts::texts($language);
		$f = new Formatter($language);
		$seller = (string)($d->seller['name'] ?? '');

		$type = isset($t[$d->type]) ? $d->type : 'invoice';
		// Draft quotes have no number yet; it is assigned when they are sent
		$number = $d->number !== '' ? ' ' . $d->number : '';
		$paragraph = sprintf($t[$d->prepayment ? 'prepayment' : $type], $number, $f->date($d->issueDate), $f->money($d->grossTotal));
		if ($type === 'invoice' && $d->dueDate !== null) {
			$paragraph .= ' ' . sprintf($t['invoice_due'], $f->date($d->dueDate));
		}
		if ($type === 'quote' && $d->validUntil !== null) {
			$paragraph .= ' ' . sprintf($t['quote_valid'], $f->date($d->validUntil));
		}
		if ($type === 'credit_note' && $d->referencedNumber !== null) {
			$paragraph .= ' ' . sprintf($t['credit_note_ref'], $d->referencedNumber);
		}

		$body = [$t['greeting'], '', $paragraph];
		if (in_array($type, ['invoice', 'credit_note'], true)) {
			$body[] = '';
			$body[] = sprintf($t['einvoice'], $xrechnung ? 'XRechnung' : 'ZUGFeRD');
		}
		array_push($body, '', $t['questions'], '', $t['closing'], $seller);

		return [
			'subject' => sprintf($t['subject'], $titles[$d->prepayment ? 'prepayment' : $type] . $number, $seller),
			'body' => $own !== '' && $language === 'de' ? self::fill($own, $d, $f) : implode("\n", $body),
		];
	}

	private static function fill(string $text, InvoiceData $d, Formatter $f): string {
		$filled = strtr($text, array_combine(self::PLACEHOLDERS, [
			$d->number,
			$f->date($d->issueDate),
			$f->money($d->grossTotal),
			$d->dueDate !== null ? $f->date($d->dueDate) : '',
			$d->validUntil !== null ? $f->date($d->validUntil) : '',
			(string)($d->buyer['name'] ?? ''),
			(string)($d->seller['name'] ?? ''),
		]));
		// A draft quote has no number yet, and not every quote ends
		return (string)preg_replace(['/(?<=\S) {2,}(?=\S)/', '/ +$/m'], [' ', ''], $filled);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;

/**
 * Texts a company uses again and again: around the items of new invoices and
 * quotes, and in the e-mails that send them. They are German like most
 * documents; documents in English keep the built-in texts.
 */
final class DocumentTexts {
	public const KEYS = ['invoiceIntro', 'invoiceOutro', 'invoiceMail', 'quoteIntro', 'quoteOutro', 'quoteMail'];

	/** @return array<string, string> all keys, empty if not set */
	public static function of(Company $company): array {
		$stored = json_decode((string)$company->getDocumentTexts(), true);
		$texts = [];
		foreach (self::KEYS as $key) {
			$texts[$key] = is_string($stored[$key] ?? null) ? $stored[$key] : '';
		}
		return $texts;
	}

	/**
	 * Fills the texts of a new document that the input does not mention.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function withDefaults(Company $company, string $type, array $input): array {
		if (!in_array($type, ['invoice', 'quote'], true) || ($input['language'] ?? 'de') !== 'de') {
			return $input;
		}
		$texts = self::of($company);
		return $input + ['introText' => $texts[$type . 'Intro'], 'outroText' => $texts[$type . 'Outro']];
	}

	/**
	 * A document made from a quote: the default texts of quotes ("thank you
	 * for your enquiry") become those of invoices, or go away in the other
	 * papers. Own texts stay.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function fromQuote(Company $company, array $input): array {
		$texts = self::of($company);
		foreach (['introText' => 'Intro', 'outroText' => 'Outro'] as $field => $key) {
			if ($texts['quote' . $key] !== '' && ($input[$field] ?? null) === $texts['quote' . $key]) {
				$input[$field] = $input['type'] === 'invoice' ? $texts['invoice' . $key] : '';
			}
		}
		return $input;
	}
}

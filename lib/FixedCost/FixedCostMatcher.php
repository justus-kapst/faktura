<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\FixedCost;

use OCA\Faktura\Db\FixedCost;
use OCA\Faktura\Inbox\InboxRules;

/**
 * Finds the fixed cost a receipt, a mail or a bank debit belongs to.
 *
 * A fixed cost is recognised by the supplier's VAT ID, its IBAN (debits) or
 * one of its texts ("A1 Telekom", "/postwerkstatt/"), which are looked for
 * in the supplier name, file name, mail sender and subject and the text of
 * the PDF. Texts work like the receipt inbox rules: case-insensitive
 * "contains", /…/ is a regular expression. When more than one fixed cost
 * fits, the amount decides; when that does not settle it, none is taken,
 * so that a receipt is never attached to the wrong contract.
 */
final class FixedCostMatcher {
	/**
	 * @param list<FixedCost> $candidates active fixed costs of the company
	 * @param list<string> $texts supplier name, file name, mail sender/subject, PDF text
	 * @param ?int $amount gross amount in cents, if known
	 */
	public static function forReceipt(array $candidates, ?string $vatId, array $texts, ?int $amount): ?FixedCost {
		$vatId = self::normalizeVatId($vatId);
		$found = [];
		foreach ($candidates as $fc) {
			if ($vatId !== null && self::normalizeVatId($fc->getSupplierVatId()) === $vatId) {
				$found[] = $fc;
				continue;
			}
			if (self::textMatches($fc, $texts)) {
				$found[] = $fc;
			}
		}
		return self::decide($found, $amount);
	}

	/**
	 * @param list<FixedCost> $candidates
	 * @param int $amount money out, positive cents
	 */
	public static function forDebit(array $candidates, ?string $iban, ?string $name, ?string $remittance, int $amount): ?FixedCost {
		$iban = self::normalizeIban($iban);
		$found = [];
		foreach ($candidates as $fc) {
			$own = self::normalizeIban($fc->getCounterpartyIban());
			if ($own !== null && $iban !== null) {
				// An IBAN on both sides decides on its own
				if ($own === $iban) {
					$found[] = $fc;
				}
				continue;
			}
			if (self::textMatches($fc, array_filter([$name, $remittance]))) {
				$found[] = $fc;
			}
		}
		$fc = self::decide($found, $amount);
		// A debit must have the amount of the contract, unless it varies
		if ($fc !== null && !$fc->getVariableAmount() && $fc->getGrossTotal() !== $amount) {
			return null;
		}
		return $fc;
	}

	/** @param list<string> $texts */
	public static function textMatches(FixedCost $fc, array $texts): bool {
		$conditions = $fc->matchTexts();
		if ($conditions === [] && mb_strlen(trim($fc->getSupplierName())) >= 3) {
			$conditions = [$fc->getSupplierName()];
		}
		foreach ($conditions as $condition) {
			foreach ($texts as $text) {
				if ($text !== null && $text !== '' && InboxRules::matches($condition, $text)) {
					return true;
				}
			}
		}
		return false;
	}

	/** @param list<FixedCost> $found */
	private static function decide(array $found, ?int $amount): ?FixedCost {
		if (count($found) <= 1) {
			return $found[0] ?? null;
		}
		if ($amount === null) {
			return null;
		}
		$same = array_values(array_filter($found, static fn (FixedCost $fc) => $fc->getGrossTotal() === $amount));
		return count($same) === 1 ? $same[0] : null;
	}

	public static function normalizeVatId(?string $vatId): ?string {
		$v = strtoupper((string)preg_replace('/[\s.\-]/', '', (string)$vatId));
		return $v !== '' ? $v : null;
	}

	public static function normalizeIban(?string $iban): ?string {
		$v = strtoupper((string)preg_replace('/\s+/', '', (string)$iban));
		return $v !== '' ? $v : null;
	}
}

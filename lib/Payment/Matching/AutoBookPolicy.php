<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

/**
 * Rules for booking payments from the automatic bank sync without anyone
 * looking at them. Stricter and easier to explain than the score of
 * PaymentMatcher, because nobody confirms the result:
 *
 * 1. The number of exactly one open invoice is in the payment reference
 *    (references, end-to-end id):
 *    - amount equals the open amount: booked;
 *    - amount equals the open amount less the agreed cash discount, paid in
 *      time: booked with the discount;
 *    - amount is lower and the full number (with prefix) was found:
 *      booked as partial payment; a number without letters ("1001") may
 *      be anything, so the payer has to fit as well;
 *    - more than the open amount: left for review.
 * 2. The numbers of several open invoices are in the reference and their
 *    open amounts add up to the amount exactly: booked on all of them.
 *    Several numbers without that sum: left for review.
 * 3. No invoice number, also none of a paid or corrected invoice (the
 *    customer may have paid twice): exactly one open invoice has exactly this open
 *    amount (or less the cash discount, paid in time) and belongs to the payer (IBAN known for the customer or the
 *    payer's name matches the customer's): booked.
 *
 * If a paid or corrected invoice is named besides an open one, only the
 * exact amounts of 1 and 2 are booked.
 *
 * Everything else stays open for review in the bank view. Booked entries
 * are marked "automatically" and can be undone there.
 */
final class AutoBookPolicy {
	public const RULE_NUMBER = 'number';
	public const RULE_PARTIAL = 'number_partial';
	public const RULE_COMBINED = 'combined';
	public const RULE_CUSTOMER_AMOUNT = 'customer_amount';

	/**
	 * @return ?array{proposal: MatchProposal, rule: string} null = leave for review
	 */
	public static function decide(MatchResult $result): ?array {
		if ($result->transaction->amount->isZero()) {
			return null;
		}
		$byNumber = [];
		$combined = null;
		$customerExact = [];
		$exact = static fn (array $reasons): bool => array_intersect(['amount_exact', 'amount_discount'], $reasons) !== [];
		foreach ($result->proposals as $proposal) {
			$reasons = $proposal->reasons;
			if (in_array('combined', $reasons, true)) {
				$combined = $proposal;
				continue;
			}
			if (in_array('number', $reasons, true) || in_array('number_digits', $reasons, true)) {
				$byNumber[] = $proposal;
			} elseif ($exact($reasons) && (in_array('iban', $reasons, true) || in_array('name', $reasons, true))) {
				$customerExact[] = $proposal;
			}
		}
		if (count($byNumber) === 1) {
			$p = $byNumber[0];
			if ($exact($p->reasons)) {
				return ['proposal' => $p, 'rule' => self::RULE_NUMBER];
			}
			if (!$result->namesOther && in_array('amount_partial', $p->reasons, true) && in_array('number', $p->reasons, true)
				&& (preg_match('/\pL/u', $p->allocations[0]->item->documentNumber) === 1 || array_intersect(['iban', 'name'], $p->reasons) !== [])) {
				return ['proposal' => $p, 'rule' => self::RULE_PARTIAL];
			}
			return null;
		}
		if (count($byNumber) > 1) {
			return $combined !== null ? ['proposal' => $combined, 'rule' => self::RULE_COMBINED] : null;
		}
		if (!$result->namesOther && count($customerExact) === 1) {
			return ['proposal' => $customerExact[0], 'rule' => self::RULE_CUSTOMER_AMOUNT];
		}
		return null;
	}
}

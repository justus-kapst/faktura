<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

/** Payment terms (BT-20) of an invoice, the same text in CII and UBL. */
final class PaymentTerms {
	public static function text(InvoiceData $d, bool $xrechnung = false): ?string {
		if ($d->type !== 'invoice' || $d->dueDate === null) {
			return null;
		}
		$en = $d->language === 'en';
		$due = $d->dueDate->format($en ? 'Y-m-d' : 'd.m.Y');
		if (is_array($d->buyer['sepa_direct_debit'] ?? null)) {
			return sprintf($en ? 'Collected by SEPA direct debit when due (%s).' : 'Einzug per SEPA-Lastschrift bei Fälligkeit (%s).', $due);
		}
		$days = (int)$d->issueDate->diff($d->dueDate)->format('%r%a');
		$text = sprintf($en ? 'Payable within %d days without deduction (due %s).' : 'Zahlbar innerhalb von %d Tagen ohne Abzug (fällig am %s).', $days, $due);
		if ($d->cashDiscount === null) {
			return $text;
		}
		$c = $d->cashDiscount;
		if ($xrechnung) {
			// Structured form that XRechnung requires (BR-DE-18): one line per discount, percentage with two decimals
			return sprintf("#SKONTO#TAGE=%d#PROZENT=%s#\n%s", $c['days'], self::percent($c['percent']), $text);
		}
		$until = $c['until']->format($en ? 'Y-m-d' : 'd.m.Y');
		$percent = $en ? $c['percent'] : str_replace('.', ',', $c['percent']);
		return sprintf($en ? '%s %% cash discount if paid within %d days (by %s). ' : '%s %% Skonto bei Zahlung innerhalb von %d Tagen (bis %s). ', $percent, $c['days'], $until) . $text;
	}

	private static function percent(string $percent): string {
		return number_format(round((float)$percent, 2), 2, '.', '');
	}
}

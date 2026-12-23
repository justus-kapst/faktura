<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\CashBook;

/** Kinds of cash book entries. */
final class CashTypes {
	/** Cash payment of an invoice, or refund of a credit note */
	public const PAYMENT = 'payment';
	/** Booked expense paid in cash */
	public const EXPENSE = 'expense';
	/**
	 * Input of a purchase that is paid back (a supplier, or an employee with
	 * money left over): recorded as EXPENSE with the amount coming in
	 */
	public const REFUND = 'refund';
	/** Cash taken without an invoice: a single sale or the takings of a day */
	public const INCOME = 'income';
	public const PRIVATE_DEPOSIT = 'private_deposit';
	public const PRIVATE_WITHDRAWAL = 'private_withdrawal';
	/** Money fetched from the bank account into the cash box */
	public const FROM_BANK = 'from_bank';
	/** Cash taken to the bank account */
	public const TO_BANK = 'to_bank';
	/** Difference found by a cash count */
	public const DIFFERENCE = 'difference';

	/** Entries made by hand => direction (1 = into the cash box) */
	public const MANUAL = [
		self::PRIVATE_DEPOSIT => 1,
		self::PRIVATE_WITHDRAWAL => -1,
		self::FROM_BANK => 1,
		self::TO_BANK => -1,
	];

	/** Entries that need no other receipt than an own one (Eigenbeleg) */
	public const VOUCHER = [self::INCOME, self::PRIVATE_DEPOSIT, self::PRIVATE_WITHDRAWAL, self::FROM_BANK, self::TO_BANK, self::DIFFERENCE];

	/** German labels for the PDF and as default booking text */
	public const LABELS = [
		self::PAYMENT => 'Zahlung',
		self::EXPENSE => 'Ausgabe',
		self::INCOME => 'Bareinnahme',
		self::PRIVATE_DEPOSIT => 'Privateinlage',
		self::PRIVATE_WITHDRAWAL => 'Privatentnahme',
		self::FROM_BANK => 'Abhebung von der Bank',
		self::TO_BANK => 'Einzahlung auf die Bank',
		self::DIFFERENCE => 'Kassendifferenz',
	];

	/** @param string $direction column of the entry, "in" or "out" */
	public static function label(string $type, string $direction): string {
		return $type === self::EXPENSE && $direction === 'in' ? 'Erstattung' : self::LABELS[$type] ?? $type;
	}
}

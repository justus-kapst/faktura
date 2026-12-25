<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense;

/**
 * Expense categories: stable keys, mapped to the tax form fields by the
 * country modules (see docs/phase2-expenses.md).
 */
final class ExpenseCategories {
	/** key => [German label, English label] */
	public const LABELS = [
		'goods' => ['Waren, Rohstoffe, Hilfsstoffe', 'Goods and materials'],
		'subcontractors' => ['Fremdleistungen, Fremdpersonal', 'Subcontractors'],
		'staff' => ['Personal', 'Staff'],
		'depreciation' => ['Abschreibungen (AfA)', 'Depreciation'],
		'low_value_assets' => ['Geringwertige Wirtschaftsgüter', 'Low-value assets'],
		'maintenance' => ['Instandhaltung Gebäude', 'Building maintenance'],
		'travel' => ['Reise- und Fahrtkosten', 'Travel'],
		'vehicle' => ['Kfz-Kosten', 'Vehicle costs'],
		'rent' => ['Miete, Pacht, Leasing', 'Rent and leasing'],
		'commissions_licences' => ['Provisionen, Lizenzen', 'Commissions and licences'],
		'advertising' => ['Werbung', 'Advertising'],
		'entertainment' => ['Bewirtung', 'Business entertainment'],
		'interest' => ['Zinsen', 'Interest'],
		'social_insurance' => ['Eigene Pflichtversicherung', 'Own social insurance'],
		'office' => ['Büro, EDV, Arbeitsmittel', 'Office, IT, equipment'],
		'telecom' => ['Telefon, Internet', 'Phone and internet'],
		'insurance' => ['Versicherungen', 'Insurance'],
		'fees' => ['Gebühren, Beiträge', 'Fees and memberships'],
		'other' => ['Sonstige Betriebsausgaben', 'Other expenses'],
	];

	/** Lines of the cash-basis summary that come from the asset register and cannot be chosen */
	private const REGISTER_LABELS = [
		'depreciation_declining' => ['Degressive Abschreibungen', 'Declining-balance depreciation'],
		'asset_book_value' => ['Restbuchwerte ausgeschiedener Anlagegüter', 'Book value of assets disposed of'],
	];

	public static function has(string $key): bool {
		return isset(self::LABELS[$key]);
	}

	public static function label(string $key, string $language = 'de'): string {
		return (self::LABELS + self::REGISTER_LABELS)[$key][$language === 'en' ? 1 : 0] ?? $key;
	}
}

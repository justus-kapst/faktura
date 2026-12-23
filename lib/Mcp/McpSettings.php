<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use OCA\Faktura\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Admin settings of the MCP server: on/off and which tool groups are
 * offered. The server itself is off until an admin switches it on. Once on,
 * only reading and creating drafts is enabled by default; anything that
 * issues, sends, books or deletes has to be switched on by an admin.
 */
class McpSettings {
	public const KEY_ENABLED = 'mcp_enabled';
	public const KEY_GROUPS = 'mcp_groups';

	/** Group key => [label, description, enabled by default]; order = display order */
	public const GROUPS = [
		'read' => ['Read data', 'Companies, customers, articles, quotes, invoices, credit notes, payments, open items, reminders, revenue, expenses, VAT and cash-basis reports.', true],
		'drafts' => ['Create drafts', 'Create and edit drafts of quotes and invoices, check them, turn a quote into an invoice draft. Nothing is issued or sent.', true],
		'documents' => ['Issue and cancel documents', 'Finalize invoices and credit notes (assigns the number, cannot be undone), cancel invoices with a credit note, set quote status, delete drafts.', false],
		'mail' => ['Send e-mails', 'Send invoices, quotes and reminders to customers by e-mail.', false],
		'payments' => ['Payments and reminders', 'Record and delete payments, issue reminders (dunning).', false],
		'cash_book' => ['Cash book', 'List the entries and the balance, record cash income, purchases, private deposits and withdrawals and transfers from and to the bank, correct and reverse entries, record cash counts, get PDF and CSV files. A purchase is booked as an expense, and receipts are taken from Nextcloud Files. Entries of payments and expenses can only be reversed if their group is enabled too. Starting the book and closing a month stay in the app.', false],
		'master_data' => ['Customers and articles', 'Create, change, archive and delete customers and articles, check VAT IDs with VIES.', false],
		'expenses' => ['Expenses', 'Create, change, book, reverse and delete expenses, travel allowances, receipt import from Nextcloud Files.', false],
		'inbox' => ['Receipt inbox', 'Mailboxes and folders checked for incoming invoices: list, set up, change, delete and check them now.', false],
		'recurring' => ['Recurring invoices', 'Create, change and delete schedules of recurring invoices.', false],
		'bank' => ['Bank', 'Bank accounts, bank statement import, matching transactions to invoices.', false],
		'sepa' => ['SEPA direct debit', 'SEPA mandates and direct debit runs (pain.008).', false],
		'exports' => ['Exports', 'E-invoice XML (ZUGFeRD/XRechnung, ebInterface, UBL/Peppol), accounting exports (DATEV, RZL), cash-basis CSV.', false],
		'backup' => ['Backup', 'Backup export of a company: settings of the automatic backup, back up now, list and check stored backups.', false],
		'settings' => ['Company settings', 'Change company data, design, dunning and accounting settings, members and roles.', false],
	];

	public function __construct(
		private IAppConfig $config,
	) {
	}

	public function isEnabled(): bool {
		return $this->config->getValueBool(Application::APP_ID, self::KEY_ENABLED, false);
	}

	/** @return list<string> */
	public function enabledGroups(): array {
		$stored = $this->config->getValueString(Application::APP_ID, self::KEY_GROUPS, '');
		$groups = $stored === '' ? null : json_decode($stored, true);
		if (!is_array($groups)) {
			return self::defaultGroups();
		}
		return array_values(array_intersect(array_keys(self::GROUPS), $groups));
	}

	public function isGroupEnabled(string $group): bool {
		return in_array($group, $this->enabledGroups(), true);
	}

	/** @param list<string> $groups */
	public function save(bool $enabled, array $groups): void {
		$this->config->setValueBool(Application::APP_ID, self::KEY_ENABLED, $enabled);
		$valid = array_values(array_intersect(array_keys(self::GROUPS), $groups));
		$this->config->setValueString(Application::APP_ID, self::KEY_GROUPS, json_encode($valid, JSON_THROW_ON_ERROR));
	}

	/** @return list<string> */
	public static function defaultGroups(): array {
		return array_keys(array_filter(self::GROUPS, static fn (array $g): bool => $g[2]));
	}
}

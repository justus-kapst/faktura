<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Inbox\InboxSettings;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Service\InboxService;

/**
 * Receipt inbox: IMAP mailboxes and Files folders that are checked for
 * incoming invoices, which become expense drafts. Changing sources needs
 * the owner role, as in the settings page.
 */
class InboxTools implements ToolProvider {
	public function __construct(
		private InboxService $inbox,
	) {
	}

	public function tools(): array {
		$id = ['id' => Schema::int('ID of the inbox source')];
		$settings = ['type' => 'object', 'description' => 'Settings of the source; see get_inbox_defaults for all keys and defaults. IMAP: host, port, security (ssl, starttls, none), username, mailbox, onlyUnread, maxAgeDays, rules, markSeen, moveTo, … Folder: path (in Nextcloud Files), recursive, filenameFilter, afterImport (keep, move), moveTo. Both: fileTypes (pdf, xml, image), notify.'];
		$source = [
			'name' => Schema::string('Name of the source'),
			'enabled' => Schema::bool('Checked automatically'),
			'intervalMinutes' => Schema::int('Check interval in minutes'),
			'settings' => $settings,
			'password' => Schema::string('IMAP password (stored encrypted); leave out to keep the stored one'),
		];
		return [
			new Tool('list_inbox_sources', 'inbox', 'List receipt inbox sources',
				'Mailboxes and folders checked for incoming invoices, with last run and errors.', Schema::company(),
				fn (Args $a, string $u) => $this->inbox->list($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('get_inbox_defaults', 'inbox', 'Get inbox source defaults',
				'Default settings of a new IMAP or folder source.',
				Schema::company(['type' => Schema::string('Type of source', InboxSettings::TYPES)], ['type']),
				fn (Args $a, string $u) => $this->inbox->defaults($u, $a->companyId(), $a->string('type')),
				readOnly: true, idempotent: true),
			new Tool('list_inbox_items', 'inbox', 'List imported inbox items',
				'The latest 50 files a source has seen: imported as expense draft, skipped or failed.', Schema::company($id, ['id']),
				fn (Args $a, string $u) => $this->inbox->items($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('test_inbox_mailbox', 'inbox', 'Test IMAP login',
				'Tries the IMAP login with the given settings and lists the mailbox folders. Without password the stored one of source "id" is used.',
				Schema::company(['settings' => $settings, 'password' => Schema::string('IMAP password'), 'id' => Schema::int('Existing source whose stored password to use')], ['settings']),
				fn (Args $a, string $u) => $this->inbox->testMailbox($u, $a->companyId(), $a->array('settings'), (string)$a->optString('password'), $a->optInt('id')),
				readOnly: true, idempotent: true),
			new Tool('create_inbox_source', 'inbox', 'Create inbox source',
				'Adds an IMAP mailbox or a Files folder to the receipt inbox (owners only).',
				Schema::company(['type' => Schema::string('Type of source', InboxSettings::TYPES)] + $source, ['type', 'name', 'settings']),
				fn (Args $a, string $u) => $this->inbox->create($u, $a->companyId(), $a->input())),
			new Tool('update_inbox_source', 'inbox', 'Update inbox source',
				'Changes a source; only the given fields change. Other members may only pause or resume it.',
				Schema::company($id + $source, ['id']),
				fn (Args $a, string $u) => $this->inbox->update($u, $a->companyId(), $a->int('id'), $a->input()),
				idempotent: true),
			new Tool('delete_inbox_source', 'inbox', 'Delete inbox source',
				'Removes a source. Expense drafts it created stay.', Schema::company($id, ['id']),
				function (Args $a, string $u): array {
					$this->inbox->delete($u, $a->companyId(), $a->int('id'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),
			new Tool('run_inbox_source', 'inbox', 'Check inbox source now',
				'Checks a source now and creates expense drafts from new invoices. With rescan the position in the mailbox and failed items are forgotten.',
				Schema::company($id + ['rescan' => Schema::bool('Start from the beginning')], ['id']),
				fn (Args $a, string $u) => $this->inbox->runNow($u, $a->companyId(), $a->int('id'), $a->bool('rescan'))),
		];
	}
}

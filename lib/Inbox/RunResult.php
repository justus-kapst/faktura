<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

/** Counters of one run of a source. */
final class RunResult {
	public int $checked = 0;
	public int $imported = 0;
	public int $duplicates = 0;
	public int $failed = 0;
	/** more mails or files were waiting than one run takes */
	public bool $more = false;
	/** an attachment is still claimed by another run */
	public bool $blocked = false;
	/** @var list<int> ids of the drafts created */
	public array $expenseIds = [];

	/** @return array<string, int|bool> */
	public function toArray(): array {
		return [
			'checked' => $this->checked,
			'imported' => $this->imported,
			'duplicates' => $this->duplicates,
			'failed' => $this->failed,
			'more' => $this->more,
		];
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\InboxItem;
use OCA\Faktura\Db\InboxItemMapper;
use OCA\Faktura\Db\InboxSource;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;

/**
 * Books each taken attachment or file in faktura_inbox_items. The item is
 * inserted BEFORE the draft is created: its unique key makes a second run
 * at the same time (cron and "check now") skip it instead of importing it
 * twice.
 *
 * It is "running" until the draft exists. An item that stays so belongs to a
 * run that died (out of memory, killed, restarted); recover() sorts it out.
 */
class ItemRecorder {
	/** An import that has been running for so long has died */
	private const DEAD_AFTER = 600;

	public function __construct(
		private InboxItemMapper $items,
		private ExpenseMapper $expenses,
		private ITimeFactory $time,
	) {
	}

	public function seen(InboxSource $source, string $key): bool {
		return !in_array($this->status($source, $key), [null, InboxItem::RETRY], true);
	}

	public function status(InboxSource $source, string $key): ?string {
		return $this->items->status((int)$source->getId(), $key);
	}

	/**
	 * Sorts out what a run that died left behind; called at the start of a
	 * run, while the source is locked. With a draft the item is done, else it
	 * is tried once more. If that run dies too, a later one lists the item as
	 * failed and goes on with the others. Until then (DEAD_AFTER each time)
	 * the source waits.
	 *
	 * @return list<string> keys of items whose draft exists
	 */
	public function recover(InboxSource $source, RunResult $result): array {
		$done = [];
		foreach ($this->items->findUnfinished($source->getCompanyId(), (int)$source->getId(), $this->time->getTime() - self::DEAD_AFTER) as $item) {
			// The key of a folder's file, or the message of a mail attachment (see stored())
			$file = preg_match('/\bfile:(\d+)/', $item->getItemKey() . ' ' . $item->getMessage(), $m) === 1 ? (int)$m[1] : null;
			$expense = $file !== null ? $this->expenses->findBySourceFile($source->getCompanyId(), $file) : null;
			if ($expense !== null) {
				$this->imported($item, $expense);
				$done[] = $item->getItemKey();
			} elseif (str_starts_with((string)$item->getMessage(), 'again')) {
				$this->failed($item, 'died');
				$result->failed++;
			} else {
				$item->setStatus(InboxItem::RETRY);
				$this->items->update($item);
			}
		}
		return $done;
	}

	/** Notes the stored file of a mail attachment, so recover() finds its draft. */
	public function stored(InboxItem $item, int $fileId): void {
		$item->setMessage(trim($item->getMessage() . ' file:' . $fileId));
		$this->items->update($item);
	}

	/** A mail that could not be read before has been read now, or is gone. */
	public function forgetRetry(InboxSource $source, string $key): void {
		$this->items->deleteRetry((int)$source->getId(), $key);
	}

	/** What waits for a second try, but was not found by a complete check. */
	public function failLeftRetries(InboxSource $source): int {
		return $this->items->failRetries((int)$source->getId());
	}

	public function isDuplicateContent(InboxSource $source, string $hash): bool {
		return $this->items->hashImported($source->getCompanyId(), $hash);
	}

	/**
	 * @param array{sender?: string, subject?: string} $mail
	 * @return InboxItem|null null when another run has taken the key meanwhile
	 */
	public function claim(InboxSource $source, string $key, ?string $hash, string $fileName, string $status, array $mail = [], ?string $message = null): ?InboxItem {
		$item = new InboxItem();
		$item->setCompanyId($source->getCompanyId());
		$item->setSourceId((int)$source->getId());
		$item->setItemKey($key);
		$item->setFileHash($hash);
		$item->setFileName(mb_substr($fileName, 0, 255));
		$item->setStatus($status);
		$item->setSender(isset($mail['sender']) ? mb_substr($mail['sender'], 0, 255) : null);
		$item->setSubject(isset($mail['subject']) ? mb_substr($mail['subject'], 0, 255) : null);
		$item->setMessage($message !== null ? mb_substr($message, 0, 255) : null);
		$item->setCreatedAt($this->time->getTime());
		try {
			return $this->items->insert($item);
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return $this->items->takeRetry((int)$source->getId(), $key, $status, $status === InboxItem::RUNNING ? 'again' : $message, $this->time->getTime());
			}
			throw $e;
		}
	}

	public function imported(InboxItem $item, ?int $expenseId): void {
		$item->setStatus(InboxItem::IMPORTED);
		$item->setMessage(null);
		$item->setExpenseId($expenseId);
		$this->items->update($item);
	}

	public function failed(InboxItem $item, string $message): void {
		$item->setStatus(InboxItem::FAILED);
		$item->setMessage(mb_substr($message, 0, 255));
		$this->items->update($item);
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Db\InboxItem;
use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\Mime\Attachment;
use OCA\Faktura\Inbox\Mime\MailHeaders;
use OCA\Faktura\Inbox\Mime\MimeParser;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\FixedCostService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * One run of a mailbox source:
 *
 * 1. search the folder for mails since the last run (UID above the last
 *    one seen, not older than maxAgeDays, optionally only unread ones),
 * 2. fetch only the headers and apply the rules,
 * 3. download matching mails, store their PDF / e-invoice / image
 *    attachments in the owner's files and create expense drafts,
 * 4. info mails of fixed costs whose receipts come from a portal (no
 *    attachment, possibly matching no rule) become a reminder to fetch
 *    the invoice,
 * 5. mark, flag or move the mails as configured.
 *
 * Mails are fetched with BODY.PEEK, so checking never marks a mail as read
 * by itself.
 */
class MailboxImporter {
	public function __construct(
		private ImapConnector $connector,
		private ExpenseImportService $imports,
		private ItemRecorder $items,
		private FixedCostService $fixedCosts,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed> $s normalized settings
	 * @param array<string, mixed> $state uidValidity and lastUid of the previous run
	 * @param callable(MailHeaders): string $note text for the draft's note
	 * @param RunResult $result filled along the way, so it is right even if the run ends with an exception
	 * @return array<string, mixed> new state
	 */
	public function run(InboxSource $source, array $s, string $password, array $state, callable $note, RunResult $result): array {
		$client = $this->connector->connect($s, $password);
		try {
			return $this->runWith($client, $source, $s, $state, $note, $result);
		} finally {
			$client->logout();
		}
	}

	/**
	 * @param array<string, mixed> $s
	 * @param array<string, mixed> $state
	 * @param callable(MailHeaders): string $note
	 * @return array<string, mixed>
	 */
	public function runWith(ImapClient $client, InboxSource $source, array $s, array $state, callable $note, RunResult $result): array {
		$this->items->recover($source, $result);
		$box = $client->select((string)$s['mailbox']);
		if ((int)($state['uidValidity'] ?? 0) !== $box['uidValidity']) {
			// The server renumbered the folder: start over (items prevent duplicates)
			$state = ['uidValidity' => $box['uidValidity'], 'lastUid' => 0];
		}
		$lastUid = (int)($state['lastUid'] ?? 0);
		$criteria = ['unseen' => (bool)$s['onlyUnread']];
		if ($lastUid > 0) {
			$criteria['minUid'] = $lastUid + 1;
		}
		if ((int)$s['maxAgeDays'] > 0) {
			$criteria['since'] = $this->time->getDateTime()->sub(new \DateInterval('P' . (int)$s['maxAgeDays'] . 'D'));
		}
		$uids = $client->search($criteria);
		if (count($uids) > (int)$s['maxMessagesPerRun']) {
			$uids = array_slice($uids, 0, (int)$s['maxMessagesPerRun']);
			$result->more = true;
		}
		$rules = new InboxRules($s['rules']);
		$seen = $flagged = $move = [];
		foreach ($client->fetchHeaders($uids) as $uid => $meta) {
			$result->checked++;
			$mail = MailHeaders::fromRaw($meta['headers'] . "\r\n\r\n");
			$taken = false;
			if ($rules->matchesMail($mail)) {
				$tooLarge = $meta['size'] > (int)$s['maxMessageMb'] * 1024 * 1024;
				$taken = $tooLarge
					? $this->recordTooLarge($source, $box['uidValidity'], $uid, $mail, $result)
					: $this->importMail($client, $source, $s, $rules, $box['uidValidity'], $uid, $mail, $note, $result);
			}
			if ($result->blocked) {
				// The position stays before this mail, so the next check sees it again
				$result->more = true;
				break;
			}
			if ($taken === false) {
				$taken = $this->remind($source, $box['uidValidity'], $uid, $mail);
			}
			// A mail whose import failed stays where it is, to be looked at
			if ($taken === true) {
				$seen[] = $uid;
				$flagged[] = $uid;
				$move[] = $uid;
			}
			$state['lastUid'] = max((int)($state['lastUid'] ?? 0), $uid);
		}
		if (!$result->more) {
			// Read by someone or moved since the first try: it will not come again
			$result->failed += $this->items->failLeftRetries($source);
		}
		if ($s['markSeen']) {
			$client->addFlags($seen, ['\\Seen']);
		}
		if ($s['flag']) {
			$client->addFlags($flagged, ['\\Flagged']);
		}
		if ($s['moveTo'] !== '') {
			$client->move($move, (string)$s['moveTo']);
		}
		return $state;
	}

	/**
	 * @param array<string, mixed> $s
	 * @param callable(MailHeaders): string $note
	 * @return bool|null true: the mail had receipts (imported now or before),
	 *                   false: none, null: an attachment failed
	 */
	private function importMail(ImapClient $client, InboxSource $source, array $s, InboxRules $rules, int $uidValidity, int $uid, MailHeaders $mail, callable $note, RunResult $result): ?bool {
		$mailKey = $mail->messageId !== '' ? $mail->messageId : $uidValidity . ':' . $uid;
		$info = ['sender' => $mail->from, 'subject' => $mail->subject];
		$unread = sha1('unread|' . $mailKey);
		try {
			$attachments = MimeParser::attachments($client->fetchMessage($uid));
			$this->items->forgetRetry($source, $unread);
		} catch (\Throwable $e) {
			$refused = $e instanceof ImapException;
			if ($refused && $e->getCode() !== ImapException::PROTOCOL) {
				throw $e;
			}
			if ($refused && $client->fetchHeaders([$uid]) === []) {
				// Moved or deleted by someone since the search
				$this->items->forgetRetry($source, $unread);
				return null;
			}
			$this->logger->warning('Receipt inbox: cannot read a mail', ['exception' => $e, 'source' => $source->getId()]);
			$known = $this->items->status($source, $unread);
			if ($known === InboxItem::FAILED) {
				return null;
			}
			// The server may just be busy: the next check tries once more. After
			// that the mail has failed, it must not keep the others waiting.
			$again = $refused && $known === null;
			$this->items->claim($source, $unread, null, $mail->subject !== '' ? $mail->subject : '-', $again ? InboxItem::RETRY : InboxItem::FAILED, $info, $e->getMessage());
			if ($again) {
				$result->blocked = true;
			} else {
				$result->failed++;
			}
			return null;
		}
		$taken = false;
		$failed = false;
		foreach ($attachments as $i => $attachment) {
			if (!$this->wanted($attachment, $s) || !$rules->acceptsAttachment($mail, $attachment->name)) {
				continue;
			}
			$taken = true;
			$hash = hash('sha256', $attachment->content);
			$key = sha1('mail|' . $mailKey . '|' . $hash);
			$name = self::fileName($attachment, $mail, $i);
			if ($this->items->seen($source, $key)) {
				// Not imported yet: the mail must not be marked as done
				$status = $this->items->status($source, $key);
				$failed = $failed || in_array($status, [InboxItem::FAILED, InboxItem::RUNNING], true);
				$result->blocked = $result->blocked || $status === InboxItem::RUNNING;
				continue;
			}
			if ($s['skipDuplicateFiles'] && $this->items->isDuplicateContent($source, $hash)) {
				$this->items->claim($source, $key, $hash, $name, InboxItem::DUPLICATE, $info);
				$result->duplicates++;
				continue;
			}
			$item = $this->items->claim($source, $key, $hash, $name, InboxItem::RUNNING, $info);
			if ($item === null) {
				continue;
			}
			try {
				$file = $this->imports->store($source->getUserId(), $source->getCompanyId(), $name, $attachment->content, (string)$s['targetFolder']);
				$this->items->stored($item, (int)$file->getId());
				$created = $this->imports->importFile($source->getUserId(), $source->getCompanyId(), $file, $s['addNote'] ? $note($mail) : null, [$mail->from, $mail->subject]);
				$expenseId = $created['created'][0]['id'] ?? null;
				$this->items->imported($item, $expenseId !== null ? (int)$expenseId : null);
				if ($expenseId !== null) {
					$result->imported++;
					$result->expenseIds[] = (int)$expenseId;
				} else {
					$result->duplicates++;
				}
			} catch (ValidationException $e) {
				$this->items->failed($item, implode(', ', $e->errors) ?: $e->getMessage());
				$result->failed++;
				$failed = true;
			} catch (\Throwable $e) {
				$this->logger->warning('Receipt inbox: cannot import an attachment', ['exception' => $e, 'source' => $source->getId()]);
				$this->items->failed($item, $e->getMessage());
				$result->failed++;
				$failed = true;
			}
		}
		return $failed ? null : $taken;
	}

	/** Info mail of a portal fixed cost: a reminder, once per mail. */
	private function remind(InboxSource $source, int $uidValidity, int $uid, MailHeaders $mail): bool {
		$key = sha1('remind|' . ($mail->messageId !== '' ? $mail->messageId : $uidValidity . ':' . $uid));
		if ($this->items->seen($source, $key)) {
			return false;
		}
		if (!$this->fixedCosts->remindFromMail($source->getCompanyId(), $source->getUserId(), $mail->from, $mail->subject, true)) {
			return false;
		}
		$item = $this->items->claim($source, $key, null, $mail->subject !== '' ? $mail->subject : '-', InboxItem::REMINDED, ['sender' => $mail->from, 'subject' => $mail->subject]);
		if ($item !== null) {
			$this->fixedCosts->remindFromMail($source->getCompanyId(), $source->getUserId(), $mail->from, $mail->subject);
		}
		return true;
	}

	private function recordTooLarge(InboxSource $source, int $uidValidity, int $uid, MailHeaders $mail, RunResult $result): ?bool {
		$key = sha1('large|' . ($mail->messageId !== '' ? $mail->messageId : $uidValidity . ':' . $uid));
		if (!$this->items->seen($source, $key)) {
			$this->items->claim($source, $key, null, $mail->subject !== '' ? $mail->subject : '-', InboxItem::FAILED, ['sender' => $mail->from, 'subject' => $mail->subject], 'too_large');
			$result->failed++;
		}
		return null;
	}

	/** @param array<string, mixed> $s */
	private function wanted(Attachment $attachment, array $s): bool {
		$kind = $attachment->kind();
		if ($kind === null || !in_array($kind, $s['fileTypes'], true)) {
			return false;
		}
		// Logos and icons in signatures are images too
		return $kind !== 'image' || strlen($attachment->content) >= (int)$s['minImageKb'] * 1024;
	}

	/** The attachment's name with the right extension, or one made from the subject. */
	private static function fileName(Attachment $attachment, MailHeaders $mail, int $index): string {
		$extension = $attachment->extension();
		$name = trim($attachment->name);
		if ($name === '') {
			$base = trim((string)preg_replace('/^((re|aw|fwd?|wg)\s*:\s*)+/i', '', $mail->subject)) ?: 'Beleg';
			$name = mb_substr($base, 0, 120) . ($index > 0 ? ' ' . ($index + 1) : '');
		}
		if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $extension
			&& !($extension === 'jpg' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'jpeg')) {
			$name .= '.' . $extension;
		}
		return $name;
	}
}

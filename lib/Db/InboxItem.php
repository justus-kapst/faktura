<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_inbox_items: one attachment or file taken from a source.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getSourceId()
 * @method void setSourceId(int $sourceId)
 * @method string getItemKey()
 * @method void setItemKey(string $itemKey)
 * @method ?string getFileHash() sha256 of the content
 * @method void setFileHash(?string $fileHash)
 * @method string getFileName()
 * @method void setFileName(string $fileName)
 * @method string getStatus() running | retry | imported | duplicate | failed | reminded
 * @method void setStatus(string $status)
 * @method ?int getExpenseId()
 * @method void setExpenseId(?int $expenseId)
 * @method ?string getSender()
 * @method void setSender(?string $sender)
 * @method ?string getSubject()
 * @method void setSubject(?string $subject)
 * @method ?string getMessage() reason of a failure; while running: "again" and the stored file, see ItemRecorder
 * @method void setMessage(?string $message)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class InboxItem extends Entity implements \JsonSerializable {
	/** being imported; still there after the run ended: the run died */
	public const RUNNING = 'running';
	/** left over by a run that died before the draft was created, or a mail the server refused: taken once more */
	public const RETRY = 'retry';
	public const IMPORTED = 'imported';
	public const DUPLICATE = 'duplicate';
	public const FAILED = 'failed';
	/** info mail of a fixed cost whose receipts come from a portal: the user was reminded */
	public const REMINDED = 'reminded';

	protected int $companyId = 0;
	protected int $sourceId = 0;
	protected string $itemKey = '';
	protected ?string $fileHash = null;
	protected string $fileName = '';
	protected string $status = '';
	protected ?int $expenseId = null;
	protected ?string $sender = null;
	protected ?string $subject = null;
	protected ?string $message = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('sourceId', 'integer');
		$this->addType('itemKey', 'string');
		$this->addType('fileHash', 'string');
		$this->addType('fileName', 'string');
		$this->addType('status', 'string');
		$this->addType('expenseId', 'integer');
		$this->addType('sender', 'string');
		$this->addType('subject', 'string');
		$this->addType('message', 'string');
		$this->addType('createdAt', 'integer');
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'fileName' => $this->fileName,
			'status' => $this->status,
			'expenseId' => $this->expenseId,
			'sender' => $this->sender,
			'subject' => $this->subject,
			'message' => $this->message,
			'createdAt' => $this->createdAt,
		];
	}
}

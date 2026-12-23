<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_cash_entries: one movement of cash. Rows are only ever added;
 * a mistake is corrected by a second entry with the opposite amount.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getNumber()
 * @method void setNumber(string $number)
 * @method string getEntryDate() day the cash moved, Y-m-d
 * @method void setEntryDate(string $entryDate)
 * @method string getType() see CashTypes
 * @method void setType(string $type)
 * @method int getAmount() cents, positive = into the cash box
 * @method void setAmount(int $amount)
 * @method string getText()
 * @method void setText(string $text)
 * @method ?string getReceiptNumber() number of the invoice, expense or own receipt
 * @method void setReceiptNumber(?string $receiptNumber)
 * @method ?string getTaxes() JSON list of VatSplit::rows()
 * @method void setTaxes(?string $taxes)
 * @method ?string getFileSha256() of the attached receipt when it was archived
 * @method void setFileSha256(?string $fileSha256)
 * @method ?string getReason() why an entry was reversed
 * @method void setReason(?string $reason)
 * @method ?string getRequestKey() chosen by the client, so that a request sent twice is recorded once
 * @method void setRequestKey(?string $requestKey)
 * @method ?int getDocumentId()
 * @method void setDocumentId(?int $documentId)
 * @method ?int getPaymentId()
 * @method void setPaymentId(?int $paymentId)
 * @method ?int getExpenseId()
 * @method void setExpenseId(?int $expenseId)
 * @method ?int getReversesId()
 * @method void setReversesId(?int $reversesId)
 * @method ?int getFileId()
 * @method void setFileId(?int $fileId)
 * @method string getContentHash()
 * @method void setContentHash(string $contentHash)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CashEntry extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $number = '';
	protected string $entryDate = '';
	protected string $type = '';
	protected int $amount = 0;
	protected string $text = '';
	protected ?string $receiptNumber = null;
	protected ?string $taxes = null;
	protected ?string $fileSha256 = null;
	protected ?string $reason = null;
	protected ?string $requestKey = null;
	protected ?int $documentId = null;
	protected ?int $paymentId = null;
	protected ?int $expenseId = null;
	protected ?int $reversesId = null;
	protected ?int $fileId = null;
	protected string $contentHash = '';
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('number', 'string');
		$this->addType('entryDate', 'string');
		$this->addType('type', 'string');
		$this->addType('amount', 'integer');
		$this->addType('text', 'string');
		$this->addType('receiptNumber', 'string');
		$this->addType('taxes', 'string');
		$this->addType('fileSha256', 'string');
		$this->addType('reason', 'string');
		$this->addType('requestKey', 'string');
		$this->addType('documentId', 'integer');
		$this->addType('paymentId', 'integer');
		$this->addType('expenseId', 'integer');
		$this->addType('reversesId', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('contentHash', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	/** @return list<array{rate_e6: int, net: int, tax: int, category?: string}> */
	public function taxRows(): array {
		$rows = json_decode((string)$this->taxes, true);
		return is_array($rows) ? array_values($rows) : [];
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		$data = ['id' => $this->getId()];
		foreach (array_keys($this->getFieldTypes()) as $field) {
			if ($field !== 'id') {
				$data[$field] = $this->$field;
			}
		}
		return $data;
	}
}

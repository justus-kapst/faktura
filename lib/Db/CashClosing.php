<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_cash_closings: a closed month of the cash book.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getMonth() Y-m
 * @method void setMonth(string $month)
 * @method int getOpeningBalance() cents
 * @method void setOpeningBalance(int $openingBalance)
 * @method int getIncome() cents
 * @method void setIncome(int $income)
 * @method int getExpenses() cents
 * @method void setExpenses(int $expenses)
 * @method int getClosingBalance() cents, carried over to the next month
 * @method void setClosingBalance(int $closingBalance)
 * @method int getEntryCount()
 * @method void setEntryCount(int $entryCount)
 * @method string getContentHash()
 * @method void setContentHash(string $contentHash)
 * @method ?string getPrevHash() content hash of the month before
 * @method void setPrevHash(?string $prevHash)
 * @method ?int getPdfFileId()
 * @method void setPdfFileId(?int $pdfFileId)
 * @method ?string getPdfSha256() of the archived PDF
 * @method void setPdfSha256(?string $pdfSha256)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CashClosing extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $month = '';
	protected int $openingBalance = 0;
	protected int $income = 0;
	protected int $expenses = 0;
	protected int $closingBalance = 0;
	protected int $entryCount = 0;
	protected string $contentHash = '';
	protected ?string $prevHash = null;
	protected ?int $pdfFileId = null;
	protected ?string $pdfSha256 = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('month', 'string');
		$this->addType('openingBalance', 'integer');
		$this->addType('income', 'integer');
		$this->addType('expenses', 'integer');
		$this->addType('closingBalance', 'integer');
		$this->addType('entryCount', 'integer');
		$this->addType('contentHash', 'string');
		$this->addType('prevHash', 'string');
		$this->addType('pdfFileId', 'integer');
		$this->addType('pdfSha256', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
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

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_expense_parts: a payment that left something of the expense
 * open. The last payment is not here but on the expense itself (paid_on),
 * over what the parts left.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getExpenseId()
 * @method void setExpenseId(int $expenseId)
 * @method string getPaidOn() "Y-m-d"
 * @method void setPaidOn(string $paidOn)
 * @method string getMethod() Payment::METHODS, not cash
 * @method void setMethod(string $method)
 * @method int getAmount() cents, above 0
 * @method void setAmount(int $amount)
 * @method ?int getBankEntryId() bank transaction that paid it
 * @method void setBankEntryId(?int $bankEntryId)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class ExpensePart extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected int $expenseId = 0;
	protected string $paidOn = '';
	protected string $method = '';
	protected int $amount = 0;
	protected ?int $bankEntryId = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('expenseId', 'integer');
		$this->addType('paidOn', 'string');
		$this->addType('method', 'string');
		$this->addType('amount', 'integer');
		$this->addType('bankEntryId', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	/** @return array{id: int, paidOn: string, method: string, amount: int, fromBank: bool} */
	public function jsonSerialize(): array {
		return ['id' => (int)$this->getId(), 'paidOn' => $this->paidOn, 'method' => $this->method, 'amount' => $this->amount, 'fromBank' => $this->bankEntryId !== null];
	}
}

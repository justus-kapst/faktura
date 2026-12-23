<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_cash_books: the cash book of a company (at most one).
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getStartDate() first day, Y-m-d
 * @method void setStartDate(string $startDate)
 * @method int getOpeningBalance() cents
 * @method void setOpeningBalance(int $openingBalance)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CashBook extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $startDate = '';
	protected int $openingBalance = 0;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('startDate', 'string');
		$this->addType('openingBalance', 'integer');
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

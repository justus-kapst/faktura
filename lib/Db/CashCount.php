<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_cash_counts: a cash count (Kassensturz).
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getCountedOn() Y-m-d
 * @method void setCountedOn(string $countedOn)
 * @method int getCounted() cents
 * @method void setCounted(int $counted)
 * @method int getExpected() cents, balance of the cash book at the end of that day
 * @method void setExpected(int $expected)
 * @method int getDifference() counted - expected
 * @method void setDifference(int $difference)
 * @method ?string getDenominations() JSON object cents => pieces
 * @method void setDenominations(?string $denominations)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?int getEntryId() entry that books the difference
 * @method void setEntryId(?int $entryId)
 * @method ?string getRequestKey() see CashEntry
 * @method void setRequestKey(?string $requestKey)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class CashCount extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $countedOn = '';
	protected int $counted = 0;
	protected int $expected = 0;
	protected int $difference = 0;
	protected ?string $denominations = null;
	protected ?string $note = null;
	protected ?int $entryId = null;
	protected ?string $requestKey = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('countedOn', 'string');
		$this->addType('counted', 'integer');
		$this->addType('expected', 'integer');
		$this->addType('difference', 'integer');
		$this->addType('denominations', 'string');
		$this->addType('note', 'string');
		$this->addType('entryId', 'integer');
		$this->addType('requestKey', 'string');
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

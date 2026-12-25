<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_vat_payments: VAT paid to the tax office or refunded by it.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getPaidOn()
 * @method void setPaidOn(string $paidOn)
 * @method int getAmount() cents; negative = refund
 * @method void setAmount(int $amount)
 * @method int getVatYear() year of the VAT return
 * @method void setVatYear(int $vatYear)
 * @method string getPeriod() "01".."12", "Q1".."Q4", "year" (annual return) or "special" (Sondervorauszahlung)
 * @method void setPeriod(string $period)
 * @method int getCountYear() year of the cash-basis summary it counts in
 * @method void setCountYear(int $countYear)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class VatPayment extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $paidOn = '';
	protected int $amount = 0;
	protected int $vatYear = 0;
	protected string $period = '';
	protected int $countYear = 0;
	protected ?string $note = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('paidOn', 'string');
		$this->addType('amount', 'integer');
		$this->addType('vatYear', 'integer');
		$this->addType('period', 'string');
		$this->addType('countYear', 'integer');
		$this->addType('note', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/** @return array{id: int, paidOn: string, amount: int, vatYear: int, period: string, countYear: int, note: ?string} */
	public function jsonSerialize(): array {
		return [
			'id' => (int)$this->getId(), 'paidOn' => $this->paidOn, 'amount' => $this->amount, 'vatYear' => $this->vatYear,
			'period' => $this->period, 'countYear' => $this->countYear, 'note' => $this->note,
		];
	}
}

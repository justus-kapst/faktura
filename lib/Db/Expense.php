<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_expenses: one expense receipt (see docs/phase2-expenses.md).
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method ?string getNumber() internal receipt number, set when booked
 * @method void setNumber(?string $number)
 * @method string getStatus() draft | booked
 * @method void setStatus(string $status)
 * @method string getSupplierName()
 * @method void setSupplierName(string $supplierName)
 * @method ?string getSupplierVatId()
 * @method void setSupplierVatId(?string $supplierVatId)
 * @method ?string getSupplierCountry()
 * @method void setSupplierCountry(?string $supplierCountry)
 * @method ?string getReceiptNumber() supplier's invoice number
 * @method void setReceiptNumber(?string $receiptNumber)
 * @method ?string getReceiptDate() "Y-m-d"
 * @method void setReceiptDate(?string $receiptDate)
 * @method ?string getPaidOn() "Y-m-d", decides the year (cash basis)
 * @method void setPaidOn(?string $paidOn)
 * @method ?int getCountYear() year a payment around the turn of the year counts in, null: not chosen
 * @method void setCountYear(?int $countYear)
 * @method ?string getDueOn() "Y-m-d", last day to pay the supplier
 * @method void setDueOn(?string $dueOn)
 * @method ?int getPaidAt() time the payment was added to the booked expense, null: paid when it was booked, or not paid
 * @method void setPaidAt(?int $paidAt)
 * @method ?int getDiscountOfId() booked expense this one is the cash discount of
 * @method void setDiscountOfId(?int $discountOfId)
 * @method ?int getInputTaxRule() see InputTax; null: booked before version 0.13.0
 * @method void setInputTaxRule(?int $inputTaxRule)
 * @method ?string getPaymentMethod() Payment::METHODS; OFFSET: reversed without having been paid, DISCOUNT: cash discount
 * @method void setPaymentMethod(?string $paymentMethod)
 * @method string getCurrency()
 * @method void setCurrency(string $currency)
 * @method int getNetTotal() cents
 * @method void setNetTotal(int $netTotal)
 * @method int getTaxTotal() cents
 * @method void setTaxTotal(int $taxTotal)
 * @method int getGrossTotal() cents
 * @method void setGrossTotal(int $grossTotal)
 * @method int getDeductibleTax() input tax that can be deducted, cents
 * @method void setDeductibleTax(int $deductibleTax)
 * @method ?int getFileId() receipt in Nextcloud files
 * @method void setFileId(?int $fileId)
 * @method ?int getSourceFileId() the user's original receipt file (file_id becomes the archived copy)
 * @method void setSourceFileId(?int $sourceFileId)
 * @method ?int getReversesId() booked expense this one reverses
 * @method void setReversesId(?int $reversesId)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?string getContentHash()
 * @method void setContentHash(?string $contentHash)
 * @method ?int getFixedCostId() fixed cost this expense was created from
 * @method void setFixedCostId(?int $fixedCostId)
 * @method ?string getFixedCostDue() "Y-m-d", the period's due day
 * @method void setFixedCostDue(?string $fixedCostDue)
 * @method ?string getFixedCostState() missing | ready | review
 * @method void setFixedCostState(?string $fixedCostState)
 * @method ?int getBookedAt()
 * @method void setBookedAt(?int $bookedAt)
 * @method ?string getBookedBy()
 * @method void setBookedBy(?string $bookedBy)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Expense extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected ?string $number = null;
	protected string $status = 'draft';
	protected string $supplierName = '';
	protected ?string $supplierVatId = null;
	protected ?string $supplierCountry = null;
	protected ?string $receiptNumber = null;
	protected ?string $receiptDate = null;
	protected ?string $paidOn = null;
	protected ?int $countYear = null;
	protected ?string $dueOn = null;
	protected ?int $paidAt = null;
	protected ?int $discountOfId = null;
	protected ?int $inputTaxRule = null;
	protected ?string $paymentMethod = null;
	protected string $currency = 'EUR';
	protected int $netTotal = 0;
	protected int $taxTotal = 0;
	protected int $grossTotal = 0;
	protected int $deductibleTax = 0;
	protected ?int $fileId = null;
	protected ?int $sourceFileId = null;
	protected ?int $reversesId = null;
	protected ?string $note = null;
	protected ?string $contentHash = null;
	protected ?int $fixedCostId = null;
	protected ?string $fixedCostDue = null;
	protected ?string $fixedCostState = null;
	protected ?int $bookedAt = null;
	protected ?string $bookedBy = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	/** Only set by Service\ExpenseParts, never stored: the share of one payment, and its lines */
	public bool $isPart = false;
	/** @var ?list<ExpenseLine> */
	public ?array $lines = null;
	/** Cents still to pay, set for lists of unpaid expenses */
	public ?int $open = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('number', 'string');
		$this->addType('status', 'string');
		$this->addType('supplierName', 'string');
		$this->addType('supplierVatId', 'string');
		$this->addType('supplierCountry', 'string');
		$this->addType('receiptNumber', 'string');
		$this->addType('receiptDate', 'string');
		$this->addType('paidOn', 'string');
		$this->addType('countYear', 'integer');
		$this->addType('dueOn', 'string');
		$this->addType('paidAt', 'integer');
		$this->addType('discountOfId', 'integer');
		$this->addType('inputTaxRule', 'integer');
		$this->addType('paymentMethod', 'string');
		$this->addType('currency', 'string');
		$this->addType('netTotal', 'integer');
		$this->addType('taxTotal', 'integer');
		$this->addType('grossTotal', 'integer');
		$this->addType('deductibleTax', 'integer');
		$this->addType('fileId', 'integer');
		$this->addType('sourceFileId', 'integer');
		$this->addType('reversesId', 'integer');
		$this->addType('note', 'string');
		$this->addType('contentHash', 'string');
		$this->addType('fixedCostId', 'integer');
		$this->addType('fixedCostDue', 'string');
		$this->addType('fixedCostState', 'string');
		$this->addType('bookedAt', 'integer');
		$this->addType('bookedBy', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		$data = ['id' => $this->getId()];
		foreach (array_keys($this->getFieldTypes()) as $field) {
			if ($field !== 'id') {
				$data[$field] = $this->$field;
			}
		}
		foreach (['receiptDate', 'paidOn', 'dueOn', 'fixedCostDue'] as $date) {
			if (isset($data[$date]) && is_string($data[$date])) {
				$data[$date] = substr($data[$date], 0, 10);
			}
		}
		return $this->open === null ? $data : $data + ['open' => $this->open];
	}

	/** Booked before it was paid: the payment is missing or was added later. */
	public function isPaidLater(): bool {
		return $this->status === 'booked' && ($this->paidOn === null || $this->paidAt !== null);
	}

	/** Whether its payment moved money: not when it was reversed unpaid, and not for a cash discount. */
	public function movedMoney(): bool {
		return $this->paidOn !== null && !in_array($this->paymentMethod, [Payment::OFFSET, Payment::DISCOUNT], true);
	}

	/**
	 * Day on which the input tax counts, unless it depends on the payment (see
	 * InputTax::day()): the receipt date, for a reversal its
	 * own day. It never takes back input tax before the receipt counted.
	 */
	public function taxDate(): string {
		$receipt = substr((string)$this->receiptDate, 0, 10);
		return $this->reversesId === null ? $receipt : max($receipt, substr((string)$this->paidOn, 0, 10));
	}
}

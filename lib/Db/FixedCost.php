<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_fixed_costs: a recurring expense (phone contract, rent,
 * software subscription) with its lines and schedule. See docs/fixed-costs.md.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getSupplierName()
 * @method void setSupplierName(string $supplierName)
 * @method ?string getSupplierVatId()
 * @method void setSupplierVatId(?string $supplierVatId)
 * @method ?string getSupplierCountry()
 * @method void setSupplierCountry(?string $supplierCountry)
 * @method ?string getMatchText() texts that identify the supplier, one per line
 * @method void setMatchText(?string $matchText)
 * @method ?string getCounterpartyIban()
 * @method void setCounterpartyIban(?string $counterpartyIban)
 * @method string getReceiptVia() mail | portal | paper
 * @method void setReceiptVia(string $receiptVia)
 * @method ?string getPortalUrl()
 * @method void setPortalUrl(?string $portalUrl)
 * @method string getFrequency()
 * @method void setFrequency(string $frequency)
 * @method string getStartDate() "Y-m-d"
 * @method void setStartDate(string $startDate)
 * @method ?string getNextDate() first day nothing was created for yet, also when it is after the end, see upcoming()
 * @method void setNextDate(?string $nextDate)
 * @method ?string getEndDate()
 * @method void setEndDate(?string $endDate)
 * @method ?string getPaymentMethod()
 * @method void setPaymentMethod(?string $paymentMethod)
 * @method ?string getLineItems() JSON list of expense lines
 * @method void setLineItems(?string $lineItems)
 * @method ?bool getVariableAmount() take the receipt's amount (one line only)
 * @method void setVariableAmount(?bool $variableAmount)
 * @method ?bool getAmountsAreGross()
 * @method void setAmountsAreGross(?bool $amountsAreGross)
 * @method int getGrossTotal() cents
 * @method void setGrossTotal(int $grossTotal)
 * @method ?string getContractEnd() "Y-m-d", end of the current contract term
 * @method void setContractEnd(?string $contractEnd)
 * @method ?int getNoticeValue()
 * @method void setNoticeValue(?int $noticeValue)
 * @method ?string getNoticeUnit() days | weeks | months
 * @method void setNoticeUnit(?string $noticeUnit)
 * @method ?int getRenewalMonths() the term is extended by this when not cancelled
 * @method void setRenewalMonths(?int $renewalMonths)
 * @method ?string getNoticeReminded() "Y-m-d:30" or "Y-m-d:7" of the last reminder
 * @method void setNoticeReminded(?string $noticeReminded)
 * @method ?int getContractFileId() archived contract or standing invoice, the receipt of every period (receipt_via "contract")
 * @method void setContractFileId(?int $contractFileId)
 * @method ?string getContractNumber() its number, part of the receipt number of each period
 * @method void setContractNumber(?string $contractNumber)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method ?bool getActive()
 * @method void setActive(?bool $active)
 * @method string getRunAs() user who creates and books the expenses
 * @method void setRunAs(string $runAs)
 * @method ?int getLastRunAt()
 * @method void setLastRunAt(?int $lastRunAt)
 * @method ?string getLastError()
 * @method void setLastError(?string $lastError)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class FixedCost extends Entity implements \JsonSerializable {
	/** "contract": one document is the receipt of every period */
	public const RECEIPT_VIA = ['mail', 'portal', 'paper', 'contract'];

	protected int $companyId = 0;
	protected string $name = '';
	protected string $supplierName = '';
	protected ?string $supplierVatId = null;
	protected ?string $supplierCountry = null;
	protected ?string $matchText = null;
	protected ?string $counterpartyIban = null;
	protected string $receiptVia = '';
	protected ?string $portalUrl = null;
	protected ?int $contractFileId = null;
	protected ?string $contractNumber = null;
	protected string $frequency = '';
	protected string $startDate = '';
	protected ?string $nextDate = null;
	protected ?string $endDate = null;
	protected ?string $paymentMethod = null;
	protected ?string $lineItems = null;
	protected ?bool $variableAmount = false;
	protected ?bool $amountsAreGross = true;
	protected int $grossTotal = 0;
	protected ?string $contractEnd = null;
	protected ?int $noticeValue = null;
	protected ?string $noticeUnit = null;
	protected ?int $renewalMonths = null;
	protected ?string $noticeReminded = null;
	protected ?string $note = null;
	protected ?bool $active = true;
	protected string $runAs = '';
	protected ?int $lastRunAt = null;
	protected ?string $lastError = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['companyId', 'contractFileId', 'grossTotal', 'noticeValue', 'renewalMonths', 'lastRunAt', 'createdAt', 'updatedAt'] as $field) {
			$this->addType($field, 'integer');
		}
		foreach (['variableAmount', 'amountsAreGross', 'active'] as $field) {
			$this->addType($field, 'boolean');
		}
		foreach (['name', 'supplierName', 'supplierVatId', 'supplierCountry', 'matchText', 'counterpartyIban', 'receiptVia', 'portalUrl', 'contractNumber',
			'frequency', 'startDate', 'nextDate', 'endDate', 'paymentMethod', 'lineItems', 'runAs', 'lastError', 'contractEnd', 'noticeUnit', 'noticeReminded', 'note'] as $field) {
			$this->addType($field, 'string');
		}
	}

	/** @return list<array<string, mixed>> */
	public function lines(): array {
		$lines = json_decode((string)$this->lineItems, true);
		return is_array($lines) ? array_values(array_filter($lines, 'is_array')) : [];
	}

	/** @return list<string> the texts of match_text, without empty lines */
	public function matchTexts(): array {
		return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)$this->matchText) ?: []), static fn (string $t) => $t !== ''));
	}

	/** Next date, or null when it is after the end. The stored date stays: a later end goes on from there. */
	public function upcoming(): ?string {
		$next = $this->nextDate !== null ? substr($this->nextDate, 0, 10) : null;
		return $next === null || ($this->endDate !== null && $next > substr($this->endDate, 0, 10)) ? null : $next;
	}

	public function jsonSerialize(): array {
		$data = ['id' => $this->getId()];
		foreach (array_keys($this->getFieldTypes()) as $field) {
			if ($field !== 'id' && $field !== 'lineItems') {
				$data[$field] = $this->$field;
			}
		}
		foreach (['startDate', 'nextDate', 'endDate', 'contractEnd'] as $date) {
			if (isset($data[$date]) && is_string($data[$date])) {
				$data[$date] = substr($data[$date], 0, 10);
			}
		}
		$data['nextDate'] = $this->upcoming();
		$data['lines'] = $this->lines();
		return $data;
	}
}

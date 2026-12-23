<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_expense_lines: amounts of one category and VAT rate on a receipt.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getExpenseId()
 * @method void setExpenseId(int $expenseId)
 * @method int getPosition()
 * @method void setPosition(int $position)
 * @method string getCategory() category key, see ExpenseCategories
 * @method void setCategory(string $category)
 * @method ?string getDescription()
 * @method void setDescription(?string $description)
 * @method int getNet() cents
 * @method void setNet(int $net)
 * @method int getVatRateE6() rate ×10^6
 * @method void setVatRateE6(int $vatRateE6)
 * @method int getTax() cents
 * @method void setTax(int $tax)
 * @method ?bool getDeductible() input tax deductible
 * @method void setDeductible(?bool $deductible)
 * @method int getPrivatePercentE6() private share ×10^6
 * @method void setPrivatePercentE6(int $privatePercentE6)
 * @method ?string getVehicle() licence plate the cost belongs to (copy, see Vehicle)
 * @method void setVehicle(?string $vehicle)
 */
class ExpenseLine extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected int $expenseId = 0;
	protected int $position = 0;
	protected string $category = '';
	protected ?string $description = null;
	protected int $net = 0;
	protected int $vatRateE6 = 0;
	protected int $tax = 0;
	protected ?bool $deductible = true;
	protected int $privatePercentE6 = 0;
	protected ?string $vehicle = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('expenseId', 'integer');
		$this->addType('position', 'integer');
		$this->addType('category', 'string');
		$this->addType('description', 'string');
		$this->addType('net', 'integer');
		$this->addType('vatRateE6', 'integer');
		$this->addType('tax', 'integer');
		$this->addType('deductible', 'boolean');
		$this->addType('privatePercentE6', 'integer');
		$this->addType('vehicle', 'string');
	}

	public function jsonSerialize(): array {
		$data = ['id' => $this->getId()];
		foreach (array_keys($this->getFieldTypes()) as $field) {
			if ($field !== 'id') {
				$data[$field] = $this->$field;
			}
		}
		foreach (['receiptDate', 'paidOn'] as $date) {
			if (isset($data[$date]) && is_string($data[$date])) {
				$data[$date] = substr($data[$date], 0, 10);
			}
		}
		return $data;
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_assets: a fixed asset of the asset register.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getCategory() expense category: depreciation or low_value_assets
 * @method void setCategory(string $category)
 * @method string getAcquiredOn()
 * @method void setAcquiredOn(string $acquiredOn)
 * @method string getInServiceOn()
 * @method void setInServiceOn(string $inServiceOn)
 * @method int getCost() cents
 * @method void setCost(int $cost)
 * @method int getUsefulLifeYears()
 * @method void setUsefulLifeYears(int $usefulLifeYears)
 * @method string getMethod() linear, declining or immediate
 * @method void setMethod(string $method)
 * @method int getDecliningRateE6()
 * @method void setDecliningRateE6(int $decliningRateE6)
 * @method int getPrivatePercentE6() from the year of the purchase on, until privateByYear changes it
 * @method void setPrivatePercentE6(int $privatePercentE6)
 * @method ?string getPrivateByYear() JSON {year: private share ×10^6}, each valid from that year on
 * @method void setPrivateByYear(?string $privateByYear)
 * @method ?int getExpenseId()
 * @method void setExpenseId(?int $expenseId)
 * @method ?int getExpenseLineId()
 * @method void setExpenseLineId(?int $expenseLineId)
 * @method ?string getDisposedOn()
 * @method void setDisposedOn(?string $disposedOn)
 * @method ?string getDisposalKind() Asset\Disposal::KINDS, null when it was not entered
 * @method void setDisposalKind(?string $disposalKind)
 * @method ?int getProceeds() cents without VAT; sale price, or value when taken for private use
 * @method void setProceeds(?int $proceeds)
 * @method ?string getProceedsOn() day the money came in, null = day of the disposal
 * @method void setProceedsOn(?string $proceedsOn)
 * @method ?string getAllowance() investment allowance (AT): Asset\ProfitAllowances::CHOICES, null when not decided
 * @method void setAllowance(?string $allowance)
 * @method string getAssetType() Asset\CarRules::TYPES
 * @method void setAssetType(string $assetType)
 * @method int getUsed() 1 = bought used
 * @method void setUsed(int $used)
 * @method ?string getFirstRegisteredOn() used cars
 * @method void setFirstRegisteredOn(?string $firstRegisteredOn)
 * @method ?int getNewPrice() used cars up to five years old: original price including VAT, cents
 * @method void setNewPrice(?int $newPrice)
 * @method ?int getRecognizedCost() cents; part of the cost that counts for tax, null = all of it
 * @method void setRecognizedCost(?int $recognizedCost)
 * @method ?int getInputTax() cents; VAT on the purchase if the asset has no receipt in Faktura, null when not entered
 * @method void setInputTax(?int $inputTax)
 * @method ?string getNote()
 * @method void setNote(?string $note)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Asset extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $name = '';
	protected string $category = 'depreciation';
	protected string $acquiredOn = '';
	protected string $inServiceOn = '';
	protected int $cost = 0;
	protected int $usefulLifeYears = 0;
	protected string $method = 'linear';
	protected int $decliningRateE6 = 0;
	protected int $privatePercentE6 = 0;
	protected ?string $privateByYear = null;
	protected ?int $expenseId = null;
	protected ?int $expenseLineId = null;
	protected ?string $disposedOn = null;
	protected ?string $disposalKind = null;
	protected ?int $proceeds = null;
	protected ?string $proceedsOn = null;
	protected ?string $allowance = null;
	protected string $assetType = 'other';
	protected int $used = 0;
	protected ?string $firstRegisteredOn = null;
	protected ?int $newPrice = null;
	protected ?int $recognizedCost = null;
	protected ?int $inputTax = null;
	protected ?string $note = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('name', 'string');
		$this->addType('category', 'string');
		$this->addType('acquiredOn', 'string');
		$this->addType('inServiceOn', 'string');
		$this->addType('cost', 'integer');
		$this->addType('usefulLifeYears', 'integer');
		$this->addType('method', 'string');
		$this->addType('decliningRateE6', 'integer');
		$this->addType('privatePercentE6', 'integer');
		$this->addType('privateByYear', 'string');
		$this->addType('expenseId', 'integer');
		$this->addType('expenseLineId', 'integer');
		$this->addType('disposedOn', 'string');
		$this->addType('disposalKind', 'string');
		$this->addType('proceeds', 'integer');
		$this->addType('proceedsOn', 'string');
		$this->addType('allowance', 'string');
		$this->addType('assetType', 'string');
		$this->addType('used', 'integer');
		$this->addType('firstRegisteredOn', 'string');
		$this->addType('newPrice', 'integer');
		$this->addType('recognizedCost', 'integer');
		$this->addType('inputTax', 'integer');
		$this->addType('note', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/** @return array<int, int> later private shares ×10^6 by the year they start in, ascending */
	public function laterPrivateShares(): array {
		$shares = [];
		foreach ((array)json_decode($this->privateByYear ?? '', true) as $year => $share) {
			$shares[(int)$year] = (int)$share;
		}
		ksort($shares);
		return $shares;
	}

	/** Private share ×10^6 of a year; without its own value that of the year before. */
	public function privateShareIn(int $year): int {
		$share = $this->privatePercentE6;
		foreach ($this->laterPrivateShares() as $from => $later) {
			if ($from <= $year) {
				$share = $later;
			}
		}
		return $share;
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

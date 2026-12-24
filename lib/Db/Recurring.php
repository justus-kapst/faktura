<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_recurring: schedule for creating invoices from a template.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getTemplateId()
 * @method void setTemplateId(int $templateId)
 * @method string getFrequency()
 * @method void setFrequency(string $frequency)
 * @method string getStartDate() date "Y-m-d"
 * @method void setStartDate(string $startDate)
 * @method ?string getNextDate() first day nothing was created for yet, also when it is after the end, see upcoming()
 * @method void setNextDate(?string $nextDate)
 * @method ?string getEndDate()
 * @method void setEndDate(?string $endDate)
 * @method string getMode() draft | finalize | send
 * @method void setMode(string $mode)
 * @method ?bool getActive()
 * @method void setActive(?bool $active)
 * @method string getRunAs() user whose files receive the PDFs
 * @method void setRunAs(string $runAs)
 * @method ?int getLastDocumentId()
 * @method void setLastDocumentId(?int $lastDocumentId)
 * @method ?int getLastRunAt()
 * @method void setLastRunAt(?int $lastRunAt)
 * @method ?string getLastError()
 * @method void setLastError(?string $lastError)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Recurring extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected int $templateId = 0;
	protected string $frequency = '';
	protected string $startDate = '';
	protected ?string $nextDate = null;
	protected ?string $endDate = null;
	protected string $mode = 'draft';
	protected ?bool $active = true;
	protected string $runAs = '';
	protected ?int $lastDocumentId = null;
	protected ?int $lastRunAt = null;
	protected ?string $lastError = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('templateId', 'integer');
		$this->addType('frequency', 'string');
		$this->addType('startDate', 'string');
		$this->addType('nextDate', 'string');
		$this->addType('endDate', 'string');
		$this->addType('mode', 'string');
		$this->addType('active', 'boolean');
		$this->addType('runAs', 'string');
		$this->addType('lastDocumentId', 'integer');
		$this->addType('lastRunAt', 'integer');
		$this->addType('lastError', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/** Next date, or null when it is after the end. The stored date stays: a later end goes on from there. */
	public function upcoming(): ?string {
		$next = $this->nextDate !== null ? substr($this->nextDate, 0, 10) : null;
		return $next === null || ($this->endDate !== null && $next > substr($this->endDate, 0, 10)) ? null : $next;
	}

	public function jsonSerialize(): array {
		$data = ['id' => $this->getId()];
		foreach (array_keys($this->getFieldTypes()) as $field) {
			if ($field !== 'id') {
				$data[$field] = $this->$field;
			}
		}
		// DATE columns come back as "Y-m-d H:i:s" on some databases
		foreach (['startDate', 'nextDate', 'endDate'] as $field) {
			$data[$field] = $data[$field] === null ? null : substr($data[$field], 0, 10);
		}
		$data['nextDate'] = $this->upcoming();
		return $data;
	}
}

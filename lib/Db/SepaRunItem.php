<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_sepa_run_items: one invoice collected in a direct debit file.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getRunId()
 * @method void setRunId(int $runId)
 * @method int getDocumentId()
 * @method void setDocumentId(int $documentId)
 * @method int getMandateId()
 * @method void setMandateId(int $mandateId)
 * @method int getAmount() cents
 * @method void setAmount(int $amount)
 * @method string getEndToEndId()
 * @method void setEndToEndId(string $endToEndId)
 * @method string getSequenceType()
 * @method void setSequenceType(string $sequenceType)
 * @method string getPrevSequenceState()
 * @method void setPrevSequenceState(string $prevSequenceState)
 * @method ?string getPrevLastUsedOn()
 * @method void setPrevLastUsedOn(?string $prevLastUsedOn)
 * @method ?string getAmendedFromReference()
 * @method void setAmendedFromReference(?string $amendedFromReference)
 * @method ?string getAmendedFromCreditorId()
 * @method void setAmendedFromCreditorId(?string $amendedFromCreditorId)
 * @method ?string getAmendedFromIban()
 * @method void setAmendedFromIban(?string $amendedFromIban)
 * @method ?string getAmendedFromBic()
 * @method void setAmendedFromBic(?string $amendedFromBic)
 * @method ?string getCollectionDate()
 * @method void setCollectionDate(?string $collectionDate)
 * @method ?string getBookedOn() date "Y-m-d" on which "book as paid" was used for it
 * @method void setBookedOn(?string $bookedOn)
 * @method ?string getReturnedOn() date "Y-m-d" of the return debit, if any
 * @method void setReturnedOn(?string $returnedOn)
 * @method ?string getReturnReason()
 * @method void setReturnReason(?string $returnReason)
 */
class SepaRunItem extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected int $runId = 0;
	protected int $documentId = 0;
	protected int $mandateId = 0;
	protected int $amount = 0;
	protected string $endToEndId = '';
	protected string $sequenceType = '';
	protected string $prevSequenceState = '';
	protected ?string $prevLastUsedOn = null;
	protected ?string $collectionDate = null;
	protected ?string $bookedOn = null;
	protected ?string $returnedOn = null;
	protected ?string $amendedFromReference = null;
	protected ?string $amendedFromCreditorId = null;
	protected ?string $amendedFromIban = null;
	protected ?string $amendedFromBic = null;
	protected ?string $returnReason = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('runId', 'integer');
		$this->addType('documentId', 'integer');
		$this->addType('mandateId', 'integer');
		$this->addType('amount', 'integer');
		$this->addType('endToEndId', 'string');
		$this->addType('sequenceType', 'string');
		$this->addType('prevSequenceState', 'string');
		$this->addType('prevLastUsedOn', 'string');
		$this->addType('collectionDate', 'string');
		$this->addType('bookedOn', 'string');
		$this->addType('returnedOn', 'string');
		$this->addType('amendedFromReference', 'string');
		$this->addType('amendedFromCreditorId', 'string');
		$this->addType('amendedFromIban', 'string');
		$this->addType('amendedFromBic', 'string');
		$this->addType('returnReason', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'runId' => $this->runId,
			'documentId' => $this->documentId,
			'mandateId' => $this->mandateId,
			'amount' => $this->amount,
			'endToEndId' => $this->endToEndId,
			'sequenceType' => $this->sequenceType,
			'collectionDate' => $this->collectionDate === null ? null : substr($this->collectionDate, 0, 10),
			'bookedOn' => $this->bookedOn === null ? null : substr($this->bookedOn, 0, 10),
			'returnedOn' => $this->returnedOn === null ? null : substr($this->returnedOn, 0, 10),
			'returnReason' => $this->returnReason,
		];
	}
}

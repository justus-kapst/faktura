<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_payments: money received for (or paid out on) a document.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getDocumentId()
 * @method void setDocumentId(int $documentId)
 * @method int getAmount() cents; negative for return debits and reversals
 * @method void setAmount(int $amount)
 * @method string getPaidOn() date "Y-m-d"
 * @method void setPaidOn(string $paidOn)
 * @method string getMethod() transfer | cash | card | paypal | direct_debit | other | discount | offset | write_off
 * @method void setMethod(string $method)
 * @method ?string getReference()
 * @method void setReference(?string $reference)
 * @method ?string getTransactionFingerprint() set by bank imports
 * @method void setTransactionFingerprint(?string $transactionFingerprint)
 * @method ?int getBankAccountId()
 * @method void setBankAccountId(?int $bankAccountId)
 * @method ?int getReversesId() cash payment taken back by this one
 * @method void setReversesId(?int $reversesId)
 * @method ?int getDiscountOf() payment a cash discount was granted with, or that changed what is written off
 * @method void setDiscountOf(?int $discountOf)
 * @method ?int getOffsetOf() payment on the overpaid invoice whose money settles this document
 * @method void setOffsetOf(?int $offsetOf)
 * @method ?string getRequestKey() id given by the client, so a repeated request is recorded once
 * @method void setRequestKey(?string $requestKey)
 * @method ?bool getWithDiscount() whether the request asked for the cash discount, also if nothing was left to deduct
 * @method void setWithDiscount(?bool $withDiscount)
 * @method ?int getCountYear() year a payment around the turn of the year counts in as income, null: the year of the payment
 * @method void setCountYear(?int $countYear)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Payment extends Entity implements \JsonSerializable {
	public const METHODS = ['transfer', 'cash', 'card', 'paypal', 'direct_debit', 'other'];

	/** Cash discount (Skonto) granted: settles the invoice, but is no money and lowers its turnover and VAT */
	public const DISCOUNT = 'discount';

	/**
	 * Set off against another invoice: no money moves. Always two payments of the
	 * same day, negative on the overpaid invoice and positive on the other one.
	 */
	public const OFFSET = 'offset';

	/**
	 * Written off as uncollectible: like a cash discount it is no money, settles
	 * the invoice and lowers its turnover and VAT. Negative, with discountOf, when
	 * the customer has paid after all.
	 */
	public const WRITE_OFF = 'write_off';

	/** Methods that settle an invoice without money */
	public const NO_MONEY = [self::DISCOUNT, self::WRITE_OFF];

	protected int $companyId = 0;
	protected int $documentId = 0;
	protected int $amount = 0;
	protected string $paidOn = '';
	protected string $method = 'transfer';
	protected ?string $reference = null;
	protected ?string $transactionFingerprint = null;
	protected ?int $bankAccountId = null;
	protected ?int $reversesId = null;
	protected ?int $discountOf = null;
	protected ?int $offsetOf = null;
	protected ?string $requestKey = null;
	protected ?bool $withDiscount = null;
	protected ?int $countYear = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('documentId', 'integer');
		$this->addType('amount', 'integer');
		$this->addType('paidOn', 'string');
		$this->addType('method', 'string');
		$this->addType('reference', 'string');
		$this->addType('transactionFingerprint', 'string');
		$this->addType('bankAccountId', 'integer');
		$this->addType('reversesId', 'integer');
		$this->addType('discountOf', 'integer');
		$this->addType('offsetOf', 'integer');
		$this->addType('requestKey', 'string');
		$this->addType('withDiscount', 'boolean');
		$this->addType('countYear', 'integer');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(), 'documentId' => $this->documentId, 'amount' => $this->amount,
			'paidOn' => substr($this->paidOn, 0, 10), 'method' => $this->method, 'reference' => $this->reference,
			'bankAccountId' => $this->bankAccountId, 'reversesId' => $this->reversesId, 'discountOf' => $this->discountOf, 'offsetOf' => $this->offsetOf, 'countYear' => $this->countYear, 'createdBy' => $this->createdBy, 'createdAt' => $this->createdAt,
		];
	}
}

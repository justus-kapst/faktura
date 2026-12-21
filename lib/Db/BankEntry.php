<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_bank_entries: one imported bank or PayPal transaction.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getImportId()
 * @method void setImportId(int $importId)
 * @method ?int getBankAccountId()
 * @method void setBankAccountId(?int $bankAccountId)
 * @method string getFingerprint()
 * @method void setFingerprint(string $fingerprint)
 * @method string getSource()
 * @method void setSource(string $source)
 * @method string getBookingDate()
 * @method void setBookingDate(string $bookingDate)
 * @method ?string getValueDate()
 * @method void setValueDate(?string $valueDate)
 * @method int getAmount() cents, positive = money in
 * @method void setAmount(int $amount)
 * @method string getCurrency()
 * @method void setCurrency(string $currency)
 * @method ?int getFee()
 * @method void setFee(?int $fee)
 * @method ?string getCounterpartyName()
 * @method void setCounterpartyName(?string $counterpartyName)
 * @method ?string getCounterpartyIban()
 * @method void setCounterpartyIban(?string $counterpartyIban)
 * @method ?string getCounterpartyBic()
 * @method void setCounterpartyBic(?string $counterpartyBic)
 * @method ?string getRemittance()
 * @method void setRemittance(?string $remittance)
 * @method ?string getCreditorReference()
 * @method void setCreditorReference(?string $creditorReference)
 * @method ?string getEndToEndId()
 * @method void setEndToEndId(?string $endToEndId)
 * @method ?string getBankReference()
 * @method void setBankReference(?string $bankReference)
 * @method string getStatus() open | booked | ignored
 * @method void setStatus(string $status)
 * @method ?int getCustomerId()
 * @method void setCustomerId(?int $customerId)
 * @method ?string getResolvedBy()
 * @method void setResolvedBy(?string $resolvedBy)
 * @method ?int getResolvedAt()
 * @method void setResolvedAt(?int $resolvedAt)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method ?string getReturnReason()
 * @method void setReturnReason(?string $returnReason)
 * @method ?int getFeeExpenseId()
 * @method void setFeeExpenseId(?int $feeExpenseId)
 * @method ?int getExpenseId() expense (fixed cost) this debit was assigned to
 * @method void setExpenseId(?int $expenseId)
 */
class BankEntry extends Entity implements \JsonSerializable {
	public const STATUS_OPEN = 'open';
	public const STATUS_BOOKED = 'booked';
	public const STATUS_IGNORED = 'ignored';

	protected int $companyId = 0;
	protected int $importId = 0;
	protected ?int $bankAccountId = null;
	protected string $fingerprint = '';
	protected string $source = '';
	protected string $bookingDate = '';
	protected ?string $valueDate = null;
	protected int $amount = 0;
	protected string $currency = '';
	protected ?int $fee = null;
	protected ?string $counterpartyName = null;
	protected ?string $counterpartyIban = null;
	protected ?string $counterpartyBic = null;
	protected ?string $remittance = null;
	protected ?string $creditorReference = null;
	protected ?string $endToEndId = null;
	protected ?string $bankReference = null;
	protected string $status = self::STATUS_OPEN;
	protected ?int $customerId = null;
	protected ?string $resolvedBy = null;
	protected ?int $resolvedAt = null;
	protected int $createdAt = 0;
	protected ?string $returnReason = null;
	protected ?int $feeExpenseId = null;
	protected ?int $expenseId = null;

	public function __construct() {
		foreach (['companyId', 'importId', 'bankAccountId', 'amount', 'fee', 'customerId', 'resolvedAt', 'createdAt', 'feeExpenseId', 'expenseId'] as $field) {
			$this->addType($field, 'integer');
		}
		foreach (['fingerprint', 'source', 'bookingDate', 'valueDate', 'currency', 'counterpartyName', 'counterpartyIban',
			'counterpartyBic', 'remittance', 'creditorReference', 'endToEndId', 'bankReference', 'status', 'resolvedBy', 'returnReason'] as $field) {
			$this->addType($field, 'string');
		}
	}

	/** Builds a row from a parsed transaction; long texts are cut to the column sizes. */
	public static function fromTransaction(BankTransaction $tx, int $companyId, int $importId, string $fingerprint, int $now): self {
		$e = new self();
		$e->setCompanyId($companyId);
		$e->setImportId($importId);
		$e->setFingerprint($fingerprint);
		$e->setSource($tx->source);
		$e->setBookingDate($tx->bookingDate);
		$e->setValueDate($tx->valueDate);
		$e->setAmount($tx->amount->getMinor());
		$e->setCurrency($tx->amount->getCurrency());
		$e->setFee($tx->fee?->getMinor());
		$e->setCounterpartyName(self::cut($tx->counterpartyName, 255));
		$e->setCounterpartyIban(self::cut($tx->counterpartyIban, 34));
		$e->setCounterpartyBic(self::cut($tx->counterpartyBic, 11));
		$e->setRemittance($tx->remittanceInfo === '' ? null : $tx->remittanceInfo);
		$e->setCreditorReference(self::cut($tx->creditorReference, 64));
		$e->setEndToEndId(self::cut($tx->endToEndId, 64));
		$e->setBankReference(self::cut($tx->bankReference, 128));
		$e->setReturnReason(self::cut($tx->returnReason, 35));
		$e->setStatus(self::STATUS_OPEN);
		$e->setCreatedAt($now);
		return $e;
	}

	/** Back to the value object the matcher works with. */
	public function toTransaction(): BankTransaction {
		return new BankTransaction(
			bookingDate: $this->day($this->bookingDate),
			amount: Money::ofMinor($this->amount, $this->currency),
			valueDate: $this->valueDate !== null ? $this->day($this->valueDate) : null,
			counterpartyName: $this->counterpartyName,
			counterpartyIban: $this->counterpartyIban,
			counterpartyBic: $this->counterpartyBic,
			remittanceInfo: $this->remittance ?? '',
			creditorReference: $this->creditorReference,
			endToEndId: $this->endToEndId,
			bankReference: $this->bankReference,
			fee: $this->fee !== null ? Money::ofMinor($this->fee, $this->currency) : null,
			source: $this->source,
			returnReason: $this->returnReason,
		);
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(), 'importId' => $this->importId, 'bankAccountId' => $this->bankAccountId, 'source' => $this->source,
			'bookingDate' => $this->day($this->bookingDate),
			'valueDate' => $this->valueDate !== null ? $this->day($this->valueDate) : null,
			'amount' => $this->amount, 'currency' => $this->currency, 'fee' => $this->fee,
			'counterpartyName' => $this->counterpartyName, 'counterpartyIban' => $this->counterpartyIban,
			'remittance' => $this->remittance, 'endToEndId' => $this->endToEndId, 'bankReference' => $this->bankReference,
			'status' => $this->status, 'customerId' => $this->customerId,
			'resolvedBy' => $this->resolvedBy, 'resolvedAt' => $this->resolvedAt,
			'returnReason' => $this->returnReason, 'feeExpenseId' => $this->feeExpenseId,
			'expenseId' => $this->expenseId,
		];
	}

	/** DATE columns come back as "Y-m-d H:i:s" on some databases. */
	private function day(string $value): string {
		return substr($value, 0, 10);
	}

	private static function cut(?string $value, int $length): ?string {
		return $value === null ? null : mb_substr($value, 0, $length);
	}
}

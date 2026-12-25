<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Payment\Matching\OpenItem;
use OCA\Faktura\Payment\Matching\SettledItems;
use OCA\Faktura\Payment\Sepa\MandateState;

/**
 * Unpaid documents as the payment matcher sees them: the same for the bank
 * view and for the reminders, so both find the same payments.
 */
class OpenItems {
	public function __construct(
		private DocumentMapper $documents,
		private BankEntryMapper $entries,
		private SepaMandateMapper $mandates,
	) {
	}

	/**
	 * @param list<Document>|null $documents null: all unpaid documents of the company, also written off ones
	 * @return array<int, OpenItem> keyed by document id; with all documents also the invoices that were paid too much
	 */
	public function find(int $companyId, ?array $documents = null): array {
		$ibans = $this->ibans($companyId);
		$items = [];
		foreach ($documents ?? [...$this->documents->findUnpaid($companyId), ...$this->documents->findWrittenOff($companyId)] as $document) {
			if (self::claim($document) <= 0 || $document->getNumber() === null) {
				continue;
			}
			$items[(int)$document->getId()] = self::of($document, $ibans[(int)$document->getCustomerId()] ?? []);
		}
		foreach ($documents === null ? $this->documents->findOverpaid($companyId) : [] as $document) {
			$items[(int)$document->getId()] = self::of($document, $ibans[(int)$document->getCustomerId()] ?? [], $document->getOverpaid());
		}
		return $items;
	}

	/** Documents that are paid or corrected in full. */
	public function settled(int $companyId): SettledItems {
		$ibans = $this->ibans($companyId);
		return new SettledItems(array_map(
			static fn (Document $d): OpenItem => self::of($d, $ibans[(int)$d->getCustomerId()] ?? []),
			$this->documents->findSettled($companyId),
		));
	}

	/** @return array<int, list<string>> known IBANs per customer */
	private function ibans(int $companyId): array {
		$ibans = $this->entries->knownIbansByCustomer($companyId);
		foreach ($this->mandates->findAllInCompany($companyId, 5000) as $mandate) {
			if ($mandate->getStatus() === MandateState::STATUS_ACTIVE) {
				$ibans[$mandate->getCustomerId()][] = $mandate->getDebtorIban();
			}
		}
		return $ibans;
	}

	/** Cents the customer still owes: what is written off can be paid all the same */
	public static function claim(Document $document): int {
		return PaymentService::openAmount($document) + $document->getWrittenOff();
	}

	/**
	 * @param list<string> $ibans known IBANs of the customer
	 * @param ?int $overpaid cents to be paid back to the customer; null: the document is to be paid
	 */
	public static function of(Document $document, array $ibans = [], ?int $overpaid = null): OpenItem {
		$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
		$discount = $document->getWrittenOff() > 0 ? 0 : CashDiscount::amount($document);
		return new OpenItem(
			documentId: (int)$document->getId(),
			documentNumber: (string)$document->getNumber(),
			// confirm() books on fully paid documents too (overpayment); the matcher needs a positive amount
			openAmount: Money::ofMinor($overpaid ?? max(1, self::claim($document)), $document->getCurrency()),
			type: $overpaid !== null ? OpenItem::TYPE_OVERPAID : ($document->getType() === 'credit_note' ? OpenItem::TYPE_CREDIT_NOTE : OpenItem::TYPE_INVOICE),
			customerNames: array_values(array_filter([$snapshot['name'] ?? null, $snapshot['contact_name'] ?? null])),
			customerIbans: array_values(array_unique($ibans)),
			dueDate: $document->getDueDate() !== null ? substr($document->getDueDate(), 0, 10) : null,
			discount: $discount > 0 ? Money::ofMinor($discount, $document->getCurrency()) : null,
			discountUntil: CashDiscount::until($document),
		);
	}
}

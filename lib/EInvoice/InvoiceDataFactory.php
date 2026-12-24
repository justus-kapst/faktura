<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Money\VatBreakdown;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Service\DirectDebitTerms;
use OCA\Faktura\Service\DocumentFinalizer;

/**
 * Builds InvoiceData from a document. Finalized documents use only frozen data
 * (snapshots, stored lines and taxes), so later changes to the company or the
 * customer never change an issued invoice.
 */
class InvoiceDataFactory {
	public function __construct(
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private CountryRegistry $countries,
		private DirectDebitTerms $directDebitTerms,
	) {
	}

	public function fromDocument(Document $d): InvoiceData {
		if ($d->getStatus() !== 'final' || $d->getNumber() === null) {
			throw new EInvoiceException('not_final', 'Only finalized documents can be rendered.');
		}
		return $this->build(
			$d,
			(string)$d->getNumber(),
			json_decode((string)$d->getCompanySnapshot(), true, 512, JSON_THROW_ON_ERROR),
			json_decode((string)$d->getCustomerSnapshot(), true, 512, JSON_THROW_ON_ERROR),
			null,
		);
	}

	/**
	 * Preview of a draft or quote with the current master data. Never used
	 * for issued documents, whose data is frozen.
	 */
	public function fromDraft(Document $d, Company $company, ?Customer $customer, string $placeholderNumber): InvoiceData {
		$buyer = $customer !== null ? DocumentFinalizer::customerSnapshot($customer, $this->directDebitTerms->forDocument($company, $customer, $d)) : ['name' => '', 'country_code' => $company->getCountryCode()];
		$module = $this->countries->has($company->getCountryCode()) ? $this->countries->get($company->getCountryCode()) : null;
		$language = $d->getLanguage() ?: 'de';
		$notes = static fn (string $category): ?string => $category === 'S' ? null : $module?->getExemptionNote($category, $language);
		// Drafts get their due date only when issued: show the one they would get
		// today, so the preview has the payment box and QR code of the real invoice
		$dueDate = null;
		if ($d->getType() === 'invoice' && $d->getDueDate() === null) {
			$dueDate = self::daysAfterIssue($d, DocumentFinalizer::paymentDays($company, $customer));
		}
		$validUntil = null;
		if ($d->getType() === 'quote' && $d->getStatus() === 'draft' && $company->getQuoteValidDays() !== null) {
			$validUntil = self::daysAfterIssue($d, $company->getQuoteValidDays());
		}
		return $this->build($d, $d->getNumber() ?? $placeholderNumber, DocumentFinalizer::companySnapshot($company), $buyer, $notes, $dueDate, $validUntil);
	}

	/**
	 * @param array<string, mixed> $seller
	 * @param array<string, mixed> $buyer
	 */
	/** @param (callable(string): ?string)|null $draftNotes exemption notes for drafts, by category */
	private function build(Document $d, string $number, array $seller, array $buyer, ?callable $draftNotes, ?DateTimeImmutable $dueDate = null, ?DateTimeImmutable $validUntil = null): InvoiceData {
		$companyId = $d->getCompanyId();
		$currency = $d->getCurrency();
		$money = static fn (int $minor): Money => Money::ofMinor($minor, $currency);

		$lines = array_map(static fn (DocumentLine $l): InvoiceLine => new InvoiceLine(
			position: $l->getPosition(),
			name: $l->getName(),
			description: $l->getDescription(),
			quantity: ScaledDecimal::toString($l->getQuantityE6()),
			unitCode: $l->getUnitCode() ?: 'C62',
			unitPrice: ScaledDecimal::toString($l->getUnitPriceE6()),
			discountPercent: ScaledDecimal::toString($l->getDiscountPercentE6()),
			vatCategory: $l->getVatCategory(),
			vatRate: ScaledDecimal::toString($l->getVatRateE6()),
			netAmount: $money($l->getNetAmount()),
		), $this->lines->findByDocument($companyId, $d->getId()));

		$exemption = $draftNotes !== null && $d->getSmallBusiness() ? $draftNotes('E') : null;
		$taxes = array_map(static function (DocumentTax $t) use ($money, &$exemption): array {
			if ($t->getVatCategory() === 'E' && $t->getExemptionReason() !== null) {
				$exemption ??= $t->getExemptionReason();
			}
			return [
				'category' => $t->getVatCategory(),
				'rate' => ScaledDecimal::toString($t->getVatRateE6()),
				'base' => $money($t->getBaseAmount()),
				'tax' => $money($t->getTaxAmount()),
				'exemption' => $t->getExemptionReason(),
			];
		}, $this->taxes->findByDocument($companyId, $d->getId()));
		if ($taxes === [] && $d->getStatus() !== 'final') {
			// Drafts have no stored VAT breakdown yet; compute it like finalization will
			$vat = new VatBreakdown($currency);
			foreach ($lines as $line) {
				$vat->addLine($line->vatCategory, $line->vatRate, $line->netAmount);
			}
			foreach ($vat->getGroups() as $group) {
				$taxes[] = $group + ['exemption' => $draftNotes !== null ? $draftNotes($group['category']) : null];
			}
		}

		$referenced = null;
		if ($d->getReferencedDocumentId() !== null) {
			/** @var Document $referenced */
			$referenced = $this->documents->findInCompany($companyId, $d->getReferencedDocumentId());
		}

		return new InvoiceData(
			type: $d->getType(),
			number: $number,
			issueDate: self::date($d->getIssueDate()) ?? new DateTimeImmutable('today'),
			currency: $currency,
			language: $d->getLanguage() ?: 'de',
			seller: $seller,
			buyer: $buyer,
			lines: $lines,
			taxes: $taxes,
			netTotal: $money($d->getNetTotal()),
			taxTotal: $money($d->getTaxTotal()),
			grossTotal: $money($d->getGrossTotal()),
			smallBusiness: (bool)$d->getSmallBusiness(),
			smallBusinessNote: $d->getSmallBusiness() ? $exemption : null,
			serviceDateFrom: self::date($d->getServiceDateFrom()),
			serviceDateTo: self::date($d->getServiceDateTo()),
			dueDate: self::date($d->getDueDate()) ?? $dueDate,
			title: $d->getTitle(),
			introText: $d->getIntroText(),
			outroText: $d->getOutroText(),
			buyerReference: $d->getBuyerReference() ?? ($buyer['buyer_reference'] ?? null),
			referencedNumber: $referenced?->getNumber(),
			referencedIssueDate: self::date($referenced?->getIssueDate()),
			validUntil: self::date($d->getValidUntil()) ?? $validUntil,
			cashDiscount: is_array($buyer['sepa_direct_debit'] ?? null) ? null : self::cashDiscount($d),
			prepayment: (bool)$d->getPrepayment(),
		);
	}

	/** @return ?array{percent: string, days: int, until: DateTimeImmutable, amount: Money} */
	private static function cashDiscount(Document $d): ?array {
		$amount = CashDiscount::amount($d);
		return $amount === 0 ? null : [
			'percent' => ScaledDecimal::toString((int)$d->getDiscountPercentE6()),
			'days' => (int)$d->getDiscountDays(),
			'until' => self::daysAfterIssue($d, (int)$d->getDiscountDays()),
			'amount' => Money::ofMinor($amount, $d->getCurrency()),
		];
	}

	private static function daysAfterIssue(Document $d, int $days): DateTimeImmutable {
		return (self::date($d->getIssueDate()) ?? new DateTimeImmutable('today'))->modify('+' . $days . ' days');
	}

	private static function date(?string $value): ?DateTimeImmutable {
		return $value === null || $value === '' ? null : new DateTimeImmutable(substr($value, 0, 10));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Money\LineAmount;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Money\VatBreakdown;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Finalizes ("festschreiben") an invoice or credit note.
 *
 * Everything happens in one transaction: recalculating totals, freezing
 * company and customer data as snapshots, assigning the gapless number,
 * computing the content hash and writing the audit entry. Either all of it
 * is committed or nothing is, so a failure never consumes a number.
 *
 * After finalization the document content must not change anymore
 * (BAO § 131, GoBD); corrections are made with a credit note.
 *
 * Not yet checked here (follow-up): country-specific mandatory fields via the
 * country module, and that the PDF/XML could be generated.
 */
class DocumentFinalizer {
	use TTransactional;

	private const FINALIZABLE_TYPES = ['invoice', 'credit_note'];
	public const DEFAULT_PAYMENT_DAYS = 14;

	public function __construct(
		private IDBConnection $db,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private NumberRangeService $numberRanges,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private CountryRegistry $countries,
		private DirectDebitTerms $directDebitTerms,
		private PaymentService $payments,
		private AuditLogEntryMapper $auditEntries,
		private DownPayments $downPayments,
	) {
	}

	/**
	 * @param ?string $revision state the user has seen, see revision()
	 * @throws FinalizationException
	 * @throws DoesNotExistException if the document does not exist in this company
	 */
	public function finalize(int $companyId, int $documentId, string $userId, ?string $revision = null): Document {
		$document = $this->documents->findInCompany($companyId, $documentId);
		$draftDate = $document->getIssueDate();
		$issueDate = $this->issueDate($document);
		// Outside the transaction, see NumberRangeService::prepare()
		$this->numberRanges->prepare($companyId, $document->getType(), $issueDate);

		return $this->atomic(function () use ($companyId, $documentId, $userId, $issueDate, $draftDate, $revision): Document {
			// Lock before reading: another request may be finalizing, changing
			// or deleting the same draft
			$this->audit->lock($companyId);
			$document = $this->documents->findInCompany($companyId, $documentId);
			$this->assertFinalizable($document);

			$company = $this->companies->find($companyId);
			$customer = $this->loadCustomer($companyId, $document);
			$lines = $this->lines->findByDocument($companyId, $documentId);
			self::assertRevision($document, $lines, $revision);
			$draftRevision = self::revision($document, $lines);
			if ($document->getIssueDate() !== $draftDate) {
				// The number range was prepared for the other date
				throw self::changed();
			}
			$this->validateLines($document, $lines);

			$vat = $this->recalculate($document, $lines);
			// Credit notes are exported as UNTDID 1001 type 381 with positive
			// amounts; the type implies the sign. A
			// negative total is therefore never valid for either type.
			if ($vat->getGrossTotal()->isNegative()) {
				throw new FinalizationException('total', 'The total must not be negative. Use a credit note (with positive amounts) to correct an invoice.');
			}
			$this->assertConsistent($company, $document);
			$this->downPayments->assertDeductible($document, $lines);
			$this->storeTaxes($companyId, $documentId, $vat, $this->exemptionReasons($document));

			$now = $this->time->getTime();
			$document->setIssueDate($issueDate->format('Y-m-d'));
			if ($document->getType() === 'invoice' && $document->getDueDate() === null) {
				$days = self::paymentDays($company, $customer);
				$document->setDueDate($issueDate->modify('+' . $days . ' days')->format('Y-m-d'));
			}
			$document->setCompanySnapshot(CanonicalJson::encode(self::companySnapshot($company)));
			$directDebit = $this->directDebitTerms->forDocument($company, $customer, $document);
			if ($directDebit === null && $document->getPaymentMeans() === 'direct_debit') {
				throw new FinalizationException('direct_debit', 'The invoice is to be paid by direct debit, but the customer has no usable SEPA mandate (or the creditor identifier or IBAN of the company is missing).');
			}
			if ($directDebit !== null) {
				// We collect the full amount, so there is nothing to deduct
				$document->setDiscountPercentE6(null);
				$document->setDiscountDays(null);
			}
			$document->setCustomerSnapshot(CanonicalJson::encode(self::customerSnapshot($customer, $directDebit)));
			$document->setNumber($this->numberRanges->next($companyId, $document->getType(), $issueDate));
			$document->setStatus('final');
			$document->setFinalizedAt($now);
			$document->setFinalizedBy($userId);
			$document->setUpdatedAt($now);
			if ($document->getGrossTotal() === 0) {
				// Nothing to pay, so it must not become overdue
				$document->setPaymentStatus('paid');
			}
			$document->setContentHash(CanonicalJson::hash($this->hashedContent($document, $lines, $this->taxes->findByDocument($companyId, $documentId))));
			$this->documents->update($document);

			$this->audit->record($companyId, $userId, 'document', $documentId, 'finalize', [
				'type' => $document->getType(),
				'number' => $document->getNumber(),
				'gross_total' => $document->getGrossTotal(),
				'content_hash' => $document->getContentHash(),
				'revision' => $draftRevision,
			]);
			// A correction settles (part of) the corrected invoice
			return $document->getType() === 'credit_note' ? $this->payments->recalculate($companyId, $documentId) : $document;
		}, $this->db);
	}

	/** Payment terms of the customer, else of the company, else 14 days */
	public static function paymentDays(Company $company, ?Customer $customer): int {
		return $customer?->getPaymentTermsDays() ?? $company->getPaymentTermsDays() ?? self::DEFAULT_PAYMENT_DAYS;
	}

	/**
	 * Short hash of the stored state of a document. A client that sends it
	 * back can only change or finalize what it has seen.
	 *
	 * @param list<DocumentLine> $lines
	 */
	public static function revision(Document $document, array $lines): string {
		$header = $document->jsonSerialize();
		unset($header['updatedAt']);
		$rows = array_map(static function (DocumentLine $line): array {
			$row = [];
			foreach (array_keys($line->getFieldTypes()) as $field) {
				$row[$field] = $line->{'get' . ucfirst($field)}();
			}
			// Saving writes the lines anew, so the ids say nothing
			unset($row['id']);
			return $row;
		}, $lines);
		return substr(CanonicalJson::hash(['document' => $header, 'lines' => $rows]), 0, 16);
	}

	/**
	 * Call after locking.
	 *
	 * @param list<DocumentLine> $lines
	 * @throws FinalizationException reason "changed"
	 */
	public static function assertRevision(Document $document, array $lines, ?string $revision): void {
		if ($revision !== null && $revision !== '' && !hash_equals(self::revision($document, $lines), $revision)) {
			throw self::changed();
		}
	}

	/**
	 * For a repeated finalize request: the document must have been finalized
	 * from the draft the client has seen, or be the one it has seen since.
	 *
	 * @throws FinalizationException reason "changed"
	 */
	public function assertFinalizedFrom(int $companyId, int $documentId, ?string $revision): void {
		foreach ($this->auditEntries->findByEntity($companyId, 'document', $documentId) as $entry) {
			if ($entry->getAction() === 'finalize' && (json_decode($entry->getPayload(), true)['revision'] ?? null) === $revision) {
				return;
			}
		}
		self::assertRevision($this->documents->findInCompany($companyId, $documentId), $this->lines->findByDocument($companyId, $documentId), $revision);
	}

	public static function changed(): FinalizationException {
		return new FinalizationException('changed', 'The document was changed in the meantime. Please reload and check it.');
	}

	private function issueDate(Document $document): DateTimeImmutable {
		$date = $document->getIssueDate();
		if ($date !== null && $date !== '') {
			return new DateTimeImmutable(substr($date, 0, 10));
		}
		return new DateTimeImmutable(LocalDate::today($this->time));
	}

	private function assertFinalizable(Document $document): void {
		if (!in_array($document->getType(), self::FINALIZABLE_TYPES, true)) {
			throw new FinalizationException('type', 'Only invoices and credit notes can be finalized.');
		}
		if ($document->getStatus() !== 'draft') {
			throw new FinalizationException('status', 'The document is already finalized.');
		}
	}

	private function loadCustomer(int $companyId, Document $document): Customer {
		if ($document->getCustomerId() === null) {
			throw new FinalizationException('customer', 'The document has no customer.');
		}
		try {
			return $this->customers->findInCompany($companyId, $document->getCustomerId());
		} catch (DoesNotExistException) {
			throw new FinalizationException('customer', 'The customer of this document does not exist.');
		}
	}

	/**
	 * @param list<DocumentLine> $lines
	 */
	private function validateLines(Document $document, array $lines): void {
		if ($lines === []) {
			throw new FinalizationException('lines', 'The document has no line items.');
		}
		foreach ($lines as $line) {
			$rate = $line->getVatRateE6();
			$category = $line->getVatCategory();
			if ($document->getSmallBusiness()) {
				// Small business: no VAT may be charged at all
				if ($rate !== 0 || $category !== 'E') {
					throw new FinalizationException('vat', sprintf('Line %d: small businesses must not charge VAT (category E, 0 %%).', $line->getPosition()));
				}
				continue;
			}
			// EN 16931: standard rated (S) needs a rate > 0, all other categories 0 %
			if ($category === 'S' ? $rate <= 0 : $rate !== 0) {
				throw new FinalizationException('vat', sprintf('Line %d: VAT rate does not match category "%s".', $line->getPosition(), $category));
			}
		}
	}

	/**
	 * Checks an invoice or credit note against the company settings and the
	 * corrected invoice. Also used before the user is asked to confirm.
	 *
	 * @throws FinalizationException
	 */
	public function assertConsistent(Company $company, Document $document): void {
		$corrected = $document->getType() === 'credit_note' ? $this->correctedInvoice((int)$company->getId(), $document) : null;
		// A draft keeps the setting it was saved with. A correction follows its invoice.
		if ((bool)$document->getSmallBusiness() !== ($corrected !== null ? (bool)$corrected->getSmallBusiness() : $this->isSmallBusiness($company, $document))) {
			throw new FinalizationException('tax_status', 'This draft was saved with another "Small business" setting than applies to it now. Open the draft, save it and check the VAT before finalizing.');
		}
	}

	/** Whether a draft is one of a small business, see TaxHistory::smallBusinessFor(). */
	public function isSmallBusiness(Company $company, Document $document): bool {
		return TaxHistory::smallBusinessFor($company, $document, $this->countries->get($company->getCountryCode())->countsSmallBusinessTurnoverWhenPaid(), LocalDate::today($this->time));
	}

	/** The invoice a credit note corrects, if it may correct it. */
	private function correctedInvoice(int $companyId, Document $document): Document {
		$refId = $document->getReferencedDocumentId();
		if ($refId === null) {
			throw new FinalizationException('reference', 'A credit note must reference the corrected invoice.');
		}
		try {
			$ref = $this->documents->findInCompany($companyId, $refId);
		} catch (DoesNotExistException) {
			throw new FinalizationException('reference', 'The referenced invoice does not exist.');
		}
		if ($ref->getType() !== 'invoice' || $ref->getStatus() === 'draft') {
			throw new FinalizationException('reference', 'A credit note can only reference a finalized invoice.');
		}
		if ($ref->getCustomerId() !== $document->getCustomerId()) {
			throw new FinalizationException('reference', 'A credit note must have the same customer as the corrected invoice.');
		}
		$credits = [...$this->documents->findCorrections($companyId, $refId), $document];
		$credited = array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $credits));
		$excess = $credited - $ref->getGrossTotal();
		// Several credit notes may exceed the invoice, but only because each of them is rounded
		if ($excess > 0 && ($excess > $this->payments->splitTolerance($credits) || $this->exactGross($credits)->minus($this->exactGross([$ref]))->isGreaterThanOrEqualTo('0.01'))) {
			throw new FinalizationException('over_credit', 'With this credit note, the corrections would exceed the total of the invoice. Please reduce the amounts.');
		}
		return $ref;
	}

	/**
	 * Total of the documents with nothing rounded to cents.
	 *
	 * @param list<Document> $documents
	 */
	private function exactGross(array $documents): BigDecimal {
		$sum = BigDecimal::zero();
		foreach ($documents as $d) {
			foreach ($this->lines->findByDocument($d->getCompanyId(), (int)$d->getId()) as $line) {
				$net = LineAmount::exact(ScaledDecimal::toString($line->getQuantityE6()), ScaledDecimal::toString($line->getUnitPriceE6()), ScaledDecimal::toString($line->getDiscountPercentE6()));
				$sum = $sum->plus($net->multipliedBy(100_000_000 + $line->getVatRateE6())->dividedByExact(100_000_000));
			}
		}
		return $sum;
	}

	/**
	 * @param list<DocumentLine> $lines
	 */
	private function recalculate(Document $document, array $lines): VatBreakdown {
		$vat = new VatBreakdown($document->getCurrency());
		foreach ($lines as $line) {
			$net = LineAmount::net(
				ScaledDecimal::toString($line->getQuantityE6()),
				ScaledDecimal::toString($line->getUnitPriceE6()),
				ScaledDecimal::toString($line->getDiscountPercentE6()),
				$document->getCurrency(),
			);
			if ($line->getNetAmount() !== $net->getMinor()) {
				$line->setNetAmount($net->getMinor());
				$this->lines->update($line);
			}
			$vat->addLine($line->getVatCategory(), ScaledDecimal::toString($line->getVatRateE6()), $net);
		}
		$document->setNetTotal($vat->getNetTotal()->getMinor());
		$document->setTaxTotal($vat->getTaxTotal()->getMinor());
		$document->setGrossTotal($vat->getGrossTotal()->getMinor());
		return $vat;
	}

	/**
	 * Frozen texts for VAT exemptions (BT-120) per category, printed on the
	 * PDF and written to the e-invoice.
	 *
	 * @return callable(string): ?string category => note
	 */
	private function exemptionReasons(Document $document): callable {
		$module = $this->countries->has($document->getCountryCode()) ? $this->countries->get($document->getCountryCode()) : null;
		$language = $document->getLanguage() ?: 'de';
		return static fn (string $category): ?string => $category === 'S' ? null : $module?->getExemptionNote($category, $language);
	}

	/** @param callable(string): ?string $exemptionReason */
	private function storeTaxes(int $companyId, int $documentId, VatBreakdown $vat, callable $exemptionReason): void {
		$this->taxes->deleteByDocument($companyId, $documentId);
		foreach ($vat->getGroups() as $group) {
			$tax = new DocumentTax();
			$tax->setCompanyId($companyId);
			$tax->setDocumentId($documentId);
			$tax->setVatCategory($group['category']);
			$tax->setVatRateE6(ScaledDecimal::toInt($group['rate']));
			$tax->setBaseAmount($group['base']->getMinor());
			$tax->setTaxAmount($group['tax']->getMinor());
			$tax->setExemptionReason($exemptionReason($group['category']));
			$this->taxes->insert($tax);
		}
	}

	/** @return array<string, mixed> */
	public static function companySnapshot(Company $c): array {
		$snapshot = [
			'name' => $c->getName(), 'legal_form' => $c->getLegalForm(), 'country_code' => $c->getCountryCode(),
			'street' => $c->getStreet(), 'postal_code' => $c->getPostalCode(), 'city' => $c->getCity(),
			'email' => $c->getEmail(), 'phone' => $c->getPhone(), 'website' => $c->getWebsite(),
			'vat_id' => $c->getVatId(), 'tax_number' => $c->getTaxNumber(),
			'register_number' => $c->getRegisterNumber(), 'register_court' => $c->getRegisterCourt(),
			'small_business' => (bool)$c->getSmallBusiness(),
			'iban' => $c->getIban(), 'bic' => $c->getBic(), 'bank_name' => $c->getBankName(),
		];
		// Only present when set, so older snapshots (and hashes) stay reproducible
		if (($c->getPeppolId() ?? '') !== '') {
			$snapshot['peppol_id'] = $c->getPeppolId();
		}
		return $snapshot;
	}

	/**
	 * @param ?array<string, mixed> $directDebit see DirectDebitTerms::forDocument()
	 * @return array<string, mixed>
	 */
	public static function customerSnapshot(Customer $c, ?array $directDebit = null): array {
		$snapshot = [
			'id' => $c->getId(), 'customer_number' => $c->getCustomerNumber(), 'kind' => $c->getKind(),
			'name' => $c->getName(), 'contact_name' => $c->getContactName(),
			'street' => $c->getStreet(), 'postal_code' => $c->getPostalCode(), 'city' => $c->getCity(),
			'country_code' => $c->getCountryCode(), 'email' => $c->getEmail(),
			'vat_id' => $c->getVatId(), 'buyer_reference' => $c->getBuyerReference(),
		];
		// Only present when set, so snapshots (and content hashes) of
		// documents finalized before the field existed stay reproducible
		if (($c->getSupplierNumber() ?? '') !== '') {
			$snapshot['supplier_number'] = $c->getSupplierNumber();
		}
		if (($c->getPeppolId() ?? '') !== '') {
			$snapshot['peppol_id'] = $c->getPeppolId();
		}
		// Only present for invoices collected by SEPA direct debit, so the
		// snapshot (and content hash) of all other documents is unchanged
		if ($directDebit !== null) {
			$snapshot['sepa_direct_debit'] = $directDebit;
		}
		return $snapshot;
	}

	/**
	 * Everything that makes up the legal content of the document.
	 *
	 * @param list<DocumentLine> $lines
	 * @param list<DocumentTax> $taxes
	 * @return array<string, mixed>
	 */
	private function hashedContent(Document $d, array $lines, array $taxes): array {
		return [
			'type' => $d->getType(), 'number' => $d->getNumber(),
			'issue_date' => $d->getIssueDate(), 'service_date_from' => $d->getServiceDateFrom(),
			'service_date_to' => $d->getServiceDateTo(), 'due_date' => $d->getDueDate(),
			'currency' => $d->getCurrency(), 'country_code' => $d->getCountryCode(), 'language' => $d->getLanguage(),
			'small_business' => (bool)$d->getSmallBusiness(), 'title' => $d->getTitle(),
			'intro_text' => $d->getIntroText(), 'outro_text' => $d->getOutroText(),
			'buyer_reference' => $d->getBuyerReference(), 'referenced_document_id' => $d->getReferencedDocumentId(),
			// Only when set, so that hashes of older documents stay reproducible
			...($d->getDiscountPercentE6() !== null ? ['discount_percent_e6' => $d->getDiscountPercentE6(), 'discount_days' => $d->getDiscountDays()] : []),
			...($d->getPrepayment() ? ['prepayment' => true] : []),
			'company' => json_decode((string)$d->getCompanySnapshot(), true),
			'customer' => json_decode((string)$d->getCustomerSnapshot(), true),
			'net_total' => $d->getNetTotal(), 'tax_total' => $d->getTaxTotal(), 'gross_total' => $d->getGrossTotal(),
			'lines' => array_map(static fn (DocumentLine $l): array => [
				'position' => $l->getPosition(), 'name' => $l->getName(), 'description' => $l->getDescription(),
				'quantity_e6' => $l->getQuantityE6(), 'unit_code' => $l->getUnitCode(),
				'unit_price_e6' => $l->getUnitPriceE6(), 'discount_percent_e6' => $l->getDiscountPercentE6(),
				'vat_category' => $l->getVatCategory(), 'vat_rate_e6' => $l->getVatRateE6(), 'net_amount' => $l->getNetAmount(),
			] + (($l->getOrderPosition() ?? '') !== '' ? ['order_position' => $l->getOrderPosition()] : [])
				+ ($l->getDeductsDocumentId() !== null ? ['deducts_document_id' => $l->getDeductsDocumentId()] : []), $lines),
			'taxes' => array_map(static fn (DocumentTax $t): array => [
				'vat_category' => $t->getVatCategory(), 'vat_rate_e6' => $t->getVatRateE6(),
				'base_amount' => $t->getBaseAmount(), 'tax_amount' => $t->getTaxAmount(),
				'exemption_reason' => $t->getExemptionReason(),
			], $taxes),
		];
	}
}

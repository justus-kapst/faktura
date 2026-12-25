<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\Db\ArticleMapper;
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
use OCA\Faktura\EInvoice\CiiXmlBuilder;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\LineAmount;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Money\VatBreakdown;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Validation\Validator;
use OCA\Faktura\Vendor\Brick\Math\Exception\MathException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Drafts of quotes, invoices and credit notes.
 *
 * Immutability (BAO § 131 / GoBD): once a document is finalized, nothing
 * here may change it. Every write method checks the status inside the same
 * transaction as the write. Corrections are made with a credit note.
 */
class DocumentService {
	use TTransactional;

	public const TYPES = ['quote', 'order_confirmation', 'delivery_note', 'invoice', 'credit_note'];
	public const QUOTE_STATUSES = ['draft', 'sent', 'accepted', 'rejected'];
	/** What a document can be turned into */
	private const DERIVABLE = [
		'quote' => ['order_confirmation', 'delivery_note', 'invoice'],
		'order_confirmation' => ['delivery_note', 'invoice'],
		'delivery_note' => ['invoice'],
		'invoice' => ['credit_note', 'delivery_note'],
	];
	public const LANGUAGES = ['de', 'en'];

	/** Invoice payment means; null = direct debit when a usable mandate exists, else transfer */
	public const PAYMENT_MEANS = ['transfer', 'direct_debit'];

	public function __construct(
		private IDBConnection $db,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private SmallBusinessMonitor $smallBusiness,
		private DocumentFinalizer $finalizer,
		private AuditLogService $audit,
		private NumberRangeService $numbers,
		private InvoiceDataFactory $invoiceData,
		private CiiXmlBuilder $xmlBuilder,
		private ITimeFactory $time,
		private DownPayments $downPayments,
		private PaymentService $payments,
		private DirectDebitTerms $directDebitTerms,
		private ArticleMapper $articles,
	) {
	}

	/**
	 * @param list<string> $types
	 * @return list<Document>
	 */
	public function search(string $userId, int $companyId, array $types = [], ?string $status = null, ?int $customerId = null): array {
		$this->access->requireMember($userId, $companyId);
		// Templates of recurring invoices are listed with their schedule, not here
		return array_values(array_filter(
			$this->documents->search($companyId, array_values(array_intersect($types, self::TYPES)), $status, $customerId),
			static fn (Document $d): bool => $status === 'template' || $d->getStatus() !== 'template',
		));
	}

	/** @return array{document: Document, lines: list<DocumentLine>, taxes: list<DocumentTax>} */
	public function get(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$document = $this->documents->findInCompany($companyId, $id);
		return [
			'document' => $document,
			'lines' => $this->lines->findByDocument($companyId, $id),
			'taxes' => $this->taxes->findByDocument($companyId, $id),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @param ?Document $source document the new one is made from
	 * @param bool $prepayment down payment invoice
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input, string $status = 'draft', ?Document $source = null, bool $prepayment = false): Document {
		$this->access->requireEditor($userId, $companyId);
		if (!in_array($status, ['draft', 'template'], true)) {
			throw new \InvalidArgumentException('Invalid initial status ' . $status);
		}
		$company = $this->companies->find($companyId);
		$type = (new Validator($input))->oneOf('type', self::TYPES);
		if ($type === null || ($status === 'template' && $type !== 'invoice')) {
			throw new ValidationException(['type' => 'Invalid value']);
		}
		$now = $this->time->getTime();
		$document = new Document();
		$document->setCompanyId($companyId);
		$document->setType($type);
		$document->setStatus($status);
		$document->setSourceDocumentId($source !== null ? (int)$source->getId() : null);
		$document->setPrepayment($prepayment && $type === 'invoice');
		$document->setCurrency($company->getCurrency() ?: 'EUR');
		$document->setCountryCode($company->getCountryCode());
		$document->setCreatedBy($userId);
		$document->setCreatedAt($now);
		$document->setUpdatedAt($now);
		$input = DocumentTexts::withDefaults($company, $type, $input);
		if ($company->getDiscountPercentE6() !== null) {
			$input += ['discountPercent' => ScaledDecimal::toString($company->getDiscountPercentE6()), 'discountDays' => $company->getDiscountDays()];
		}

		return $this->atomic(function () use ($document, $company, $input, $userId, $companyId): Document {
			$document = $this->documents->insert($document);
			$this->applyDraft($company, $document, $input);
			$this->audit->record($companyId, $userId, 'document', $document->getId(), 'create', ['type' => $document->getType()]);
			return $document;
		}, $this->db);
	}

	/**
	 * Replaces header fields and all lines of a draft. Without "lines" the lines stay.
	 *
	 * @param array<string, mixed> $input with "revision", only if the draft is still in that state
	 * @throws ValidationException
	 * @throws FinalizationException reason "immutable" for finalized documents, "changed" for another revision
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Document {
		$this->access->requireEditor($userId, $companyId);
		$company = $this->companies->find($companyId);
		return $this->atomic(function () use ($company, $input, $companyId, $id): Document {
			$document = $this->lockedDraft($companyId, $id);
			$stored = $this->lines->findByDocument($companyId, $id);
			$current = DocumentFinalizer::revision($document, $stored);
			$revision = (new Validator($input))->string('revision') ?? $current;
			$input['lines'] ??= self::copyInput($document, $stored)['lines'];
			$document->setUpdatedAt($this->time->getTime());
			// Drafts follow the company settings until they are finalized, see applyDraft()
			$document->setCountryCode($company->getCountryCode());
			$this->applyDraft($company, $document, $input);
			if ($revision !== $current) {
				// Refused, unless it was stored like this already: the answer to the first try was lost
				DocumentFinalizer::assertRevision($this->documents->findInCompany($companyId, $id), $this->lines->findByDocument($companyId, $id), $current);
			}
			return $document;
		}, $this->db);
	}

	/** Drafts may be deleted; they never had a number. */
	public function delete(string $userId, int $companyId, int $id, ?string $revision = null): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id, $revision): void {
			$document = $this->lockedDraft($companyId, $id, $revision);
			if ($document->getStatus() === 'template') {
				throw new FinalizationException('template', 'This is the template of a recurring invoice. Delete the schedule instead.');
			}
			$this->lines->deleteByDocument($companyId, $id);
			$this->taxes->deleteByDocument($companyId, $id);
			$this->documents->delete($document);
			$this->audit->record($companyId, $userId, 'document', $id, 'delete', ['type' => $document->getType()]);
		}, $this->db);
	}

	public function finalize(string $userId, int $companyId, int $id, ?string $revision = null): Document {
		$this->access->requireEditor($userId, $companyId);
		$this->preflight($companyId, $id);
		return $this->finalizer->finalize($companyId, $id, $userId, $revision);
	}

	/** @throws FinalizationException reason "changed" if the document was not finalized from this revision */
	public function assertFinalizedFrom(string $userId, int $companyId, int $id, ?string $revision): void {
		$this->access->requireMember($userId, $companyId);
		$this->finalizer->assertFinalizedFrom($companyId, $id, $revision);
	}

	/**
	 * Runs the finalization checks without finalizing, so the UI can show
	 * missing data before asking for confirmation.
	 *
	 * @return array{dateNotes: list<array<string, mixed>>, hints: list<array<string, mixed>>} see dateNotes() and hints()
	 * @throws FinalizationException like finalize()
	 */
	public function check(string $userId, int $companyId, int $id): array {
		$this->access->requireEditor($userId, $companyId);
		$this->preflight($companyId, $id);
		$document = $this->documents->findInCompany($companyId, $id);
		return ['dateNotes' => $this->dateNotes($companyId, $document), 'hints' => $this->hints($document)];
	}

	/**
	 * What to know before finalizing, without a question:
	 * - "discount": the customer has taken a cash discount on the invoice this
	 *   credit note corrects; "refund" is what will be paid back
	 * - "direct_debit": the agreed cash discount falls away, because the full
	 *   amount is collected
	 *
	 * @return list<array{kind: string, discount: int, refund?: int}> amounts in cents
	 */
	private function hints(Document $document): array {
		if ($document->getStatus() === 'draft' && $document->getType() === 'invoice' && $document->getDiscountPercentE6() !== null && $this->collectedByDirectDebit($document)) {
			return [['kind' => 'direct_debit', 'discount' => CashDiscount::of($document->getGrossTotal(), $document->getDiscountPercentE6())]];
		}
		if ($document->getStatus() !== 'draft' || $document->getType() !== 'credit_note') {
			return [];
		}
		$discount = $this->payments->discountOnCorrection($document);
		return $discount === null ? [] : [['kind' => 'discount'] + $discount];
	}

	/** Whether the invoice made from this draft or template will be collected by direct debit, so that a cash discount falls away */
	public function collectedByDirectDebit(Document $document): bool {
		if (!in_array($document->getStatus(), ['draft', 'template'], true) || $document->getType() !== 'invoice' || $document->getCustomerId() === null) {
			return false;
		}
		$company = $this->companies->find($document->getCompanyId());
		try {
			/** @var Customer $customer */
			$customer = $this->customers->findInCompany($document->getCompanyId(), $document->getCustomerId());
		} catch (DoesNotExistException) {
			return false;
		}
		$issued = clone $document;
		if ($issued->getDueDate() === null) {
			// As the finalization will fill it in
			$date = new DateTimeImmutable($issued->getIssueDate() ?? LocalDate::today($this->time));
			$issued->setDueDate($date->modify('+' . DocumentFinalizer::paymentDays($company, $customer) . ' days')->format('Y-m-d'));
		}
		return $this->directDebitTerms->forDocument($company, $customer, $issued) !== null;
	}

	/**
	 * What is unusual about the date of a draft. It can be right, so the user
	 * is only asked: "future", "year" (not the current one), "before" (an
	 * issued document of the same number range has a later date).
	 *
	 * @return list<array{kind: string, date: string, number?: ?string, issued?: string}>
	 */
	private function dateNotes(int $companyId, Document $document): array {
		if ($document->getStatus() !== 'draft' || !in_array($document->getType(), ['invoice', 'credit_note'], true)) {
			return [];
		}
		$today = LocalDate::today($this->time);
		$date = substr($document->getIssueDate() ?? $today, 0, 10);
		$notes = [];
		if ($date > $today) {
			$notes[] = ['kind' => 'future', 'date' => $date];
		} elseif (substr($date, 0, 4) !== substr($today, 0, 4)) {
			$notes[] = ['kind' => 'year', 'date' => $date];
		}
		$latest = $this->documents->findLatestIssued($companyId, $document->getType(),
			$this->numbers->restartsYearly($companyId, $document->getType()) ? (int)substr($date, 0, 4) : null);
		$issued = substr((string)$latest?->getIssueDate(), 0, 10);
		if ($date < $issued) {
			$notes[] = ['kind' => 'before', 'date' => $date, 'number' => $latest?->getNumber(), 'issued' => $issued];
		}
		return $notes;
	}

	/**
	 * Finalization cannot be undone, so check first that the e-invoice can be
	 * produced from the data that will be frozen (mandatory fields of seller
	 * and buyer). Otherwise a finalized invoice could never get its files.
	 *
	 * @throws FinalizationException reason "missing_data"
	 */
	private function preflight(int $companyId, int $id): void {
		$document = $this->documents->findInCompany($companyId, $id);
		if ($document->getStatus() !== 'draft' || $document->isPaper()) {
			return;
		}
		$company = $this->companies->find($companyId);
		$customer = null;
		if ($document->getCustomerId() !== null) {
			try {
				$customer = $this->customers->findInCompany($companyId, $document->getCustomerId());
			} catch (DoesNotExistException) {
			}
		}
		if ($customer === null) {
			throw new FinalizationException('customer', 'The document has no customer.');
		}
		try {
			$data = $this->invoiceData->fromDraft($document, $company, $customer, 'PREFLIGHT');
			$this->xmlBuilder->build($data, $data->needsXrechnung() ? CiiXmlBuilder::PROFILE_XRECHNUNG : CiiXmlBuilder::PROFILE_ZUGFERD);
		} catch (EInvoiceException $e) {
			throw new FinalizationException('missing_data', $e->getMessage(), $e->fields);
		}
		if ($data->needsXrechnung() && (string)$company->getIban() === '' && !isset($data->buyer['sepa_direct_debit'])) {
			// XRechnung needs payment instructions (BR-DE-1). Checked only here:
			// documents that are already issued must still get their files
			throw new FinalizationException('missing_data', 'Missing data for the e-invoice: seller IBAN', ['seller.iban']);
		}
		$missing = $this->countries->get($company->getCountryCode())->checkInvoice($data);
		if ($missing !== []) {
			throw new FinalizationException('missing_data', 'Missing data: ' . implode(', ', $missing), array_keys($missing));
		}
		$this->finalizer->assertConsistent($company, $document);
		$this->downPayments->assertDeductible($document, $this->lines->findByDocument($companyId, $id));
		if ($document->getSmallBusiness() && $document->getType() === 'invoice') {
			$this->smallBusiness->assertWithinLimits($company, $document);
		}
	}

	/** Quote workflow: draft -> sent -> accepted | rejected. Order confirmations and delivery notes end with "sent". */
	public function setQuoteStatus(string $userId, int $companyId, int $id, string $status): Document {
		$this->access->requireEditor($userId, $companyId);
		if (!in_array($status, self::QUOTE_STATUSES, true)) {
			throw new ValidationException(['status' => 'Invalid value']);
		}
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		// The number belongs to the year of the issue date
		$draftDate = $this->documents->findInCompany($companyId, $id)->getIssueDate();
		$issueDate = new DateTimeImmutable($draftDate ?? $today->format('Y-m-d'));
		$type = $this->documents->findInCompany($companyId, $id)->getType();
		if (!in_array($type, Document::PAPERS, true) || ($type !== 'quote' && !in_array($status, ['draft', 'sent'], true))) {
			throw new FinalizationException('type', 'This document does not have this status.');
		}
		$this->numbers->prepare($companyId, $type, $issueDate);
		return $this->atomic(function () use ($userId, $companyId, $id, $status, $draftDate, $issueDate): Document {
			$this->audit->lock($companyId);
			$document = $this->documents->findInCompany($companyId, $id);
			// A quote gets its number when it leaves the draft state
			if ($status !== 'draft' && $document->getNumber() === null) {
				if ($document->getIssueDate() !== $draftDate) {
					throw DocumentFinalizer::changed();
				}
				$document->setIssueDate($issueDate->format('Y-m-d'));
				$validDays = $this->companies->find($companyId)->getQuoteValidDays();
				if ($document->getType() === 'quote' && $document->getValidUntil() === null && $validDays !== null) {
					$document->setValidUntil($issueDate->modify('+' . $validDays . ' days')->format('Y-m-d'));
				}
				$document->setNumber($this->numbers->next($companyId, $document->getType(), $issueDate));
			}
			$old = $document->getStatus();
			$document->setStatus($status);
			$document->setUpdatedAt($this->time->getTime());
			$this->documents->update($document);
			$this->audit->record($companyId, $userId, 'document', $id, 'status', ['from' => $old, 'to' => $status]);
			return $document;
		}, $this->db);
	}

	/**
	 * New draft made from another document: a quote becomes an order
	 * confirmation, delivery note or invoice, an invoice a credit note that
	 * corrects it (same lines, positive amounts, reference set).
	 *
	 * An invoice takes off the paid down payments of the order.
	 */
	public function derive(string $userId, int $companyId, int $sourceId, string $targetType): Document {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->get($userId, $companyId, $sourceId);
		$from = $source['document'];
		if (!in_array($targetType, self::DERIVABLE[$from->getType()] ?? [], true) || ($from->getType() === 'invoice' && $from->getStatus() !== 'final')) {
			throw new FinalizationException('derive', 'A document of this type cannot be created from this one.');
		}
		$input = ['type' => $targetType] + self::copyInput($from, $source['lines']);
		$input['title'] = $targetType === 'invoice' && $from->getType() === 'quote' ? $from->getTitle() : null;
		$input['referencedDocumentId'] = $targetType === 'credit_note' ? $from->getId() : null;
		if ($targetType === 'delivery_note') {
			// What is taken off (down payments) was not delivered
			$input['lines'] = array_values(array_filter($input['lines'], static fn (array $l): bool => $l['deductsDocumentId'] === null));
		}
		if ($from->isPaper()) {
			// They have no cash discount of their own: the invoice starts with that of the company
			unset($input['discountPercent'], $input['discountDays']);
			$input = DocumentTexts::fromQuote($this->companies->find($companyId), $input);
		}
		if ($targetType === 'invoice') {
			$deductions = $this->downPayments->deductions($from);
			if ($deductions !== []) {
				$input['lines'] = [...$input['lines'], ...$deductions];
				$input['title'] ??= $from->getLanguage() === 'en' ? 'Final invoice' : 'Schlussrechnung';
			}
		}
		$document = $this->create($userId, $companyId, $input, source: $from);
		$this->acceptOrder($userId, $from, $targetType);
		return $document;
	}

	/**
	 * Draft of a down payment invoice for a quote or an order confirmation.
	 *
	 * @param array<string, mixed> $input percent
	 */
	public function downPayment(string $userId, int $companyId, int $sourceId, array $input): Document {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->get($userId, $companyId, $sourceId);
		$from = $source['document'];
		if (!in_array($from->getType(), ['quote', 'order_confirmation'], true)) {
			throw new FinalizationException('derive', 'A down payment invoice can only be created from a quote or an order confirmation.');
		}
		// The lines name the document, so it needs its number first
		$this->downPayments->lines($from, $source['lines'], $input);
		$this->acceptOrder($userId, $from, 'invoice');
		$from = $this->documents->findInCompany($companyId, $sourceId);
		$header = array_intersect_key(self::copyInput($from, []), array_flip(['customerId', 'language', 'buyerReference', 'paymentMeans']));
		return $this->create($userId, $companyId, ['type' => 'invoice', 'lines' => $this->downPayments->lines($from, $source['lines'], $input)] + $header, source: $from, prepayment: true);
	}

	/** Going on with an order means that the quote was accepted, or that the paper was handed out. */
	private function acceptOrder(string $userId, Document $from, string $targetType): void {
		if ($from->getType() === 'quote' && $from->getStatus() !== 'accepted' && $targetType !== 'delivery_note') {
			$this->setQuoteStatus($userId, $from->getCompanyId(), (int)$from->getId(), 'accepted');
		} elseif ($from->isPaper() && $from->getType() !== 'quote' && $from->getStatus() === 'draft') {
			$this->setQuoteStatus($userId, $from->getCompanyId(), (int)$from->getId(), 'sent');
		}
	}

	/**
	 * New draft of the same type with customer, texts and lines. Dates belong
	 * to the original and are left out.
	 */
	public function copy(string $userId, int $companyId, int $sourceId): Document {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->get($userId, $companyId, $sourceId);
		$from = $source['document'];
		if ((!$from->isPaper() && $from->getType() !== 'invoice') || $from->getStatus() === 'template') {
			throw new FinalizationException('copy', 'This document cannot be copied.');
		}
		if ($from->getPrepayment()) {
			throw new FinalizationException('copy', 'Create another down payment invoice from the quote or order confirmation instead.');
		}
		$input = ['serviceDateFrom' => null, 'serviceDateTo' => null] + self::copyInput($from, self::ownLines($source['lines']));
		return $this->create($userId, $companyId, ['type' => $from->getType()] + $input);
	}

	/**
	 * Without the lines that take off a down payment: that happens only once.
	 *
	 * @param list<DocumentLine> $lines
	 * @return list<DocumentLine>
	 */
	public static function ownLines(array $lines): array {
		return array_values(array_filter($lines, static fn (DocumentLine $l): bool => $l->getDeductsDocumentId() === null));
	}

	/**
	 * Header and lines of a document in the shape create() expects.
	 *
	 * @param list<DocumentLine> $lines
	 * @return array<string, mixed>
	 */
	public static function copyInput(Document $from, array $lines): array {
		return [
			'customerId' => $from->getCustomerId(),
			'language' => $from->getLanguage(),
			'serviceDateFrom' => $from->getServiceDateFrom(),
			'serviceDateTo' => $from->getServiceDateTo(),
			'buyerReference' => $from->getBuyerReference(),
			'paymentMeans' => $from->getPaymentMeans(),
			'discountPercent' => $from->getDiscountPercentE6() === null ? null : ScaledDecimal::toString($from->getDiscountPercentE6()),
			'discountDays' => $from->getDiscountDays(),
			'title' => $from->getTitle(),
			'introText' => $from->getIntroText(),
			'outroText' => $from->getOutroText(),
			'lines' => array_map(static fn (DocumentLine $l): array => [
				'deductsDocumentId' => $l->getDeductsDocumentId(),
				'articleId' => $l->getArticleId(),
				'name' => $l->getName(),
				'description' => $l->getDescription(),
				'quantity' => ScaledDecimal::toString($l->getQuantityE6()),
				'unitCode' => $l->getUnitCode(),
				'unitPrice' => ScaledDecimal::toString($l->getUnitPriceE6()),
				'discountPercent' => ScaledDecimal::toString($l->getDiscountPercentE6()),
				'vatRateKey' => $l->getVatRateKey(),
				'orderPosition' => $l->getOrderPosition(),
			], $lines),
		];
	}

	/** Drafts and recurring templates can be edited and deleted. */
	private function lockedDraft(int $companyId, int $id, ?string $revision = null): Document {
		// Lock before reading, so the status cannot change until the commit
		$this->audit->lock($companyId);
		$document = $this->documents->findInCompany($companyId, $id);
		if ($document->getStatus() !== 'draft' && $document->getStatus() !== 'template') {
			throw new FinalizationException('immutable', 'Finalized documents cannot be changed. Create a credit note to correct an invoice.');
		}
		DocumentFinalizer::assertRevision($document, $this->lines->findByDocument($companyId, $id), $revision);
		return $document;
	}

	/**
	 * Validates and stores the header and lines, then recalculates totals so
	 * lists and the editor show the same numbers finalization will produce.
	 *
	 * @param array<string, mixed> $input
	 */
	private function applyDraft(Company $company, Document $d, array $input): void {
		$v = new Validator($input);
		$companyId = $company->getId();

		$customerId = $v->int('customerId', 1);
		if ($customerId !== null) {
			try {
				$this->customers->findInCompany($companyId, $customerId);
			} catch (DoesNotExistException) {
				$v->addError('customerId', 'Invalid value');
			}
		}
		$d->setCustomerId($customerId);
		$d->setIssueDate($v->date('issueDate'));
		$d->setServiceDateFrom($v->date('serviceDateFrom'));
		$d->setServiceDateTo($v->date('serviceDateTo') ?? $d->getServiceDateFrom());
		if ($d->getServiceDateFrom() !== null && $d->getServiceDateTo() < $d->getServiceDateFrom()) {
			$v->addError('serviceDateTo', 'Must not be before the start date');
		}
		$d->setDueDate($v->date('dueDate', openEnd: true));
		$d->setValidUntil($d->getType() === 'quote' ? $v->date('validUntil', openEnd: true) : null);
		if ($d->getValidUntil() !== null && $d->getIssueDate() !== null && $d->getValidUntil() < $d->getIssueDate()) {
			$v->addError('validUntil', 'Must not be before the issue date');
		}
		$d->setLanguage((string)$v->oneOf('language', self::LANGUAGES, 'de'));
		$d->setTitle($v->string('title'));
		$d->setIntroText($v->string('introText', false, 10000));
		$d->setOutroText($v->string('outroText', false, 10000));
		$d->setBuyerReference($v->string('buyerReference', false, 64));
		$percent = $d->getType() === 'invoice' && !$d->getPrepayment() ? $v->decimalE6('discountPercent') : null;
		$days = $d->getType() === 'invoice' && !$d->getPrepayment() ? $v->int('discountDays', 0, 365) : null;
		if ($percent !== null && $percent >= 100_000_000) {
			$v->addError('discountPercent', 'Out of range');
		}
		if (($percent ?? 0) > 0 && $days === null) {
			$v->addError('discountDays', 'Required');
		}
		$d->setDiscountPercentE6(($percent ?? 0) > 0 ? $percent : null);
		$d->setDiscountDays(($percent ?? 0) > 0 ? $days : null);
		$d->setPaymentMeans($d->getType() === 'invoice' ? $v->oneOf('paymentMeans', self::PAYMENT_MEANS) : null);
		$d->setReferencedDocumentId($d->getType() === 'credit_note' ? $v->int('referencedDocumentId', 1) : null);
		$corrected = $this->correctedInvoice($d);
		// A correction takes back what the invoice charged, whatever applies today
		$d->setSmallBusiness($corrected !== null ? (bool)$corrected->getSmallBusiness() : $this->finalizer->isSmallBusiness($company, $d));

		$rates = $this->ratesFor($company, $d, $corrected);
		$rawLines = $input['lines'] ?? [];
		if (!is_array($rawLines) || count($rawLines) > 500) {
			$v->addError('lines', 'Invalid value');
			$rawLines = [];
		}
		$lines = [];
		foreach (array_values($rawLines) as $i => $raw) {
			$lines[] = $this->line($d, $i, is_array($raw) ? $raw : [], $rates, $v);
		}
		$v->throwIfInvalid();

		$this->lines->deleteByDocument($companyId, $d->getId());
		foreach ($lines as $line) {
			$this->lines->insert($line);
		}
		$this->setTotals($d, $lines);
		$this->documents->update($d);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @param array<string, VatRate> $rates
	 */
	private function line(Document $d, int $index, array $raw, array $rates, Validator $outer): DocumentLine {
		$v = new Validator($raw);
		$line = new DocumentLine();
		$line->setCompanyId($d->getCompanyId());
		$line->setDocumentId($d->getId());
		$line->setPosition($index + 1);
		$line->setArticleId($v->int('articleId', 1));
		$line->setName((string)$v->string('name', true));
		$line->setDescription($v->string('description', false, 10000));
		$line->setQuantityE6($v->decimalE6('quantity', true, true) ?? 0);
		$line->setUnitCode((string)$v->oneOf('unitCode', PdfTexts::unitCodes(), 'C62'));
		$line->setUnitPriceE6($v->decimalE6('unitPrice', true, true) ?? 0);
		$discount = $v->decimalE6('discountPercent') ?? 0;
		if ($discount > 100_000_000) {
			$v->addError('discountPercent', 'Out of range');
		}
		$line->setDiscountPercentE6($discount);
		$deducts = $d->getType() === 'invoice' ? $v->int('deductsDocumentId', 1) : null;
		if ($deducts !== null && !$this->isPrepayment($d->getCompanyId(), $deducts)) {
			$v->addError('deductsDocumentId', 'Invalid value');
		}
		$line->setDeductsDocumentId($deducts);
		$line->setOrderPosition($v->string('orderPosition', false, 32));

		$key = $raw['vatRateKey'] ?? null;
		$this->setTax($line, (bool)$d->getSmallBusiness(), $rates, $d->getSmallBusiness() ? (is_string($key) ? $key : null) : $v->oneOf('vatRateKey', array_keys($rates)));
		try {
			$net = LineAmount::net(
				ScaledDecimal::toString($line->getQuantityE6()),
				ScaledDecimal::toString($line->getUnitPriceE6()),
				ScaledDecimal::toString($line->getDiscountPercentE6()),
				$d->getCurrency(),
			)->getMinor();
		} catch (MathException) {
			$net = PHP_INT_MAX;
		}
		// The sum of 500 such lines with VAT must fit as well
		if (abs($net) > intdiv(PHP_INT_MAX, 1000)) {
			$v->addError('unitPrice', 'Out of range');
		}
		$line->setNetAmount($net);

		foreach ($v->errors() as $field => $message) {
			$outer->addError(sprintf('lines.%d.%s', $index, $field), $message);
		}
		return $line;
	}

	/**
	 * VAT rates valid on the date of supply (the end of the service period),
	 * falling back to the issue date and today.
	 *
	 * @return array<string, VatRate> key => rate
	 */
	private function ratesFor(Company $company, Document $d, ?Document $corrected): array {
		$date = $d->getServiceDateTo() ?? $corrected?->getServiceDateTo() ?? $corrected?->getIssueDate() ?? $d->getIssueDate() ?? LocalDate::today($this->time);
		$rates = [];
		foreach ($this->countries->get($company->getCountryCode())->getVatRates(new DateTimeImmutable($date)) as $rate) {
			$rates[$rate->key] = $rate;
		}
		return $rates;
	}

	private function isPrepayment(int $companyId, int $id): bool {
		try {
			$invoice = $this->documents->findInCompany($companyId, $id);
		} catch (DoesNotExistException) {
			return false;
		}
		return $invoice->getPrepayment() && $invoice->getStatus() === 'final';
	}

	/**
	 * @param array<string, VatRate> $rates
	 * @param ?string $key null: the rate of the article, otherwise the standard rate
	 */
	private function setTax(DocumentLine $line, bool $smallBusiness, array $rates, ?string $key): void {
		if ($key === null && $line->getArticleId() !== null) {
			try {
				$key = $this->articles->findInCompany($line->getCompanyId(), $line->getArticleId())->getVatRateKey();
			} catch (DoesNotExistException) {
			}
		}
		$key = isset($rates[$key ?? '']) ? $key : 'standard';
		$rate = $rates[$key] ?? null;
		// Kept without VAT as well: it applies as soon as the company is no longer a small business
		$line->setVatRateKey($key);
		$line->setVatCategory($smallBusiness ? 'E' : $rate?->category ?? 'S');
		$line->setVatRateE6($smallBusiness || $rate === null ? 0 : ScaledDecimal::toInt($rate->rate));
	}

	/**
	 * Drafts and the templates of recurring invoices follow the setting "Small
	 * business" when it changes, so that the lists and the editor show what
	 * will be invoiced. The day of the supply decides, so drafts for what was
	 * supplied before the change stay as they are. Left out, and refused by the finalization until they
	 * are saved again: drafts that take off a down payment, because its VAT
	 * does not change. Credit notes follow their invoice.
	 *
	 * @return int number of documents changed
	 */
	public function followTaxSetting(int $companyId): int {
		return $this->atomic(function () use ($companyId): int {
			$this->audit->lock($companyId);
			$company = $this->companies->find($companyId);
			$changed = 0;
			foreach (['draft', 'template'] as $status) {
				foreach ($this->documents->search($companyId, ['invoice', ...Document::PAPERS], $status, null) as $document) {
					$small = $this->finalizer->isSmallBusiness($company, $document);
					if ((bool)$document->getSmallBusiness() === $small) {
						continue;
					}
					$lines = $this->lines->findByDocument($companyId, (int)$document->getId());
					if (count(self::ownLines($lines)) !== count($lines)) {
						continue;
					}
					$document->setSmallBusiness($small);
					$rates = $this->ratesFor($company, $document, null);
					foreach ($lines as $line) {
						$this->setTax($line, $small, $rates, $line->getVatRateKey());
						$this->lines->update($line);
					}
					$this->setTotals($document, $lines);
					$document->setUpdatedAt($this->time->getTime());
					$this->documents->update($document);
					$changed++;
				}
			}
			return $changed;
		}, $this->db);
	}

	/** @param list<DocumentLine> $lines */
	private function setTotals(Document $d, array $lines): void {
		$vat = new VatBreakdown($d->getCurrency());
		foreach ($lines as $line) {
			$vat->addLine($line->getVatCategory(), ScaledDecimal::toString($line->getVatRateE6()), Money::ofMinor($line->getNetAmount(), $d->getCurrency()));
		}
		$d->setNetTotal($vat->getNetTotal()->getMinor());
		$d->setTaxTotal($vat->getTaxTotal()->getMinor());
		$d->setGrossTotal($vat->getGrossTotal()->getMinor());
	}

	/** The issued invoice a credit note draft refers to; the finalization insists on one. */
	private function correctedInvoice(Document $d): ?Document {
		if ($d->getReferencedDocumentId() === null) {
			return null;
		}
		try {
			$invoice = $this->documents->findInCompany($d->getCompanyId(), $d->getReferencedDocumentId());
		} catch (DoesNotExistException) {
			return null;
		}
		return $invoice->getType() === 'invoice' && $invoice->getStatus() === 'final' ? $invoice : null;
	}
}

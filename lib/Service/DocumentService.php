<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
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
use OCA\Faktura\Validation\Validator;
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

	public const TYPES = ['quote', 'invoice', 'credit_note'];
	public const QUOTE_STATUSES = ['draft', 'sent', 'accepted', 'rejected'];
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
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input, string $status = 'draft'): Document {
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
		$document->setCurrency($company->getCurrency() ?: 'EUR');
		$document->setCountryCode($company->getCountryCode());
		$document->setSmallBusiness((bool)$company->getSmallBusiness());
		$document->setCreatedBy($userId);
		$document->setCreatedAt($now);
		$document->setUpdatedAt($now);
		$input = DocumentTexts::withDefaults($company, $type, $input);

		return $this->atomic(function () use ($document, $company, $input, $userId, $companyId): Document {
			$document = $this->documents->insert($document);
			$this->applyDraft($company, $document, $input);
			$this->audit->record($companyId, $userId, 'document', $document->getId(), 'create', ['type' => $document->getType()]);
			return $document;
		}, $this->db);
	}

	/**
	 * Replaces header fields and all lines of a draft.
	 *
	 * @param array<string, mixed> $input with "revision", only if the draft is still in that state
	 * @throws ValidationException
	 * @throws FinalizationException reason "immutable" for finalized documents, "changed" for another revision
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Document {
		$this->access->requireEditor($userId, $companyId);
		$company = $this->companies->find($companyId);
		return $this->atomic(function () use ($company, $input, $companyId, $id): Document {
			$document = $this->lockedDraft($companyId, $id, (new Validator($input))->string('revision'));
			$document->setUpdatedAt($this->time->getTime());
			// Drafts follow the current company settings until they are finalized
			$document->setSmallBusiness((bool)$company->getSmallBusiness());
			$document->setCountryCode($company->getCountryCode());
			$this->applyDraft($company, $document, $input);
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
	 * @throws FinalizationException like finalize()
	 */
	public function check(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$this->preflight($companyId, $id);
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
		if ($document->getStatus() !== 'draft' || $document->getType() === 'quote') {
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
		if ($company->getSmallBusiness() && $document->getType() === 'invoice') {
			// The turnover that crosses the limit is already taxable (DE § 19 UStG,
			// AT § 6 Abs. 1 Z 27 UStG beyond the tolerance), so such an invoice
			// must not be issued without VAT.
			$year = (int)substr($document->getIssueDate() ?? LocalDate::today($this->time), 0, 4);
			if ($this->smallBusiness->excess($company, $year, $document->getGrossTotal()) > 0) {
				throw new FinalizationException('small_business_limit', 'With this invoice the turnover exceeds the small business limit. The invoice must show VAT: turn off the small business setting and charge VAT.');
			}
		}
	}

	/** Quote workflow: draft -> sent -> accepted | rejected. */
	public function setQuoteStatus(string $userId, int $companyId, int $id, string $status): Document {
		$this->access->requireEditor($userId, $companyId);
		if (!in_array($status, self::QUOTE_STATUSES, true)) {
			throw new ValidationException(['status' => 'Invalid value']);
		}
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		// The number belongs to the year of the issue date
		$draftDate = $this->documents->findInCompany($companyId, $id)->getIssueDate();
		$issueDate = new DateTimeImmutable($draftDate ?? $today->format('Y-m-d'));
		$this->numbers->prepare($companyId, 'quote', $issueDate);
		return $this->atomic(function () use ($userId, $companyId, $id, $status, $draftDate, $issueDate): Document {
			$this->audit->lock($companyId);
			$document = $this->documents->findInCompany($companyId, $id);
			if ($document->getType() !== 'quote') {
				throw new FinalizationException('type', 'Only quotes have this status.');
			}
			// A quote gets its number when it leaves the draft state
			if ($status !== 'draft' && $document->getNumber() === null) {
				if ($document->getIssueDate() !== $draftDate) {
					throw DocumentFinalizer::changed();
				}
				$document->setIssueDate($issueDate->format('Y-m-d'));
				$validDays = $this->companies->find($companyId)->getQuoteValidDays();
				if ($document->getValidUntil() === null && $validDays !== null) {
					$document->setValidUntil($issueDate->modify('+' . $validDays . ' days')->format('Y-m-d'));
				}
				$document->setNumber($this->numbers->next($companyId, 'quote', $issueDate));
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
	 * New invoice draft from a quote, or a credit note draft correcting an
	 * invoice (same lines, positive amounts, reference set).
	 */
	public function derive(string $userId, int $companyId, int $sourceId, string $targetType): Document {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->get($userId, $companyId, $sourceId);
		$from = $source['document'];
		$allowed = ($from->getType() === 'quote' && $targetType === 'invoice')
			|| ($from->getType() === 'invoice' && $from->getStatus() === 'final' && $targetType === 'credit_note');
		if (!$allowed) {
			throw new FinalizationException('derive', sprintf('A %s cannot be created from this document.', $targetType));
		}
		$input = ['type' => $targetType] + self::copyInput($from, $source['lines']);
		$input['title'] = $targetType === 'credit_note' ? null : $from->getTitle();
		$input['referencedDocumentId'] = $targetType === 'credit_note' ? $from->getId() : null;
		if ($from->getType() === 'quote') {
			$input = DocumentTexts::fromQuote($this->companies->find($companyId), $input);
		}
		$document = $this->create($userId, $companyId, $input);
		if ($from->getType() === 'quote' && $from->getStatus() !== 'accepted') {
			$this->setQuoteStatus($userId, $companyId, $sourceId, 'accepted');
		}
		return $document;
	}

	/**
	 * New draft of the same type with customer, texts and lines. Dates belong
	 * to the original and are left out.
	 */
	public function copy(string $userId, int $companyId, int $sourceId): Document {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->get($userId, $companyId, $sourceId);
		$from = $source['document'];
		if (!in_array($from->getType(), ['invoice', 'quote'], true) || $from->getStatus() === 'template') {
			throw new FinalizationException('copy', 'Only invoices and quotes can be copied.');
		}
		$input = ['serviceDateFrom' => null, 'serviceDateTo' => null] + self::copyInput($from, $source['lines']);
		return $this->create($userId, $companyId, ['type' => $from->getType()] + $input);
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
			'title' => $from->getTitle(),
			'introText' => $from->getIntroText(),
			'outroText' => $from->getOutroText(),
			'lines' => array_map(static fn (DocumentLine $l): array => [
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
		$d->setIssueDate(self::date($v, 'issueDate'));
		$d->setServiceDateFrom(self::date($v, 'serviceDateFrom'));
		$d->setServiceDateTo(self::date($v, 'serviceDateTo') ?? $d->getServiceDateFrom());
		if ($d->getServiceDateFrom() !== null && $d->getServiceDateTo() < $d->getServiceDateFrom()) {
			$v->addError('serviceDateTo', 'Must not be before the start date');
		}
		$d->setDueDate(self::date($v, 'dueDate'));
		$d->setValidUntil($d->getType() === 'quote' ? self::date($v, 'validUntil') : null);
		if ($d->getValidUntil() !== null && $d->getIssueDate() !== null && $d->getValidUntil() < $d->getIssueDate()) {
			$v->addError('validUntil', 'Must not be before the issue date');
		}
		$d->setLanguage((string)$v->oneOf('language', self::LANGUAGES, 'de'));
		$d->setTitle($v->string('title'));
		$d->setIntroText($v->string('introText', false, 10000));
		$d->setOutroText($v->string('outroText', false, 10000));
		$d->setBuyerReference($v->string('buyerReference', false, 64));
		$d->setPaymentMeans($d->getType() === 'invoice' ? $v->oneOf('paymentMeans', self::PAYMENT_MEANS) : null);
		$d->setReferencedDocumentId($d->getType() === 'credit_note' ? $v->int('referencedDocumentId', 1) : null);
		$corrected = $this->correctedInvoice($d);
		if ($corrected !== null) {
			// A correction takes back what the invoice charged, whatever applies today
			$d->setSmallBusiness((bool)$corrected->getSmallBusiness());
		}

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
		$vat = new VatBreakdown($d->getCurrency());
		foreach ($lines as $line) {
			$this->lines->insert($line);
			$vat->addLine($line->getVatCategory(), ScaledDecimal::toString($line->getVatRateE6()), Money::ofMinor($line->getNetAmount(), $d->getCurrency()));
		}
		$d->setNetTotal($vat->getNetTotal()->getMinor());
		$d->setTaxTotal($vat->getTaxTotal()->getMinor());
		$d->setGrossTotal($vat->getGrossTotal()->getMinor());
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
		$line->setOrderPosition($v->string('orderPosition', false, 32));

		if ($d->getSmallBusiness()) {
			$line->setVatRateKey(null);
			$line->setVatCategory('E');
			$line->setVatRateE6(0);
		} else {
			$key = (string)$v->oneOf('vatRateKey', array_keys($rates), 'standard');
			$rate = $rates[$key] ?? null;
			$line->setVatRateKey($key);
			$line->setVatCategory($rate?->category ?? 'S');
			$line->setVatRateE6($rate === null ? 0 : ScaledDecimal::toInt($rate->rate));
		}
		$line->setNetAmount(LineAmount::net(
			ScaledDecimal::toString($line->getQuantityE6()),
			ScaledDecimal::toString($line->getUnitPriceE6()),
			ScaledDecimal::toString($line->getDiscountPercentE6()),
			$d->getCurrency(),
		)->getMinor());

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

	private static function date(Validator $v, string $field): ?string {
		$value = $v->string($field, false, 10);
		if ($value === null) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
			$v->addError($field, 'Invalid date');
			return null;
		}
		return $value;
	}
}

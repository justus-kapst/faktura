<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Controller\DocumentController;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\EInvoice\UblXmlBuilder;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\EbInterface\EbInterfaceExporter;
use OCA\Faktura\Export\Ubl\UblExporter;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\ToolResult;
use OCA\Faktura\Service\ArticleService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\SmallBusinessMonitor;
use OCA\Faktura\Service\VatReturnService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/** Companies, quotes, invoices, credit notes and the reports built on them. */
class DocumentTools implements ToolProvider {
	public function __construct(
		private CompanyService $companies,
		private ArticleService $articles,
		private DocumentService $documents,
		private DocumentExportService $export,
		private DocumentPreviewService $preview,
		private DocumentMailService $mail,
		private EbInterfaceExporter $ebInterface,
		private UblExporter $ubl,
		private CustomerMapper $customers,
		private BankImportService $bank,
		private DunningService $dunning,
		private PaymentService $payments,
		private CashBasisService $cashBasis,
		private CashBookService $cashBook,
		private VatReturnService $vatReturns,
		private SmallBusinessMonitor $smallBusiness,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function tools(): array {
		$id = ['id' => Schema::int('ID of the document')];
		return [
			// --- read ---
			new Tool('list_companies', 'read', 'List companies',
				'Companies (own businesses) the user is a member of, with the user\'s role (owner, member or viewer; viewers can only read).',
				Schema::object(),
				fn (Args $a, string $u) => array_map(
					static fn (array $m): array => $m['company']->jsonSerialize() + ['role' => $m['role']],
					$this->companies->listForUser($u),
				), readOnly: true, idempotent: true),
			new Tool('get_company', 'read', 'Get company',
				'Master data of a company plus the VAT rates (keys for document lines) and unit codes it can use.',
				Schema::company(),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					return [
						'company' => $this->companies->get($u, $companyId),
						'vatRates' => array_map(static fn (VatRate $r): array => [
							'key' => $r->key, 'category' => $r->category, 'rate' => $r->rate, 'label' => $r->label,
						], $this->articles->vatRates($u, $companyId)),
						'units' => PdfTexts::units('de'),
					];
				}, readOnly: true, idempotent: true),
			new Tool('list_documents', 'read', 'List quotes, invoices and credit notes',
				'Searches documents. Totals are integer cents. Returns {total, documents}: total is the number of matching documents, documents at most "limit" of them (newest first). When total is larger, get the rest with "offset" before adding anything up.',
				Schema::company([
					'types' => Schema::array(Schema::string('Document type', DocumentService::TYPES), 'Only these types'),
					'status' => Schema::string('Only this status: draft or final (quotes also sent, accepted, rejected)', ['draft', 'final', 'sent', 'accepted', 'rejected']),
					'paymentStatus' => Schema::string('Only this payment status', ['open', 'partial', 'paid']),
					'customerId' => Schema::int('Only documents of this customer'),
					'from' => Schema::date('Issued on or after'),
					'to' => Schema::date('Issued on or before'),
					'query' => Schema::string('Text in number, title or customer name'),
					'limit' => Schema::int('Maximum number of results, default 100'),
					'offset' => Schema::int('Number of results to skip, default 0'),
				]),
				fn (Args $a, string $u) => $this->listDocuments($a, $u),
				readOnly: true, idempotent: true),
			new Tool('get_document', 'read', 'Get document',
				'A quote, invoice or credit note with lines and VAT breakdown. Totals are integer cents, line values decimal strings.',
				Schema::company($id, ['id']),
				fn (Args $a, string $u) => DocumentController::presentFull($this->documents->get($u, $a->companyId(), $a->int('id'))),
				readOnly: true, idempotent: true),
			new Tool('get_document_pdf', 'read', 'Get document PDF',
				'The PDF of a document. Finalized documents return the archived file exactly as issued; drafts are rendered as preview.',
				Schema::company($id, ['id']),
				fn (Args $a, string $u) => $this->pdf($a, $u),
				readOnly: true, idempotent: true),
			new Tool('list_open_items', 'read', 'List open items',
				'Finalized invoices and credit notes that are not fully paid, with open amount (cents) and due date.',
				Schema::company(),
				function (Args $a, string $u): array {
					$items = $this->bank->openDocuments($u, $a->companyId());
					$today = LocalDate::today($this->time);
					return [
						'totalOpen' => array_sum(array_map(static fn (array $i): int => $i['type'] === 'credit_note' ? -$i['openAmount'] : $i['openAmount'], $items)),
						'items' => array_map(static fn (array $i): array => $i + ['overdue' => $i['dueDate'] !== null && $i['dueDate'] < $today], $items),
					];
				}, readOnly: true, idempotent: true),
			new Tool('list_overdue_invoices', 'read', 'List overdue invoices',
				'Overdue invoices with days overdue, current reminder level and whether the next reminder is due.',
				Schema::company(),
				fn (Args $a, string $u) => array_map(static function (array $row): array {
					unset($row['history']);
					return $row;
				}, $this->dunning->overdue($u, $a->companyId())),
				readOnly: true, idempotent: true),
			new Tool('list_payments', 'read', 'List payments of a document',
				'Payments recorded on an invoice or credit note, paid total and open amount (cents). Payments in cashBookIds are in the cash book: take them back with reverse_payment, the others with delete_payment.',
				Schema::company($id, ['id']),
				fn (Args $a, string $u) => $this->paymentState($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('list_reminders', 'read', 'List reminders of an invoice',
				'Reminders (dunning letters) issued for an invoice.',
				Schema::company($id, ['id']),
				fn (Args $a, string $u) => $this->dunning->history($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('get_revenue', 'read', 'Get revenue',
				'Revenue of a year: invoiced (finalized invoices minus credit notes, by issue date) per month, cashIncome (sales in the cash book without an invoice; add it to invoiced for the whole turnover) per month, received payments (cash basis, includes cash income) and currently open amount. Amounts in cents.',
				Schema::company(['year' => Schema::int('Year, default the current year')]),
				fn (Args $a, string $u) => $this->revenue($u, $a->companyId(), $a->optInt('year') ?? (int)substr(LocalDate::today($this->time), 0, 4)),
				readOnly: true, idempotent: true),
			new Tool('get_cash_basis_report', 'read', 'Get income/expense report',
				'Cash-basis income and expense report (Einnahmen-Ausgaben-Rechnung) of a year with profit and form fields. Amounts in cents.',
				Schema::company([
					'year' => Schema::int('Year'),
					'includeEntries' => Schema::bool('Include every single entry (long), default false'),
				], ['year']),
				function (Args $a, string $u): array {
					$report = $this->cashBasis->year($u, $a->companyId(), $a->int('year'));
					if (!$a->bool('includeEntries')) {
						unset($report['entries']);
					}
					return $report;
				}, readOnly: true, idempotent: true),
			new Tool('get_vat_report', 'read', 'Get VAT report',
				'VAT return figures (UVA / UStVA) of a month or quarter, or of a whole year for the annual return (AT U 1, DE USt 2 A). Amounts in cents. For a year, annual.open is what is left after the payments to the tax office recorded in Faktura; earlierYears are reductions of what was taxed in earlier years. downPayments.waiting are reported with their final invoice; for downPayments.choices without a month the user has to choose it in the app. pendingRefunds (Germany): credit notes of the period for paid invoices, not included as far as the money was not paid back until its end. changed: null, or invoices for which an update of Faktura (since, Unix time) changed the figures of this past period: they should be compared with what was filed.',
				Schema::company([
					'year' => Schema::int('Year'),
					'period' => Schema::string('Month "01".."12", quarter "Q1".."Q4" or "year"'),
				], ['year', 'period']),
				fn (Args $a, string $u) => $this->vatReturns->report($u, $a->companyId(), $a->int('year'), $a->string('period')),
				readOnly: true, idempotent: true),
			new Tool('get_small_business_status', 'read', 'Get small business status',
				'Turnover against the small business (Kleinunternehmer) limits, in cents; null for companies charging VAT. Germany counts what was received in the year (countsWhenPaid), Austria what was supplied. exceeded: "previous" (last year was above previousLimit, so VAT is due since 1 January), "current" or null.',
				Schema::company(),
				fn (Args $a, string $u) => ['status' => $this->smallBusiness->status($u, $a->companyId())],
				readOnly: true, idempotent: true),

			// --- drafts ---
			new Tool('create_document_draft', 'drafts', 'Create quote or invoice draft',
				'Creates a draft quote, order confirmation, delivery note or invoice. Nothing is issued: the draft gets no number and can be changed or deleted in Faktura. Returns the draft with computed totals.',
				self::documentSchema(true),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$a->oneOf('type', ['quote', 'order_confirmation', 'delivery_note', 'invoice']);
					$document = $this->documents->create($u, $companyId, $a->input());
					return DocumentController::presentFull($this->documents->get($u, $companyId, (int)$document->getId()));
				}),
			new Tool('update_document_draft', 'drafts', 'Update draft',
				'Changes a draft. Only the given fields change; "lines", if given, replaces all lines. Finalized documents cannot be changed.',
				self::documentSchema(false),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$id = $a->int('id');
					$current = $this->documents->get($u, $companyId, $id);
					$doc = $current['document'];
					$input = DocumentService::copyInput($doc, $current['lines']) + [
						'issueDate' => $doc->getIssueDate() !== null ? substr($doc->getIssueDate(), 0, 10) : null,
						'dueDate' => $doc->getDueDate() !== null ? substr($doc->getDueDate(), 0, 10) : null,
						'validUntil' => $doc->getValidUntil() !== null ? substr($doc->getValidUntil(), 0, 10) : null,
						'referencedDocumentId' => $doc->getReferencedDocumentId(),
						// Do not write back old values over a change made meanwhile
						'revision' => $a->optString('revision') ?? DocumentFinalizer::revision($doc, $current['lines']),
					];
					// The end was filled in from a single service date: it moves with it
					if (array_key_exists('serviceDateFrom', $a->input()) && $doc->getServiceDateTo() === $doc->getServiceDateFrom()) {
						$input['serviceDateTo'] = null;
					}
					$this->documents->update($u, $companyId, $id, array_merge($input, $a->input(['companyId', 'id', 'type', 'revision'])));
					return DocumentController::presentFull($this->documents->get($u, $companyId, $id));
				}, idempotent: true),
			new Tool('check_document', 'drafts', 'Check draft',
				'Checks whether a draft invoice or credit note could be finalized (complete e-invoice data, small business limit) without finalizing it. Returns ok or the missing fields. "dateNotes" says when the date is unusual (in the future, in another year, or before the date of an issued document with the same number range): ask the user whether it is right before finalizing. "hints" are facts to tell the user (amounts in cents): "discount" (the customer took a cash discount on the corrected invoice; refund = what will be paid back), "direct_debit" (the customer has a SEPA mandate, so the full amount is collected and the agreed cash discount falls away).',
				Schema::company($id, ['id']),
				function (Args $a, string $u): array {
					return ['ok' => true] + $this->documents->check($u, $a->companyId(), $a->int('id'));
				}, readOnly: true, idempotent: true),
			new Tool('create_invoice_from_quote', 'drafts', 'Create invoice draft from quote',
				'Copies a quote, order confirmation or delivery note into a new invoice draft; paid down payments are deducted. A quote is marked accepted (and gets its number if it had none).',
				Schema::company(['quoteId' => Schema::int('ID of the quote, order confirmation or delivery note')], ['quoteId']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$document = $this->documents->derive($u, $companyId, $a->int('quoteId'), 'invoice');
					return DocumentController::presentFull($this->documents->get($u, $companyId, (int)$document->getId()));
				}),

			// --- documents ---
			new Tool('finalize_document', 'documents', 'Finalize document',
				'Finalizes (issues) a draft invoice or credit note: assigns the next number, freezes it and archives PDF and e-invoice XML in Nextcloud Files. Cannot be undone. Call check_document first and tell the user about its "dateNotes", then ask before calling.',
				Schema::company($id + ['revision' => Schema::string('"revision" of get_document: finalizes only if the draft was not changed since')], ['id']),
				fn (Args $a, string $u) => $this->finalize($u, $a->companyId(), $a->int('id'), $a->optString('revision')),
				destructive: true),
			new Tool('create_credit_note', 'documents', 'Create credit note draft (cancellation)',
				'Creates a credit note draft for a finalized invoice, copying its lines (full cancellation). Edit the lines for a partial correction, then finalize it.',
				Schema::company(['invoiceId' => Schema::int('ID of the finalized invoice')], ['invoiceId']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$document = $this->documents->derive($u, $companyId, $a->int('invoiceId'), 'credit_note');
					return DocumentController::presentFull($this->documents->get($u, $companyId, (int)$document->getId()));
				}),
			new Tool('set_quote_status', 'documents', 'Set quote status',
				'Sets the status of a quote (sent, accepted, rejected or back to draft). A quote gets its number when it leaves draft.',
				Schema::company($id + ['status' => Schema::string('New status', DocumentService::QUOTE_STATUSES)], ['id', 'status']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->documents->setQuoteStatus($u, $companyId, $a->int('id'), $a->string('status'));
					return DocumentController::presentFull($this->documents->get($u, $companyId, $a->int('id')));
				}, idempotent: true),
			new Tool('delete_draft', 'documents', 'Delete draft',
				'Deletes a draft document. Finalized documents cannot be deleted.',
				Schema::company($id + ['revision' => Schema::string('"revision" of get_document: deletes only if the draft was not changed since')], ['id']),
				function (Args $a, string $u): array {
					$this->documents->delete($u, $a->companyId(), $a->int('id'), $a->optString('revision'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),

			// --- mail ---
			new Tool('get_mail_suggestion', 'mail', 'Suggest e-mail for a document',
				'Suggested recipient, subject, text and attachments for sending a document.',
				Schema::company($id, ['id']),
				fn (Args $a, string $u) => $this->mail->suggestion($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('send_document', 'mail', 'Send document by e-mail',
				'Sends a finalized invoice/credit note or a quote to the customer by e-mail with PDF (and e-invoice) attached. Missing fields are taken from the suggestion. This sends real e-mail, again with every call: confirm recipient and text with the user first.',
				Schema::company($id + [
					'to' => Schema::string('Recipients, comma separated'),
					'cc' => Schema::string('CC recipients, comma separated'),
					'subject' => Schema::string('Subject'),
					'body' => Schema::string('Text'),
					'copyToCompany' => Schema::bool('Send a copy to the company e-mail address'),
				], ['id']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$id = $a->int('id');
					$suggestion = $this->mail->suggestion($u, $companyId, $id);
					$input = $a->input() + ['to' => $suggestion['to'], 'cc' => $suggestion['cc'], 'subject' => $suggestion['subject'], 'body' => $suggestion['body']];
					$this->mail->send($u, $companyId, $id, $input);
					return DocumentController::presentFull($this->documents->get($u, $companyId, $id));
				}),

			// --- exports ---
			new Tool('get_einvoice_xml', 'exports', 'Get e-invoice XML',
				'E-invoice XML of a finalized invoice or credit note: cii (ZUGFeRD/XRechnung CII, as archived), ebinterface (Austria), ubl_peppol or ubl_xrechnung.',
				Schema::company($id + ['format' => Schema::string('Format, default cii', ['cii', 'ebinterface', 'ubl_peppol', 'ubl_xrechnung'])], ['id']),
				fn (Args $a, string $u) => $this->xml($a, $u),
				readOnly: true, idempotent: true),
		];
	}

	/** @return array<string, mixed> */
	public static function documentSchema(bool $create): array {
		$line = Schema::object([
			'articleId' => Schema::int('Article to copy from (optional; name/price must still be given)'),
			'name' => Schema::string('Name of the item or service'),
			'description' => Schema::string('Longer description'),
			'quantity' => Schema::decimal('Quantity.'),
			'unitCode' => Schema::string('UN/ECE unit code, e.g. C62 (piece), HUR (hour), DAY, MON, KGM; see get_company'),
			'unitPrice' => Schema::decimal('Net unit price.'),
			'discountPercent' => Schema::decimal('Discount in percent.'),
			'vatRateKey' => Schema::string('VAT rate key, e.g. standard, reduced; see get_company'),
			'orderPosition' => Schema::string('Position in the customer\'s order'),
			'deductsDocumentId' => Schema::int('Final invoices: down payment invoice this line deducts. Pass such lines on as get_document returns them.'),
		], ['name', 'quantity', 'unitPrice']);
		$properties = [
			'customerId' => Schema::int('Customer (see list_customers)'),
			'issueDate' => Schema::date('Issue date; empty = set when finalized'),
			'serviceDateFrom' => Schema::date('Service/delivery date or start of the service period'),
			'serviceDateTo' => Schema::date('End of the service period'),
			'dueDate' => Schema::date('Due date; empty = payment terms of the customer'),
			'validUntil' => Schema::date('Quotes: valid until; empty = default of the company, if it has one'),
			'language' => Schema::string('Document language', DocumentService::LANGUAGES),
			'title' => Schema::string('Title / subject line'),
			'introText' => Schema::string($create ? 'Text above the lines; not given = default text of the company' : 'Text above the lines'),
			'outroText' => Schema::string($create ? 'Text below the lines; not given = default text of the company' : 'Text below the lines'),
			'buyerReference' => Schema::string('Buyer reference (Leitweg-ID for German public customers)'),
			'paymentMeans' => Schema::string('Invoices: transfer or direct_debit; empty = direct debit if the customer has a mandate', DocumentService::PAYMENT_MEANS),
			'discountPercent' => Schema::decimal('Invoices: cash discount (Skonto) in percent' . ($create ? '; not given = default of the company.' : '.')),
			'discountDays' => Schema::int('Invoices: days within which the cash discount may be deducted'),
			'lines' => Schema::array($line, $create ? 'Lines' : 'Lines; replaces all existing lines. Only the fields listed here, not the calculated ones that get_document returns.'),
		];
		if ($create) {
			return Schema::company(['type' => Schema::string('Document type', ['quote', 'order_confirmation', 'delivery_note', 'invoice'])] + $properties, ['type', 'customerId', 'lines']);
		}
		return Schema::company(['id' => Schema::int('ID of the draft'), 'revision' => Schema::string('"revision" of get_document: changes only if the draft was not changed since')] + $properties, ['id']);
	}

	/** @return array{total: int, documents: list<array<string, mixed>>} */
	private function listDocuments(Args $a, string $userId): array {
		$companyId = $a->companyId();
		$types = array_values(array_filter($a->array('types', false), 'is_string'));
		$list = $this->documents->search($userId, $companyId, $types, $a->optString('status'), $a->optInt('customerId'));
		$names = [];
		foreach ($this->customers->findAllInCompany($companyId, 10000) as $customer) {
			$names[$customer->getId()] = $customer->getName();
		}
		$paymentStatus = $a->optString('paymentStatus');
		$from = $a->optString('from');
		$to = $a->optString('to');
		$query = mb_strtolower((string)$a->optString('query'));
		$result = [];
		foreach ($list as $d) {
			$snapshot = $d->getCustomerSnapshot() !== null ? json_decode($d->getCustomerSnapshot(), true) : null;
			$customerName = $snapshot['name'] ?? $names[$d->getCustomerId()] ?? null;
			$issueDate = $d->getIssueDate() !== null ? substr($d->getIssueDate(), 0, 10) : null;
			if (($paymentStatus !== null && $d->getPaymentStatus() !== $paymentStatus)
				|| ($from !== null && ($issueDate === null || $issueDate < $from))
				|| ($to !== null && ($issueDate === null || $issueDate > $to))
				|| ($query !== '' && !str_contains(mb_strtolower(implode(' ', [$d->getNumber(), $d->getTitle(), $customerName])), $query))) {
				continue;
			}
			$result[] = [
				'id' => $d->getId(), 'type' => $d->getType(), 'status' => $d->getStatus(), 'number' => $d->getNumber(),
				'customerId' => $d->getCustomerId(), 'customerName' => $customerName, 'title' => $d->getTitle(),
				'issueDate' => $issueDate, 'dueDate' => $d->getDueDate() !== null ? substr($d->getDueDate(), 0, 10) : null,
				'currency' => $d->getCurrency(), 'netTotal' => $d->getNetTotal(), 'grossTotal' => $d->getGrossTotal(),
				'paidTotal' => $d->getPaidTotal(), 'paymentStatus' => $d->getPaymentStatus(), 'writtenOff' => $d->getWrittenOff(), 'sentAt' => $d->getSentAt(),
			];
		}
		return ['total' => count($result), 'documents' => array_slice($result, max(0, $a->optInt('offset') ?? 0), max(1, $a->optInt('limit') ?? 100))];
	}

	private function pdf(Args $a, string $userId): ToolResult {
		$companyId = $a->companyId();
		$id = $a->int('id');
		$document = $this->documents->get($userId, $companyId, $id)['document'];
		if ($document->getStatus() === 'final') {
			$file = $this->export->export($companyId, $id, $userId)['pdf'];
			$name = $file->getName();
			$content = $file->getContent();
		} else {
			$rendered = $this->preview->pdf($userId, $companyId, $id);
			$name = $rendered['filename'];
			$content = $rendered['pdf'];
		}
		return ToolResult::file('faktura://companies/' . $companyId . '/documents/' . $id . '/' . rawurlencode($name), 'application/pdf', $content,
			['filename' => $name, 'status' => $document->getStatus(), 'size' => strlen($content)]);
	}

	private function xml(Args $a, string $userId): ToolResult {
		$companyId = $a->companyId();
		$id = $a->int('id');
		$format = $a->oneOf('format', ['cii', 'ebinterface', 'ubl_peppol', 'ubl_xrechnung'], 'cii');
		$document = $this->documents->get($userId, $companyId, $id)['document'];
		if ($document->getStatus() !== 'final') {
			throw new ValidationException(['id' => 'Only finalized documents have an e-invoice']);
		}
		$number = (string)$document->getNumber();
		[$name, $xml] = match ($format) {
			'cii' => (function () use ($companyId, $id, $userId): array {
				$file = $this->export->export($companyId, $id, $userId)['xml'];
				return [$file->getName(), $file->getContent()];
			})(),
			'ebinterface' => [EbInterfaceExporter::fileName($number), $this->ebInterface->export($companyId, $id)],
			'ubl_peppol' => [UblExporter::fileName($number, UblXmlBuilder::PROFILE_PEPPOL), $this->ubl->export($companyId, $id, UblXmlBuilder::PROFILE_PEPPOL)],
			'ubl_xrechnung' => [UblExporter::fileName($number, UblXmlBuilder::PROFILE_XRECHNUNG), $this->ubl->export($companyId, $id, UblXmlBuilder::PROFILE_XRECHNUNG)],
		};
		return ToolResult::textFile('faktura://companies/' . $companyId . '/documents/' . $id . '/' . rawurlencode($name), 'application/xml', $xml,
			['filename' => $name, 'format' => $format]);
	}

	/** @return array<string, mixed> */
	private function finalize(string $userId, int $companyId, int $id, ?string $revision): array {
		$document = $this->documents->get($userId, $companyId, $id)['document'];
		if ($document->getStatus() === 'draft') {
			$this->documents->finalize($userId, $companyId, $id, $revision);
		} else {
			$this->documents->assertFinalizedFrom($userId, $companyId, $id, $revision);
		}
		$warning = null;
		try {
			$this->export->export($companyId, $id, $userId);
		} catch (EInvoiceException $e) {
			$warning = $e->getMessage();
		} catch (\Throwable $e) {
			$this->logger->error('Export of document failed', ['exception' => $e, 'documentId' => $id]);
			$warning = 'The document was finalized, but its files could not be stored. Call finalize_document again to retry.';
		}
		return DocumentController::presentFull($this->documents->get($userId, $companyId, $id)) + ['warning' => $warning];
	}

	/** @return array<string, mixed> */
	public function paymentState(string $userId, int $companyId, int $id): array {
		$document = $this->documents->get($userId, $companyId, $id)['document'];
		$payments = $this->payments->list($userId, $companyId, $id);
		$overpaid = $this->payments->overpaid($document);
		return [
			'payments' => $payments,
			// Payments in the cash book are reversed, not deleted
			'cashBookIds' => $this->payments->cashBookIds($userId, $companyId, $id),
			'cashBookStart' => $this->payments->cashBookStart($userId, $companyId),
			'paidTotal' => $document->getPaidTotal(),
			'paymentStatus' => $document->getPaymentStatus(),
			'openAmount' => PaymentService::openAmount($document),
		] + ($overpaid['surplus'] > 0 ? ['overpaidAmount' => $overpaid['surplus'], 'overpaidKept' => $document->getOverpaidKept() >= $overpaid['surplus']] : [])
			+ ($document->getWrittenOff() > 0 ? ['writtenOff' => $document->getWrittenOff()] : [])
			+ ($overpaid['charges'] > 0 ? ['paidCharges' => $overpaid['charges']] : []);
	}

	/** @return array<string, mixed> */
	private function revenue(string $userId, int $companyId, int $year): array {
		$months = [];
		for ($m = 1; $m <= 12; $m++) {
			$months[sprintf('%04d-%02d', $year, $m)] = ['net' => 0, 'gross' => 0, 'invoices' => 0, 'creditNotes' => 0];
		}
		$currency = null;
		foreach ($this->documents->search($userId, $companyId, ['invoice', 'credit_note'], 'final') as $d) {
			$month = substr((string)$d->getIssueDate(), 0, 7);
			if (!isset($months[$month])) {
				continue;
			}
			$currency ??= $d->getCurrency();
			$sign = $d->getType() === 'credit_note' ? -1 : 1;
			$months[$month]['net'] += $sign * $d->getNetTotal();
			$months[$month]['gross'] += $sign * $d->getGrossTotal();
			$months[$month][$d->getType() === 'credit_note' ? 'creditNotes' : 'invoices']++;
		}
		$cash = $this->cashBasis->year($userId, $companyId, $year);
		$cashIncome = $this->cashBook->incomeByMonth($userId, $companyId, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
		$open = $this->bank->openDocuments($userId, $companyId);
		return [
			'year' => $year,
			'currency' => $currency ?? $cash['currency'],
			'invoiced' => [
				'net' => array_sum(array_column($months, 'net')),
				'gross' => array_sum(array_column($months, 'gross')),
				'byMonth' => $months,
			],
			'cashIncome' => [
				'net' => array_sum(array_column($cashIncome, 'net')),
				'gross' => array_sum(array_column($cashIncome, 'gross')),
				'byMonth' => (object)$cashIncome,
			],
			'received' => $cash['income'],
			'expenses' => $cash['expenseTotal'],
			'profit' => $cash['profit'],
			'openNow' => array_sum(array_map(static fn (array $i): int => $i['type'] === 'credit_note' ? -$i['openAmount'] : $i['openAmount'], $open)),
		];
	}
}

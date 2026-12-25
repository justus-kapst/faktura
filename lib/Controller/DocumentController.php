<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\EInvoice\UblXmlBuilder;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\EbInterface\EbInterfaceExporter;
use OCA\Faktura\Export\Ubl\UblExporter;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DownPayments;
use OCA\Faktura\Service\SmallBusinessMonitor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DocumentController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private DocumentService $documents,
		private DocumentExportService $export,
		private DocumentPreviewService $preview,
		private DocumentMailService $mail,
		private DownPayments $downPayments,
		private SmallBusinessMonitor $smallBusiness,
		private EbInterfaceExporter $ebInterface,
		private UblExporter $ubl,
		private CustomerMapper $customers,
		private IUserSession $session,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** @param string $type comma separated document types */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents')]
	public function index(int $companyId, string $type = '', ?string $status = null, ?int $customerId = null): Response {
		return $this->handle(function () use ($companyId, $type, $status, $customerId): array {
			$list = $this->documents->search($this->userId(), $companyId, array_filter(explode(',', $type)), $status ?: null, $customerId);
			$names = [];
			foreach ($this->customers->findAllInCompany($companyId, 10000) as $customer) {
				$names[$customer->getId()] = $customer->getName();
			}
			return array_map(static function (Document $d) use ($names): array {
				$snapshot = $d->getCustomerSnapshot() !== null ? json_decode($d->getCustomerSnapshot(), true) : null;
				return self::presentDocument($d) + ['customerName' => $snapshot['name'] ?? $names[$d->getCustomerId()] ?? null];
			}, $list);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->full($companyId, $this->documents->create($this->userId(), $companyId, $this->request->getParams())->getId()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}')]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->full($companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->documents->update($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->full($companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/documents/{id}')]
	public function destroy(int $companyId, int $id, ?string $revision = null): Response {
		return $this->handle(function () use ($companyId, $id, $revision): array {
			$this->documents->delete($this->userId(), $companyId, $id, $revision);
			return ['deleted' => true];
		});
	}

	/** Checks whether the draft can be finalized (missing data etc.), without finalizing it. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/check')]
	public function check(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			return ['ok' => true] + $this->documents->check($this->userId(), $companyId, $id);
		});
	}

	/** The user has checked that this invoice may be issued without VAT although Faktura counts a turnover above the limit. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/small-business-checked')]
	public function smallBusinessChecked(int $companyId, int $id): Response {
		return $this->handle(fn (): array => $this->smallBusiness->confirm($this->userId(), $companyId, $id));
	}

	/**
	 * Finalizes and immediately archives PDF and XML in the user's files.
	 * If archiving fails, the document stays finalized (that cannot be undone)
	 * and the export can be retried with the same endpoint.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/finalize')]
	public function finalize(int $companyId, int $id, ?string $revision = null): Response {
		return $this->handle(function () use ($companyId, $id, $revision): array {
			$userId = $this->userId();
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
				$warning = 'The document was finalized, but its files could not be stored. Please try again.';
			}
			return $this->full($companyId, $id) + ['warning' => $warning];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/status')]
	public function status(int $companyId, int $id, string $status): Response {
		return $this->handle(function () use ($companyId, $id, $status): array {
			$this->documents->setQuoteStatus($this->userId(), $companyId, $id, $status);
			return $this->full($companyId, $id);
		});
	}

	/** Creates the next document of an order, or a credit note for an invoice. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/derive')]
	public function derive(int $companyId, int $id, string $type): Response {
		return $this->handle(fn () => $this->full($companyId, $this->documents->derive($this->userId(), $companyId, $id, $type)->getId()), Http::STATUS_CREATED);
	}

	/** Draft of a down payment invoice for a quote or an order confirmation. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/down-payment')]
	public function downPayment(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->full($companyId, $this->documents->downPayment($this->userId(), $companyId, $id, $this->request->getParams())->getId()), Http::STATUS_CREATED);
	}

	/** New draft with the customer, texts and lines of an invoice or quote. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/copy')]
	public function copy(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->full($companyId, $this->documents->copy($this->userId(), $companyId, $id)->getId()), Http::STATUS_CREATED);
	}

	/**
	 * PDF for viewing or download. Finalized documents come from the archived
	 * file, so the user sees exactly what was issued.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/pdf')]
	public function pdf(int $companyId, int $id, bool $download = false): Response {
		$response = $this->handle(function () use ($companyId, $id, $download): Response {
			$userId = $this->userId();
			$document = $this->documents->get($userId, $companyId, $id)['document'];
			if ($document->getStatus() === 'final') {
				$file = $this->export->export($companyId, $id, $userId)['pdf'];
				return self::fileResponse($file->getContent(), $file->getName(), 'application/pdf', $download);
			}
			$rendered = $this->preview->pdf($userId, $companyId, $id);
			return self::fileResponse($rendered['pdf'], $rendered['filename'], 'application/pdf', $download);
		});
		// The document view shows the PDF in a frame of the app page (same origin)
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameAncestorDomain("'self'");
		$response->setContentSecurityPolicy($csp);
		return $response;
	}

	/** Whether Nextcloud can send e-mail (hint before sending). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/mail-server')]
	public function mailServer(int $companyId): Response {
		return $this->handle(fn () => $this->mail->mailServerStatusOf($this->userId(), $companyId));
	}

	/** Suggested recipient, subject and text for sending the document. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/mail')]
	public function mailSuggestion(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->mail->suggestion($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/mail')]
	public function sendMail(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->mail->send($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->full($companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/xml')]
	public function xml(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): Response {
			// get() checks that the user is a member of the company; export() does not
			$this->documents->get($this->userId(), $companyId, $id);
			$file = $this->export->export($companyId, $id, $this->userId())['xml'];
			return self::fileResponse($file->getContent(), $file->getName(), 'application/xml', true);
		});
	}

	/**
	 * ebInterface 6.1 XML (Austrian e-invoice format, e.g. for e-rechnung.gv.at),
	 * generated on demand from the frozen document data.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/ebinterface')]
	public function ebInterface(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): Response {
			// get() checks that the user is a member of the company
			$document = $this->documents->get($this->userId(), $companyId, $id)['document'];
			$xml = $this->ebInterface->export($companyId, $id);
			return self::fileResponse($xml, EbInterfaceExporter::fileName((string)$document->getNumber()), EbInterfaceExporter::MIME_TYPE, true);
		});
	}

	/**
	 * UBL XML: Peppol BIS Billing 3.0 (default) or XRechnung UBL. With
	 * check=1 only reports whether the file can be built, so the UI can show
	 * missing data before starting the download.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/ubl')]
	public function ubl(int $companyId, int $id, string $profile = UblXmlBuilder::PROFILE_PEPPOL, bool $check = false): Response {
		return $this->handle(function () use ($companyId, $id, $profile, $check): Response {
			if (!in_array($profile, [UblXmlBuilder::PROFILE_PEPPOL, UblXmlBuilder::PROFILE_XRECHNUNG], true)) {
				throw new ValidationException(['profile' => 'Unknown profile']);
			}
			// get() checks that the user is a member of the company
			$document = $this->documents->get($this->userId(), $companyId, $id)['document'];
			$xml = $this->ubl->export($companyId, $id, $profile);
			if ($check) {
				return new JSONResponse(['ok' => true]);
			}
			return self::fileResponse($xml, UblExporter::fileName((string)$document->getNumber(), $profile), UblExporter::MIME_TYPE, true);
		});
	}

	private static function fileResponse(string $content, string $name, string $mime, bool $download): Response {
		$response = new DataDownloadResponse($content, $name, $mime);
		if (!$download) {
			$response->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($name) . '"');
		}
		return $response;
	}

	/** @return array<string, mixed> */
	private function full(int $companyId, int $id): array {
		$data = $this->documents->get($this->userId(), $companyId, $id);
		return self::presentFull($data) + [
			'openDownPayments' => $this->downPayments->notDeducted($data['document']),
			'directDebit' => $this->documents->collectedByDirectDebit($data['document']),
		];
	}

	/**
	 * Document with lines and VAT breakdown, as the API returns it (also
	 * used by the MCP server).
	 *
	 * @param array{document: Document, lines: list<DocumentLine>, taxes: list<DocumentTax>} $data
	 * @return array<string, mixed>
	 */
	public static function presentFull(array $data): array {
		return self::presentDocument($data['document']) + [
			// Sent back with a change, it prevents overwriting somebody else's
			'revision' => DocumentFinalizer::revision($data['document'], $data['lines']),
			'lines' => array_map(self::presentLine(...), $data['lines']),
			'taxes' => array_map(static fn (DocumentTax $t): array => [
				'category' => $t->getVatCategory(),
				'rate' => ScaledDecimal::toString($t->getVatRateE6()),
				'base' => $t->getBaseAmount(),
				'tax' => $t->getTaxAmount(),
				'exemptionReason' => $t->getExemptionReason(),
			], $data['taxes']),
		];
	}

	/** Totals stay integer cents; snapshots are decoded for the client. */
	public static function presentDocument(Document $d): array {
		$data = $d->jsonSerialize();
		unset($data['companySnapshot'], $data['customerSnapshot'], $data['discountPercentE6']);
		$data['discountPercent'] = $d->getDiscountPercentE6() !== null ? ScaledDecimal::toString($d->getDiscountPercentE6()) : null;
		return $data;
	}

	private static function presentLine(DocumentLine $l): array {
		return [
			'id' => $l->getId(),
			'position' => $l->getPosition(),
			'articleId' => $l->getArticleId(),
			'name' => $l->getName(),
			'description' => $l->getDescription(),
			'quantity' => ScaledDecimal::toString($l->getQuantityE6()),
			'unitCode' => $l->getUnitCode(),
			'unitPrice' => ScaledDecimal::toString($l->getUnitPriceE6()),
			'discountPercent' => ScaledDecimal::toString($l->getDiscountPercentE6()),
			'vatRateKey' => $l->getVatRateKey(),
			'vatCategory' => $l->getVatCategory(),
			'vatRate' => ScaledDecimal::toString($l->getVatRateE6()),
			'netAmount' => $l->getNetAmount(),
			'orderPosition' => $l->getOrderPosition(),
			'deductsDocumentId' => $l->getDeductsDocumentId(),
		];
	}
}

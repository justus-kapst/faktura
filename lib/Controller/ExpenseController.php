<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\ReceiptScanService;
use OCA\Faktura\Service\TurnOfYearService;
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

/** Expense receipts (drafts, booking, reversal) and their receipt files. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class ExpenseController extends Controller {
	use ApiErrors;
	use CurrentUser;

	private const INLINE_MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'];

	public function __construct(
		IRequest $request,
		private ExpenseService $expenses,
		private ReceiptScanService $scans,
		private ExpenseImportService $imports,
		private TurnOfYearService $turnOfYear,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/expenses')]
	public function index(int $companyId, ?string $status = null, ?int $year = null): Response {
		return $this->handle(fn () => $this->expenses->search($this->userId(), $companyId, $status ?: null, $year ?: null));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/expense-categories')]
	public function categories(int $companyId): Response {
		return $this->handle(fn () => $this->expenses->categories($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/travel-allowance')]
	public function travelAllowance(int $companyId, string $start = '', string $end = '', int $km = 0, string $route = '', string $purpose = ''): Response {
		return $this->handle(fn () => $this->expenses->travelAllowance($this->userId(), $companyId, $start, $end, $km, trim($route), trim($purpose)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expense-import')]
	public function import(int $companyId, array $paths = []): Response {
		return $this->handle(fn () => $this->imports->importPaths($this->userId(), $companyId, array_values(array_filter($paths, 'is_string'))), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expense-upload')]
	public function upload(int $companyId): Response {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
			return new JSONResponse(['error' => 'validation', 'message' => 'No file received', 'fields' => ['file' => 'Required']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return $this->handle(fn () => $this->imports->upload(
			$this->userId(), $companyId, (string)$file['name'], (string)file_get_contents((string)$file['tmp_name']),
		), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/receipt-scan')]
	public function scan(int $companyId, string $filePath = ''): Response {
		return $this->handle(fn () => $this->scans->scan($this->userId(), $companyId, $filePath));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/receipt-scan/{taskId}')]
	public function scanResult(int $companyId, int $taskId): Response {
		return $this->handle(fn () => $this->scans->result($this->userId(), $companyId, $taskId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/expenses/{id}')]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->expenses->get($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expenses')]
	public function create(int $companyId): Response {
		return $this->handle(function () use ($companyId): array {
			$expense = $this->expenses->create($this->userId(), $companyId, $this->request->getParams());
			return $this->expenses->get($this->userId(), $companyId, (int)$expense->getId());
		}, Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/expenses/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->expenses->update($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->expenses->get($this->userId(), $companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/expenses/{id}')]
	public function destroy(int $companyId, int $id, ?string $revision = null): Response {
		return $this->handle(function () use ($companyId, $id, $revision): array {
			$this->expenses->delete($this->userId(), $companyId, $id, $revision);
			return [];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expenses/{id}/book')]
	public function book(int $companyId, int $id, ?string $revision = null, bool $unpaid = false): Response {
		return $this->handle(function () use ($companyId, $id, $revision, $unpaid): array {
			$this->expenses->book($this->userId(), $companyId, $id, revision: $revision, unpaid: $unpaid);
			return $this->expenses->get($this->userId(), $companyId, $id);
		});
	}

	/** Booked expenses that are not paid yet. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/unpaid-expenses')]
	public function unpaid(int $companyId): Response {
		return $this->handle(fn () => $this->expenses->unpaid($this->userId(), $companyId));
	}

	/** Adds the payment of an expense that was booked unpaid: paidOn, paymentMethod, amount, discount. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expenses/{id}/payment')]
	public function pay(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->expenses->pay($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->expenses->get($this->userId(), $companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/expenses/{id}/payment')]
	public function unpay(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->expenses->unpay($this->userId(), $companyId, $id);
			return $this->expenses->get($this->userId(), $companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/expenses/{id}/reverse')]
	public function reverse(int $companyId, int $id, ?string $date = null, ?string $reason = null): Response {
		return $this->handle(function () use ($companyId, $id, $date, $reason): array {
			$reversal = $this->expenses->reverse($this->userId(), $companyId, $id, $date ?: null, $reason ?: null);
			return $this->expenses->get($this->userId(), $companyId, (int)$reversal->getId());
		}, Http::STATUS_CREATED);
	}

	/** Year in which a payment around the turn of the year counts; without "year" the year of the payment again. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/expenses/{id}/count-year')]
	public function countYear(int $companyId, int $id, ?int $year = null): Response {
		return $this->handle(function () use ($companyId, $id, $year): array {
			$this->turnOfYear->choose($this->userId(), $companyId, $id, $year);
			return $this->expenses->get($this->userId(), $companyId, $id);
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/expenses/{id}/file')]
	public function file(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): Response {
			$file = $this->expenses->receiptFile($this->userId(), $companyId, $id);
			$response = new DataDownloadResponse($file->getContent(), $file->getName(), $file->getMimetype());
			// PDFs and plain images are shown beside the form in the expense editor;
			// anything else (XML, …) stays a download
			if (in_array($file->getMimetype(), self::INLINE_MIME_TYPES, true)) {
				$response->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($file->getName()) . '"');
				$csp = new ContentSecurityPolicy();
				$csp->addAllowedFrameAncestorDomain("'self'");
				$response->setContentSecurityPolicy($csp);
			}
			return $response;
		});
	}
}

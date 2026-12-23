<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\CashBookService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Cash book: months, entries by hand, corrections, cash counts, closing, PDF and CSV. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class CashBookController extends Controller {
	use ApiErrors;
	use CurrentUser;

	private const INLINE_MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'];
	private const MONTH = ['month' => '\d{4}-\d{2}'];

	public function __construct(
		IRequest $request,
		private CashBookService $cashBook,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** @param ?string $month Y-m, default the current month */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book')]
	public function show(int $companyId, ?string $month = null): Response {
		return $this->handle(fn () => $this->cashBook->month($this->userId(), $companyId, $month));
	}

	/** Cash income without an invoice per month, for the overview. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/income')]
	public function income(int $companyId, string $from = ''): Response {
		return $this->handle(fn () => (object)$this->cashBook->incomeByMonth($this->userId(), $companyId, $from));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book')]
	public function start(int $companyId): Response {
		return $this->handle(fn () => $this->cashBook->start($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/entries')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->cashBook->add($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/entries/{id}/reverse', requirements: ['id' => '\d+'])]
	public function reverse(int $companyId, int $id, ?string $date = null, ?string $reason = null): Response {
		return $this->handle(fn () => $this->cashBook->reverse($this->userId(), $companyId, $id, $date, $reason), Http::STATUS_CREATED);
	}

	/** Reverses an entry made by hand and makes the right one. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/entries/{id}/correct', requirements: ['id' => '\d+'])]
	public function correct(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->cashBook->correct($this->userId(), $companyId, $id, $this->request->getParams()), Http::STATUS_CREATED);
	}

	/** Stores a photo or PDF of a receipt in the user's files, to be attached to an entry. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/receipts')]
	public function upload(int $companyId): Response {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
			// Mostly a file above the upload limit of the server; PHP drops it without a trace
			$message = 'The file did not arrive. It may be too large.';
			return new JSONResponse(['error' => 'validation', 'message' => $message, 'fields' => ['filePath' => $message]], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return $this->handle(fn (): array => $this->cashBook->storeReceipt(
			$this->userId(), $companyId, (string)$file['name'], (string)file_get_contents((string)$file['tmp_name']),
		), Http::STATUS_CREATED);
	}

	/** Own receipt (Eigenbeleg) as PDF. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/entries/{id}/voucher', requirements: ['id' => '\d+'])]
	public function voucher(int $companyId, int $id): Response {
		return $this->download(fn (): array => $this->cashBook->voucher($this->userId(), $companyId, $id), 'application/pdf');
	}

	/** Daily cash report (Kassenbericht) as PDF. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/days/{date}/pdf', requirements: ['date' => '\d{4}-\d{2}-\d{2}'])]
	public function dayPdf(int $companyId, string $date): Response {
		return $this->download(fn (): array => $this->cashBook->dayPdf($this->userId(), $companyId, $date), 'application/pdf');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/export')]
	public function csv(int $companyId, string $from = '', string $until = ''): Response {
		return $this->download(fn (): array => $this->cashBook->csv($this->userId(), $companyId, $from, $until), 'text/csv; charset=UTF-8');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/entries/{id}/file', requirements: ['id' => '\d+'])]
	public function file(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): Response {
			$file = $this->cashBook->receiptFile($this->userId(), $companyId, $id);
			return $this->shown(new DataDownloadResponse($file->getContent(), $file->getName(), $file->getMimetype()), $file->getName(), $file->getMimetype());
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/counts')]
	public function count(int $companyId): Response {
		return $this->handle(fn () => $this->cashBook->count($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/cash-book/{month}/close', requirements: self::MONTH)]
	public function close(int $companyId, string $month): Response {
		return $this->handle(fn () => $this->cashBook->close($this->userId(), $companyId, $month));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-book/{month}/pdf', requirements: self::MONTH)]
	public function pdf(int $companyId, string $month): Response {
		return $this->download(fn (): array => $this->cashBook->pdf($this->userId(), $companyId, $month), 'application/pdf');
	}

	/** @param callable(): array{content: string, filename: string} $file */
	private function download(callable $file, string $type): Response {
		return $this->handle(function () use ($file, $type): Response {
			$f = $file();
			return $this->shown(new DataDownloadResponse($f['content'], $f['filename'], $type), $f['filename'], $type);
		});
	}

	/** PDFs and photos are shown in the browser (the links open a new tab), anything else is downloaded. */
	private function shown(DataDownloadResponse $response, string $name, string $type): Response {
		if (in_array($type, self::INLINE_MIME_TYPES, true)) {
			$response->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($name) . '"');
		}
		return $response;
	}
}

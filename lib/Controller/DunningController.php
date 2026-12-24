<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\DunningAutoService;
use OCA\Faktura\Service\DunningService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Overdue invoices, payment reminders and their settings. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DunningController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private DunningService $dunning,
		private DunningAutoService $auto,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/dunning')]
	public function overdue(int $companyId): Response {
		return $this->handle(fn () => $this->dunning->overdue($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/dunning/settings')]
	public function settings(int $companyId): Response {
		return $this->handle(fn () => $this->dunning->settings($this->userId(), $companyId));
	}

	/** Last automatic run (null if it never ran). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/dunning/auto')]
	public function autoState(int $companyId): Response {
		return $this->handle(fn () => ['lastRun' => $this->auto->lastRun($this->userId(), $companyId)]);
	}

	/** Approval: issues and sends the reminders the automatic run proposes. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/dunning/approve')]
	public function approve(int $companyId): Response {
		$ids = $this->request->getParam('documentIds');
		return $this->handle(fn () => $this->dunning->approve($this->userId(), $companyId, is_array($ids) ? array_values($ids) : []));
	}

	/** Keeps an invoice out of the automatic run, or lets it in again. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}/dunning-block')]
	public function block(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->dunning->setBlocked($this->userId(), $companyId, $id, (bool)$this->request->getParam('blocked', false)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/dunning/settings')]
	public function updateSettings(int $companyId): Response {
		return $this->handle(fn () => $this->dunning->updateSettings($this->userId(), $companyId, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/dunnings')]
	public function history(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->dunning->history($this->userId(), $companyId, $id));
	}

	/** Issues the next reminder level for the invoice. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/dunnings')]
	public function create(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->dunning->create($this->userId(), $companyId, $id), Http::STATUS_CREATED);
	}

	/** The letter of the next reminder, without issuing it. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/dunnings/preview')]
	public function preview(int $companyId, int $id): Response {
		return $this->handle(fn (): Response => self::pdfResponse($this->dunning->preview($this->userId(), $companyId, $id), false));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/dunnings/{dunningId}/pdf')]
	public function pdf(int $companyId, int $dunningId, bool $download = false): Response {
		return $this->handle(fn (): Response => self::pdfResponse($this->dunning->pdf($this->userId(), $companyId, $dunningId), $download));
	}

	/** @param array{pdf: string, filename: string} $pdf */
	private static function pdfResponse(array $pdf, bool $download): Response {
		$response = new DataDownloadResponse($pdf['pdf'], $pdf['filename'], 'application/pdf');
		if (!$download) {
			$response->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($pdf['filename']) . '"');
		}
		return $response;
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/dunnings/{dunningId}/mail')]
	public function mailSuggestion(int $companyId, int $dunningId): Response {
		return $this->handle(fn () => $this->dunning->mailSuggestion($this->userId(), $companyId, $dunningId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/dunnings/{dunningId}/mail')]
	public function sendMail(int $companyId, int $dunningId): Response {
		return $this->handle(fn () => $this->dunning->send($this->userId(), $companyId, $dunningId, $this->request->getParams()));
	}
}

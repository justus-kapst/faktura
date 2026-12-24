<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\AnnualReportService;
use OCA\Faktura\Service\CashBasisService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Yearly cash-basis summary (Einnahmen-Ausgaben-Rechnung / EÜR). */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class CashBasisController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private CashBasisService $cashBasis,
		private AnnualReportService $annualReport,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-basis/{year}', requirements: ['year' => '\d{4}'])]
	public function show(int $companyId, int $year): Response {
		return $this->handle(fn () => $this->cashBasis->year($this->userId(), $companyId, $year));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-basis/{year}/csv', requirements: ['year' => '\d{4}'])]
	public function csv(int $companyId, int $year): Response {
		return $this->handle(fn () => new DataDownloadResponse(
			$this->cashBasis->csv($this->userId(), $companyId, $year),
			sprintf('Einnahmen-Ausgaben-%d.csv', $year),
			'text/csv; charset=utf-8',
		));
	}

	/** Year-end report as PDF: form fields, categories, asset register, single entries. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/cash-basis/{year}/pdf', requirements: ['year' => '\d{4}'])]
	public function pdf(int $companyId, int $year): Response {
		return $this->handle(function () use ($companyId, $year): Response {
			$pdf = $this->annualReport->pdf($this->userId(), $companyId, $year);
			$response = new DataDownloadResponse($pdf['content'], $pdf['filename'], 'application/pdf');
			$response->addHeader('Content-Disposition', 'inline; filename="' . rawurlencode($pdf['filename']) . '"');
			return $response;
		});
	}
}

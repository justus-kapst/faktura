<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\VatReturnService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Advance VAT return figures (UVA / UStVA) per month or quarter, and for the annual return. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class VatReturnController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private VatReturnService $vatReturns,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/vat-return/{year}/{period}', requirements: ['year' => '\d{4}', 'period' => '(0[1-9]|1[0-2]|Q[1-4]|year)'])]
	public function show(int $companyId, int $year, string $period): Response {
		return $this->handle(fn () => $this->vatReturns->report($this->userId(), $companyId, $year, $period));
	}

	/** Month of the VAT return a down payment belongs to, where the user has to choose it. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}/vat-month')]
	public function chooseMonth(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->vatReturns->chooseMonth($this->userId(), $companyId, $id, $this->request->getParam('month')));
	}
}

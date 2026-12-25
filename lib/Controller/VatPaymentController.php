<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\VatPaymentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** VAT paid to the tax office and refunds. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class VatPaymentController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private VatPaymentService $payments,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/vat-payments/{year}', requirements: ['year' => '\d{4}'])]
	public function index(int $companyId, int $year): Response {
		return $this->handle(fn () => $this->payments->list($this->userId(), $companyId, $year));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/vat-payments')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->payments->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/vat-payments/{id}', requirements: ['id' => '\d+'])]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->payments->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/vat-payments/{id}', requirements: ['id' => '\d+'])]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->payments->delete($this->userId(), $companyId, $id);
			return ['deleted' => true];
		});
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\VatIdCheckService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class CustomerController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private CustomerService $customers,
		private VatIdCheckService $vatIds,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/customers')]
	public function index(int $companyId, ?string $q = null, bool $archived = false): Response {
		return $this->handle(fn () => $this->customers->search($this->userId(), $companyId, $q, $archived));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/customers')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->customers->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	/** Rows of a file, already in the shape of create(); "dryRun" only checks them. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/customer-import')]
	public function import(int $companyId, array $rows = [], bool $dryRun = false): Response {
		return $this->handle(fn () => $this->customers->import($this->userId(), $companyId, array_values($rows), $dryRun));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/customers/{id}')]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->customers->get($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/customers/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->customers->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	/** Deletes unused customers; customers with documents are archived instead. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/customers/{id}')]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(fn () => ['deleted' => $this->customers->delete($this->userId(), $companyId, $id)]);
	}

	/** Checks the customer's VAT ID with VIES (sends it to the European Commission). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/customers/{id}/vies')]
	public function vies(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->vatIds->check($this->userId(), $companyId, $id));
	}
}

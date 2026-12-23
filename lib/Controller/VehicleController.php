<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\VehicleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class VehicleController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private VehicleService $vehicles,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/vehicles')]
	public function index(int $companyId, ?string $q = null, bool $archived = false): Response {
		return $this->handle(fn () => $this->vehicles->search($this->userId(), $companyId, $q, $archived));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/vehicles')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->vehicles->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/vehicles/{id}')]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->vehicles->get($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/vehicles/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->vehicles->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/vehicles/{id}')]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(fn () => ['deleted' => $this->vehicles->delete($this->userId(), $companyId, $id)]);
	}
}

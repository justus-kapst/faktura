<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\AssetService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Asset register: list for a year, create, change, delete, receipt lines to take over. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class AssetController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private AssetService $assets,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/assets')]
	public function index(int $companyId, ?int $year = null): Response {
		return $this->handle(fn () => $this->assets->register($this->userId(), $companyId, $year));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/assets/candidates')]
	public function candidates(int $companyId): Response {
		return $this->handle(fn () => $this->assets->candidates($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/assets')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->assets->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/assets/{id}', requirements: ['id' => '\d+'])]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->assets->get($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/assets/{id}', requirements: ['id' => '\d+'])]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->assets->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/assets/{id}', requirements: ['id' => '\d+'])]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->assets->delete($this->userId(), $companyId, $id);
			return ['deleted' => true];
		});
	}
}

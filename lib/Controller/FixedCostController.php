<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\FixedCostService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class FixedCostController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private FixedCostService $fixedCosts,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/fixed-costs')]
	public function index(int $companyId): Response {
		return $this->handle(fn () => $this->fixedCosts->list($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/fixed-costs')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->fixedCosts->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	/** Drafts of fixed costs still waiting for their receipt. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/fixed-costs/missing-receipts')]
	public function missing(int $companyId): Response {
		return $this->handle(fn () => $this->fixedCosts->missingReceipts($this->userId(), $companyId));
	}

	/** Payments that look like a contract and are no fixed cost yet. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/fixed-costs/suggestions')]
	public function suggestions(int $companyId): Response {
		return $this->handle(fn () => $this->fixedCosts->suggestions($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/fixed-costs/suggestions/dismiss')]
	public function dismiss(int $companyId, string $key): Response {
		return $this->handle(function () use ($companyId, $key): array {
			$this->fixedCosts->dismissSuggestion($this->userId(), $companyId, $key);
			return [];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/fixed-costs/{id}', requirements: ['id' => '\d+'])]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->fixedCosts->get($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/fixed-costs/{id}', requirements: ['id' => '\d+'])]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->fixedCosts->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/fixed-costs/{id}', requirements: ['id' => '\d+'])]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->fixedCosts->delete($this->userId(), $companyId, $id);
			return [];
		});
	}
}

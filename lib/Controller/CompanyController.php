<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Service\ArticleService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\SmallBusinessMonitor;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Nextcloud concept: controllers get the request parameters as method
 * arguments (JSON body, query string and URL placeholders, matched by name).
 * #[NoAdminRequired] opens the route to normal users; CSRF protection stays
 * on, the frontend sends the request token via @nextcloud/axios.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class CompanyController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private CompanyService $companies,
		private ArticleService $articles,
		private SmallBusinessMonitor $smallBusiness,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies')]
	public function index(): Response {
		return $this->handle(fn () => array_map(
			static fn (array $m): array => $m['company']->jsonSerialize() + ['role' => $m['role']],
			$this->companies->listForUser($this->userId()),
		));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies')]
	public function create(): Response {
		return $this->handle(fn () => $this->companies->create($this->userId(), $this->request->getParams())->jsonSerialize() + ['role' => 'owner'], Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}')]
	public function show(int $companyId): Response {
		return $this->handle(fn () => $this->companies->get($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}')]
	public function update(int $companyId): Response {
		return $this->handle(fn () => $this->companies->update($this->userId(), $companyId, $this->request->getParams()));
	}

	/** Choices the forms need: VAT rates of the company's country and units. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/options')]
	public function options(int $companyId, string $language = 'de'): Response {
		return $this->handle(fn () => [
			'vatRates' => array_map(static fn (VatRate $r): array => [
				'key' => $r->key, 'category' => $r->category, 'rate' => $r->rate, 'label' => $r->label,
			], $this->articles->vatRates($this->userId(), $companyId)),
			'knownVatRates' => $this->articles->knownVatRates($this->userId(), $companyId),
			'units' => PdfTexts::units($language),
		]);
	}

	/** Turnover against the small business limits (null for regular companies), and what was received without VAT above them. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/small-business')]
	public function smallBusiness(int $companyId): Response {
		return $this->handle(fn () => [
			'status' => $this->smallBusiness->status($this->userId(), $companyId),
			'untaxed' => $this->smallBusiness->untaxedThisYear($this->userId(), $companyId),
		]);
	}

	/** From when VAT is due if the small business setting is turned off now. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/first-vat-day')]
	public function firstVatDay(int $companyId): Response {
		return $this->handle(fn () => $this->smallBusiness->firstVatDay($this->userId(), $companyId));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\Article;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\ArticleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class ArticleController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private ArticleService $articles,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/articles')]
	public function index(int $companyId, ?string $q = null, bool $archived = false): Response {
		return $this->handle(fn () => array_map(self::present(...), $this->articles->search($this->userId(), $companyId, $q, $archived)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/articles')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => self::present($this->articles->create($this->userId(), $companyId, $this->request->getParams())), Http::STATUS_CREATED);
	}

	/** Rows of a file, already in the shape of create(); "dryRun" only checks them. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/article-import')]
	public function import(int $companyId, array $rows = [], bool $dryRun = false): Response {
		return $this->handle(fn () => $this->articles->import($this->userId(), $companyId, array_values($rows), $dryRun));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/articles/{id}')]
	public function show(int $companyId, int $id): Response {
		return $this->handle(fn () => self::present($this->articles->get($this->userId(), $companyId, $id)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/articles/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => self::present($this->articles->update($this->userId(), $companyId, $id, $this->request->getParams())));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/articles/{id}')]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->articles->delete($this->userId(), $companyId, $id);
			return ['deleted' => true];
		});
	}

	/** Prices go out as decimal strings; the scaled integer stays internal. */
	private static function present(Article $a): array {
		$data = $a->jsonSerialize();
		unset($data['unitPriceE6']);
		return $data + ['unitPrice' => ScaledDecimal::toString($a->getUnitPriceE6())];
	}
}

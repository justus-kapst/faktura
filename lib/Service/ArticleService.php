<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\Db\Article;
use OCA\Faktura\Db\ArticleMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Articles (products and services) with a default net price and a VAT rate
 * key. The key ("standard", "reduced_10", ...) is resolved to a rate when it
 * is used on a document, so rate changes by law need no article updates.
 *
 * Articles are copied into document lines, so they can always be deleted.
 */
class ArticleService {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
		private ArticleMapper $articles,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return list<Article> */
	public function search(string $userId, int $companyId, ?string $query = null, bool $includeArchived = false): array {
		$this->access->requireMember($userId, $companyId);
		return $this->articles->search($companyId, $query, $includeArchived);
	}

	public function get(string $userId, int $companyId, int $id): Article {
		$this->access->requireMember($userId, $companyId);
		return $this->articles->findInCompany($companyId, $id);
	}

	/**
	 * VAT rates the company can choose from today.
	 *
	 * @return list<VatRate>
	 */
	public function vatRates(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		return $this->countries->get($company->getCountryCode())->getVatRates(new DateTimeImmutable(LocalDate::today($this->time)));
	}

	/** @return list<string> see CountryModule::getKnownVatRates() */
	public function knownVatRates(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->countries->get($this->companies->find($companyId)->getCountryCode())->getKnownVatRates();
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input): Article {
		$article = new Article();
		$article->setCompanyId($companyId);
		$this->access->requireEditor($userId, $companyId);
		$this->apply($article, $input, $this->vatRates($userId, $companyId));
		$now = $this->time->getTime();
		$article->setCreatedAt($now);
		$article->setUpdatedAt($now);
		return $this->atomic(function () use ($article, $userId, $companyId): Article {
			$article = $this->articles->insert($article);
			$this->audit->record($companyId, $userId, 'article', $article->getId(), 'create', ['name' => $article->getName()]);
			return $article;
		}, $this->db);
	}

	/**
	 * Creates articles from the rows of a file. Rows with errors and
	 * articles that exist already (same number, or same name without a
	 * number) are left out and reported.
	 *
	 * @param list<mixed> $rows each as for create()
	 * @param bool $dryRun only report what would happen
	 * @return array{created: int, rows: list<array{index: int, status: string, name: string, errors: array<string, string>}>}
	 * @throws ValidationException
	 */
	public function import(string $userId, int $companyId, array $rows, bool $dryRun = false): array {
		$this->access->requireEditor($userId, $companyId);
		$rates = $this->vatRates($userId, $companyId);
		$import = new MasterDataImport(static fn (Article $a): array => [
			(string)$a->getArticleNumber() !== '' ? 'number:' . mb_strtolower((string)$a->getArticleNumber()) : 'name:' . mb_strtolower($a->getName()),
		], $this->articles->search($companyId, null, true));
		return $import->run($rows, function (array $input) use ($companyId, $rates): Article {
			$article = new Article();
			$article->setCompanyId($companyId);
			$this->apply($article, $input, $rates);
			return $article;
		}, $dryRun ? null : fn (array $input) => $this->create($userId, $companyId, $input));
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Article {
		$this->access->requireEditor($userId, $companyId);
		$rates = $this->vatRates($userId, $companyId);
		$article = $this->articles->findInCompany($companyId, $id);
		$before = $article->jsonSerialize();
		$this->apply($article, $input, $rates);
		$changes = AuditDiff::changes($before, $article->jsonSerialize());
		if ($changes === []) {
			return $article;
		}
		$article->setUpdatedAt($this->time->getTime());
		return $this->atomic(function () use ($article, $userId, $companyId, $changes): Article {
			$article = $this->articles->update($article);
			$this->audit->record($companyId, $userId, 'article', $article->getId(), 'update', ['changes' => $changes]);
			return $article;
		}, $this->db);
	}

	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$article = $this->articles->findInCompany($companyId, $id);
		$this->atomic(function () use ($article, $userId, $companyId): void {
			$this->articles->delete($article);
			$this->audit->record($companyId, $userId, 'article', $article->getId(), 'delete', ['name' => $article->getName()]);
		}, $this->db);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param list<VatRate> $rates
	 */
	private function apply(Article $a, array $input, array $rates): void {
		$v = new Validator($input);
		$a->setArticleNumber($v->string('articleNumber', false, 32));
		$a->setName((string)$v->string('name', true));
		$a->setDescription($v->string('description', false, 10000));
		$a->setUnitCode((string)$v->oneOf('unitCode', PdfTexts::unitCodes(), 'C62'));
		$a->setUnitPriceE6($v->decimalE6('unitPrice', true) ?? 0);
		$keys = array_map(static fn (VatRate $r): string => $r->key, $rates);
		$a->setVatRateKey((string)$v->oneOf('vatRateKey', $keys, 'standard'));
		$a->setArchived($v->bool('archived'));
		$v->throwIfInvalid();
	}
}

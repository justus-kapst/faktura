<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Exception\MappingRequiredException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\Import\CsvPresets;
use OCA\Faktura\Payment\Import\ImportException;
use OCA\Faktura\Payment\Import\ImportMessage;
use OCA\Faktura\Service\BankAccountService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\ImportMessageTranslator;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Bank statement import and assignment of transactions to invoices.
 *
 * The upload is a normal multipart form post (field "file"); Nextcloud's
 * IRequest::getUploadedFile() returns PHP's $_FILES entry for it.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class BankController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private BankImportService $bank,
		private BankAccountService $accounts,
		private IUserSession $session,
		private ImportMessageTranslator $translator,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/imports')]
	public function upload(int $companyId): Response {
		$skip = $this->request->getParam('skip');
		$skip = is_string($skip) && $skip !== '' ? json_decode($skip, true) : null;
		// Without the parameter possible duplicates are left out (API without a preview)
		$skip = is_array($skip) ? array_values(array_map('intval', array_filter($skip, 'is_numeric'))) : null;
		return $this->withUpload(fn (string $name, string $content, ?array $mapping, bool $save) => $this->handle(fn () => $this->bank->import(
			$this->userId(), $companyId, $name, $content, $mapping, $save, $this->accountParam(), $skip,
		), Http::STATUS_CREATED));
	}

	/** Dry run of an upload: what would be imported, nothing is stored. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/imports/preview')]
	public function previewUpload(int $companyId): Response {
		return $this->withUpload(fn (string $name, string $content, ?array $mapping) => $this->handle(fn () => $this->bank->preview(
			$this->userId(), $companyId, $content, $mapping, $this->accountParam(),
		)));
	}

	/** @param callable(string, string, ?array<string, mixed>, bool): Response $action */
	private function withUpload(callable $action): Response {
		$file = $this->request->getUploadedFile('file');
		if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
			return new JSONResponse(['error' => 'validation', 'message' => 'No file received', 'fields' => ['file' => 'Required']], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$mappingJson = $this->request->getParam('mapping');
		$mapping = is_string($mappingJson) && $mappingJson !== '' ? json_decode($mappingJson, true) : null;
		$save = filter_var($this->request->getParam('saveMapping', false), FILTER_VALIDATE_BOOLEAN);
		try {
			return $action((string)$file['name'], (string)file_get_contents((string)$file['tmp_name']), is_array($mapping) ? $mapping : null, $save);
		} catch (MappingRequiredException $e) {
			return new JSONResponse(['error' => 'mapping_required', 'message' => $this->translator->translate(new ImportMessage($e->getMessage())), 'delimiter' => $e->delimiter, 'preview' => $e->preview, 'presets' => CsvPresets::list()], Http::STATUS_CONFLICT);
		} catch (ImportException $e) {
			return new JSONResponse(['error' => 'import', 'message' => $this->translator->exception($e)], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/imports')]
	public function history(int $companyId): Response {
		return $this->handle(fn () => $this->bank->history($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/entries')]
	public function entries(int $companyId, string $status = 'open'): Response {
		return $this->handle(fn () => $this->bank->entries($this->userId(), $companyId, $status));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/open-documents')]
	public function openDocuments(int $companyId): Response {
		return $this->handle(fn () => $this->bank->openDocuments($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/entries/{id}/confirm')]
	public function confirm(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id) {
			$allocations = $this->request->getParam('allocations');
			if (!is_array($allocations)) {
				throw new ValidationException(['allocations' => 'Required']);
			}
			return $this->bank->confirm($this->userId(), $companyId, $id, array_values($allocations));
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/entries/{id}/return-debit')]
	public function returnDebit(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->bank->bookReturnDebit($this->userId(), $companyId, $id));
	}

	/** Recorded expenses that this debit may have paid. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/entries/{id}/expenses')]
	public function expenses(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->bank->expensesFor($this->userId(), $companyId, $id));
	}

	/** Assigns a debit to an expense; without "expenseId" to a new draft. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/entries/{id}/expense')]
	public function assignExpense(int $companyId, int $id, ?int $expenseId = null): Response {
		return $this->handle(fn () => $this->bank->assignExpense($this->userId(), $companyId, $id, $expenseId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/entries/{id}/ignore')]
	public function ignore(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->bank->ignore($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/entries/{id}/reopen')]
	public function reopen(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->bank->reopen($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/csv-mapping')]
	public function csvMapping(int $companyId): Response {
		return $this->handle(fn () => ['mapping' => $this->bank->csvMapping($this->userId(), $companyId, $this->accountParam())]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/bank/csv-mapping')]
	public function saveCsvMapping(int $companyId): Response {
		return $this->handle(fn () => ['mapping' => $this->bank->saveCsvMapping($this->userId(), $companyId, $this->request->getParams(), $this->accountParam())->toArray()]);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank/accounts')]
	public function accounts(int $companyId): Response {
		return $this->handle(fn () => $this->accounts->list($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank/accounts')]
	public function createAccount(int $companyId): Response {
		return $this->handle(fn () => $this->accounts->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/bank/accounts/{id}')]
	public function updateAccount(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->accounts->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	/** Optional bank account of an upload or CSV mapping ("bankAccountId"). */
	private function accountParam(): ?int {
		$value = $this->request->getParam('bankAccountId');
		return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
	}
}

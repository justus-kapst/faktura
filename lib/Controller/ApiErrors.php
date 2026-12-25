<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\PastYearsException;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;

/**
 * Maps domain exceptions to JSON error responses with a stable shape:
 * { "error": "<code>", "message": "...", "fields": { field: message } }
 */
trait ApiErrors {
	/** @param callable(): mixed $fn */
	protected function handle(callable $fn, int $status = Http::STATUS_OK): Response {
		try {
			$result = $fn();
			return $result instanceof Response ? $result : new JSONResponse($result, $status);
		} catch (ValidationException $e) {
			return new JSONResponse(['error' => 'validation', 'message' => $e->getMessage(), 'fields' => $e->errors], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (ForbiddenException $e) {
			return new JSONResponse(['error' => 'forbidden', 'message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (PastYearsException $e) {
			return new JSONResponse(['error' => 'past_years', 'message' => $e->getMessage(), 'years' => $e->years], Http::STATUS_CONFLICT);
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => 'not_found', 'message' => 'Not found'], Http::STATUS_NOT_FOUND);
		} catch (FinalizationException|EInvoiceException $e) {
			return new JSONResponse(['error' => $e->reason, 'message' => $e->getMessage(), 'missing' => $e->fields], Http::STATUS_CONFLICT);
		}
	}
}

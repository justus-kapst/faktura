<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Exception;

use RuntimeException;

/**
 * Saving would change figures of years that are over. The user has to
 * confirm it, because those years may have been filed.
 */
final class PastYearsException extends RuntimeException {
	/** @param list<array{year: int, before: int, after: int}> $years cents */
	public function __construct(
		public readonly array $years,
	) {
		parent::__construct('This changes the depreciation of past years');
	}
}

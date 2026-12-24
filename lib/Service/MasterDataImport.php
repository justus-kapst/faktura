<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use Closure;
use OCA\Faktura\Exception\ValidationException;

/**
 * Creates entries from the rows of a file: rows that are wrong or exist
 * already are reported and left out, so the same file can be read again
 * after a correction.
 *
 * @template T of object
 */
final class MasterDataImport {
	public const MAX_ROWS = 2000;

	public const STATUS_NEW = 'new';
	public const STATUS_EXISTS = 'exists';
	public const STATUS_ERROR = 'error';

	/** @var array<string, true> */
	private array $known = [];

	/**
	 * @param Closure(T): list<?string> $keys what makes two entries the same; one match is enough
	 * @param iterable<T> $existing
	 */
	public function __construct(
		private Closure $keys,
		iterable $existing,
	) {
		foreach ($existing as $entry) {
			$this->remember($entry);
		}
	}

	/**
	 * @param list<mixed> $rows
	 * @param callable(array<string, mixed>): T $check builds the entry without storing it
	 * @param ?callable(array<string, mixed>): mixed $create null = only check
	 * @return array{created: int, rows: list<array{index: int, status: string, name: string, errors: array<string, string>}>}
	 * @throws ValidationException
	 */
	public function run(array $rows, callable $check, ?callable $create): array {
		if ($rows === []) {
			throw new ValidationException(['rows' => 'The file contains no entries']);
		}
		if (count($rows) > self::MAX_ROWS) {
			throw new ValidationException(['rows' => 'At most 2000 entries at once. Please split the file.']);
		}
		$created = 0;
		$result = [];
		foreach ($rows as $index => $row) {
			$row = is_array($row) ? $row : [];
			$name = is_string($row['name'] ?? null) ? $row['name'] : '';
			$errors = [];
			try {
				$entry = $check($row);
				$status = $this->isKnown($entry) ? self::STATUS_EXISTS : self::STATUS_NEW;
				if ($status === self::STATUS_NEW) {
					if ($create !== null) {
						$create($row);
						$created++;
					}
					$this->remember($entry);
				}
			} catch (ValidationException $e) {
				$status = self::STATUS_ERROR;
				$errors = $e->errors;
			}
			$result[] = ['index' => $index, 'status' => $status, 'name' => $name, 'errors' => $errors];
		}
		return ['created' => $created, 'rows' => $result];
	}

	/** @param T $entry */
	private function isKnown(object $entry): bool {
		foreach (($this->keys)($entry) as $key) {
			if ($key !== null && isset($this->known[$key])) {
				return true;
			}
		}
		return false;
	}

	/** @param T $entry */
	private function remember(object $entry): void {
		foreach (($this->keys)($entry) as $key) {
			if ($key !== null) {
				$this->known[$key] = true;
			}
		}
	}
}

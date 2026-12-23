<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use OCA\Faktura\Service\LocalDate;

/** Small helpers to write the JSON schemas of the tools. */
final class Schema {
	/**
	 * @param array<string, array<string, mixed>> $properties
	 * @param list<string> $required
	 * @return array<string, mixed>
	 */
	public static function object(array $properties = [], array $required = [], bool $additional = false): array {
		$schema = ['type' => 'object', 'properties' => (object)$properties];
		if ($required !== []) {
			$schema['required'] = $required;
		}
		if (!$additional) {
			$schema['additionalProperties'] = false;
		}
		return $schema;
	}

	/**
	 * Schema with the optional companyId every company tool takes.
	 *
	 * @param array<string, array<string, mixed>> $properties
	 * @param list<string> $required
	 * @return array<string, mixed>
	 */
	public static function company(array $properties = [], array $required = [], bool $additional = false): array {
		return self::object(['companyId' => self::companyId()] + $properties, $required, $additional);
	}

	/** @return array<string, mixed> */
	public static function companyId(): array {
		return self::int('ID of the company (see list_companies). May be left out when the user belongs to exactly one company.');
	}

	/** @return array<string, mixed> */
	public static function int(string $description): array {
		return ['type' => 'integer', 'description' => $description];
	}

	/**
	 * @param list<string>|null $enum
	 * @return array<string, mixed>
	 */
	public static function string(string $description, ?array $enum = null): array {
		$schema = ['type' => 'string', 'description' => $description];
		if ($enum !== null) {
			$schema['enum'] = $enum;
		}
		return $schema;
	}

	/** @return array<string, mixed> */
	public static function date(string $description): array {
		return ['type' => 'string', 'format' => 'date', 'description' => $description . ' (YYYY-MM-DD)'];
	}

	/** Decimal amount; strings keep the exact value. */
	public static function decimal(string $description): array {
		return ['type' => ['string', 'number'], 'description' => $description . ' Decimal, preferably as string, e.g. "12.50".'];
	}

	/** @return array<string, mixed> */
	public static function bool(string $description): array {
		return ['type' => 'boolean', 'description' => $description];
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array<string, mixed>
	 */
	public static function array(array $items, string $description): array {
		return ['type' => 'array', 'items' => $items, 'description' => $description];
	}

	/**
	 * Missing and unknown keys of a call, values that are not in the list of
	 * allowed ones and invalid dates, also inside lists. A misspelled key or
	 * filter would otherwise be ignored and the call do something else than
	 * meant. Everything else is checked by the tools themselves.
	 *
	 * @param array<string, mixed> $schema schema of an object
	 * @param array<mixed> $values
	 * @return array<string, string> field => message
	 */
	public static function errors(array $schema, array $values, string $path = ''): array {
		$properties = (array)($schema['properties'] ?? []);
		$errors = [];
		foreach ($schema['required'] ?? [] as $name) {
			if (($values[$name] ?? null) === null) {
				$errors[$path . $name] = 'Required';
			}
		}
		foreach ($values as $name => $value) {
			if (!isset($properties[$name])) {
				if (($schema['additionalProperties'] ?? true) === false) {
					$errors[$path . $name] = 'Unknown field. Allowed: ' . (implode(', ', array_keys($properties)) ?: 'none');
				}
				continue;
			}
			$items = $properties[$name]['items'] ?? null;
			if ($items === null || $value === null) {
				$errors += self::valueError($properties[$name], $value, $path . $name);
				continue;
			}
			if (!is_array($value)) {
				$errors[$path . $name] = 'Must be a list';
				continue;
			}
			foreach ($value as $i => $item) {
				$at = $path . $name . '.' . $i;
				if (($items['type'] ?? null) !== 'object') {
					$errors += self::valueError($items, $item, $at);
				} else {
					$errors += is_array($item) ? self::errors($items, $item, $at . '.') : [$at => 'Must be an object'];
				}
			}
		}
		return $errors;
	}

	/**
	 * @param array<string, mixed> $schema
	 * @return array<string, string> field => message; null and '' mean "not given"
	 */
	private static function valueError(array $schema, mixed $value, string $at): array {
		if ($value === null || $value === '') {
			return [];
		}
		if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
			return [$at => 'Invalid value. Allowed: ' . implode(', ', $schema['enum'])];
		}
		if (($schema['format'] ?? null) === 'date' && !(is_string($value) && LocalDate::isDate($value))) {
			return [$at => 'Invalid date. Expected: YYYY-MM-DD'];
		}
		return [];
	}
}

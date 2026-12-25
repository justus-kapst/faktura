<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Validation;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Payment\Sepa\Bic;
use OCA\Faktura\Payment\Sepa\Iban;
use OCA\Faktura\Service\LocalDate;

/**
 * Normalises and checks user input field by field and collects all errors,
 * so the frontend can show them next to the fields at once.
 *
 * Error messages are English keys-as-text; the frontend translates them.
 */
final class Validator {
	/** @var array<string, string> */
	private array $errors = [];

	/** @param array<string, mixed> $input */
	public function __construct(
		private array $input,
	) {
	}

	public function has(string $field): bool {
		return array_key_exists($field, $this->input);
	}

	/** Trimmed string; empty becomes null. */
	public function string(string $field, bool $required = false, int $maxLength = 255): ?string {
		$value = $this->input[$field] ?? null;
		if ($value !== null && !is_scalar($value)) {
			return $this->fail($field, 'Invalid value');
		}
		$value = $value === null ? null : trim((string)$value);
		if ($value === null || $value === '') {
			return $required ? $this->fail($field, 'Required') : null;
		}
		if (mb_strlen($value) > $maxLength) {
			return $this->fail($field, sprintf('At most %d characters', $maxLength));
		}
		return $value;
	}

	public function email(string $field, bool $required = false): ?string {
		$value = $this->string($field, $required);
		if ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
			return $this->fail($field, 'Invalid e-mail address');
		}
		return $value;
	}

	/** ISO 3166-1 alpha-2, upper case. */
	public function country(string $field, bool $required = true): ?string {
		$value = $this->string($field, $required, 2);
		if ($value === null) {
			return null;
		}
		$value = strtoupper($value);
		return preg_match('/^[A-Z]{2}$/', $value) === 1 ? $value : $this->fail($field, 'Invalid country code');
	}

	/**
	 * EU VAT identification number, normalised without spaces. Only the
	 * format is checked here; VIES lookup is a separate, optional step.
	 */
	public function vatId(string $field): ?string {
		$value = $this->string($field, false, 20);
		if ($value === null) {
			return null;
		}
		// Numbers pasted from a PDF or website often bring invisible characters
		$value = strtoupper((string)preg_replace('/[\s\p{Z}\p{C}\p{Pd}.]/u', '', $value));
		$patterns = [
			'AT' => '/^ATU\d{8}$/',
			'DE' => '/^DE\d{9}$/',
			'CH' => '/^CHE\d{9}(MWST|TVA|IVA)?$/',
		];
		$prefix = substr($value, 0, 2);
		$pattern = $patterns[$prefix] ?? '/^[A-Z]{2}[0-9A-Z+*]{2,13}$/';
		if (preg_match($pattern, $value) === 1) {
			return $value;
		}
		return $this->fail($field, match (true) {
			$prefix === 'DE' => 'A German VAT ID has 9 digits after DE, e.g. DE123456788',
			$prefix === 'AT' => 'An Austrian VAT ID has 8 digits after ATU, e.g. ATU12345675',
			preg_match('/^\d/', $value) === 1 => 'The VAT ID starts with the country code, e.g. DE123456788 or ATU12345675',
			default => 'Invalid VAT ID',
		});
	}

	/** IBAN with ISO 13616 checksum, stored without spaces. */
	public function iban(string $field): ?string {
		$value = $this->string($field, false, 42);
		if ($value === null) {
			return null;
		}
		$value = Iban::normalize($value);
		return Iban::isWellFormed($value) ? $value : $this->fail($field, 'Invalid IBAN');
	}

	public function bic(string $field): ?string {
		$value = $this->string($field, false, 11);
		if ($value === null) {
			return null;
		}
		$value = Bic::normalize($value);
		return Bic::isValid($value) ? $value : $this->fail($field, 'Invalid BIC');
	}

	public function bool(string $field, bool $default = false): bool {
		$value = $this->input[$field] ?? $default;
		return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $this->failBool($field);
	}

	public function int(string $field, ?int $min = null, ?int $max = null): ?int {
		$value = $this->input[$field] ?? null;
		if ($value === null || $value === '') {
			return null;
		}
		if (filter_var($value, FILTER_VALIDATE_INT) === false) {
			return $this->fail($field, 'Must be a whole number');
		}
		$value = (int)$value;
		if (($min !== null && $value < $min) || ($max !== null && $value > $max)) {
			return $this->fail($field, 'Out of range');
		}
		return $value;
	}

	/**
	 * Day as "Y-m-d", with a year that can be meant.
	 *
	 * @param bool $openEnd end of something: a far year may stand for "no end"
	 */
	public function date(string $field, bool $required = false, bool $openEnd = false): ?string {
		$value = $this->string($field, $required, 10);
		if ($value === null) {
			return null;
		}
		if (!LocalDate::isDate($value)) {
			return $this->fail($field, 'Invalid date');
		}
		if (!LocalDate::isPossibleYear($openEnd ? min($value, '2100') : $value)) {
			return $this->fail($field, 'The year must be between 1900 and 2100');
		}
		return $value;
	}

	/** Decimal string such as "12.50" (also accepts "12,50"), returned scaled by 10^6. */
	public function decimalE6(string $field, bool $required = false, bool $allowNegative = false): ?int {
		$value = $this->input[$field] ?? null;
		if ($value === null || $value === '') {
			return $required ? $this->fail($field, 'Required') : null;
		}
		if (!is_string($value) && !is_int($value)) {
			// Floats are rejected on purpose: send amounts as strings
			return $this->fail($field, 'Send numbers as strings');
		}
		$value = str_replace(',', '.', trim((string)$value));
		if (preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) !== 1) {
			return $this->fail($field, 'Invalid number');
		}
		$scaled = ScaledDecimal::toInt($value);
		if (!$allowNegative && $scaled < 0) {
			return $this->fail($field, 'Must not be negative');
		}
		return $scaled;
	}

	/**
	 * Amount of money in cents. Three or more decimal places are refused even
	 * if they are zeros: "1.200" may well mean one thousand two hundred.
	 */
	public function cents(string $field, int $min = 0): int {
		$e6 = $this->decimalE6($field, true, true);
		if ($e6 === null) {
			return 0;
		}
		if (preg_match('/[.,]\d{3,}\s*$/', (string)$this->input[$field]) === 1) {
			$this->addError($field, 'At most 2 decimal places');
		} elseif (intdiv($e6, 10000) < $min) {
			$this->addError($field, $min > 0 ? 'Must be greater than zero' : 'Must not be negative');
		}
		return intdiv($e6, 10000);
	}

	/** @param list<string> $allowed */
	public function oneOf(string $field, array $allowed, ?string $default = null): ?string {
		$value = $this->string($field) ?? $default;
		if ($value === null) {
			return null;
		}
		return in_array($value, $allowed, true) ? $value : $this->fail($field, 'Invalid value');
	}

	public function addError(string $field, string $message): void {
		$this->errors[$field] ??= $message;
	}

	/** @throws ValidationException */
	public function throwIfInvalid(): void {
		if ($this->errors !== []) {
			throw new ValidationException($this->errors);
		}
	}

	/** @return array<string, string> */
	public function errors(): array {
		return $this->errors;
	}

	private function fail(string $field, string $message): null {
		$this->addError($field, $message);
		return null;
	}

	private function failBool(string $field): bool {
		$this->addError($field, 'Invalid value');
		return false;
	}
}

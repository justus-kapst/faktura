<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use ZipArchive;

/**
 * ZIP archive with several CAMT files, as offered by Austrian online banking
 * (George, ELBA) for a period with several daily statements.
 *
 * All XML files of the archive are parsed with CamtParser and merged into
 * one statement. Statements often overlap (a monthly statement next to the
 * daily ones): a transaction that occurs in several files is taken once, as
 * many times as it occurs in the file where it occurs most often. Files that
 * are not CAMT are skipped with a warning.
 *
 * Limits against ZIP bombs: 200 files, 10 MB per file and 50 MB in total,
 * counted on the uncompressed data actually read.
 */
final class CamtArchive {
	public const MAX_FILES = 200;
	public const MAX_FILE_BYTES = 10 * 1024 * 1024;
	public const MAX_TOTAL_BYTES = 50 * 1024 * 1024;

	public static function isZip(string $content): bool {
		return str_starts_with($content, "PK\x03\x04");
	}

	public function parse(string $content): BankStatement {
		$path = tempnam(sys_get_temp_dir(), 'faktura-camt');
		if ($path === false) {
			throw new ImportException('The ZIP archive could not be read.');
		}
		try {
			file_put_contents($path, $content);
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::RDONLY) !== true) {
				throw new ImportException('The ZIP archive could not be read.');
			}
			try {
				return $this->merge($this->read($zip));
			} finally {
				$zip->close();
			}
		} finally {
			@unlink($path);
		}
	}

	/** @return array{files: array<string, BankStatement>, warnings: list<ImportMessage>} */
	private function read(ZipArchive $zip): array {
		$files = [];
		$warnings = [];
		$total = 0;
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			$base = basename($name);
			if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_starts_with($base, '.')) {
				continue;
			}
			if (!preg_match('/\.xml$/i', $base)) {
				$warnings[] = new ImportMessage('%1$s in the ZIP archive is not an XML file and was skipped.', [$base]);
				continue;
			}
			$names[$i] = $name;
		}
		if (count($names) > self::MAX_FILES) {
			throw new ImportException('The ZIP archive contains more than %1$s files.', [self::MAX_FILES]);
		}
		natsort($names);
		foreach ($names as $i => $name) {
			$xml = $this->entry($zip, $i, self::MAX_FILE_BYTES + 1);
			if (strlen($xml) > self::MAX_FILE_BYTES) {
				throw new ImportException('%1$s in the ZIP archive is larger than 10 MB.', [basename($name)]);
			}
			$total += strlen($xml);
			if ($total > self::MAX_TOTAL_BYTES) {
				throw new ImportException('The ZIP archive is larger than 50 MB when unpacked.');
			}
			try {
				$files[basename($name)] = (new CamtParser())->parse($xml);
			} catch (ImportException $e) {
				$warnings[] = new ImportMessage('%1$s in the ZIP archive was skipped: %2$s', [basename($name), $e->importMessage]);
			}
		}
		if ($files === []) {
			throw new ImportException('The ZIP archive contains no CAMT file.');
		}
		return ['files' => $files, 'warnings' => $warnings];
	}

	private function entry(ZipArchive $zip, int $index, int $limit): string {
		$stream = $zip->getStreamIndex($index);
		if ($stream === false) {
			throw new ImportException('The ZIP archive could not be read.');
		}
		try {
			$data = '';
			while (!feof($stream) && strlen($data) < $limit) {
				$chunk = fread($stream, min(65536, $limit - strlen($data)));
				if ($chunk === false) {
					throw new ImportException('The ZIP archive could not be read.');
				}
				$data .= $chunk;
			}
			return $data;
		} finally {
			fclose($stream);
		}
	}

	/** @param array{files: array<string, BankStatement>, warnings: list<ImportMessage>} $read */
	private function merge(array $read): BankStatement {
		$transactions = [];
		$taken = [];
		$overlap = 0;
		$warnings = $read['warnings'];
		$ibans = [];
		foreach ($read['files'] as $statement) {
			if ($statement->accountIban !== null) {
				$ibans[$statement->accountIban] = true;
			}
			array_push($warnings, ...$statement->warnings);
			$inFile = [];
			foreach ($statement->transactions as $tx) {
				// Per account: two accounts may have equal transactions (monthly fee)
				$fingerprint = ($tx->accountIban ?? $statement->accountIban) . '|' . $tx->fingerprint();
				$n = $inFile[$fingerprint] = ($inFile[$fingerprint] ?? 0) + 1;
				if ($n <= ($taken[$fingerprint] ?? 0)) {
					$overlap++;
					continue;
				}
				$taken[$fingerprint] = $n;
				$transactions[] = $tx;
			}
		}
		if ($overlap > 0) {
			$warnings[] = new ImportMessage('%1$s transactions occur in several files of the ZIP archive and were taken once.', [$overlap]);
		}
		return new BankStatement(
			transactions: $transactions,
			accountIban: count($ibans) === 1 ? (string)array_key_first($ibans) : null,
			warnings: $warnings,
		);
	}
}

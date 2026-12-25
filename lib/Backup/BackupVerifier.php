<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use ZipArchive;

/**
 * Checks a backup ZIP: manifest readable and of a known format, every entry
 * listed in the manifest present with the same SHA-256, and the row counts
 * of the data files matching the manifest.
 */
final class BackupVerifier {
	/**
	 * @return array{ok: bool, errors: list<string>, warnings: list<string>, formatVersion: ?int, createdAt: ?string, appVersion: ?string, company: ?array<string, mixed>, rows: int, files: int, missingFiles: int, entries: int}
	 */
	public static function verify(string $path): array {
		$out = ['ok' => false, 'errors' => [], 'warnings' => [], 'formatVersion' => null, 'createdAt' => null, 'appVersion' => null, 'company' => null, 'rows' => 0, 'files' => 0, 'missingFiles' => 0, 'entries' => 0];
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			$out['errors'][] = 'Not a ZIP file';
			return $out;
		}
		try {
			$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
			if (!is_array($manifest) || ($manifest['format'] ?? null) !== BackupWriter::FORMAT) {
				$out['errors'][] = 'No Faktura backup (manifest.json missing or unknown)';
				return $out;
			}
			$version = (int)($manifest['formatVersion'] ?? 0);
			$out['formatVersion'] = $version;
			$out['createdAt'] = is_string($manifest['createdAt'] ?? null) ? $manifest['createdAt'] : null;
			$out['appVersion'] = is_string($manifest['app']['version'] ?? null) ? $manifest['app']['version'] : null;
			$out['company'] = is_array($manifest['company'] ?? null) ? $manifest['company'] : null;
			$out['files'] = (int)($manifest['files'] ?? 0);
			$out['missingFiles'] = (int)($manifest['missingFiles'] ?? 0);
			if ($version < 1 || $version > BackupWriter::FORMAT_VERSION) {
				$out['errors'][] = sprintf('Format version %d is not supported by this version of Faktura', $version);
				return $out;
			}
			$hashes = is_array($manifest['sha256'] ?? null) ? $manifest['sha256'] : [];
			foreach ($hashes as $name => $expected) {
				$actual = self::hashEntry($zip, (string)$name);
				if ($actual === null) {
					$out['errors'][] = 'Missing: ' . $name;
				} elseif (!hash_equals((string)$expected, $actual)) {
					$out['errors'][] = 'Checksum does not match: ' . $name;
				}
			}
			$out['entries'] = count($hashes);
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string)$zip->getNameIndex($i);
				if ($name !== 'manifest.json' && !str_ends_with($name, '/') && !array_key_exists($name, $hashes)) {
					$out['warnings'][] = 'Not listed in the manifest: ' . $name;
				}
			}
			foreach ((array)($manifest['tables'] ?? []) as $table => $info) {
				$rows = json_decode((string)$zip->getFromName((string)($info['json'] ?? '')), true);
				if (!is_array($rows)) {
					$out['errors'][] = 'Unreadable: ' . ($info['json'] ?? $table);
					continue;
				}
				if (count($rows) !== (int)($info['rows'] ?? -1)) {
					$out['errors'][] = sprintf('Row count of "%s" does not match', $table);
				}
				$out['rows'] += count($rows);
			}
			foreach (array_keys(BackupTables::TABLES) as $table) {
				if (!isset($manifest['tables'][$table])) {
					$out['warnings'][] = 'Table not in backup: ' . $table;
				}
			}
			if ($out['missingFiles'] > 0) {
				$out['warnings'][] = sprintf('%d referenced files were already missing when the backup was made', $out['missingFiles']);
			}
		} finally {
			$zip->close();
		}
		$out['ok'] = $out['errors'] === [];
		return $out;
	}

	private static function hashEntry(ZipArchive $zip, string $name): ?string {
		$stream = $zip->getStream($name);
		if ($stream === false) {
			return null;
		}
		$ctx = hash_init('sha256');
		while (!feof($stream)) {
			$chunk = fread($stream, 1 << 20);
			if ($chunk === false) {
				break;
			}
			hash_update($ctx, $chunk);
		}
		fclose($stream);
		return hash_final($ctx);
	}
}

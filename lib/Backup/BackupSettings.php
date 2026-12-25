<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use OCA\Faktura\Exception\ValidationException;

/**
 * Settings of the automatic backup export of a company (stored as JSON in
 * faktura_companies.backup_settings).
 *
 * - enabled:  the background job writes backups on its own
 * - interval: daily, weekly or monthly
 * - folder:   target folder in the files of the archive user; empty means
 *             "<invoice folder>/Sicherungen"
 * - keep:     number of backups kept in the folder; older ones made by
 *             Faktura are deleted (to the trash bin). 0 keeps all.
 */
final class BackupSettings {
	public const INTERVALS = ['daily' => 86400, 'weekly' => 604800, 'monthly' => 2592000];
	public const DEFAULT_SUBFOLDER = 'Sicherungen';
	public const MAX_KEEP = 1000;

	private const DEFAULTS = [
		'enabled' => false,
		'interval' => 'weekly',
		'folder' => '',
		'keep' => 12,
	];

	/** @return array{enabled: bool, interval: string, folder: string, keep: int} */
	public static function defaults(): array {
		return self::DEFAULTS;
	}

	/** @return array{enabled: bool, interval: string, folder: string, keep: int} */
	public static function fromJson(?string $json): array {
		$data = $json !== null && $json !== '' ? json_decode($json, true) : null;
		/** @var array{enabled: bool, interval: string, folder: string, keep: int} */
		return array_replace(self::DEFAULTS, is_array($data) ? array_intersect_key($data, self::DEFAULTS) : []);
	}

	/**
	 * Checked settings; unknown keys are dropped, missing ones keep the
	 * current value.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @return array{enabled: bool, interval: string, folder: string, keep: int}
	 * @throws ValidationException
	 */
	public static function normalize(array $input, array $current = []): array {
		$s = array_replace(self::DEFAULTS, array_intersect_key($current, self::DEFAULTS), array_intersect_key($input, self::DEFAULTS));
		$errors = [];

		$enabled = filter_var($s['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($enabled === null) {
			$errors['enabled'] = 'Invalid value';
		}
		if (!is_string($s['interval']) || !isset(self::INTERVALS[$s['interval']])) {
			$errors['interval'] = 'Invalid value';
		}
		$keep = filter_var($s['keep'], FILTER_VALIDATE_INT);
		if ($keep === false || $keep < 0 || $keep > self::MAX_KEEP) {
			$errors['keep'] = sprintf('Must be between 0 and %d', self::MAX_KEEP);
		}
		$folder = null;
		if (!is_string($s['folder'])) {
			$errors['folder'] = 'Invalid value';
		} else {
			$folder = self::folder($s['folder']);
			if ($folder === null) {
				$errors['folder'] = 'Invalid folder';
			}
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		return ['enabled' => (bool)$enabled, 'interval' => $s['interval'], 'folder' => (string)$folder, 'keep' => (int)$keep];
	}

	/** Folder path without leading/trailing slashes; null if it leaves the user's files. */
	public static function folder(string $path): ?string {
		$path = trim(str_replace('\\', '/', $path));
		$parts = [];
		foreach (explode('/', $path) as $segment) {
			$segment = trim($segment);
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..' || preg_match('/[\x00-\x1f]/', $segment) === 1 || mb_strlen($segment) > 250) {
				return null;
			}
			$parts[] = $segment;
		}
		return implode('/', $parts);
	}

	/** Effective target folder, relative to the archive user's files. */
	public static function targetFolder(array $settings, string $invoiceRoot): string {
		$folder = (string)($settings['folder'] ?? '');
		return $folder !== '' ? $folder : trim($invoiceRoot, '/') . '/' . self::DEFAULT_SUBFOLDER;
	}

	/**
	 * Whether the job should write a backup now. A little slack, so an
	 * hourly job does not push a daily backup one hour later every day.
	 * After a failure it waits 6 hours before trying again.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<string, mixed> $state
	 */
	public static function isDue(array $settings, array $state, int $now): bool {
		if (!($settings['enabled'] ?? false)) {
			return false;
		}
		$interval = self::INTERVALS[$settings['interval'] ?? 'weekly'] ?? self::INTERVALS['weekly'];
		$lastSuccess = (int)($state['lastSuccessAt'] ?? 0);
		$lastRun = (int)($state['lastRunAt'] ?? 0);
		if (($state['lastError'] ?? null) !== null && $lastRun > $now - 6 * 3600) {
			return false;
		}
		return $lastSuccess === 0 || $lastSuccess + $interval - 1800 <= $now;
	}
}

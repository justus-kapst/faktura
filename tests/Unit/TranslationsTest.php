<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Every text the server translates has a German version (build-tools/l10n-de.py). */
final class TranslationsTest extends TestCase {
	public function testServerTextsAreTranslated(): void {
		$root = dirname(__DIR__, 2);
		$known = json_decode((string)file_get_contents($root . '/l10n/de.json'), true, 512, JSON_THROW_ON_ERROR)['translations'];
		$missing = [];
		$count = 0;
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/lib', \FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$text = "'((?:[^'\\\\]|\\\\.)*)'";
			preg_match_all("/->(?:t\\(\\s*$text|n\\(\\s*$text\\s*,\\s*$text)/s", (string)file_get_contents($file->getPathname()), $calls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
			foreach ($calls as $c) {
				$key = stripslashes($c[1] ?? '_' . $c[2] . '_::_' . $c[3] . '_');
				$count++;
				if (!isset($known[$key])) {
					$missing[$key] = $file->getFilename() . ': ' . $key;
				}
			}
		}
		self::assertGreaterThan(40, $count, 'the search still finds the texts');
		self::assertSame([], array_values($missing));
	}
}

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

	/**
	 * Messages of refused requests are translated in the browser. One with a value in it is looked up
	 * as a pattern with {1}, {2}, see withValues() in src/api.js; this does the same with the source code.
	 */
	public function testMessagesOfRefusedRequestsAreTranslated(): void {
		$root = dirname(__DIR__, 2);
		$known = json_decode((string)file_get_contents($root . '/l10n/de.json'), true, 512, JSON_THROW_ON_ERROR)['translations'];
		$string = "'((?:[^'\\\\]|\\\\.)*)'";
		$places = 'new (?:Validation|Finalization|EInvoice|Forbidden)Exception\(|->addError\(|->fail\(|\$errors\[[^=;]*\]\s*=\s|\$(?:out|result)\[\'(?:errors|warnings)\'\]\[\]\s*=\s|\$error\s*=\s';
		$missing = [];
		$count = 0;
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/lib', \FilesystemIterator::SKIP_DOTS)) as $file) {
			// The assistants and the command line speak English
			if ($file->getExtension() !== 'php' || preg_match('#[/\\\\]lib[/\\\\](?:Mcp|Command)[/\\\\]#', $file->getPathname()) === 1) {
				continue;
			}
			preg_match_all("/(?:$places)(?:$string|[^;'])*;/s", (string)file_get_contents($file->getPathname()), $statements);
			preg_match_all("/$string(\s*\.)?/s", implode("\n", $statements[0]), $texts, PREG_SET_ORDER);
			foreach ($texts as $t) {
				$text = stripslashes($t[1]);
				// Not field names, codes and separators
				if (preg_match('/^["%]*[A-Z%].* |^[A-Z][a-z]+$/s', $text) !== 1) {
					continue;
				}
				$count++;
				$n = 0;
				$pattern = (string)preg_replace_callback('/%(?:\d\$)?[sd]|%%|\d+/', static function (array $m) use (&$n): string {
					return $m[0] === '%%' ? '%' : '{' . ++$n . '}';
				}, $text) . (isset($t[2]) ? '{1}' : '');
				if (!isset($known[$text]) && !isset($known[$pattern])) {
					$missing[$pattern] = $file->getFilename() . ': ' . $pattern;
				}
			}
		}
		self::assertGreaterThan(200, $count, 'the search still finds the messages');
		self::assertSame([], array_values($missing));
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Dunning;

use OCA\Faktura\Dunning\DunningTexts;
use PHPUnit\Framework\TestCase;

final class DunningTextsTest extends TestCase {
	/** The letter goes on after "Sehr geehrte Damen und Herren,". */
	public function testGermanLettersStartInLowerCase(): void {
		self::assertStringEndsWith(',', DunningTexts::texts('de')['greeting']);
		foreach ([1 => 'sicher ', 2 => 'leider ', 3 => 'trotz ', 4 => 'trotz '] as $level => $start) {
			self::assertStringStartsWith($start, DunningTexts::letter($level, 'de'));
		}
	}
}

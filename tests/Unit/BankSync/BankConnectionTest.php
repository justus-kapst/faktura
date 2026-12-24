<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\BankSync;

use OCA\Faktura\Db\BankConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankConnectionTest extends TestCase {
	/** @return array<string, array{?string, ?string, ?int}> last result, last error, expected */
	public static function results(): array {
		return [
			'known' => ['{"successAt":500}', 'Bank down', 500],
			'never succeeded' => ['{"successAt":null}', null, null],
			'from before it was kept, works' => ['{"new":3}', null, 900],
			'from before it was kept, fails' => ['{"new":3}', 'Bank down', null],
			'no result yet' => [null, null, 900],
		];
	}

	#[DataProvider('results')]
	public function testLastSuccess(?string $result, ?string $error, ?int $expected): void {
		$c = new BankConnection();
		$c->setLastSyncAt(900);
		$c->setLastResult($result);
		$c->setLastError($error);
		self::assertSame($expected, $c->lastSuccessAt());
	}
}

<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Import;

use OCA\Faktura\Payment\Import\CamtArchive;
use OCA\Faktura\Payment\Import\ImportException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class CamtArchiveTest extends TestCase {
	private static function fixture(string $name): string {
		return (string)file_get_contents(__DIR__ . '/../../../Fixtures/payments/' . $name);
	}

	/** @param array<string, string> $files name => content */
	private static function zip(array $files): string {
		$path = tempnam(sys_get_temp_dir(), 'faktura-test');
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($files as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);
		return $content;
	}

	public function testMergesStatementsAndTakesOverlapsOnce(): void {
		$v02 = self::fixture('camt053_v02.xml');
		$content = self::zip([
			'2026-12-09.xml' => $v02,
			'monat/2026-12.XML' => $v02,
			'__MACOSX/._2026-12-09.xml' => 'junk',
			'liesmich.pdf' => '%PDF',
			'kaputt.xml' => '<nope/>',
		]);
		$this->assertTrue(CamtArchive::isZip($content));
		$statement = (new CamtArchive())->parse($content);

		$this->assertCount(2, $statement->transactions);
		$this->assertSame('AT611904300234573201', $statement->accountIban);
		$warnings = array_map('strval', $statement->warnings);
		$this->assertContains('liesmich.pdf in the ZIP archive is not an XML file and was skipped.', $warnings);
		$this->assertStringStartsWith('kaputt.xml in the ZIP archive was skipped: Not a CAMT', implode("\n", array_filter($warnings, fn ($w) => str_starts_with($w, 'kaputt'))));
		$this->assertContains('2 transactions occur in several files of the ZIP archive and were taken once.', $warnings);
	}

	public function testSeveralAccounts(): void {
		$statement = (new CamtArchive())->parse(self::zip([
			'a.xml' => self::fixture('camt053_v02.xml'),
			'b.xml' => self::fixture('camt053_v08_batch.xml'),
		]));
		$this->assertGreaterThan(2, count($statement->transactions));
		$this->assertNull($statement->accountIban, 'different accounts');
	}

	public function testEqualTransactionsOfTwoAccountsAreBothTaken(): void {
		$a = self::fixture('camt053_v02.xml');
		$b = str_replace('AT611904300234573201', 'DE02120300000000202051', $a);
		self::assertNotSame($a, $b);
		$this->assertCount(4, (new CamtArchive())->parse(self::zip(['a.xml' => $a, 'b.xml' => $b]))->transactions);
	}

	public function testArchiveWithoutCamt(): void {
		$this->expectException(ImportException::class);
		$this->expectExceptionMessage('The ZIP archive contains no CAMT file.');
		(new CamtArchive())->parse(self::zip(['a.txt' => 'x']));
	}

	public function testUnpackedSizeIsLimited(): void {
		$this->expectException(ImportException::class);
		$this->expectExceptionMessage('big.xml in the ZIP archive is larger than 10 MB.');
		(new CamtArchive())->parse(self::zip(['big.xml' => str_repeat(' ', CamtArchive::MAX_FILE_BYTES + 10)]));
	}

	public function testBrokenArchive(): void {
		$this->expectException(ImportException::class);
		(new CamtArchive())->parse("PK\x03\x04garbage");
	}
}

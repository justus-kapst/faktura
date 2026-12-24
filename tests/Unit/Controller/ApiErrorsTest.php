<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Controller;

use OCA\Faktura\Controller\ApiErrors;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Lock\LockedException;
use PHPUnit\Framework\TestCase;

final class ApiErrorsTest extends TestCase {
	private function locked(string $accept): Response {
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnMap([['Accept', $accept]]);
		$controller = new class($request) {
			use ApiErrors;

			public function __construct(
				private IRequest $request,
			) {
			}

			public function pdf(): Response {
				return $this->handle(static fn () => throw new LockedException('files/123'));
			}
		};
		return $controller->pdf();
	}

	public function testLockedFileIsAnErrorForPrograms(): void {
		$response = $this->locked('application/json, text/plain, */*');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(423, $response->getStatus());
		self::assertSame('locked', $response->getData()['error']);
		self::assertStringNotContainsString('files/123', $response->getData()['message']);
	}

	public function testLockedFileIsAPageInTheBrowser(): void {
		$response = $this->locked('text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8');
		self::assertInstanceOf(TemplateResponse::class, $response);
		self::assertSame(423, $response->getStatus());
		self::assertFileExists(__DIR__ . '/../../../templates/' . $response->getTemplateName() . '.php');
	}
}

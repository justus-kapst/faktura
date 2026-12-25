<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Notification;

use OCA\Faktura\Notification\Notifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotifierTest extends TestCase {
	/** @return array<string, array{array<string, mixed>, string}> */
	public static function receipts(): array {
		return [
			'paper, on the due date' => [['name' => 'Rent', 'expense' => 7], 'Fixed cost "Rent" is due: please add the receipt'],
			'portal' => [['name' => 'Rent', 'url' => 'https://portal.test'], 'Fixed cost "Rent": a new invoice is ready to be fetched'],
			'portal without address' => [['name' => 'Rent', 'url' => null], 'Fixed cost "Rent": a new invoice is ready to be fetched'],
		];
	}

	/** @param array<string, mixed> $params */
	#[DataProvider('receipts')]
	public function testOnlyAPortalHasAnInvoiceToFetch(array $params, string $subject): void {
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $values = []): string => vsprintf($text, $values));
		$factory = $this->createStub(IFactory::class);
		$factory->method('get')->willReturn($l);
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('faktura');
		$notification->method('getSubject')->willReturn('fixed_cost_fetch');
		$notification->method('getSubjectParameters')->willReturn($params);
		$notification->expects(self::once())->method('setParsedSubject')->with($subject)->willReturnSelf();
		(new Notifier($factory, $this->createStub(IURLGenerator::class), $this->createStub(IUserManager::class)))->prepare($notification, 'en');
	}
}

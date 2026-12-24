<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\AppInfo;

use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\De\DeCountryModule;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Listener\ReceiptAiListener;
use OCA\Faktura\Listener\UserDeletedListener;
use OCA\Faktura\Notification\Notifier;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\ITempManager;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Container\ContainerInterface;

// Third-party libraries, prefixed with OCA\Faktura\Vendor\ so they cannot
// clash with other copies (see build-tools/scope.php). vendor/ is for
// development only and is never loaded at runtime.
require_once __DIR__ . '/../../vendor-scoped/vendor/autoload.php';

/**
 * Entry point of the app. Nextcloud calls register() early during every
 * request (only cheap DI registrations allowed there) and boot() once the
 * server is fully initialised.
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'faktura';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// Country modules are plain classes; the registry is the single place
		// where the core learns which countries exist.
		$context->registerService(CountryRegistry::class, static fn () => new CountryRegistry([
			new AtCountryModule(),
			new DeCountryModule(),
		]));
		$context->registerNotifierService(Notifier::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(TaskSuccessfulEvent::class, ReceiptAiListener::class);
		// dompdf needs a writable local directory for font metrics
		$context->registerService(InvoicePdfRenderer::class, static fn (ContainerInterface $c) => new InvoicePdfRenderer(
			$c->get(ITempManager::class)->getTempBaseDir() . '/faktura-dompdf',
			$c->get(CountryRegistry::class),
		));
	}

	public function boot(IBootContext $context): void {
	}
}

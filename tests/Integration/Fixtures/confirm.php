<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Helper for the concurrency test: books a bank transaction (50.00) on an
// invoice in a separate PHP process and prints the result.
// Usage: php confirm.php <userId> <companyId> <entryId> <documentId>

require_once (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/lib/base.php';

try {
	\OCP\Server::get(\OCA\Faktura\Service\BankImportService::class)
		->confirm($argv[1], (int)$argv[2], (int)$argv[3], [['documentId' => (int)$argv[4], 'amount' => '50']]);
	echo 'booked';
} catch (\OCA\Faktura\Exception\FinalizationException $e) {
	echo $e->reason;
} catch (\Throwable $e) {
	fwrite(STDERR, $e->getMessage());
	exit(1);
}

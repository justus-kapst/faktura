<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Helper for the concurrency test: reverses an expense in a separate PHP
// process and prints the number of the reversal.
// Usage: php reverse-expense.php <userId> <companyId> <expenseId>

require_once (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/lib/base.php';

try {
	$expenses = \OCP\Server::get(\OCA\Faktura\Service\ExpenseService::class);
	echo $expenses->reverse($argv[1], (int)$argv[2], (int)$argv[3])->getNumber();
} catch (\Throwable $e) {
	fwrite(STDERR, $e->getMessage());
	exit(1);
}

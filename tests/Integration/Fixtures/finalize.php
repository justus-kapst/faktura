<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Helper for the concurrency test: finalizes one document in a separate
// PHP process and prints the assigned number.
// Usage: php finalize.php <companyId> <documentId> [revision]

require_once (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/lib/base.php';

try {
	$finalizer = \OCP\Server::get(\OCA\Faktura\Service\DocumentFinalizer::class);
	echo $finalizer->finalize((int)$argv[1], (int)$argv[2], 'concurrency-test', $argv[3] ?? null)->getNumber();
} catch (\Throwable $e) {
	fwrite(STDERR, $e->getMessage());
	exit(1);
}

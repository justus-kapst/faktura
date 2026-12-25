<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Locks of running work, see LockService. */
class Version001330Date20261225170000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_locks')) {
			return null;
		}
		$t = $schema->createTable('faktura_locks');
		$t->addColumn('lock_key', Types::STRING, ['length' => 32]);
		$t->addColumn('token', Types::STRING, ['length' => 32]);
		$t->addColumn('expires_at', Types::BIGINT);
		$t->setPrimaryKey(['lock_key']);
		return $schema;
	}
}

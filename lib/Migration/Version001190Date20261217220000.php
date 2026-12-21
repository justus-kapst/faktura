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

/**
 * Automatic dunning: faktura_documents.dunning_blocked keeps an invoice out
 * of the automatic reminder run (e.g. disputed or agreed payment by
 * instalments). Manual reminders stay possible.
 */
class Version001190Date20261217220000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$documents = $schema->getTable('faktura_documents');
		if ($documents->hasColumn('dunning_blocked')) {
			return null;
		}
		$documents->addColumn('dunning_blocked', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		return $schema;
	}
}

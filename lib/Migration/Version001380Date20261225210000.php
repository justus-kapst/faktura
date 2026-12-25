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

/** What was paid too much on an invoice and is kept, so that it is no longer shown as a task. */
class Version001380Date20261225210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_documents');
		if ($table->hasColumn('overpaid_kept')) {
			return null;
		}
		$table->addColumn('overpaid_kept', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		return $schema;
	}
}

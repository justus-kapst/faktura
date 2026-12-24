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
 * Day on which an invoice of a direct debit file was booked as paid: a file
 * with several collection days is booked in steps.
 */
class Version001240Date20261224210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_sepa_run_items');
		if ($table->hasColumn('booked_on')) {
			return null;
		}
		$table->addColumn('booked_on', Types::STRING, ['notnull' => false, 'length' => 10]);
		return $schema;
	}
}

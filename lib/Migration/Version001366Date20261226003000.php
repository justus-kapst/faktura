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

/** Year a payment received around the turn of the year counts in, chosen by the user (null: not chosen, the year of the payment). */
class Version001366Date20261226003000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_payments');
		if ($table->hasColumn('count_year')) {
			return null;
		}
		$table->addColumn('count_year', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
		return $schema;
	}
}

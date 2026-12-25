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

/** Fixed costs without an invoice per period: the contract or standing invoice that is the receipt of every period. */
class Version001362Date20261225220000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_fixed_costs');
		if ($table->hasColumn('contract_file_id')) {
			return null;
		}
		$table->addColumn('contract_file_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('contract_number', Types::STRING, ['notnull' => false, 'length' => 50]);
		return $schema;
	}
}

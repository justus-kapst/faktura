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
 * Fixed assets: kind (car or other), bought used, and the part of the cost
 * that counts for tax. Existing assets stay as they are.
 */
class Version001260Date20261225120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_assets');
		if ($table->hasColumn('asset_type')) {
			return null;
		}
		$table->addColumn('asset_type', Types::STRING, ['length' => 16, 'default' => 'other']);
		$table->addColumn('used', Types::SMALLINT, ['default' => 0]);
		$table->addColumn('first_registered_on', Types::STRING, ['length' => 10, 'notnull' => false]);
		$table->addColumn('new_price', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('recognized_cost', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}
}

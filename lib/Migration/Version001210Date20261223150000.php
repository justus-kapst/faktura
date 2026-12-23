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
 * Vehicles of a company, and the licence plate a cost belongs to. The plate
 * is copied into the expense line, so a booked expense never changes with
 * the list.
 */
class Version001210Date20261223150000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('faktura_vehicles')) {
			$t = $schema->createTable('faktura_vehicles');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('plate', Types::STRING, ['notnull' => true, 'length' => 20]);
			$t->addColumn('plate_key', Types::STRING, ['notnull' => true, 'length' => 40]);
			$t->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('archived', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'plate_key'], 'faktura_veh_plate');
		}
		$lines = $schema->getTable('faktura_expense_lines');
		if (!$lines->hasColumn('vehicle')) {
			$lines->addColumn('vehicle', Types::STRING, ['notnull' => false, 'length' => 20]);
		}
		return $schema;
	}
}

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
 * Fixed assets: private shares that change after the year of the purchase.
 * Empty for existing assets, their one share goes on for all years.
 */
class Version001370Date20261225210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_assets');
		if ($table->hasColumn('private_by_year')) {
			return null;
		}
		$table->addColumn('private_by_year', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}

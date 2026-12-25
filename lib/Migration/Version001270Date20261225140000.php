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
 * Fixed assets: how an asset left the business and what it was sold for.
 */
class Version001270Date20261225140000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_assets');
		if ($table->hasColumn('disposal_kind')) {
			return null;
		}
		$table->addColumn('disposal_kind', Types::STRING, ['length' => 16, 'notnull' => false]);
		$table->addColumn('proceeds', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('proceeds_on', Types::STRING, ['length' => 10, 'notnull' => false]);
		return $schema;
	}
}

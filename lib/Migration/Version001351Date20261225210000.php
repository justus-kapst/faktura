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

/** Small business limits: when the business started (DE), and what the user has checked. */
class Version001351Date20261225210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('business_start')) {
			return null;
		}
		$table->addColumn('business_start', Types::STRING, ['notnull' => false, 'length' => 10]);
		$table->addColumn('small_business_checked', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}

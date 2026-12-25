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

/** Links the two payments of a set-off: the one on the other invoice points to the one on the overpaid invoice. */
class Version001360Date20261225200000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_payments');
		if ($table->hasColumn('offset_of')) {
			return null;
		}
		$table->addColumn('offset_of', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		return $schema;
	}
}

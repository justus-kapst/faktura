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
 * Whether a company uses the cash book. Off for the companies that exist
 * already; new ones get it unless it is deselected (CompanyService::create()).
 */
class Version001210Date20261223210000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('cash_book')) {
			return null;
		}
		$table->addColumn('cash_book', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		return $schema;
	}
}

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

/** VAT paid to the tax office and refunds. */
class Version001290Date20261225120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_vat_payments')) {
			return null;
		}
		$id = ['notnull' => true, 'unsigned' => true];
		$t = $schema->createTable('faktura_vat_payments');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
		$t->addColumn('company_id', Types::BIGINT, $id);
		$t->addColumn('paid_on', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('amount', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('vat_year', Types::INTEGER, $id);
		$t->addColumn('period', Types::STRING, ['notnull' => true, 'length' => 8]);
		$t->addColumn('count_year', Types::INTEGER, $id);
		$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 255]);
		$t->addColumn('created_at', Types::BIGINT, $id);
		$t->addColumn('updated_at', Types::BIGINT, $id);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id', 'count_year'], 'faktura_vatp_count');
		return $schema;
	}
}

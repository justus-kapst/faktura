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
 * Cash discount (Skonto) of invoices, down payment invoices and the document
 * another one was made from.
 */
class Version001230Date20261224150000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$documents = $schema->getTable('faktura_documents');
		if (!$documents->hasColumn('discount_percent_e6')) {
			$documents->addColumn('discount_percent_e6', Types::BIGINT, ['notnull' => false]);
			$documents->addColumn('discount_days', Types::INTEGER, ['notnull' => false]);
			$documents->addColumn('prepayment', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$documents->addColumn('source_document_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$documents->addIndex(['company_id', 'source_document_id'], 'faktura_doc_source');
		}
		// "order_confirmation" is longer than the 16 characters of the first types
		$documents->getColumn('type')->setLength(32);
		$schema->getTable('faktura_number_ranges')->getColumn('document_type')->setLength(32);
		$lines = $schema->getTable('faktura_document_lines');
		if (!$lines->hasColumn('deducts_document_id')) {
			$lines->addColumn('deducts_document_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$lines->addIndex(['company_id', 'deducts_document_id'], 'faktura_dline_deducts');
		}
		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('discount_percent_e6')) {
			$companies->addColumn('discount_percent_e6', Types::BIGINT, ['notnull' => false]);
			$companies->addColumn('discount_days', Types::INTEGER, ['notnull' => false]);
		}
		$payments = $schema->getTable('faktura_payments');
		if (!$payments->hasColumn('discount_of')) {
			$payments->addColumn('discount_of', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		}
		return $schema;
	}
}

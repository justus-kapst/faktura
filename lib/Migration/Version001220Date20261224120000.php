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
 * Start of the number ranges, default payment terms and texts of a company,
 * and the date until which a quote is valid.
 */
class Version001220Date20261224120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$ranges = $schema->getTable('faktura_number_ranges');
		if (!$ranges->hasColumn('first_value')) {
			$ranges->addColumn('first_value', Types::BIGINT, ['notnull' => true, 'default' => 1, 'unsigned' => true]);
		}
		$companies = $schema->getTable('faktura_companies');
		if (!$companies->hasColumn('payment_terms_days')) {
			$companies->addColumn('payment_terms_days', Types::INTEGER, ['notnull' => false]);
			$companies->addColumn('quote_valid_days', Types::INTEGER, ['notnull' => false]);
			$companies->addColumn('document_texts', Types::TEXT, ['notnull' => false]);
		}
		$documents = $schema->getTable('faktura_documents');
		if (!$documents->hasColumn('valid_until')) {
			$documents->addColumn('valid_until', Types::DATE, ['notnull' => false]);
		}
		return $schema;
	}
}

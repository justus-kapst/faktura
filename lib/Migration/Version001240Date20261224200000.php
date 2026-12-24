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
 * The id a client gives a payment, so that sending the same request again
 * after a lost answer does not record it twice, and whether it asked for the
 * cash discount, to tell it from another request with the same id. Existing payments have none.
 */
class Version001240Date20261224200000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$payments = $schema->getTable('faktura_payments');
		if ($payments->hasColumn('request_key')) {
			return null;
		}
		$payments->addColumn('request_key', Types::STRING, ['notnull' => false, 'length' => 64]);
		$payments->addColumn('with_discount', Types::BOOLEAN, ['notnull' => false]);
		$payments->addUniqueIndex(['company_id', 'request_key'], 'faktura_pay_request');
		return $schema;
	}
}

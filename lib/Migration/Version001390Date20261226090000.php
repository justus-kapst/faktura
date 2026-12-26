<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\ChangedFigures;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The time of the update that changed figures is kept for each company, so
 * that one restored from an older backup can have its own.
 */
class Version001390Date20261226090000 extends SimpleMigrationStep {
	public function __construct(
		private IAppConfig $config,
		private IDBConnection $db,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('figures_changed_at')) {
			return null;
		}
		$table->addColumn('figures_changed_at', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$since = $this->config->getValueInt(Application::APP_ID, ChangedFigures::SINCE);
		if ($since === 0) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_companies')
			->set('figures_changed_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->isNull('figures_changed_at'))
			->executeStatement();
	}
}

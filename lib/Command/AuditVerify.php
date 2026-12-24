<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\AuditAnchorService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ faktura:audit:verify [company-id] [--anchor]
 *
 * Nextcloud concept: occ commands are Symfony console commands registered
 * in appinfo/info.xml.
 */
class AuditVerify extends Command {
	public function __construct(
		private CompanyMapper $companies,
		private AuditAnchorService $anchors,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:audit:verify')
			->setDescription('Checks the hash chain of the audit log and the anchor files in the archive')
			->addArgument('company-id', InputArgument::OPTIONAL, 'Only this company')
			->addOption('anchor', null, InputOption::VALUE_NONE, 'Write a new anchor file first');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('company-id');
		$ids = $id !== null ? [(int)$id] : $this->companies->findAllIds();
		$ok = true;
		foreach ($ids as $companyId) {
			// A problem with one company must not keep the others from being checked.
			try {
				$ok = $this->check($companyId, (bool)$input->getOption('anchor'), $output) && $ok;
			} catch (\Throwable $e) {
				$ok = false;
				$this->error($output, sprintf('%d: could not be checked: %s', $companyId, $e->getMessage()));
			}
		}
		return $ok ? self::SUCCESS : self::FAILURE;
	}

	private function check(int $companyId, bool $anchor, OutputInterface $output): bool {
		$label = $companyId . ' ' . $this->companies->find($companyId)->getName();
		$errors = [];
		if ($anchor) {
			try {
				$this->anchors->anchor($companyId);
			} catch (\Throwable $e) {
				$errors[] = 'no new anchor file written: ' . $e->getMessage();
			}
		}
		$result = $this->anchors->verify($companyId);
		if ($result['brokenEntry'] !== null) {
			$errors[] = sprintf('chain broken at entry %d', $result['brokenEntry']);
		}
		array_push($errors, ...$result['mismatches']);
		if ($result['archiveError'] !== null) {
			$errors[] = sprintf(
				'%sanchor files not compared, archive not available: %s',
				$result['brokenEntry'] === null ? 'chain intact, but ' : '',
				$result['archiveError'],
			);
		}
		if ($errors === []) {
			$output->writeln(sprintf('<info>%s: chain intact, %d anchor file(s) match</info>', OutputFormatter::escape($label), $result['anchors']));
			return true;
		}
		foreach ($errors as $error) {
			$this->error($output, $label . ': ' . $error);
		}
		return false;
	}

	private function error(OutputInterface $output, string $message): void {
		$output->writeln('<error>' . OutputFormatter::escape($message) . '</error>');
	}
}

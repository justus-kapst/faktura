<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use OCA\Faktura\Service\DunningAutoService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** occ faktura:dunning:run [company-id]: runs the automatic dunning now. */
class DunningRun extends Command {
	public function __construct(
		private DunningAutoService $auto,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('faktura:dunning:run')
			->setDescription('Runs the automatic dunning now (also before the configured hour or a second time today) for every company where it is on')
			->addArgument('company-id', InputArgument::OPTIONAL, 'Only this company');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = $input->getArgument('company-id');
		$runs = $this->auto->runAll($id !== null ? (int)$id : null, true);
		if ($runs === []) {
			$output->writeln('No company with automatic dunning turned on.');
			return self::SUCCESS;
		}
		$failed = false;
		foreach ($runs as $run) {
			$output->writeln(sprintf('<info>%d %s (%s): %d sent, %d failed, %d waiting for approval or the next run, %d need a look</info>',
				$run['id'], $run['name'], $run['mode'], count($run['sent']), count($run['failed']), count($run['pending']), count($run['attention'])));
			if ($run['held'] !== null) {
				$output->writeln(sprintf('<comment>  held back: %s</comment>', $run['held']));
			}
			foreach ($run['failed'] as $f) {
				$failed = true;
				$output->writeln(sprintf('<error>  %s: %s</error>', (string)$f['number'], (string)$f['error']));
			}
		}
		return $failed ? self::FAILURE : self::SUCCESS;
	}
}

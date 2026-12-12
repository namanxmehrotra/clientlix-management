<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\System\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'system:releasenotes',
    // Clientlix core patch: the updater reads only the latest release's notes.
    description: 'Shows the release notes of the latest Clientlix release',
    hidden: false
)]
class ReleaseNotes extends Command implements \Clientlix\InjectionAwareInterface
{
    protected $di;

    public function setDi($di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Clientlix core patch: the feed gives notes only for a newer release; say so instead of printing an empty line.
        $info = $this->di['updater']->getLatestVersionInfo();
        if (!empty($info['check_error']) || $info['last_check'] === null) {
            $output->writeln('<error>' . \Symfony\Component\Console\Formatter\OutputFormatter::escape(!empty($info['check_error']) ? 'The update check failed: ' . $info['check_error'] : 'No update check has run yet: turn on the update check or run system:update --check.') . '</error>');

            return Command::FAILURE;
        }
        if ($info['version'] === \Clientlix\Version::CLIENTLIX) {
            $output->writeln('Clientlix ' . \Clientlix\Version::CLIENTLIX . ' is the latest release: there are no newer release notes.');
        } else {
            $output->writeln($info['release_notes'] !== '' ? $info['release_notes'] : 'Clientlix ' . $info['version'] . ' has no release notes.');
        }

        return Command::SUCCESS;
    }
}

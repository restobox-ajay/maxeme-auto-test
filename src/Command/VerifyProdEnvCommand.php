<?php

declare(strict_types=1);

namespace App\Command;

use App\Deploy\ProdEnvCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Fails when a setting production needs is missing; bin/rbx-install.sh runs it on every install and update. */
#[AsCommand(name: 'app:verify-prod-env', description: 'Check the production environment settings (run by bin/rbx-install.sh)')]
class VerifyProdEnvCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = ProdEnvCheck::inspect($_SERVER + $_ENV);
        foreach ($result['warnings'] as $warning) {
            $output->writeln('<comment>Warning: ' . $warning . '</comment>');
        }
        foreach ($result['errors'] as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }
        if ($result['errors'] !== []) {
            return Command::FAILURE;
        }
        $output->writeln('Production environment OK.');

        return Command::SUCCESS;
    }
}

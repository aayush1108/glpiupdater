<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Glpiupdater\Upgrader;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class UpgradeCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();

        $this->setName('plugins:glpiupdater:upgrade');
        $this->setDescription('Upgrade GLPI to the latest release allowed by the configured scope (or to --target).');
        $this->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Exact GLPI version to install (e.g. 11.0.8)');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Proceed even if prechecks report warnings');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Download, verify and extract, print the plan, change nothing');
        $this->addOption('resume-plugins', null, InputOption::VALUE_NONE, 'Resume plugins execution after a major/minor upgrade');
        $this->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<info>GLPI Updater</info>');
        $output->writeln('GLPI will be put in maintenance mode, its database backed up, its code replaced and its database migrated.');
        if (!$input->getOption('yes') && !$input->getOption('dry-run')) {
            $this->askForConfirmation(false);
        }

        $upgrader = new Upgrader(static function (string $line) use ($output): void {
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        });
        $code = $upgrader->upgrade([
            'version'        => $input->getOption('target'),
            'force'          => (bool) $input->getOption('force'),
            'dry_run'        => (bool) $input->getOption('dry-run'),
            'resume_plugins' => (bool) $input->getOption('resume-plugins'),
        ]);

        if ($input->getOption('dry-run')) {
            return $code;
        }
        // The GLPI code tree may have been replaced: exit now instead of letting the
        // old in-memory kernel autoload classes from the new tree during shutdown.
        exit($code);
    }

    public function mustCheckMandatoryRequirements(): bool
    {
        return false;
    }
}

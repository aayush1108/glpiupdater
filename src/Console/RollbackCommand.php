<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Glpiupdater\Upgrader;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class RollbackCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:glpiupdater:rollback');
        $this->setDescription('List upgrade backups, or restore one (code AND database).');
        $this->addArgument('id', InputArgument::OPTIONAL, 'Backup id (omit to list backups)');
        $this->addOption('yes', 'y', InputOption::VALUE_NONE, 'Confirm: data entered after the upgrade will be lost');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument('id');
        if ($id === null) {
            foreach (Upgrader::listBackups() as $b) {
                $output->writeln(sprintf(
                    '%s  %s -> %s  mode=%s  db_dump=%s',
                    $b['id'],
                    $b['from'],
                    $b['to'],
                    $b['mode'],
                    !empty($b['db_dump']) && is_file($b['db_dump']) ? 'yes' : 'no'
                ));
            }
            return 0;
        }
        $upgrader = new Upgrader(static fn (string $l) => $output->writeln($l, OutputInterface::OUTPUT_RAW));
        $code = $upgrader->rollback((string) $id, (bool) $input->getOption('yes'));
        if (!$input->getOption('yes')) {
            return $code;
        }
        exit($code); // code tree replaced, see UpgradeCommand
    }
}

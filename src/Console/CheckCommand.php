<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Glpiupdater\Paths;
use GlpiPlugin\Glpiupdater\Prechecks;
use GlpiPlugin\Glpiupdater\ReleaseChecker;
use GlpiPlugin\Glpiupdater\Settings;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CheckCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();
        $this->setName('plugins:glpiupdater:check');
        $this->setDescription('Check for a new GLPI release and run the upgrade prechecks.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = ReleaseChecker::refresh();
        $output->writeln(sprintf('Installed version : %s', GLPI_VERSION));
        $output->writeln(sprintf('Latest release    : %s', $state['latest']['version']));
        $output->writeln(sprintf('Upgrade scope     : %s', Settings::get('upgrade_scope')));
        if ($state['target'] === null) {
            $output->writeln('<info>GLPI is up to date for the configured scope.</info>');
            return 0;
        }
        $target = $state['target'];
        $output->writeln(sprintf(
            '<comment>Target version    : %s (%s upgrade, %s)</comment>',
            $target['version'],
            ReleaseChecker::upgradeKind(Paths::currentGlpiVersion(), $target['version']),
            $target['html_url']
        ));

        $checks = (new Prechecks())->run($target);
        foreach ($checks->results() as $r) {
            $tag = match ($r['status']) {
                Prechecks::FAIL => 'error',
                Prechecks::WARN => 'comment',
                default         => 'info',
            };
            $output->writeln(sprintf('  <%s>[%s]</%s> %s: %s', $tag, strtoupper($r['status']), $tag, $r['label'], $r['message']));
        }
        if ($checks->hasFailures()) {
            return 2;
        }
        $output->writeln('Run: php bin/console plugins:glpiupdater:upgrade' . ($checks->hasWarnings() ? ' --force' : ''));
        return 1; // an update is available
    }
}

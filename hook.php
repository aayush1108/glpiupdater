<?php

/**
 * GLPI Updater plugin - install / uninstall / hooks
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpiupdater\Paths;
use GlpiPlugin\Glpiupdater\Settings;
use GlpiPlugin\Glpiupdater\Updater;

function plugin_glpiupdater_install(): bool
{
    Settings::installDefaults();
    Paths::ensureDirectories();

    CronTask::register(
        Updater::class,
        'checkUpdate',
        DAY_TIMESTAMP,
        [
            'mode'    => CronTask::MODE_EXTERNAL,
            'state'   => CronTask::STATE_WAITING,
            'comment' => 'Check GitHub for new GLPI releases',
        ]
    );

    return true;
}

function plugin_glpiupdater_uninstall(): bool
{
    Settings::removeAll();
    CronTask::unregister('glpiupdater');
    // Downloaded archives, logs and backups are intentionally kept in
    // GLPI_PLUGIN_DOC_DIR/glpiupdater so a rollback is still possible.
    return true;
}

/**
 * Banner on the central page when an update is available.
 */
function plugin_glpiupdater_display_central(): void
{
    Updater::displayCentralBanner();
}

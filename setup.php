<?php

/**
 * GLPI Updater plugin
 *
 * Checks GitHub for new GLPI releases and upgrades the GLPI core to the
 * latest version allowed by the configured policy (backup, download,
 * checksum verification, code switch, database migration, rollback).
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpiupdater\Updater;

define('PLUGIN_GLPIUPDATER_VERSION', '1.0.0');
// Minimal GLPI version, inclusive
define('PLUGIN_GLPIUPDATER_MIN_GLPI', '11.0.0');
// Maximum GLPI version, exclusive
define('PLUGIN_GLPIUPDATER_MAX_GLPI', '12.0.99');

function plugin_init_glpiupdater(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['glpiupdater'] = true;

    // Everything in this plugin is reserved to users who can update the GLPI configuration.
    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS['menu_toadd']['glpiupdater']      = ['config' => Updater::class];
        $PLUGIN_HOOKS['config_page']['glpiupdater']     = 'front/updater.php';
        $PLUGIN_HOOKS['display_central']['glpiupdater'] = 'plugin_glpiupdater_display_central';
    }
}

function plugin_version_glpiupdater(): array
{
    return [
        'name'         => 'GLPI Updater',
        'version'      => PLUGIN_GLPIUPDATER_VERSION,
        'author'       => 'GLPI Updater contributors',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/your-org/glpiupdater',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GLPIUPDATER_MIN_GLPI,
                'max' => PLUGIN_GLPIUPDATER_MAX_GLPI,
            ],
            'php'  => [
                'min'  => '8.2',
                'exts' => [
                    'curl' => ['required' => true],
                    'zlib' => ['required' => true],
                ],
            ],
        ],
    ];
}

function plugin_glpiupdater_check_prerequisites(): bool
{
    return true;
}

function plugin_glpiupdater_check_config($verbose = false): bool
{
    return true;
}

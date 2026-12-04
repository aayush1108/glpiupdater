<?php

/**
 * GLPI Updater - administration page.
 *
 * @license GPL-3.0-or-later
 */

use GlpiPlugin\Glpiupdater\Paths;
use GlpiPlugin\Glpiupdater\ReleaseChecker;
use GlpiPlugin\Glpiupdater\Settings;
use GlpiPlugin\Glpiupdater\Updater;
use GlpiPlugin\Glpiupdater\Upgrader;

// GLPI 11+ boots the application itself: inc/includes.php must not be included.
Session::checkRight('config', UPDATE);

// POST requests are CSRF-checked by GLPI before reaching this script.
if (isset($_POST['save_settings'])) {
    try {
        Settings::saveFromForm($_POST);
        ReleaseChecker::refresh();
        Session::addMessageAfterRedirect(__('Settings saved.', 'glpiupdater'), false, INFO);
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['check'])) {
    try {
        $state = ReleaseChecker::refresh();
        Session::addMessageAfterRedirect(htmlescape($state['target'] !== null
            ? sprintf(__('GLPI %s is available.', 'glpiupdater'), $state['target']['version'])
            : __('GLPI is up to date for the configured scope.', 'glpiupdater')), false, INFO);
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['launch'])) {
    $version = (string) ($_POST['version'] ?? '');
    if (empty($_POST['confirm']) || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
        Session::addMessageAfterRedirect(__('Please confirm the upgrade.', 'glpiupdater'), false, ERROR);
        Html::back();
    }
    $status = Paths::readStatus();
    if (in_array($status['state'] ?? '', ['launched', 'running'], true)
        && strtotime((string) ($status['updated_at'] ?? '')) > time() - 3600) {
        Session::addMessageAfterRedirect(__('An upgrade is already in progress.', 'glpiupdater'), false, WARNING);
        Html::back();
    }
    try {
        Upgrader::launchInBackground($version, !empty($_POST['force']));
        Session::addMessageAfterRedirect(
            htmlescape(sprintf(__('Upgrade to GLPI %s started. GLPI will be in maintenance mode for a few minutes.', 'glpiupdater'), $version)),
            false,
            INFO
        );
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::back();
}

Html::header(Updater::getTypeName(), '', 'config', Updater::class);
Updater::showPage();
Html::footer();

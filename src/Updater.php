<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use CommonGLPI;
use CronTask;
use Html;
use Session;
use Throwable;

/**
 * Menu entry, administration page and cron task.
 */
final class Updater extends CommonGLPI
{

    public static function getTypeName($nb = 0)
    {
        return __('GLPI Updater', 'glpiupdater');
    }

    public static function getMenuName()
    {
        return self::getTypeName();
    }

    public static function getIcon()
    {
        return 'ti ti-cloud-download';
    }

    public static function canView(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    // ------------------------------------------------------------------ cron

    public static function cronInfo($name)
    {
        if ($name === 'checkUpdate') {
            return ['description' => __('Check for new GLPI releases (and optionally install bugfix releases)', 'glpiupdater')];
        }
        return [];
    }

    public static function cronCheckUpdate(CronTask $task): int
    {
        try {
            $state = ReleaseChecker::refresh();
        } catch (Throwable $e) {
            $task->log('Release check failed: ' . $e->getMessage());
            return -1;
        }
        $target = $state['target'];
        if ($target === null) {
            $task->log(sprintf('GLPI %s is up to date (latest: %s).', $state['current'], $state['latest']['version']));
            return 1;
        }
        $task->log(sprintf('GLPI %s is available (installed: %s).', $target['version'], $state['current']));

        $kind = ReleaseChecker::upgradeKind($state['current'], $target['version']);
        if (Settings::get('auto_upgrade_patch') === '1' && $kind === Settings::SCOPE_PATCH) {
            $checks = (new Prechecks())->run($target);
            if ($checks->hasFailures() || $checks->hasWarnings()) {
                $task->log('Automatic upgrade skipped: prechecks reported problems, see the GLPI Updater page.');
            } else {
                try {
                    $log = Upgrader::launchInBackground($target['version'], false);
                    $task->log("Automatic upgrade to {$target['version']} started, log: {$log}");
                } catch (Throwable $e) {
                    $task->log('Automatic upgrade could not start: ' . $e->getMessage());
                }
            }
        }
        $task->addVolume(1);
        return 1;
    }

    // ------------------------------------------------------------------ central banner

    public static function displayCentralBanner(): void
    {
        if (!self::canView()) {
            return;
        }
        $target = Settings::get('target_version');
        if ($target === '' || version_compare($target, Paths::currentGlpiVersion(), '<=')) {
            return;
        }
        echo '<div class="alert alert-info d-flex align-items-center m-2">'
            . '<i class="ti ti-cloud-download me-2"></i><div>'
            . htmlescape(sprintf(__('GLPI %s is available.', 'glpiupdater'), $target))
            . ' <a href="' . htmlescape(self::getSearchURL()) . '">' . htmlescape(__('Open GLPI Updater', 'glpiupdater')) . '</a>'
            . '</div></div>';
    }

    // ------------------------------------------------------------------ page

    public static function showPage(): void
    {
        $settings = Settings::all();
        $current  = Paths::currentGlpiVersion();
        $url      = self::getSearchURL();
        $status   = Paths::readStatus();

        $releases = [];
        $target   = null;
        $fetch_error = null;
        try {
            $releases = ReleaseChecker::fetchReleases();
            $target   = ReleaseChecker::pickTarget($releases, $current, $settings['upgrade_scope']);
        } catch (Throwable $e) {
            $fetch_error = $e->getMessage();
        }
        $latest = $releases[0] ?? null;

        echo '<div class="container-fluid"><div class="row g-3">';

        // --- Status
        echo '<div class="col-12 col-xl-6"><div class="card"><div class="card-header"><h3 class="card-title">'
            . htmlescape(__('Version status', 'glpiupdater')) . '</h3></div><div class="card-body">';
        echo '<table class="table table-sm mb-3">';
        self::row(__('Installed version', 'glpiupdater'), GLPI_VERSION);
        self::row(__('Latest GLPI release', 'glpiupdater'), $latest['version'] ?? '-');
        self::row(__('Upgrade scope', 'glpiupdater'), Settings::scopeLabels()[$settings['upgrade_scope']] ?? $settings['upgrade_scope']);
        self::row(__('Target version', 'glpiupdater'), $target['version'] ?? __('Up to date', 'glpiupdater'));
        if ($target !== null) {
            self::row(__('Published', 'glpiupdater'), substr($target['published_at'], 0, 10));
            self::row(__('Checksum', 'glpiupdater'), $target['sha256'] ? 'SHA-256 ' . substr($target['sha256'], 0, 16) . '…' : __('not published', 'glpiupdater'));
        }
        echo '</table>';
        if ($fetch_error !== null) {
            echo '<div class="alert alert-danger">' . htmlescape(__('Unable to read GLPI releases:', 'glpiupdater') . ' ' . $fetch_error) . '</div>';
        }
        echo '<form method="post" action="' . htmlescape($url) . '" class="d-inline me-2">'
            . '<button type="submit" name="check" value="1" class="btn btn-outline-primary btn-sm">'
            . '<i class="ti ti-refresh me-1"></i>' . htmlescape(__('Check now', 'glpiupdater')) . '</button>';
        Html::closeForm();
        if ($target !== null && $target['html_url'] !== '') {
            echo '<a class="btn btn-outline-secondary btn-sm" target="_blank" rel="noopener" href="' . htmlescape($target['html_url']) . '">'
                . '<i class="ti ti-file-text me-1"></i>' . htmlescape(__('Release notes', 'glpiupdater')) . '</a>';
        }
        if ($latest !== null && $target !== null && $latest['version'] !== $target['version']) {
            echo '<p class="text-muted mt-2 mb-0">' . htmlescape(sprintf(
                __('GLPI %s is also available but outside the configured upgrade scope.', 'glpiupdater'),
                $latest['version']
            )) . '</p>';
        }
        echo '</div></div></div>';

        // --- Last upgrade
        echo '<div class="col-12 col-xl-6"><div class="card"><div class="card-header"><h3 class="card-title">'
            . htmlescape(__('Last upgrade', 'glpiupdater')) . '</h3></div><div class="card-body">';
        if ($status === []) {
            echo '<p class="text-muted">' . htmlescape(__('No upgrade has been run with this plugin yet.', 'glpiupdater')) . '</p>';
        } else {
            $badge = match ($status['state'] ?? '') {
                'success'     => 'bg-success',
                'rolled_back' => 'bg-warning',
                'failed'      => 'bg-danger',
                default       => 'bg-info',
            };
            echo '<p><span class="badge ' . $badge . ' text-white me-2">' . htmlescape($status['state'] ?? '?') . '</span>'
                . htmlescape($status['message'] ?? '') . ' <small class="text-muted">(' . htmlescape($status['updated_at'] ?? '') . ')</small></p>';
            if (!empty($status['log']) && is_readable($status['log'])) {
                $lines = array_slice(file($status['log']) ?: [], -40);
                echo '<pre class="bg-dark text-light p-2 small" style="max-height:300px;overflow:auto;white-space:pre-wrap;word-break:break-all">'
                    . htmlescape(implode('', $lines)) . '</pre>';
            }
        }
        echo '</div></div></div>';

        // --- Prechecks & action
        if ($target !== null) {
            $checks = (new Prechecks())->run($target);
            echo '<div class="col-12"><div class="card"><div class="card-header"><h3 class="card-title">'
                . htmlescape(sprintf(__('Upgrade to GLPI %s', 'glpiupdater'), $target['version'])) . '</h3></div><div class="card-body">';
            echo '<table class="table table-sm"><thead><tr><th style="width:110px"></th><th>' . htmlescape(__('Check', 'glpiupdater'))
                . '</th><th>' . htmlescape(__('Result', 'glpiupdater')) . '</th></tr></thead><tbody>';
            foreach ($checks->results() as $r) {
                $cls = match ($r['status']) {
                    Prechecks::OK   => 'bg-success',
                    Prechecks::WARN => 'bg-warning',
                    Prechecks::FAIL => 'bg-danger',
                    default         => 'bg-secondary',
                };
                echo '<tr><td><span class="badge ' . $cls . ' text-white">' . htmlescape($r['status']) . '</span></td><td>'
                    . htmlescape($r['label']) . '</td><td>' . htmlescape($r['message']) . '</td></tr>';
            }
            echo '</tbody></table>';

            $cli = 'cd ' . Paths::glpiRoot() . ' && sudo -u ' . self::ownerName() . ' php bin/console plugins:glpiupdater:upgrade --target=' . $target['version'];
            echo '<p>' . htmlescape(__('Recommended: run the upgrade from a shell, as the owner of the GLPI files:', 'glpiupdater')) . '</p>';
            echo '<pre class="p-2 bg-light border" style="white-space:pre-wrap;word-break:break-all"><code>' . htmlescape($cli) . '</code></pre>';

            if (!$checks->hasFailures()) {
                echo '<form method="post" action="' . htmlescape($url) . '" class="mt-3">';
                echo Html::hidden('version', ['value' => $target['version']]);
                echo '<div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="glpiupdater_confirm" required>'
                    . '<label class="form-check-label" for="glpiupdater_confirm">'
                    . htmlescape(__('I understand that GLPI will be in maintenance mode during the upgrade and that I have read the release notes.', 'glpiupdater'))
                    . '</label></div>';
                if ($checks->hasWarnings()) {
                    echo '<div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="force" value="1" id="glpiupdater_force" required>'
                        . '<label class="form-check-label" for="glpiupdater_force">'
                        . htmlescape(__('Proceed despite the warnings above.', 'glpiupdater')) . '</label></div>';
                }
                echo '<button type="submit" name="launch" value="1" class="btn btn-primary">'
                    . '<i class="ti ti-player-play me-1"></i>' . htmlescape(sprintf(__('Upgrade to %s now (background)', 'glpiupdater'), $target['version']))
                    . '</button>';
                echo '<p class="text-muted small mt-2 mb-0">' . htmlescape(__('The upgrade runs as the web server user in a background process. GLPI becomes unavailable until it finishes; reload this page after a few minutes.', 'glpiupdater')) . '</p>';
                Html::closeForm();
            }
            echo '</div></div></div>';
        }

        // --- Settings
        echo '<div class="col-12 col-xl-6"><div class="card"><div class="card-header"><h3 class="card-title">'
            . htmlescape(__('Settings', 'glpiupdater')) . '</h3></div><div class="card-body">';
        echo '<form method="post" action="' . htmlescape($url) . '">';
        echo '<div class="mb-3"><label class="form-label">' . htmlescape(__('Upgrade scope', 'glpiupdater')) . '</label><select name="upgrade_scope" class="form-select">';
        foreach (Settings::scopeLabels() as $value => $label) {
            echo '<option value="' . htmlescape($value) . '"' . ($settings['upgrade_scope'] === $value ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
        }
        echo '</select></div>';
        self::checkbox('auto_upgrade_patch', __('Automatically install bugfix releases (daily cron task, only when all prechecks pass)', 'glpiupdater'), $settings);
        self::checkbox('backup_database', __('Back up the database before upgrading (required for automatic rollback)', 'glpiupdater'), $settings);
        self::checkbox('require_checksum', __('Refuse archives without a published SHA-256 checksum', 'glpiupdater'), $settings);
        self::checkbox('skip_db_checks', __('Skip database schema integrity checks during migration (not recommended)', 'glpiupdater'), $settings);
        echo '<div class="mb-3"><label class="form-label">' . htmlescape(__('Backups to keep', 'glpiupdater')) . '</label>'
            . '<input type="number" min="1" max="20" name="keep_backups" class="form-control" value="' . htmlescape($settings['keep_backups']) . '"></div>';
        echo '<div class="mb-3"><label class="form-label">' . htmlescape(__('PHP CLI binary (empty = auto-detect)', 'glpiupdater')) . '</label>'
            . '<input type="text" name="php_binary" class="form-control" placeholder="/usr/bin/php8.3" value="' . htmlescape($settings['php_binary']) . '"></div>';
        echo '<div class="mb-3"><label class="form-label">' . htmlescape(__('Releases API URL', 'glpiupdater')) . '</label>'
            . '<input type="url" name="releases_api_url" class="form-control" value="' . htmlescape($settings['releases_api_url']) . '"></div>';
        echo '<button type="submit" name="save_settings" value="1" class="btn btn-primary">' . htmlescape(_x('button', 'Save')) . '</button>';
        Html::closeForm();
        echo '</div></div></div>';

        // --- Backups
        echo '<div class="col-12 col-xl-6"><div class="card"><div class="card-header"><h3 class="card-title">'
            . htmlescape(__('Backups', 'glpiupdater')) . '</h3></div><div class="card-body">';
        $backups = Upgrader::listBackups();
        if ($backups === []) {
            echo '<p class="text-muted">' . htmlescape(__('No backup yet.', 'glpiupdater')) . '</p>';
        } else {
            echo '<table class="table table-sm"><thead><tr><th>ID</th><th>' . htmlescape(__('Upgrade', 'glpiupdater')) . '</th><th>'
                . htmlescape(__('Database dump', 'glpiupdater')) . '</th></tr></thead><tbody>';
            foreach ($backups as $b) {
                echo '<tr><td>' . htmlescape($b['id']) . '</td><td>' . htmlescape($b['from'] . ' → ' . $b['to']) . '</td><td>'
                    . htmlescape(!empty($b['db_dump']) && is_file($b['db_dump']) ? __('yes', 'glpiupdater') : __('no', 'glpiupdater')) . '</td></tr>';
            }
            echo '</tbody></table>';
            echo '<p class="small text-muted">' . htmlescape(__('To roll back (restores code AND database; data entered after the upgrade is lost):', 'glpiupdater')) . '</p>';
            echo '<pre class="p-2 bg-light border small" style="white-space:pre-wrap;word-break:break-all"><code>' . htmlescape('php ' . Paths::backupsDir() . '/<ID>/runner.php rollback ' . Paths::backupsDir() . '/<ID>/manifest.json --yes') . '</code></pre>';
        }
        echo '</div></div></div>';

        echo '</div></div>';
    }

    private static function row(string $label, string $value): void
    {
        echo '<tr><th style="width:40%">' . htmlescape($label) . '</th><td>' . htmlescape($value) . '</td></tr>';
    }

    private static function checkbox(string $name, string $label, array $settings): void
    {
        $id = 'glpiupdater_' . $name;
        echo '<div class="form-check mb-2"><input type="hidden" name="' . htmlescape($name) . '" value="0">'
            . '<input class="form-check-input" type="checkbox" name="' . htmlescape($name) . '" value="1" id="' . $id . '"'
            . ($settings[$name] === '1' ? ' checked' : '') . '><label class="form-check-label" for="' . $id . '">'
            . htmlescape($label) . '</label></div>';
    }

    private static function ownerName(): string
    {
        $uid = @fileowner(Paths::glpiRoot());
        if ($uid !== false && function_exists('posix_getpwuid')) {
            return (posix_getpwuid($uid)['name'] ?? '') ?: 'www-data';
        }
        return 'www-data';
    }
}

<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use Config;
use RuntimeException;
use Throwable;

/**
 * Orchestrates an upgrade.
 *
 * Steps run here (with GLPI booted): release selection, prechecks, download,
 * checksum verification, extraction, maintenance mode, database dump.
 * Then the standalone runner (runner/runner.php) switches the code and runs
 * `bin/console database:update` from the new version, rolling back on failure.
 */
final class Upgrader
{
    /** @var callable(string):void */
    private $out;
    /** @var resource|null */
    private $lock = null;

    public function __construct(callable $out)
    {
        $this->out = $out;
    }

    /**
     * @param array{version?:?string, force?:bool, dry_run?:bool, resume_plugins?:bool} $options
     * @return int exit code (0 success / nothing to do, 1 failure, 2 manual action required)
     */
    public function upgrade(array $options = []): int
    {
        $out = $this->out;
        Paths::ensureDirectories();

        if (!$this->acquireLock()) {
            $out('Another upgrade is already running.');
            return 1;
        }

        $staged = null;
        try {
            // 1. Select the target release
            $current  = Paths::currentGlpiVersion();
            $releases = ReleaseChecker::fetchReleases(false);
            if (!empty($options['version'])) {
                $target = ReleaseChecker::findVersion($releases, $options['version']);
                if ($target === null) {
                    throw new RuntimeException("GLPI {$options['version']} is not a stable release with a downloadable archive.");
                }
                if (version_compare($target['version'], $current, '<=')) {
                    throw new RuntimeException("GLPI {$target['version']} is not newer than the installed {$current}.");
                }
            } else {
                $target = ReleaseChecker::pickTarget($releases, $current, Settings::get('upgrade_scope'));
            }
            if ($target === null) {
                $out("GLPI {$current} is up to date for the configured scope (" . Settings::get('upgrade_scope') . ').');
                if ($releases !== [] && version_compare($releases[0]['version'], $current, '>')) {
                    $out("Newer release outside the scope: {$releases[0]['version']} (use --target or change the scope).");
                }
                return 0;
            }
            $kind = ReleaseChecker::upgradeKind($current, $target['version']);
            $out("Upgrade: GLPI {$current} -> {$target['version']} ({$kind} upgrade)");
            $out("Release notes: {$target['html_url']}");

            // 2. Prechecks
            $checks = (new Prechecks())->run($target);
            foreach ($checks->results() as $r) {
                $out(sprintf('  [%s] %s: %s', strtoupper($r['status']), $r['label'], $r['message']));
            }
            if ($checks->hasFailures()) {
                throw new RuntimeException('Prechecks failed.');
            }
            if ($checks->hasWarnings() && empty($options['force'])) {
                throw new RuntimeException('Prechecks reported warnings. Review them and re-run with --force to proceed.');
            }
            $mode   = (string) $checks->mode();
            $root   = Paths::glpiRoot();
            $php    = (string) Shell::phpBinary();
            $id     = date('Ymd-His');

            // 3. Download, verify, extract
            $archive = Stager::download($target, $out);
            $staged  = $mode === 'swap'
                ? dirname($root) . '/.' . basename($root) . '.glpiupdater-new-' . $id
                : Paths::workDir() . '/staging-' . $id;
            $info = Stager::extract($archive, $staged, $target['version'], $out);

            $cli_php = (string) Shell::phpVersionOf($php);
            if (!Stager::phpSupported($cli_php, $info)) {
                throw new RuntimeException(sprintf(
                    'GLPI %s requires PHP %s to %s; the CLI binary %s is PHP %s.',
                    $target['version'], $info['min_php'], $info['max_php'], $php, $cli_php
                ));
            }
            if (PHP_SAPI !== 'cli' && !Stager::phpSupported(PHP_VERSION, $info)) {
                throw new RuntimeException(sprintf(
                    'GLPI %s requires PHP %s to %s; your web server runs PHP %s. Upgrade PHP first.',
                    $target['version'], $info['min_php'], $info['max_php'], PHP_VERSION
                ));
            }
            $out(sprintf('PHP requirement for %s: %s - %s (CLI: %s)', $target['version'], $info['min_php'], $info['max_php'], $cli_php));
            if (PHP_SAPI === 'cli') {
                $out('Make sure your web server PHP version is in that range too.');
            }

            // 4. Work out which entries are kept from the current installation
            $layout = $this->layout($root, $staged);
            foreach ($layout['dropped'] as $entry) {
                $out("  Not carried over (no longer part of GLPI {$target['version']}): {$entry}");
            }

            $backup_dir = Paths::backupsDir() . '/' . $id;
            $plan = [
                'id'                      => $id,
                'started_at'              => date('Y-m-d H:i:s'),
                'from'                    => $current,
                'to'                      => $target['version'],
                'kind'                    => $kind,
                'mode'                    => $mode,
                'root'                    => $root,
                'config_dir'              => rtrim(GLPI_CONFIG_DIR, '/'),
                'staged_dir'              => $staged,
                'backup_dir'              => $backup_dir,
                'backups_dir'             => Paths::backupsDir(),
                'backup_code_dir'         => $mode === 'swap' ? $root . '.glpiupdater-bak-' . $current . '-' . $id : null,
                'code_archive'            => $mode === 'inplace' ? $backup_dir . '/code-' . $current . '.tar.gz' : null,
                'copy_entries'            => $layout['copy'],
                'move_entries'            => $layout['move'],
                'keep_entries'            => $layout['keep'],
                'archive_exclude'         => $layout['archive_exclude'],
                'php_binary'              => $php,
                'tar_binary'              => Shell::which('tar'),
                'mysql_binary'            => Shell::which('mysql'),
                'db_update_options'       => Settings::get('skip_db_checks') === '1' ? ['--skip-db-checks'] : [],
                'resume_plugins'          => !empty($options['resume_plugins']),
                'maintenance_was_enabled' => !empty(Config::getConfigurationValues('core', ['maintenance_mode'])['maintenance_mode']),
                'keep_backups'            => (int) Settings::get('keep_backups'),
                'db_dump'                 => null,
                'db_dump_format'          => null,
                'status_file'             => Paths::statusFile(),
                'run_log'                 => $backup_dir . '/upgrade.log',
                'final_log'               => Paths::logsDir() . '/upgrade-' . $id . '.log',
            ];

            if (!empty($options['dry_run'])) {
                $out('Dry run: nothing was changed. Plan:');
                $out(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                Stager::removeTree($staged);
                return 0;
            }

            if (!@mkdir($backup_dir, 0700, true) && !is_dir($backup_dir)) {
                throw new RuntimeException("Unable to create {$backup_dir}");
            }

            // 5. Maintenance mode + database dump
            if (!$plan['maintenance_was_enabled']) {
                $out('Enabling maintenance mode...');
                Config::setConfigurationValues('core', ['maintenance_mode' => 1]);
            }
            try {
                if (Settings::get('backup_database') === '1') {
                    $plan['db_dump']        = $backup_dir . '/database-' . $current . '.sql.gz';
                    $plan['db_dump_format'] = DatabaseBackup::dump($plan['db_dump'], $out);
                }
                $manifest = $backup_dir . '/manifest.json';
                file_put_contents($manifest, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                chmod($manifest, 0600);
                if (!copy(__DIR__ . '/../runner/runner.php', $backup_dir . '/runner.php')) {
                    throw new RuntimeException('Unable to copy runner.php to the backup directory.');
                }
            } catch (Throwable $e) {
                if (!$plan['maintenance_was_enabled']) {
                    Config::setConfigurationValues('core', ['maintenance_mode' => 0]);
                }
                throw $e;
            }

            // 6. Hand over to the standalone runner. From here on, this process must not
            //    use GLPI classes anymore: the code tree is being replaced.
            $out('Starting code switch and database migration...');
            $staged = null; // owned by the runner now
            return $this->runRunner($php, $backup_dir . '/runner.php', ['upgrade', $manifest]);
        } catch (Throwable $e) {
            $out('ERROR: ' . $e->getMessage());
            if ($staged !== null) {
                Stager::removeTree($staged);
            }
            @file_put_contents(Paths::statusFile(), json_encode([
                'state'      => 'failed',
                'message'    => 'Upgrade aborted before any change: ' . $e->getMessage(),
                'updated_at' => date('Y-m-d H:i:s'),
            ], JSON_PRETTY_PRINT));
            return 1;
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * Rolls back a previous upgrade with its backup (restores code AND database).
     */
    public function rollback(string $id, bool $confirmed): int
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $id)) {
            ($this->out)('Invalid backup id.');
            return 1;
        }
        $dir = Paths::backupsDir() . '/' . $id;
        if (!is_file($dir . '/manifest.json') || !is_file($dir . '/runner.php')) {
            ($this->out)("Backup {$id} not found.");
            return 1;
        }
        $args = ['rollback', $dir . '/manifest.json'];
        if ($confirmed) {
            $args[] = '--yes';
        }
        return $this->runRunner((string) Shell::phpBinary(), $dir . '/runner.php', $args);
    }

    /**
     * Lists available backups, newest first.
     */
    public static function listBackups(): array
    {
        $list = [];
        foreach (glob(Paths::backupsDir() . '/*/manifest.json') ?: [] as $file) {
            $m = json_decode((string) file_get_contents($file), true);
            if (is_array($m)) {
                $list[] = $m;
            }
        }
        usort($list, static fn ($a, $b) => strcmp($b['id'], $a['id']));
        return $list;
    }

    /**
     * Starts the upgrade in a detached background process (used by the web UI and the cron task).
     */
    public static function launchInBackground(?string $version, bool $force): string
    {
        $php = Shell::phpBinary();
        if ($php === null || !Shell::canExecute()) {
            throw new RuntimeException('Unable to start a background process (no PHP CLI / proc_open disabled).');
        }
        Paths::ensureDirectories();
        $log = Paths::logsDir() . '/launch-' . date('Ymd-His') . '.log';
        $cmd = [$php, Paths::glpiRoot() . '/bin/console', 'plugins:glpiupdater:upgrade', '--yes', '--no-interaction'];
        if ($version !== null) {
            $cmd[] = '--target=' . $version;
        }
        if ($force) {
            $cmd[] = '--force';
        }
        $line = implode(' ', array_map('escapeshellarg', $cmd));
        $setsid = Shell::which('setsid');
        $shell  = ($setsid ? escapeshellarg($setsid) . ' ' : '') . 'nohup ' . $line
            . ' > ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';

        $proc = proc_open(['/bin/sh', '-c', $shell], [], $pipes, Paths::glpiRoot());
        if (!is_resource($proc)) {
            throw new RuntimeException('Unable to start the background process.');
        }
        proc_close($proc);

        file_put_contents(Paths::statusFile(), json_encode([
            'state'      => 'launched',
            'message'    => 'Upgrade started in the background.',
            'log'        => $log,
            'updated_at' => date('Y-m-d H:i:s'),
        ], JSON_PRETTY_PRINT));
        return $log;
    }

    /**
     * Decides what happens to each top-level entry of the current installation.
     */
    private function layout(string $root, string $staged): array
    {
        $old = array_values(array_diff(scandir($root) ?: [], ['.', '..']));
        $new = array_values(array_diff(scandir($staged) ?: [], ['.', '..']));

        $copy = ['config', 'plugins'];
        $move = [];
        $var_entry = Paths::topLevelEntry(GLPI_VAR_DIR, $root);
        if ($var_entry !== null) {
            $move[] = $var_entry;
        }
        $market_entry = Paths::topLevelEntry(GLPI_MARKETPLACE_DIR, $root);
        if ($market_entry !== null && $market_entry !== $var_entry) {
            $copy[] = $market_entry;
        }
        // Hidden files (.htaccess, .user.ini, ...) that GLPI does not ship are kept.
        $dropped = [];
        foreach ($old as $entry) {
            if (in_array($entry, $new, true) || in_array($entry, $copy, true) || in_array($entry, $move, true)) {
                continue;
            }
            if (str_starts_with($entry, '.')) {
                $copy[] = $entry;
            } else {
                $dropped[] = $entry;
            }
        }
        $copy = array_values(array_unique(array_diff($copy, $move)));

        return [
            'copy'            => $copy,
            'move'            => $move,
            'keep'            => array_values(array_unique(array_merge($copy, $move))),
            'archive_exclude' => $move,
            'dropped'         => $dropped,
        ];
    }

    private function runRunner(string $php, string $runner, array $args): int
    {
        $out  = $this->out;
        $proc = proc_open(
            array_merge([$php, $runner], $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            sys_get_temp_dir()
        );
        if (!is_resource($proc)) {
            $out('Unable to start the runner.');
            return 2;
        }
        while (($line = fgets($pipes[1])) !== false) {
            $out(rtrim($line, "\r\n"));
        }
        fclose($pipes[1]);
        return proc_close($proc);
    }

    private function acquireLock(): bool
    {
        $fh = @fopen(Paths::lockFile(), 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $this->lock = $fh;
        return true;
    }

    private function releaseLock(): void
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }
}

<?php

/**
 * GLPI Updater - standalone runner.
 *
 * This script switches the GLPI code base and runs the database migration.
 * It deliberately does NOT boot GLPI and has no dependency: while it runs the
 * GLPI source tree is being replaced, so loading any class from it would mix
 * two versions of the code.
 *
 * Usage:
 *   php runner.php upgrade  <plan.json>
 *   php runner.php rollback <manifest.json> [--yes]
 *
 * Exit codes: 0 = success, 1 = failed and rolled back, 2 = failed, manual action required.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(2);
}

final class GlpiUpdaterRunner
{
    private array $plan;
    private $log = null;
    private array $state = [
        'code_switched'     => false, // swap: new tree renamed into place / inplace: old tree cleared
        'moved_back'        => [],    // swap: entries moved from backup tree into new root
        'migration_started' => false,
    ];

    public function __construct(array $plan)
    {
        $this->plan = $plan;
        if (!empty($plan['run_log'])) {
            $this->log = @fopen($plan['run_log'], 'ab');
        }
    }

    // ------------------------------------------------------------------ upgrade

    public function upgrade(): int
    {
        $p = $this->plan;
        $this->status('running', "Upgrading GLPI {$p['from']} -> {$p['to']} ({$p['mode']} mode)");

        try {
            $this->switchCode();
        } catch (Throwable $e) {
            $this->out('ERROR while switching code: ' . $e->getMessage());
            return $this->rollbackAfterFailure('Code switch failed: ' . $e->getMessage());
        }

        $this->out('Running database migration...');
        $this->state['migration_started'] = true;
        $args = array_merge(['database:update', '--no-interaction'], $p['db_update_options'] ?? []);
        $exit = $this->console($p['root'], $args);
        if ($exit !== 0) {
            return $this->rollbackAfterFailure("database:update exited with code {$exit}");
        }

        // Post-update tasks: failures here are reported but do not trigger a rollback.
        $this->out('Clearing cache...');
        if ($this->console($p['root'], ['cache:clear', '--no-interaction']) !== 0) {
            $this->out('WARNING: cache:clear failed, clear GLPI_CACHE_DIR manually.');
        }
        if (!empty($p['resume_plugins'])) {
            $this->out('Resuming plugins execution...');
            $this->console($p['root'], ['plugin:resume_execution', '--no-interaction']);
        }
        if (empty($p['maintenance_was_enabled'])) {
            $this->out('Disabling maintenance mode...');
            if ($this->console($p['root'], ['maintenance:disable', '--no-interaction']) !== 0) {
                $this->out('WARNING: unable to disable maintenance mode, run: php bin/console maintenance:disable');
            }
        }

        $this->cleanupAfterSuccess();
        $this->status('success', "GLPI upgraded to {$p['to']}.");
        $this->out('');
        $this->out("SUCCESS: GLPI is now {$p['to']}.");
        $this->out('Reload PHP-FPM / your web server so OPcache does not serve the old code.');
        if (($p['kind'] ?? '') !== 'patch' && empty($p['resume_plugins'])) {
            $this->out('Plugins were suspended by GLPI for this upgrade: check their compatibility, then run');
            $this->out('  php bin/console plugin:resume_execution');
        }
        $this->out("Rollback (restores code and database, loses data entered after the upgrade):");
        $this->out('  php ' . $p['backup_dir'] . '/runner.php rollback ' . $p['backup_dir'] . '/manifest.json');
        return 0;
    }

    private function switchCode(): void
    {
        $p    = $this->plan;
        $root = $p['root'];

        if ($p['mode'] === 'swap') {
            $new = $p['staged_dir'];
            foreach ($p['copy_entries'] as $entry) {
                $src = "{$root}/{$entry}";
                $dst = "{$new}/{$entry}";
                if (!file_exists($src) && !is_link($src)) {
                    continue;
                }
                $this->out("Copying {$entry} into the new code tree...");
                $this->remove($dst);
                $this->copy($src, $dst);
            }
            foreach ($p['move_entries'] as $entry) {
                $this->remove("{$new}/{$entry}"); // placeholder shipped in the archive
            }

            $this->out("Switching code: {$root} -> {$p['backup_code_dir']}");
            $this->rename($root, $p['backup_code_dir']);
            $this->state['code_switched'] = true;
            try {
                $this->rename($new, $root);
            } catch (Throwable $e) {
                // Put the old tree back immediately.
                $this->rename($p['backup_code_dir'], $root);
                $this->state['code_switched'] = false;
                throw $e;
            }
            foreach ($p['move_entries'] as $entry) {
                $this->out("Moving {$entry}/ into the new code tree...");
                $this->rename("{$p['backup_code_dir']}/{$entry}", "{$root}/{$entry}");
                $this->state['moved_back'][] = $entry;
            }
            return;
        }

        // In-place mode: archive current code, clear it, copy the new code in.
        $this->out('Archiving current code to ' . $p['code_archive'] . ' ...');
        $this->tarCreate($root, $p['code_archive'], $p['archive_exclude']);

        $this->state['code_switched'] = true;
        $this->out('Removing old code...');
        foreach ($this->listEntries($root) as $entry) {
            if (!in_array($entry, $p['keep_entries'], true)) {
                $this->remove("{$root}/{$entry}");
            }
        }
        $this->out('Copying new code...');
        foreach ($this->listEntries($p['staged_dir']) as $entry) {
            if (!in_array($entry, $p['keep_entries'], true)) {
                $this->copy("{$p['staged_dir']}/{$entry}", "{$root}/{$entry}");
            }
        }
    }

    private function cleanupAfterSuccess(): void
    {
        $p = $this->plan;
        if ($p['mode'] === 'inplace') {
            $this->remove($p['staged_dir']);
        }
        $this->pruneBackups();
    }

    /**
     * Keeps only the N most recent backups (database dump + old code).
     */
    private function pruneBackups(): void
    {
        $p    = $this->plan;
        $keep = max(1, (int) ($p['keep_backups'] ?? 3));
        $dirs = glob(rtrim($p['backups_dir'], '/') . '/*/manifest.json') ?: [];
        rsort($dirs); // ids are timestamps: newest first
        foreach (array_slice($dirs, $keep) as $manifest_file) {
            $manifest = json_decode((string) file_get_contents($manifest_file), true) ?: [];
            if (!empty($manifest['backup_code_dir']) && is_dir($manifest['backup_code_dir'])) {
                $this->remove($manifest['backup_code_dir']);
            }
            $this->remove(dirname($manifest_file));
            $this->out('Pruned old backup ' . basename(dirname($manifest_file)));
        }
    }

    // ------------------------------------------------------------------ rollback

    private function rollbackAfterFailure(string $reason): int
    {
        $this->out('');
        $this->out("FAILED: {$reason}");
        $this->out('Rolling back...');
        try {
            $this->restoreCode();
            if ($this->state['migration_started']) {
                $this->restoreDatabase();
            }
            $this->afterRestore();
        } catch (Throwable $e) {
            $this->out('ROLLBACK FAILED: ' . $e->getMessage());
            $this->out('Manual action required. Backup location: ' . $this->plan['backup_dir']);
            $this->status('failed', "Upgrade failed ({$reason}) and rollback failed: " . $e->getMessage());
            return 2;
        }
        $this->status('rolled_back', "Upgrade failed ({$reason}); GLPI was restored to {$this->plan['from']}.");
        $this->out("Rollback complete: GLPI {$this->plan['from']} restored.");
        return 1;
    }

    /**
     * Rollback requested by an administrator after a completed upgrade.
     */
    public function manualRollback(bool $confirmed): int
    {
        $p = $this->plan;
        $this->out("Rollback of upgrade {$p['id']} ({$p['from']} -> {$p['to']}).");
        $this->out('The database will be restored to its state at ' . $p['started_at'] . '.');
        $this->out('ALL DATA CREATED OR MODIFIED IN GLPI SINCE THEN WILL BE LOST.');
        if (!$confirmed) {
            $this->out('Re-run with --yes to confirm.');
            return 2;
        }
        if ($p['mode'] === 'swap' && !is_dir($p['backup_code_dir'])) {
            $this->out('Old code directory not found: ' . $p['backup_code_dir']);
            return 2;
        }
        if (empty($p['db_dump']) || !is_file($p['db_dump'])) {
            // Old code on a migrated database does not work: refuse instead of half-restoring.
            $this->out('This backup has no database dump: rollback is not possible.');
            return 2;
        }

        // Enable maintenance with the current (new) code before touching anything.
        $this->console($p['root'], ['maintenance:enable', '--no-interaction']);
        $this->state = [
            'code_switched'     => true,
            'moved_back'        => $p['move_entries'],
            'migration_started' => true,
        ];
        $this->plan['maintenance_was_enabled'] = false;
        try {
            // Plugins and config are restored as they were before the upgrade, which
            // matches the database (including plugin tables) restored from the dump.
            $this->restoreCode();
            $this->restoreDatabase();
            $this->afterRestore();
        } catch (Throwable $e) {
            $this->out('ROLLBACK FAILED: ' . $e->getMessage());
            $this->status('failed', 'Manual rollback failed: ' . $e->getMessage());
            return 2;
        }
        $this->status('rolled_back', "GLPI restored to {$p['from']} by manual rollback.");
        $this->out("Rollback complete: GLPI {$p['from']} restored. Reload PHP-FPM / your web server.");
        return 0;
    }

    private function restoreCode(): void
    {
        $p    = $this->plan;
        $root = $p['root'];
        if (!$this->state['code_switched']) {
            $this->out('Code was not modified.');
            return;
        }

        if ($p['mode'] === 'swap') {
            foreach (array_reverse($this->state['moved_back']) as $entry) {
                $this->out("Moving {$entry}/ back to the old code tree...");
                $this->remove("{$p['backup_code_dir']}/{$entry}"); // in case of an empty placeholder
                $this->rename("{$root}/{$entry}", "{$p['backup_code_dir']}/{$entry}");
            }
            $failed = $root . '.glpiupdater-failed-' . $p['id'];
            $this->out("Restoring old code tree (new tree kept in {$failed})...");
            $this->rename($root, $failed);
            $this->rename($p['backup_code_dir'], $root);
        } else {
            $this->out('Restoring old code from archive...');
            foreach ($this->listEntries($root) as $entry) {
                if (!in_array($entry, $p['archive_exclude'], true)) {
                    $this->remove("{$root}/{$entry}");
                }
            }
            $this->tarExtract($p['code_archive'], $root);
        }
        $this->state['code_switched'] = false;
    }

    private function afterRestore(): void
    {
        $root = $this->plan['root'];
        $this->console($root, ['cache:clear', '--no-interaction']);
        if (empty($this->plan['maintenance_was_enabled'])) {
            $this->console($root, ['maintenance:disable', '--no-interaction']);
        }
    }

    // ------------------------------------------------------------------ database

    private function dbCredentials(): array
    {
        $file = rtrim($this->plan['config_dir'], '/') . '/config_db.php';
        $code = @file_get_contents($file);
        if ($code === false) {
            throw new RuntimeException("Unable to read {$file}");
        }
        $get = static function (string $prop) use ($code): ?string {
            if (preg_match('/public\s+\$' . $prop . '\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $code, $m)) {
                return stripcslashes($m[1]);
            }
            if (preg_match('/public\s+\$' . $prop . '\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $code, $m)) {
                return stripcslashes($m[1]);
            }
            return null;
        };
        $host = $get('dbhost');
        if ($host === null && preg_match('/public\s+\$dbhost\s*=\s*\[\s*[\'"]([^\'"]+)[\'"]/', $code, $m)) {
            $host = $m[1]; // replicated setup: use the first host
        }
        $creds = [
            'host'     => $host ?? 'localhost',
            'user'     => (string) $get('dbuser'),
            'password' => rawurldecode((string) $get('dbpassword')),
            'name'     => (string) $get('dbdefault'),
            'port'     => null,
            'socket'   => null,
        ];
        $parts = explode(':', $creds['host'], 2);
        if (count($parts) === 2) {
            $creds['host'] = $parts[0];
            if (ctype_digit($parts[1])) {
                $creds['port'] = (int) $parts[1];
            } else {
                $creds['socket'] = $parts[1];
            }
        }
        if ($creds['name'] === '') {
            throw new RuntimeException("Unable to parse database settings from {$file}");
        }
        return $creds;
    }

    private function connect(array $c): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = mysqli_init();
        $db->real_connect($c['host'], $c['user'], $c['password'], $c['name'], $c['port'] ?? 0, $c['socket']);
        $db->set_charset('utf8mb4');
        return $db;
    }

    private function restoreDatabase(): void
    {
        $dump = $this->plan['db_dump'] ?? '';
        if ($dump === '' || !is_file($dump)) {
            $this->out('WARNING: no database dump available, database NOT restored.');
            if ($this->state['migration_started']) {
                throw new RuntimeException('Database may be partially migrated and no dump is available.');
            }
            return;
        }
        $c  = $this->dbCredentials();
        $db = $this->connect($c);

        $this->out('Dropping GLPI tables before restore...');
        $db->query('SET FOREIGN_KEY_CHECKS=0');
        $result = $db->query("SHOW FULL TABLES WHERE `Tables_in_" . $db->real_escape_string($c['name']) . "` LIKE 'glpi\\_%'");
        foreach ($result->fetch_all() as $row) {
            $kind = strtoupper($row[1]) === 'VIEW' ? 'VIEW' : 'TABLE';
            $db->query("DROP {$kind} IF EXISTS `" . str_replace('`', '``', $row[0]) . '`');
        }

        $this->out("Restoring database from {$dump} ...");
        if (($this->plan['db_dump_format'] ?? 'php') === 'mysqldump') {
            $db->close();
            $this->restoreWithMysqlClient($c, $dump);
            return;
        }

        // Dump produced by the plugin: one SQL statement per line.
        $gz = gzopen($dump, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Unable to open {$dump}");
        }
        $count = 0;
        while (!gzeof($gz)) {
            $line = gzgets($gz);
            if ($line === false) {
                break;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }
            $db->query($line);
            $count++;
        }
        gzclose($gz);
        $db->query('SET FOREIGN_KEY_CHECKS=1');
        $db->close();
        $this->out("Database restored ({$count} statements).");
    }

    private function restoreWithMysqlClient(array $c, string $dump): void
    {
        $mysql = $this->plan['mysql_binary'] ?? 'mysql';
        $cnf   = tempnam(sys_get_temp_dir(), 'glpiupd');
        chmod($cnf, 0600);
        $lines = ['[client]', 'user=' . $this->cnfValue($c['user']), 'password=' . $this->cnfValue($c['password'])];
        if ($c['socket']) {
            $lines[] = 'socket=' . $this->cnfValue($c['socket']);
        } else {
            $lines[] = 'host=' . $this->cnfValue($c['host']);
            if ($c['port']) {
                $lines[] = 'port=' . $c['port'];
            }
        }
        file_put_contents($cnf, implode("\n", $lines) . "\n");

        try {
            $proc = proc_open(
                [$mysql, '--defaults-extra-file=' . $cnf, '--default-character-set=utf8mb4', $c['name']],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (!is_resource($proc)) {
                throw new RuntimeException('Unable to start mysql client');
            }
            $gz = gzopen($dump, 'rb');
            while (!gzeof($gz)) {
                $chunk = gzread($gz, 1 << 20);
                if ($chunk === false) {
                    break;
                }
                fwrite($pipes[0], $chunk);
            }
            gzclose($gz);
            fclose($pipes[0]);
            $stderr = stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            if ($exit !== 0) {
                throw new RuntimeException("mysql client failed ({$exit}): " . trim((string) $stderr));
            }
            $this->out('Database restored.');
        } finally {
            @unlink($cnf);
        }
    }

    private function cnfValue(string $value): string
    {
        return '"' . addcslashes($value, "\"\\") . '"';
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Runs a GLPI console command with the given code tree, streaming its output.
     */
    private function console(string $root, array $args): int
    {
        $cmd = array_merge([$this->plan['php_binary'], $root . '/bin/console'], $args);
        $this->out('$ ' . implode(' ', array_map('escapeshellarg', $cmd)));
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root);
        if (!is_resource($proc)) {
            $this->out('Unable to start process.');
            return 127;
        }
        while (($line = fgets($pipes[1])) !== false) {
            $this->out('  ' . rtrim($line, "\r\n"));
        }
        fclose($pipes[1]);
        return proc_close($proc);
    }

    private function listEntries(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    private function rename(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            $err = error_get_last()['message'] ?? 'unknown error';
            throw new RuntimeException("Unable to rename {$from} to {$to}: {$err}");
        }
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException("Unable to delete {$path}");
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            /** @var SplFileInfo $file */
            $ok = ($file->isDir() && !$file->isLink()) ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            if (!$ok) {
                throw new RuntimeException('Unable to delete ' . $file->getPathname());
            }
        }
        if (!@rmdir($path)) {
            throw new RuntimeException("Unable to delete {$path}");
        }
    }

    /**
     * Recursive copy preserving symlinks and permissions.
     */
    private function copy(string $src, string $dst): void
    {
        if (is_link($src)) {
            if (!@symlink((string) readlink($src), $dst)) {
                throw new RuntimeException("Unable to create symlink {$dst}");
            }
            return;
        }
        if (is_file($src)) {
            if (!@copy($src, $dst)) {
                throw new RuntimeException("Unable to copy {$src} to {$dst}");
            }
            @chmod($dst, fileperms($src) & 0777);
            return;
        }
        if (!is_dir($dst) && !@mkdir($dst, fileperms($src) & 0777, true)) {
            throw new RuntimeException("Unable to create {$dst}");
        }
        foreach ($this->listEntries($src) as $entry) {
            $this->copy("{$src}/{$entry}", "{$dst}/{$entry}");
        }
    }

    private function tarCreate(string $root, string $archive, array $exclude): void
    {
        $includes = array_values(array_diff($this->listEntries($root), $exclude));
        $tar = $this->plan['tar_binary'] ?? null;
        if ($tar) {
            $cmd  = array_merge([$tar, '-czf', $archive, '-C', $root, '--'], $includes);
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $err  = stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('tar failed: ' . trim((string) $err));
            }
            return;
        }
        $tarfile = preg_replace('/\.gz$/', '', $archive);
        $phar    = new PharData($tarfile);
        foreach ($includes as $entry) {
            $path = "{$root}/{$entry}";
            if (is_dir($path)) {
                $phar->buildFromDirectory($root, '#^' . preg_quote($path, '#') . '(/|$)#');
            } else {
                $phar->addFile($path, $entry);
            }
        }
        $phar->compress(Phar::GZ);
        unset($phar);
        @unlink($tarfile);
    }

    private function tarExtract(string $archive, string $dest): void
    {
        $tar = $this->plan['tar_binary'] ?? null;
        if ($tar) {
            $proc = proc_open([$tar, '-xzf', $archive, '-C', $dest], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $err  = stream_get_contents($pipes[2]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException('tar extraction failed: ' . trim((string) $err));
            }
            return;
        }
        (new PharData($archive))->extractTo($dest, null, true);
    }

    private function out(string $message): void
    {
        $line = '[' . date('H:i:s') . '] ' . $message;
        fwrite(STDOUT, $line . PHP_EOL);
        if ($this->log) {
            fwrite($this->log, $line . PHP_EOL);
        }
    }

    private function status(string $state, string $message): void
    {
        $file = $this->plan['status_file'] ?? null;
        if (!$file) {
            return;
        }
        $data = [
            'id'         => $this->plan['id'],
            'state'      => $state,
            'from'       => $this->plan['from'],
            'to'         => $this->plan['to'],
            'message'    => $message,
            'log'        => $this->plan['final_log'] ?? null,
            'backup_dir' => $this->plan['backup_dir'] ?? null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        // The status file lives in GLPI_VAR_DIR which can be briefly unavailable in swap mode.
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function finish(): void
    {
        if ($this->log) {
            fclose($this->log);
            $this->log = null;
        }
        $src = $this->plan['run_log'] ?? null;
        $dst = $this->plan['final_log'] ?? null;
        if ($src && $dst && $src !== $dst && is_file($src)) {
            @copy($src, $dst);
        }
    }
}

// ---------------------------------------------------------------------- main

$action = $argv[1] ?? '';
$file   = $argv[2] ?? '';
if (!in_array($action, ['upgrade', 'rollback'], true) || !is_file($file)) {
    fwrite(STDERR, "Usage: php runner.php upgrade <plan.json> | rollback <manifest.json> [--yes]\n");
    exit(2);
}
$plan = json_decode((string) file_get_contents($file), true);
if (!is_array($plan) || empty($plan['root']) || empty($plan['mode'])) {
    fwrite(STDERR, "Invalid plan file {$file}\n");
    exit(2);
}

if ($action === 'rollback') {
    // Write logs next to the manifest, never into the tree being replaced.
    $plan['run_log']   = dirname($file) . '/rollback-' . date('Ymd-His') . '.log';
    $plan['final_log'] = $plan['run_log'];
}

$runner = new GlpiUpdaterRunner($plan);
$exit   = $action === 'upgrade'
    ? $runner->upgrade()
    : $runner->manualRollback(in_array('--yes', $argv, true));
$runner->finish();
exit($exit);

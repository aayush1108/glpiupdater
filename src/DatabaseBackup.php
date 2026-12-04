<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use mysqli;
use RuntimeException;

/**
 * Dumps the GLPI database to a gzip file.
 *
 * Uses mysqldump when both mysqldump and mysql clients are available, otherwise a
 * built-in dumper that writes one SQL statement per line (restorable by runner.php
 * or by any MySQL client).
 */
final class DatabaseBackup
{
    /**
     * @return string format: "mysqldump" or "php"
     */
    public static function dump(string $destination, callable $out): string
    {
        $creds = self::credentials();
        $mysqldump = Shell::which('mysqldump');
        if ($mysqldump !== null && Shell::which('mysql') !== null && Shell::canExecute()) {
            $out('Dumping database with mysqldump...');
            self::dumpWithMysqldump($mysqldump, $creds, $destination);
            $format = 'mysqldump';
        } else {
            $out('Dumping database with the built-in PHP dumper...');
            self::dumpWithPhp($creds, $destination, $out);
            $format = 'php';
        }
        @chmod($destination, 0600);
        $out(sprintf('Database dump written: %s (%s)', $destination, \Toolbox::getSize((int) filesize($destination))));
        return $format;
    }

    public static function credentials(): array
    {
        global $DB;

        $host = is_array($DB->dbhost) ? reset($DB->dbhost) : (string) $DB->dbhost;
        $c = [
            'host'     => $host,
            'user'     => (string) $DB->dbuser,
            'password' => rawurldecode((string) $DB->dbpassword),
            'name'     => (string) $DB->dbdefault,
            'port'     => null,
            'socket'   => null,
        ];
        $parts = explode(':', $host, 2);
        if (count($parts) === 2) {
            $c['host'] = $parts[0];
            if (ctype_digit($parts[1])) {
                $c['port'] = (int) $parts[1];
            } else {
                $c['socket'] = $parts[1];
            }
        }
        return $c;
    }

    private static function dumpWithMysqldump(string $bin, array $c, string $destination): void
    {
        $cnf = tempnam(sys_get_temp_dir(), 'glpiupd');
        chmod($cnf, 0600);
        $q = static fn (string $v) => '"' . addcslashes($v, "\"\\") . '"';
        $lines = ['[client]', 'user=' . $q($c['user']), 'password=' . $q($c['password'])];
        if ($c['socket']) {
            $lines[] = 'socket=' . $q($c['socket']);
        } else {
            $lines[] = 'host=' . $q($c['host']);
            if ($c['port']) {
                $lines[] = 'port=' . $c['port'];
            }
        }
        file_put_contents($cnf, implode("\n", $lines) . "\n");
        $errfile = tempnam(sys_get_temp_dir(), 'glpiupd');

        try {
            $proc = proc_open(
                [$bin, '--defaults-extra-file=' . $cnf, '--single-transaction', '--quick', '--triggers',
                    '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', $c['name']],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errfile, 'w']],
                $pipes
            );
            if (!is_resource($proc)) {
                throw new RuntimeException('Unable to start mysqldump');
            }
            $gz = gzopen($destination, 'wb6');
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 1 << 20);
                if ($chunk === false) {
                    break;
                }
                gzwrite($gz, $chunk);
            }
            gzclose($gz);
            fclose($pipes[1]);
            $exit = proc_close($proc);
            if ($exit !== 0) {
                @unlink($destination);
                throw new RuntimeException("mysqldump failed ({$exit}): " . trim((string) file_get_contents($errfile)));
            }
        } finally {
            @unlink($cnf);
            @unlink($errfile);
        }
    }

    private static function dumpWithPhp(array $c, string $destination, callable $out): void
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = mysqli_init();
        $db->real_connect($c['host'], $c['user'], $c['password'], $c['name'], $c['port'] ?? 0, $c['socket']);
        $db->set_charset('utf8mb4');
        $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $gz = gzopen($destination, 'wb6');
        $w  = static fn (string $line) => gzwrite($gz, $line . "\n");
        $w('-- GLPI database dump by glpiupdater, ' . date('c'));
        $w('-- One statement per line.');
        $w('SET NAMES utf8mb4;');
        $w('SET FOREIGN_KEY_CHECKS=0;');
        $w("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';");

        $tables = [];
        $views  = [];
        foreach ($db->query('SHOW FULL TABLES')->fetch_all() as $row) {
            if (strtoupper($row[1]) === 'VIEW') {
                $views[] = $row[0];
            } else {
                $tables[] = $row[0];
            }
        }

        foreach ($tables as $table) {
            $qt     = '`' . str_replace('`', '``', $table) . '`';
            $create = $db->query("SHOW CREATE TABLE {$qt}")->fetch_row()[1];
            $w("DROP TABLE IF EXISTS {$qt};");
            $w(self::oneLine($create) . ';');

            $result = $db->query("SELECT * FROM {$qt}", MYSQLI_USE_RESULT);
            $batch  = [];
            $size   = 0;
            while ($row = $result->fetch_row()) {
                $values = [];
                foreach ($row as $value) {
                    $values[] = $value === null ? 'NULL' : "'" . $db->real_escape_string((string) $value) . "'";
                }
                $tuple   = '(' . implode(',', $values) . ')';
                $batch[] = $tuple;
                $size   += strlen($tuple);
                if (count($batch) >= 500 || $size > 512 * 1024) {
                    $w("INSERT INTO {$qt} VALUES " . implode(',', $batch) . ';');
                    $batch = [];
                    $size  = 0;
                }
            }
            if ($batch !== []) {
                $w("INSERT INTO {$qt} VALUES " . implode(',', $batch) . ';');
            }
            $result->free();
        }

        foreach ($views as $view) {
            $qv     = '`' . str_replace('`', '``', $view) . '`';
            $create = $db->query("SHOW CREATE VIEW {$qv}")->fetch_row()[1];
            $w("DROP VIEW IF EXISTS {$qv};");
            $w(self::oneLine($create) . ';');
        }

        $w('SET FOREIGN_KEY_CHECKS=1;');
        gzclose($gz);
        $db->query('COMMIT');
        $db->close();
        $out(sprintf('%d tables and %d views dumped.', count($tables), count($views)));
    }

    private static function oneLine(string $sql): string
    {
        return trim(preg_replace('/\s*\R\s*/', ' ', $sql));
    }
}

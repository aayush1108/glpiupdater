<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

/**
 * Filesystem locations used by the plugin.
 */
final class Paths
{
    public static function glpiRoot(): string
    {
        return rtrim((string) realpath(GLPI_ROOT), '/');
    }

    public static function workDir(): string
    {
        return rtrim(GLPI_PLUGIN_DOC_DIR, '/') . '/glpiupdater';
    }

    public static function downloadsDir(): string
    {
        return self::workDir() . '/downloads';
    }

    public static function backupsDir(): string
    {
        return self::workDir() . '/backups';
    }

    public static function logsDir(): string
    {
        return self::workDir() . '/logs';
    }

    public static function lockFile(): string
    {
        return self::workDir() . '/upgrade.lock';
    }

    public static function statusFile(): string
    {
        return self::workDir() . '/status.json';
    }

    public static function ensureDirectories(): void
    {
        foreach ([self::workDir(), self::downloadsDir(), self::backupsDir(), self::logsDir()] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
        }
        // Backups contain a full database dump: never let them be world readable.
        @chmod(self::backupsDir(), 0700);
        $htaccess = self::workDir() . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n");
        }
    }

    /**
     * Returns true when $path is located inside $root (both resolved).
     */
    public static function isInside(string $path, string $root): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        $root = rtrim($root, '/') . '/';
        return str_starts_with(rtrim($real, '/') . '/', $root);
    }

    /**
     * Returns the top-level entry of $root that contains $path (e.g. "files"),
     * or null when $path is outside $root.
     */
    public static function topLevelEntry(string $path, string $root): ?string
    {
        if (!self::isInside($path, $root)) {
            return null;
        }
        $relative = ltrim(substr((string) realpath($path), strlen(rtrim($root, '/'))), '/');
        if ($relative === '') {
            return null;
        }
        return explode('/', $relative)[0];
    }

    /**
     * Normalized current GLPI version (drops "-dev", "-rc1", ...).
     */
    public static function currentGlpiVersion(): string
    {
        return (string) preg_replace('/^((\d+\.?)+).*$/', '$1', GLPI_VERSION);
    }

    /**
     * Status of the last/ongoing upgrade, written by the runner.
     */
    public static function readStatus(): array
    {
        $file = self::statusFile();
        if (!is_readable($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }
}

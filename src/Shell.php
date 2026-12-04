<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

/**
 * Process helpers (argument arrays only, never a shell string).
 */
final class Shell
{
    public static function canExecute(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return function_exists('proc_open') && !in_array('proc_open', $disabled, true);
    }

    /**
     * Finds an executable in PATH (or common sbin locations).
     */
    public static function which(string $name): ?string
    {
        $dirs = array_merge(
            explode(PATH_SEPARATOR, (string) getenv('PATH')),
            ['/usr/local/bin', '/usr/bin', '/bin', '/usr/local/sbin', '/usr/sbin']
        );
        foreach (array_unique(array_filter($dirs)) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $name;
            if (@is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * @return array{0:int, 1:string, 2:string} exit code, stdout, stderr
     */
    public static function run(array $cmd, ?string $cwd = null): array
    {
        $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        if (!is_resource($proc)) {
            return [127, '', 'Unable to start ' . $cmd[0]];
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }

    /**
     * PHP CLI binary used to run GLPI console commands.
     */
    public static function phpBinary(): ?string
    {
        $configured = Settings::get('php_binary');
        if ($configured !== '') {
            return $configured;
        }
        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            return PHP_BINARY;
        }
        // Web context: PHP_BINARY is php-fpm. Look for a matching CLI binary.
        $short = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        foreach (["php{$short}", "php{$short}-cli", 'php'] as $name) {
            if (($bin = self::which($name)) !== null) {
                return $bin;
            }
        }
        return null;
    }

    public static function phpVersionOf(string $binary): ?string
    {
        if (!self::canExecute()) {
            return null;
        }
        [$code, $out] = self::run([$binary, '-r', 'echo PHP_VERSION;']);
        $out = trim($out);
        return $code === 0 && preg_match('/^\d+\.\d+\.\d+/', $out) ? $out : null;
    }
}

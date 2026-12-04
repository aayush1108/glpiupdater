<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use PharData;
use RuntimeException;

/**
 * Downloads, verifies and extracts a GLPI release archive.
 */
final class Stager
{
    /**
     * Downloads the archive (reusing a verified copy) and returns its path.
     */
    public static function download(array $release, callable $out): string
    {
        Paths::ensureDirectories();
        $file = Paths::downloadsDir() . '/' . basename($release['asset_name']);

        if (is_file($file) && self::checksumMatches($file, $release)) {
            $out("Using already downloaded {$file}");
            return $file;
        }

        $out("Downloading {$release['asset_url']} ...");
        Http::download($release['asset_url'], $file);

        if ($release['size'] > 0 && filesize($file) !== $release['size']) {
            @unlink($file);
            throw new RuntimeException(sprintf('Size mismatch for %s (expected %d bytes).', $file, $release['size']));
        }
        if (!self::checksumMatches($file, $release)) {
            @unlink($file);
            throw new RuntimeException('SHA-256 checksum mismatch: the downloaded archive was rejected.');
        }
        $out(!empty($release['sha256'])
            ? 'Checksum verified (SHA-256 ' . $release['sha256'] . ').'
            : 'WARNING: no checksum published for this archive, it was not verified.');
        return $file;
    }

    private static function checksumMatches(string $file, array $release): bool
    {
        if (empty($release['sha256'])) {
            if (Settings::get('require_checksum') === '1') {
                throw new RuntimeException('No SHA-256 digest is published for this archive and checksums are required (see settings).');
            }
            return true;
        }
        return hash_equals($release['sha256'], hash_file('sha256', $file));
    }

    /**
     * Extracts $archive into $destination (which must not exist) and validates its content.
     *
     * @return array{version:string, min_php:?string, max_php:?string}
     */
    public static function extract(string $archive, string $destination, string $expected_version, callable $out): array
    {
        if (file_exists($destination)) {
            throw new RuntimeException("{$destination} already exists, remove it first.");
        }
        $tmp = $destination . '.extract';
        if (!@mkdir($tmp, 0755) && !is_dir($tmp)) {
            throw new RuntimeException("Unable to create {$tmp}");
        }

        $out("Extracting to {$destination} ...");
        try {
            $tar = Shell::which('tar');
            if ($tar !== null && Shell::canExecute()) {
                [$code, , $err] = Shell::run([$tar, '-xzf', $archive, '-C', $tmp, '--no-same-owner']);
                if ($code !== 0) {
                    throw new RuntimeException('tar failed: ' . trim($err));
                }
            } else {
                (new PharData($archive))->extractTo($tmp, null, true);
            }

            if (!is_dir($tmp . '/glpi')) {
                throw new RuntimeException('Unexpected archive layout (no top-level "glpi" directory).');
            }
            if (!rename($tmp . '/glpi', $destination)) {
                throw new RuntimeException("Unable to move extracted files to {$destination}");
            }
        } finally {
            self::removeTree($tmp);
        }

        $constants = @file_get_contents($destination . '/src/autoload/constants.php');
        if ($constants === false) {
            self::removeTree($destination);
            throw new RuntimeException('Invalid archive: src/autoload/constants.php is missing.');
        }
        $read = static fn (string $name) => preg_match("/define\('{$name}',\s*'([^']+)'\)/", $constants, $m) ? $m[1] : null;
        $info = [
            'version' => (string) $read('GLPI_VERSION'),
            'min_php' => $read('GLPI_MIN_PHP'),
            'max_php' => $read('GLPI_MAX_PHP'),
        ];
        if ($info['version'] !== $expected_version) {
            self::removeTree($destination);
            throw new RuntimeException(sprintf('Archive contains GLPI %s, expected %s.', $info['version'], $expected_version));
        }
        return $info;
    }

    /**
     * Checks a PHP version against the [min, max] range of the staged GLPI.
     */
    public static function phpSupported(string $php_version, array $info): bool
    {
        $short = implode('.', array_slice(explode('.', $php_version), 0, 2));
        if ($info['min_php'] !== null && version_compare($short, $info['min_php'], '<')) {
            return false;
        }
        if ($info['max_php'] !== null && version_compare($short, $info['max_php'], '>')) {
            return false;
        }
        return true;
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            ($file->isDir() && !$file->isLink()) ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($path);
    }
}

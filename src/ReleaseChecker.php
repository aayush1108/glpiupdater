<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use RuntimeException;
use Throwable;

/**
 * Reads GLPI releases from the GitHub API and selects the upgrade target.
 */
final class ReleaseChecker
{
    /**
     * Returns stable releases (newest first) that ship an installable archive.
     *
     * @return array<int, array{version:string, published_at:string, html_url:string,
     *                          asset_name:string, asset_url:string, size:int, sha256:?string}>
     */
    public static function fetchReleases(bool $use_cache = true): array
    {
        $api_url = Settings::get('releases_api_url');
        $cache   = Paths::workDir() . '/releases-cache.json';

        // The unauthenticated GitHub API allows 60 requests/hour: cache for one hour.
        if ($use_cache && is_readable($cache) && filemtime($cache) > time() - 3600) {
            $cached = json_decode((string) file_get_contents($cache), true);
            if (is_array($cached) && ($cached['url'] ?? null) === $api_url && is_array($cached['releases'] ?? null)) {
                return $cached['releases'];
            }
        }

        $releases = [];
        foreach (Http::getJson($api_url) as $release) {
            if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
                continue;
            }
            $version = (string) ($release['tag_name'] ?? '');
            if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
                continue; // skip RC/beta tags not flagged as prerelease
            }
            $asset = null;
            foreach ($release['assets'] ?? [] as $candidate) {
                if (($candidate['name'] ?? '') === "glpi-{$version}.tgz") {
                    $asset = $candidate;
                    break;
                }
            }
            if ($asset === null) {
                continue;
            }
            $sha256 = null;
            if (preg_match('/^sha256:([a-f0-9]{64})$/i', (string) ($asset['digest'] ?? ''), $m)) {
                $sha256 = strtolower($m[1]);
            }
            $releases[] = [
                'version'      => $version,
                'published_at' => (string) ($release['published_at'] ?? ''),
                'html_url'     => (string) ($release['html_url'] ?? ''),
                'asset_name'   => (string) $asset['name'],
                'asset_url'    => (string) $asset['browser_download_url'],
                'size'         => (int) ($asset['size'] ?? 0),
                'sha256'       => $sha256,
            ];
        }

        usort($releases, static fn ($a, $b) => version_compare($b['version'], $a['version']));

        Paths::ensureDirectories();
        @file_put_contents($cache, json_encode(['url' => $api_url, 'releases' => $releases]));
        return $releases;
    }

    /**
     * Picks the newest release allowed by $scope that is newer than $current.
     */
    public static function pickTarget(array $releases, string $current, string $scope): ?array
    {
        [$cur_major, $cur_minor] = array_map('intval', explode('.', $current . '.0.0'));

        foreach ($releases as $release) { // newest first
            if (version_compare($release['version'], $current, '<=')) {
                continue;
            }
            [$major, $minor] = array_map('intval', explode('.', $release['version']));
            $allowed = match ($scope) {
                Settings::SCOPE_PATCH => $major === $cur_major && $minor === $cur_minor,
                Settings::SCOPE_MINOR => $major === $cur_major,
                default               => true,
            };
            if ($allowed) {
                return $release;
            }
        }
        return null;
    }

    public static function findVersion(array $releases, string $version): ?array
    {
        foreach ($releases as $release) {
            if ($release['version'] === $version) {
                return $release;
            }
        }
        return null;
    }

    /**
     * Classifies an upgrade: "patch", "minor" or "major".
     */
    public static function upgradeKind(string $from, string $to): string
    {
        [$fa, $fb] = array_map('intval', explode('.', $from . '.0.0'));
        [$ta, $tb] = array_map('intval', explode('.', $to . '.0.0'));
        if ($fa !== $ta) {
            return Settings::SCOPE_MAJOR;
        }
        return $fb !== $tb ? Settings::SCOPE_MINOR : Settings::SCOPE_PATCH;
    }

    /**
     * Refreshes the stored "latest" / "target" versions. Returns the stored state.
     */
    public static function refresh(): array
    {
        $current = Paths::currentGlpiVersion();
        try {
            $releases = self::fetchReleases(false);
            if ($releases === []) {
                throw new RuntimeException('No stable GLPI release found.');
            }
            $target = self::pickTarget($releases, $current, Settings::get('upgrade_scope'));
            Settings::set([
                'last_check'       => date('Y-m-d H:i:s'),
                'last_check_error' => '',
                'latest_version'   => $releases[0]['version'],
                'target_version'   => $target['version'] ?? '',
            ]);
            return ['current' => $current, 'latest' => $releases[0], 'target' => $target, 'releases' => $releases];
        } catch (Throwable $e) {
            Settings::set([
                'last_check'       => date('Y-m-d H:i:s'),
                'last_check_error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}

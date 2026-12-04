<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use Config;

/**
 * Plugin settings stored in glpi_configs (context "plugin:glpiupdater").
 */
final class Settings
{
    public const CONTEXT = 'plugin:glpiupdater';

    /** Upgrade scope: only X.Y.z bugfix releases of the current X.Y branch. */
    public const SCOPE_PATCH = 'patch';
    /** Upgrade scope: any release of the current major X (e.g. 11.0 -> 11.1). */
    public const SCOPE_MINOR = 'minor';
    /** Upgrade scope: any release, including new major versions (e.g. 11 -> 12). */
    public const SCOPE_MAJOR = 'major';

    public const DEFAULTS = [
        'upgrade_scope'       => self::SCOPE_MINOR,
        'auto_upgrade_patch'  => '0',
        'php_binary'          => '',
        'backup_database'     => '1',
        'keep_backups'        => '3',
        'require_checksum'    => '1',
        'skip_db_checks'      => '0',
        'releases_api_url'    => 'https://api.github.com/repos/glpi-project/glpi/releases?per_page=50',
        // State (written by the release checker)
        'last_check'          => '',
        'last_check_error'    => '',
        'latest_version'      => '',
        'target_version'      => '',
    ];

    public static function installDefaults(): void
    {
        $current = Config::getConfigurationValues(self::CONTEXT);
        $missing = array_diff_key(self::DEFAULTS, $current);
        if ($missing !== []) {
            Config::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    public static function removeAll(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, array_keys(self::DEFAULTS));
    }

    public static function all(): array
    {
        return array_merge(self::DEFAULTS, Config::getConfigurationValues(self::CONTEXT));
    }

    public static function get(string $key): string
    {
        return (string) (self::all()[$key] ?? '');
    }

    public static function set(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, array_intersect_key($values, self::DEFAULTS));
    }

    /**
     * Validates and saves values posted by the settings form.
     */
    public static function saveFromForm(array $input): void
    {
        $scope = $input['upgrade_scope'] ?? self::SCOPE_MINOR;
        if (!in_array($scope, [self::SCOPE_PATCH, self::SCOPE_MINOR, self::SCOPE_MAJOR], true)) {
            $scope = self::SCOPE_MINOR;
        }

        $php_binary = trim((string) ($input['php_binary'] ?? ''));
        if ($php_binary !== '' && (!is_file($php_binary) || !is_executable($php_binary))) {
            throw new \InvalidArgumentException(sprintf(
                __('PHP binary "%s" does not exist or is not executable.', 'glpiupdater'),
                $php_binary
            ));
        }

        $api = trim((string) ($input['releases_api_url'] ?? self::DEFAULTS['releases_api_url']));
        if (!preg_match('#^https://#', $api)) {
            throw new \InvalidArgumentException(__('The releases API URL must use HTTPS.', 'glpiupdater'));
        }

        self::set([
            'upgrade_scope'      => $scope,
            'auto_upgrade_patch' => !empty($input['auto_upgrade_patch']) ? '1' : '0',
            'php_binary'         => $php_binary,
            'backup_database'    => !empty($input['backup_database']) ? '1' : '0',
            'keep_backups'       => (string) max(1, min(20, (int) ($input['keep_backups'] ?? 3))),
            'require_checksum'   => !empty($input['require_checksum']) ? '1' : '0',
            'skip_db_checks'     => !empty($input['skip_db_checks']) ? '1' : '0',
            'releases_api_url'   => $api,
        ]);
    }

    public static function scopeLabels(): array
    {
        return [
            self::SCOPE_PATCH => __('Bugfix releases only (e.g. 11.0.x → 11.0.y)', 'glpiupdater'),
            self::SCOPE_MINOR => __('Same major version (e.g. 11.0 → 11.1)', 'glpiupdater'),
            self::SCOPE_MAJOR => __('Latest release, including major upgrades (e.g. 11 → 12)', 'glpiupdater'),
        ];
    }
}

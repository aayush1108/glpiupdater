<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use Plugin;

/**
 * Environment checks run before an upgrade.
 */
final class Prechecks
{
    public const OK   = 'ok';
    public const INFO = 'info';
    public const WARN = 'warning';
    public const FAIL = 'error';

    /** @var array<int, array{status:string, label:string, message:string}> */
    private array $results = [];
    private ?string $mode = null;

    /**
     * @param array|null $target release selected by ReleaseChecker
     */
    public function run(?array $target): self
    {
        $this->results = [];
        $root   = Paths::glpiRoot();
        $parent = dirname($root);

        // Distribution packages (Debian, RPM, ...) must be updated with the package manager.
        if (file_exists($root . '/inc/downstream.php')) {
            $this->add(self::FAIL, __('Installation type', 'glpiupdater'), __('GLPI was installed from a distribution package (inc/downstream.php exists). Update it with your package manager.', 'glpiupdater'));
        }

        if (!Shell::canExecute()) {
            $this->add(self::FAIL, __('Process execution', 'glpiupdater'), __('proc_open() is disabled; it is required to run the GLPI console.', 'glpiupdater'));
        } else {
            $php = Shell::phpBinary();
            $ver = $php ? Shell::phpVersionOf($php) : null;
            if ($ver === null) {
                $this->add(self::FAIL, __('PHP CLI', 'glpiupdater'), __('No usable PHP CLI binary found. Set it in the plugin settings.', 'glpiupdater'));
            } else {
                $this->add(self::OK, __('PHP CLI', 'glpiupdater'), sprintf('%s (PHP %s)', $php, $ver));
            }
        }

        // Write access: "swap" (new tree next to the old one, atomic rename) is preferred.
        $same_fs = @stat($root)['dev'] === @stat($parent)['dev'];
        if (is_writable($parent) && is_writable($root) && $same_fs) {
            $this->mode = 'swap';
            $this->add(self::OK, __('Write access', 'glpiupdater'), sprintf(__('Swap mode: the new version is prepared in %s and switched with an atomic rename.', 'glpiupdater'), $parent));
        } elseif ($this->treeWritable($root)) {
            $this->mode = 'inplace';
            $this->add(self::WARN, __('Write access', 'glpiupdater'), sprintf(__('In-place mode (%s is not writable or is a mount point): the code is archived, then replaced.', 'glpiupdater'), $parent));
        } else {
            $this->add(self::FAIL, __('Write access', 'glpiupdater'), sprintf(__('%s is not writable by the current user (%s). Run the upgrade from the command line as the owner of the GLPI files.', 'glpiupdater'), $root, $this->currentUser()));
        }

        if (function_exists('posix_geteuid') && @fileowner($root) !== posix_geteuid()) {
            $this->add(self::WARN, __('File ownership', 'glpiupdater'), sprintf(__('Current user (%s) does not own %s; new files will belong to the current user.', 'glpiupdater'), $this->currentUser(), $root));
        }

        $free = @disk_free_space($parent);
        if ($free !== false && $free < 1.5 * 1024 ** 3) {
            $this->add(self::WARN, __('Disk space', 'glpiupdater'), sprintf(__('Only %s free; at least 1.5 GB plus the size of the database dump is recommended.', 'glpiupdater'), \Toolbox::getSize($free)));
        }

        $this->add(
            Shell::which('tar') ? self::OK : self::INFO,
            'tar',
            Shell::which('tar') ? __('available', 'glpiupdater') : __('not found, the slower PHP extractor will be used', 'glpiupdater')
        );
        if (Settings::get('backup_database') === '1') {
            $have_client = Shell::which('mysqldump') && Shell::which('mysql');
            $this->add(self::INFO, __('Database backup', 'glpiupdater'), $have_client
                ? __('mysqldump will be used', 'glpiupdater')
                : __('mysqldump not found, the built-in PHP dumper will be used', 'glpiupdater'));
        } else {
            $this->add(self::WARN, __('Database backup', 'glpiupdater'), __('Disabled in settings: a failed migration cannot be rolled back automatically.', 'glpiupdater'));
        }

        if ($target !== null) {
            $this->checkPlugins($target['version']);
            $kind = ReleaseChecker::upgradeKind(Paths::currentGlpiVersion(), $target['version']);
            if ($kind !== Settings::SCOPE_PATCH) {
                $this->add(self::WARN, __('Upgrade type', 'glpiupdater'), __('This is not a bugfix release: GLPI will suspend all plugins after the update until you resume them.', 'glpiupdater'));
            }
            if (empty($target['sha256'])) {
                $this->add(
                    Settings::get('require_checksum') === '1' ? self::FAIL : self::WARN,
                    __('Checksum', 'glpiupdater'),
                    __('GitHub does not publish a SHA-256 digest for this archive.', 'glpiupdater')
                );
            }
        }

        return $this;
    }

    private function checkPlugins(string $target): void
    {
        $plugin = new Plugin();
        $issues = [];
        foreach (Plugin::getPlugins() as $key) {
            if ($key === 'glpiupdater') {
                continue;
            }
            $info = $plugin->getInformationsFromDirectory($key, false);
            $max  = $info['requirements']['glpi']['max'] ?? null;
            if ($max !== null && version_compare($target, (string) $max, '>=')) {
                $issues[] = sprintf('%s %s (GLPI < %s)', $key, $info['version'] ?? '?', $max);
            }
        }
        if ($issues === []) {
            $this->add(self::OK, __('Active plugins', 'glpiupdater'), __('All active plugins declare compatibility with the target version.', 'glpiupdater'));
        } else {
            $this->add(self::WARN, __('Active plugins', 'glpiupdater'), sprintf(
                __('Not declared compatible with %s, update them after the upgrade: %s', 'glpiupdater'),
                $target,
                implode(', ', $issues)
            ));
        }
    }

    private function treeWritable(string $root): bool
    {
        foreach (['', '/src', '/vendor', '/public', '/bin', '/install', '/templates', '/js', '/css', '/locales'] as $sub) {
            $path = $root . $sub;
            if (is_dir($path) && !is_writable($path)) {
                return false;
            }
        }
        return is_writable($root);
    }

    private function currentUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            return (posix_getpwuid(posix_geteuid())['name'] ?? '') ?: (string) posix_geteuid();
        }
        return get_current_user();
    }

    private function add(string $status, string $label, string $message): void
    {
        $this->results[] = ['status' => $status, 'label' => $label, 'message' => $message];
    }

    public function results(): array
    {
        return $this->results;
    }

    public function hasFailures(): bool
    {
        foreach ($this->results as $r) {
            if ($r['status'] === self::FAIL) {
                return true;
            }
        }
        return false;
    }

    public function hasWarnings(): bool
    {
        foreach ($this->results as $r) {
            if ($r['status'] === self::WARN) {
                return true;
            }
        }
        return false;
    }

    /** "swap", "inplace" or null when no write access. */
    public function mode(): ?string
    {
        return $this->mode;
    }
}

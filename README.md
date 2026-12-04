# GLPI Updater

A GLPI plugin that keeps the GLPI core up to date. It checks the GitHub releases of
`glpi-project/glpi` and upgrades your instance to the latest version allowed by your
policy, with a backup and an automatic rollback if the migration fails.

Compatible with **GLPI 11.0.x and 12.0.x** (PHP 8.2+). At the time of writing the latest
release is GLPI 12.0.2.

## What an upgrade does

1. **Selects the target release.** It picks the newest stable release (no drafts or
   pre-releases) that fits the configured scope:
   - `patch`: bugfix releases only (11.0.7 → 11.0.8)
   - `minor`: stay on the same major version (11.0 → 11.1). This is the default.
   - `major`: the latest release (11 → 12)
2. **Prechecks.** It refuses distro-packaged installs (`inc/downstream.php`). It also
   checks write access, the PHP CLI, `proc_open`, free disk space, the checksum, and which
   active plugins declare compatibility with the target.
3. **Download and verify.** It downloads `glpi-X.Y.Z.tgz` and checks its size and the
   SHA-256 digest that GitHub publishes for the asset. It extracts the archive and checks
   that it really contains the expected version. It also checks the new version's
   `GLPI_MIN_PHP`/`GLPI_MAX_PHP` against your PHP.
4. **Maintenance mode and database backup.** It turns maintenance mode on, then dumps the
   database (with `mysqldump` if it is installed, otherwise with a built-in PHP dumper)
   to `files/_plugins/glpiupdater/backups/<id>/`.
5. **Code switch.** A standalone runner does this, without loading GLPI:
   - **Swap mode** (preferred): the new tree is prepared next to the current one. `config/`,
     `plugins/`, `marketplace/` and hidden files such as `.htaccess` are copied into it.
     The trees are then switched with atomic renames, and `files/` is moved across.
     The old tree is kept as `glpi.glpiupdater-bak-<version>-<id>`.
   - **In-place mode** (used when the parent directory isn't writable or GLPI is a mount
     point): the code is archived to a `.tar.gz`, deleted, and replaced. `config/`,
     `files/`, `plugins/` and `marketplace/` are left untouched.
6. **Migration.** It runs `bin/console database:update` from the **new** code.
   - If the migration succeeds, it runs `cache:clear` and `maintenance:disable`, then
     deletes old backups beyond the configured number.
   - If it fails, it puts the old code back, restores the database dump and disables
     maintenance mode.

## Installation

```bash
cd /var/www/glpi/plugins
unzip glpiupdater-1.0.0.zip          # creates plugins/glpiupdater
sudo -u www-data php ../bin/console plugin:install glpiupdater
sudo -u www-data php ../bin/console plugin:activate glpiupdater
```

The plugin page is under **Setup › GLPI Updater**, and the plugin also has a
*Configure* link in **Setup › Plugins**. Only profiles that can update the GLPI
configuration (`config` right) can see or use the plugin.

## Usage

### Command line (recommended)

Run these as the owner of the GLPI files:

```bash
# What's available and are we ready?
php bin/console plugins:glpiupdater:check

# Try it: download + verify + extract, print the plan, change nothing
php bin/console plugins:glpiupdater:upgrade --dry-run

# Upgrade to the latest version allowed by the scope
php bin/console plugins:glpiupdater:upgrade

# Upgrade to a specific version, accept precheck warnings, resume plugins afterwards
php bin/console plugins:glpiupdater:upgrade --target=12.0.2 --force --resume-plugins --yes
```

`check` exits with 0 if GLPI is up to date, 1 if an update is available, and 2 if
prechecks fail, so you can use it in monitoring.

### Web interface

The page shows the installed, latest and target versions, the precheck results, the last
upgrade with the end of its log, the settings, and the list of backups.
**Upgrade now (background)** starts the same console command as a detached process,
running as the web-server user. This only works if that user may write to the GLPI
tree, and the prechecks show whether it can.

### Automatic bugfix upgrades

If you turn on *Automatically install bugfix releases*, the daily `checkUpdate` task
installs new `X.Y.z` releases. It only does so when every precheck passes with no
warnings. Configure GLPI's cron in CLI mode (`php front/cron.php`) for this.

## Rollback

Every upgrade keeps a backup folder in `files/_plugins/glpiupdater/backups/<id>/` with
`manifest.json`, the database dump and a copy of the runner. In in-place mode it also
holds the code archive. A rollback restores the code **and** the database. Anything
entered in GLPI after the upgrade is lost.

```bash
php bin/console plugins:glpiupdater:rollback            # list backups
php bin/console plugins:glpiupdater:rollback 20261203-143700 --yes
```

After a major upgrade GLPI suspends all plugins, and this command is then unavailable.
Call the runner directly instead (it needs no GLPI):

```bash
php files/_plugins/glpiupdater/backups/<id>/runner.php rollback \
    files/_plugins/glpiupdater/backups/<id>/manifest.json --yes
```

## Important notes

- **Reload PHP-FPM or your web server after an upgrade.** With
  `opcache.validate_timestamps=0`, OPcache would keep serving the old code.
- **PHP version.** GLPI 12 requires PHP 8.3–8.5 and GLPI 11 requires PHP 8.2–8.5. The
  upgrade is refused if the CLI PHP (or the web PHP, when started from the browser) is
  outside the target's range. From the CLI the plugin can't see the web server's PHP, so
  check it yourself.
- **Plugins.** After a minor or major upgrade GLPI suspends plugin execution. Update any
  incompatible plugins, then run `php bin/console plugin:resume_execution` (or pass
  `--resume-plugins`).
- **Backups hold a full database dump.** They are created with mode `0700`/`0600` and an
  `.htaccess` `Require all denied`. In swap mode the old code tree is kept next to the
  GLPI directory. Make sure your web server's document root is GLPI's `public/` folder
  (required since GLPI 11), so those sibling folders are never served.
- **Checksums.** By default an archive without a GitHub SHA-256 digest is refused. You
  can relax this in the settings.
- **Distribution packages** (Debian, RPM…) are not supported. Use your package manager.
- **Extra top-level files** that are not part of the new GLPI release (old leftovers,
  custom scripts) are not carried over in swap mode. They stay in the backup tree, and
  the upgrade output lists them.
- **Proxy.** Requests to GitHub use the proxy configured in GLPI
  (*Setup › General › System*).

## Layout

```
glpiupdater/
├── setup.php / hook.php           plugin registration, install, cron, central banner
├── front/updater.php              administration page
├── runner/runner.php              standalone code switch + migration + rollback
└── src/
    ├── Settings.php               settings (glpi_configs, context plugin:glpiupdater)
    ├── ReleaseChecker.php         GitHub releases, target selection
    ├── Prechecks.php              environment checks, swap/in-place decision
    ├── Stager.php                 download, SHA-256 verification, extraction
    ├── DatabaseBackup.php         mysqldump / PHP dumper
    ├── Upgrader.php               orchestration, background launch, backups
    ├── Updater.php                menu, page rendering, cron task
    ├── Http.php, Shell.php, Paths.php
    └── Console/                   check, upgrade, rollback commands
```

## License

GPL-3.0-or-later

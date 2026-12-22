# UA Backup PRO for Joomla

**Current version: 1.2.0**

Full Joomla site backup and restore component with a separate PRO sync capability.

## Features
- Installer script is generated only as a string; no installer code executes while Joomla autoloads the BackupEngine model.
- Full website files and database backup in one ZIP archive.
- Multi-step backup with live progress and Stop button.
- Responsive administration dashboard styled consistently with the WordPress UA Backup plugin.
- Restore wizard asks for the destination MySQL connection, checks that the target database is empty, imports SQL with error reporting, and updates Joomla's `configuration.php` database credentials, live site URL, and local log/tmp paths.
- Failed restores retain the SQL file and installer so the issue can be corrected without losing the backup.
- Free edition: full ZIP backups, archive downloads/deletion, restore wizard and self-test, with a hard limit of 5 stored backup archives at a time.
- PRO edition: all Free features plus unlimited stored backup archives and Local ↔ Hosting synchronization using a Sync Key.
- Dashboard displays the Free/PRO comparison and configured Pay Box price and checkout options.
- Ukrainian and English interface with automatic locale selection.
- GitHub update notifications and Joomla extension update manifest. PRO status is checked on dashboard load so successful payments appear automatically.
- PRO checkout and entitlement through UA Project Manager / Pay Box (Freemius configuration is managed centrally).

## Requirements
- Joomla 4.4, 5.x or 6.x
- PHP 8.1+

## Installation and updates
Install the component package from **System → Install → Extensions**. Subsequent updates are delivered through Joomla's extension updater using `update-manifest.xml`.

GitHub Actions validates PHP/XML, creates the installable component ZIP and publishes a versioned release.

Repository: https://github.com/portallcomua/ua-backup-joomla

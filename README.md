# UA Backup PRO for Joomla

**Current version: 1.1.7**

Full Joomla site backup and restore component with a separate PRO sync capability.

## Features
- Full files + database backup into one ZIP.
- Multi-step backup with live progress and Stop button to avoid request timeouts.
- Streaming downloads and standalone `installer.php` restore wizard.
- Free edition: full ZIP backups, archive downloads/deletion, restore wizard and self-test.
- PRO edition: all Free features plus Local ↔ Hosting synchronization using a Sync Key.
- Dashboard displays the Free/PRO comparison and the configured Pay Box price and checkout options.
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

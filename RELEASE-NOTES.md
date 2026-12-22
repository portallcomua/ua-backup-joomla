# UA Backup for Joomla 1.2.0

## 1.2.0
- Enforced a maximum of five stored backup archives in Free; creation is blocked server-side at the limit and no existing archives are automatically deleted.
- PRO has unlimited stored backup archives.
- Added visible Free/PRO comparison and live Free usage counter (used of 5) to the dashboard.
- Corrected stale dashboard version labels and update text.
- Improved update-site registration error logging for future diagnostics.

## 1.1.9
- Fixed the fatal `Call to undefined function ...uab_h()` error by removing a duplicated restore-installer block that had been left after the BackupEngine class and executed during Joomla class loading.
- Added a CI regression guard that rejects this stray executable installer block.

## 1.1.8
- Redesigned the Joomla administrator dashboard styling to align with the WordPress UA Backup plugin.
- Rebuilt the standalone restore wizard: validates destination MySQL credentials and requires an empty target database.
- Imports SQL while reporting query errors instead of silently continuing.
- Updates Joomla configuration.php with the destination database credentials, optional local site URL, and new local log/tmp paths.
- Keeps installer and SQL recovery files when the restore fails.

## 1.1.7
- Fixed the missing Storage model import on the dashboard.
- Refreshes Pay Box PRO entitlement automatically.

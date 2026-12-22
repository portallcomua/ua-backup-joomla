# UA Backup for Joomla 1.1.8

## 1.1.8
- Redesigned the Joomla administrator dashboard styling to align with the WordPress UA Backup plugin.
- Rebuilt the standalone restore wizard: validates destination MySQL credentials and requires an empty target database.
- Imports SQL while reporting query errors instead of silently continuing.
- Updates Joomla configuration.php with the destination database credentials, optional local site URL, and new local log/tmp paths.
- Keeps installer and SQL recovery files when the restore fails.

## 1.1.7
- Fixed the missing Storage model import on the dashboard.
- Refreshes Pay Box PRO entitlement automatically.

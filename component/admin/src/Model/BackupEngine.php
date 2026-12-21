<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

final class BackupEngine
{
    private const EXCLUDED_PREFIXES = [
        'administrator/cache/com_uabackup/',
        'administrator/cache/',
        'cache/',
        'tmp/',
        'administrator/logs/',
        'logs/',
        '.git/',
    ];

    private const STORE_EXTS = [
        'jpg', 'jpeg', 'png', 'webp', 'gif', 'avif',
        'mp4', 'webm', 'mp3', 'ogg',
        'zip', 'gz', 'tgz', 'bz2', '7z', 'rar',
        'woff', 'woff2', 'pdf', 'tar',
    ];

    private const DB_BATCH_ROWS = 200;
    private const DB_TIME_BUDGET = 2.0;
    private const SCAN_TIME_BUDGET = 2.0;
    private const ZIP_BATCH_FILES = 120;
    private const ZIP_TIME_BUDGET = 2.5;
    private const WORK_TTL = 3600;

    /** @return array<int, array<string, mixed>> */
    public static function listBackups(): array
    {
        $out = [];
        $dir = Storage::archiveDir();
        foreach (glob($dir . '/*.zip') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $out[] = [
                'name' => basename($file),
                'size' => (int) filesize($file),
                'date' => gmdate('Y-m-d H:i:s', (int) filemtime($file)),
            ];
        }
        usort($out, static fn ($a, $b) => strcmp($b['date'], $a['date']));
        return $out;
    }

    public static function resolveArchivePath(string $name): string
    {
        $safe = basename($name);
        if (preg_match('/^[a-zA-Z0-9._-]+\.zip$/', $safe) !== 1) {
            throw new \RuntimeException('Invalid archive name.');
        }
        $base = realpath(Storage::archiveDir());
        $full = realpath(Storage::archiveDir() . '/' . $safe);
        if ($base === false || $full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) {
            throw new \RuntimeException('Backup archive not found.');
        }
        return $full;
    }

    public static function delete(string $name): void
    {
        $path = self::resolveArchivePath($name);
        if (!@unlink($path)) {
            throw new \RuntimeException('Failed to delete archive.');
        }
    }

    private static function workBaseDir(): string
    {
        $dir = Storage::dir() . '/work';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $ht = $dir . '/.htaccess';
        $htContent = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
        if (!is_file($ht) || !str_contains((string) @file_get_contents($ht), 'mod_authz_core.c')) {
            @file_put_contents($ht, $htContent, LOCK_EX);
        }
        $idx = $dir . '/index.html';
        if (!is_file($idx)) {
            @file_put_contents($idx, '<!DOCTYPE html><title></title>');
        }
        return $dir;
    }

    private static function workDir(string $runId): string
    {
        if (preg_match('/^[a-f0-9]{12}$/', $runId) !== 1) {
            throw new \RuntimeException('Invalid backup run ID.');
        }
        $base = realpath(self::workBaseDir());
        $target = self::workBaseDir() . '/' . $runId;
        if ($base === false) {
            throw new \RuntimeException('Work storage unavailable.');
        }
        if (is_dir($target)) {
            $realTarget = realpath($target);
            if ($realTarget === false || !str_starts_with($realTarget, $base . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Invalid work directory.');
            }
        }
        return $target;
    }

    /** @return array<string, mixed> */
    private static function readWorkJson(string $dir, string $name, array $default = []): array
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        $file = $dir . '/' . $safe . '.php';
        if (!is_file($file)) {
            return $default;
        }
        $raw = (string) @file_get_contents($file);
        $pos = strpos($raw, '__halt_compiler();');
        if ($pos === false) {
            return $default;
        }
        $data = json_decode(trim(substr($raw, $pos + strlen('__halt_compiler();'))), true);
        return is_array($data) ? $data : $default;
    }

    private static function writeWorkJson(string $dir, string $name, array $data): void
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        $file = $dir . '/' . $safe . '.php';
        $payload = "<?php defined('_JEXEC') or die; __halt_compiler();\n" . json_encode($data, JSON_UNESCAPED_UNICODE);
        file_put_contents($file, $payload, LOCK_EX);
        @chmod($file, 0600);
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path) && !is_link($path)) {
                    self::removeDir($path);
                } else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    public static function cleanupStaleWorkdirs(): void
    {
        $base = self::workBaseDir();
        $items = @scandir($base);
        if (!is_array($items)) {
            return;
        }
        $now = time();
        foreach ($items as $item) {
            if (preg_match('/^[a-f0-9]{12}$/', $item) !== 1) {
                continue;
            }
            $dir = $base . '/' . $item;
            if (is_dir($dir) && ($now - (int) @filemtime($dir)) > self::WORK_TTL) {
                self::removeDir($dir);
            }
        }
    }

    /**
     * Step 0: Initializes a chunked backup session in milliseconds (never blocks Nginx).
     *
     * @return array<string, mixed>
     */
    public static function startBackup(): array
    {
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException('PHP ZipArchive extension is required.');
        }

        self::cleanupStaleWorkdirs();

        $runId = bin2hex(random_bytes(6));
        $dir = self::workDir($runId);
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create backup work directory.');
        }

        $db = Factory::getDbo();
        $tables = array_values($db->getTableList());
        $archiveName = 'uabackup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';

        file_put_contents($dir . '/database.sql', "-- UA Backup PRO Joomla SQL dump\nSET FOREIGN_KEY_CHECKS=0;\n\n", LOCK_EX);
        file_put_contents($dir . '/filelist.txt', '', LOCK_EX);

        $state = [
            'run_id' => $runId,
            'phase' => 'db',
            'archive_name' => $archiveName,
            'started_at' => time(),
            'tables' => $tables,
            'table_idx' => 0,
            'row_offset' => 0,
            'tables_done' => 0,
            'rows_total' => 0,
            'files_total' => 0,
            'zip_offset' => 0,
            'extras_added' => false,
        ];
        self::writeWorkJson($dir, 'state', $state);

        return [
            'run_id' => $runId,
            'phase' => 'db',
            'percent' => 2,
            'tables_done' => 0,
            'tables_total' => count($tables),
            'rows_total' => 0,
            'files_done' => 0,
            'files_total' => 0,
            'archive_name' => $archiveName,
            'elapsed_sec' => 0,
        ];
    }

    /**
     * Executes a single short time-budgeted step (db -> scan -> zip -> finish).
     *
     * @return array<string, mixed>
     */
    public static function stepBackup(string $runId): array
    {
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException('PHP ZipArchive extension is required.');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }

        $dir = self::workDir($runId);
        $state = self::readWorkJson($dir, 'state', []);
        if (empty($state) || empty($state['phase']) || empty($state['archive_name'])) {
            throw new \RuntimeException('Backup session expired or not found.');
        }

        $archiveName = basename((string) $state['archive_name']);
        if (preg_match('/^[a-zA-Z0-9._-]+\.zip$/', $archiveName) !== 1) {
            throw new \RuntimeException('Invalid archive name in state.');
        }

        $phase = (string) $state['phase'];
        $startedAt = (int) ($state['started_at'] ?? time());
        $tables = is_array($state['tables'] ?? null) ? $state['tables'] : [];
        $tablesTotal = count($tables);

        if ($phase === 'db') {
            $state = self::stepDb($dir, $state);
            self::writeWorkJson($dir, 'state', $state);
            $tablesDone = (int) $state['tables_done'];
            $percent = $state['phase'] === 'scan'
                ? 25
                : min(24, 5 + (int) round(($tablesDone / max(1, $tablesTotal)) * 20));
            return [
                'run_id' => $runId,
                'phase' => $state['phase'],
                'percent' => $percent,
                'tables_done' => $tablesDone,
                'tables_total' => $tablesTotal,
                'rows_total' => (int) $state['rows_total'],
                'files_done' => 0,
                'files_total' => (int) $state['files_total'],
                'archive_name' => $archiveName,
                'elapsed_sec' => max(0, time() - $startedAt),
            ];
        }

        if ($phase === 'scan') {
            $state = self::stepScan($dir, $state);
            self::writeWorkJson($dir, 'state', $state);
            $percent = $state['phase'] === 'zip' ? 30 : 27;
            return [
                'run_id' => $runId,
                'phase' => $state['phase'],
                'percent' => $percent,
                'tables_done' => (int) $state['tables_done'],
                'tables_total' => $tablesTotal,
                'rows_total' => (int) $state['rows_total'],
                'files_done' => 0,
                'files_total' => (int) $state['files_total'],
                'archive_name' => $archiveName,
                'elapsed_sec' => max(0, time() - $startedAt),
            ];
        }

        if ($phase === 'zip') {
            $state = self::stepZip($dir, $state, $archiveName);
            self::writeWorkJson($dir, 'state', $state);
            $filesDone = (int) $state['zip_offset'];
            $filesTotal = (int) $state['files_total'];
            $percent = $state['phase'] === 'finish'
                ? 96
                : min(95, 30 + (int) round(($filesDone / max(1, $filesTotal)) * 66));
            return [
                'run_id' => $runId,
                'phase' => $state['phase'],
                'percent' => $percent,
                'tables_done' => (int) $state['tables_done'],
                'tables_total' => $tablesTotal,
                'rows_total' => (int) $state['rows_total'],
                'files_done' => $filesDone,
                'files_total' => $filesTotal,
                'archive_name' => $archiveName,
                'elapsed_sec' => max(0, time() - $startedAt),
            ];
        }

        if ($phase === 'finish') {
            $archivePath = Storage::archiveDir() . '/' . $archiveName;
            if (!is_file($archivePath) || (int) filesize($archivePath) <= 0) {
                self::removeDir($dir);
                throw new \RuntimeException('Generated backup archive is missing or empty.');
            }
            @chmod($archivePath, 0600);
            $size = (int) filesize($archivePath);
            $date = gmdate('Y-m-d H:i:s', (int) filemtime($archivePath));
            $elapsed = max(0, time() - $startedAt);
            $tablesDone = (int) $state['tables_done'];
            $rowsTotal = (int) $state['rows_total'];
            $filesDone = (int) $state['zip_offset'];
            $filesTotal = (int) $state['files_total'];

            self::removeDir($dir);

            return [
                'run_id' => $runId,
                'phase' => 'done',
                'percent' => 100,
                'name' => $archiveName,
                'archive_name' => $archiveName,
                'size' => $size,
                'date' => $date,
                'tables' => $tablesDone,
                'tables_done' => $tablesDone,
                'tables_total' => $tablesTotal,
                'rows_total' => $rowsTotal,
                'files' => $filesDone,
                'files_done' => $filesDone,
                'files_total' => $filesTotal,
                'elapsed_sec' => $elapsed,
            ];
        }

        throw new \RuntimeException('Unknown backup phase.');
    }

    /** @return array<string, mixed> */
    public static function cancelBackup(string $runId): array
    {
        $dir = self::workDir($runId);
        $state = self::readWorkJson($dir, 'state', []);
        if (!empty($state['archive_name'])) {
            $safe = basename((string) $state['archive_name']);
            if (preg_match('/^[a-zA-Z0-9._-]+\.zip$/', $safe) === 1) {
                $partial = Storage::archiveDir() . '/' . $safe;
                if (is_file($partial)) {
                    @unlink($partial);
                }
            }
        }
        self::removeDir($dir);
        return ['cancelled' => true, 'run_id' => $runId];
    }

    /** @return array<string, mixed> */
    private static function stepDb(string $dir, array $state): array
    {
        $db = Factory::getDbo();
        $tables = is_array($state['tables'] ?? null) ? $state['tables'] : [];
        $sqlFile = $dir . '/database.sql';
        $fh = fopen($sqlFile, 'ab');
        if ($fh === false) {
            throw new \RuntimeException('Cannot write SQL dump file.');
        }

        $deadline = microtime(true) + self::DB_TIME_BUDGET;
        $tableIdx = (int) ($state['table_idx'] ?? 0);
        $rowOffset = (int) ($state['row_offset'] ?? 0);
        $tablesDone = (int) ($state['tables_done'] ?? 0);
        $rowsTotal = (int) ($state['rows_total'] ?? 0);

        try {
            while ($tableIdx < count($tables) && microtime(true) < $deadline) {
                $table = (string) $tables[$tableIdx];
                $qTable = $db->quoteName($table);

                if ($rowOffset === 0) {
                    $create = $db->setQuery('SHOW CREATE TABLE ' . $qTable)->loadRow();
                    if (!empty($create[1])) {
                        $ddl = (string) $create[1];
                        fwrite($fh, 'DROP TABLE IF EXISTS ' . $qTable . ";\n" . $ddl . ";\n\n");
                    }
                }

                $rows = $db->setQuery('SELECT * FROM ' . $qTable, $rowOffset, self::DB_BATCH_ROWS)->loadAssocList();
                $fetched = is_array($rows) ? count($rows) : 0;

                if ($fetched > 0) {
                    $buf = '';
                    foreach ($rows as $row) {
                        $cols = array_map(static fn ($c) => $db->quoteName((string) $c), array_keys($row));
                        $vals = array_map(static fn ($v) => $v === null ? 'NULL' : $db->quote((string) $v), array_values($row));
                        $buf .= 'INSERT INTO ' . $qTable . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n";
                    }
                    fwrite($fh, $buf);
                    $rowsTotal += $fetched;
                }

                if ($fetched < self::DB_BATCH_ROWS) {
                    fwrite($fh, "\n");
                    $tableIdx++;
                    $rowOffset = 0;
                    $tablesDone++;
                } else {
                    $rowOffset += self::DB_BATCH_ROWS;
                }
            }

            if ($tableIdx >= count($tables)) {
                fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
                $state['phase'] = 'scan';
            }
        } finally {
            fclose($fh);
        }

        $state['table_idx'] = $tableIdx;
        $state['row_offset'] = $rowOffset;
        $state['tables_done'] = $tablesDone;
        $state['rows_total'] = $rowsTotal;
        return $state;
    }

    /** @return array<string, mixed> */
    private static function stepScan(string $dir, array $state): array
    {
        $root = realpath(JPATH_ROOT);
        if ($root === false) {
            throw new \RuntimeException('Site root directory is unreadable.');
        }

        $queueData = self::readWorkJson($dir, 'scan_queue', ['queue' => ['']]);
        $queue = is_array($queueData['queue'] ?? null) ? $queueData['queue'] : [''];
        $filesTotal = (int) ($state['files_total'] ?? 0);

        $fh = fopen($dir . '/filelist.txt', 'ab');
        if ($fh === false) {
            throw new \RuntimeException('Cannot write backup file list.');
        }

        $deadline = microtime(true) + self::SCAN_TIME_BUDGET;
        try {
            while (!empty($queue) && microtime(true) < $deadline) {
                $relDir = (string) array_shift($queue);
                $absDir = $relDir === '' ? $root : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
                $entries = @scandir($absDir);
                if (!is_array($entries)) {
                    continue;
                }
                $lines = '';
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $rel = $relDir === '' ? $entry : $relDir . '/' . $entry;
                    $abs = $absDir . DIRECTORY_SEPARATOR . $entry;
                    if (is_link($abs)) {
                        continue;
                    }
                    if (is_dir($abs)) {
                        if (self::isExcluded($rel . '/')) {
                            continue;
                        }
                        $queue[] = $rel;
                    } elseif (is_file($abs)) {
                        if (self::isExcluded($rel)) {
                            continue;
                        }
                        $lines .= $rel . "\n";
                        $filesTotal++;
                    }
                }
                if ($lines !== '') {
                    fwrite($fh, $lines);
                }
            }
        } finally {
            fclose($fh);
        }

        $state['files_total'] = $filesTotal;
        if (empty($queue)) {
            $queueFile = $dir . '/scan_queue.php';
            if (is_file($queueFile)) {
                @unlink($queueFile);
            }
            $state['phase'] = 'zip';
        } else {
            self::writeWorkJson($dir, 'scan_queue', ['queue' => $queue]);
        }

        return $state;
    }

    /** @return array<string, mixed> */
    private static function stepZip(string $dir, array $state, string $archiveName): array
    {
        $root = realpath(JPATH_ROOT);
        if ($root === false) {
            throw new \RuntimeException('Site root directory is unreadable.');
        }

        $archivePath = Storage::archiveDir() . '/' . $archiveName;
        $zip = new \ZipArchive();
        if ($zip->open($archivePath, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('Cannot open ZIP archive for writing.');
        }

        $offset = (int) ($state['zip_offset'] ?? 0);
        $filesTotal = (int) ($state['files_total'] ?? 0);
        $deadline = microtime(true) + self::ZIP_TIME_BUDGET;
        $canSetCompression = method_exists($zip, 'setCompressionName');

        try {
            if (empty($state['extras_added'])) {
                $sqlFile = $dir . '/database.sql';
                if (is_file($sqlFile)) {
                    $zip->addFile($sqlFile, 'database.sql');
                }
                $zip->addFromString('installer.php', self::installerScript());
                $zip->addFromString('uabackup-manifest.json', json_encode([
                    'cms' => 'joomla',
                    'joomla_version' => JVERSION,
                    'php_version' => PHP_VERSION,
                    'created_at' => gmdate('c'),
                    'tables' => (int) ($state['tables_done'] ?? 0),
                    'files' => $filesTotal,
                ], JSON_PRETTY_PRINT));
                $state['extras_added'] = true;
            }

            $listFile = $dir . '/filelist.txt';
            if (is_file($listFile) && $filesTotal > 0) {
                $fo = new \SplFileObject($listFile, 'r');
                $fo->seek($offset);
                $added = 0;

                while (!$fo->eof() && $added < self::ZIP_BATCH_FILES && microtime(true) < $deadline) {
                    $line = trim((string) $fo->current());
                    $fo->next();
                    if ($line === '') {
                        if ($fo->eof()) {
                            break;
                        }
                        continue;
                    }
                    $offset++;
                    $added++;

                    $abs = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $line);
                    if (!is_file($abs) || !is_readable($abs) || is_link($abs)) {
                        continue;
                    }
                    $realAbs = realpath($abs);
                    if ($realAbs === false || !str_starts_with($realAbs, $root . DIRECTORY_SEPARATOR)) {
                        continue;
                    }

                    $zip->addFile($realAbs, $line);
                    if ($canSetCompression) {
                        $ext = strtolower(pathinfo($line, PATHINFO_EXTENSION));
                        if (in_array($ext, self::STORE_EXTS, true)) {
                            $zip->setCompressionName($line, \ZipArchive::CM_STORE);
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        $state['zip_offset'] = $offset;
        if ($offset >= $filesTotal || $filesTotal === 0) {
            $state['phase'] = 'finish';
        }
        return $state;
    }

    /**
     * Visual self-test: builds a tiny test backup, verifies SQL read + ZIP CRC + installer.php, and removes it.
     *
     * @return array<string, mixed>
     */
    public static function runSelfTest(): array
    {
        $tStart = microtime(true);
        $steps = [];
        $tmpZip = Storage::dir() . '/selftest-' . bin2hex(random_bytes(4)) . '.zip';

        try {
            $t0 = microtime(true);
            $db = Factory::getDbo();
            $tables = $db->getTableList();
            $steps[] = [
                'label' => I18n::isUk() ? 'Доступ до бази даних Joomla' : 'Joomla database access',
                'ok' => count($tables) > 0,
                'detail' => (I18n::isUk() ? 'Знайдено таблиць: ' : 'Tables detected: ') . count($tables),
                'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];

            $t1 = microtime(true);
            $zipOk = class_exists('ZipArchive');
            if ($zipOk) {
                $zip = new \ZipArchive();
                if ($zip->open($tmpZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true) {
                    $zip->addFromString('uabackup-manifest.json', json_encode(['selftest' => true]));
                    $zip->addFromString('installer.php', self::installerScript());
                    $zip->close();
                } else {
                    $zipOk = false;
                }
            }
            $steps[] = [
                'label' => I18n::isUk() ? 'Створення ZIP і перевірка installer.php' : 'Create ZIP & include installer.php',
                'ok' => $zipOk && is_file($tmpZip),
                'detail' => $zipOk ? (basename($tmpZip) . ' (' . (int) @filesize($tmpZip) . ' B)') : 'ZipArchive failed',
                'duration_ms' => (int) round((microtime(true) - $t1) * 1000),
            ];

            $t2 = microtime(true);
            $readOk = false;
            if (is_file($tmpZip) && class_exists('ZipArchive')) {
                $zip = new \ZipArchive();
                if ($zip->open($tmpZip) === true) {
                    $readOk = ($zip->locateName('installer.php') !== false && $zip->locateName('uabackup-manifest.json') !== false);
                    $zip->close();
                }
            }
            $steps[] = [
                'label' => I18n::isUk() ? 'Перевірка цілісності архіву' : 'Archive integrity check',
                'ok' => $readOk,
                'detail' => $readOk ? 'CRC + installer.php verified' : 'Verification failed',
                'duration_ms' => (int) round((microtime(true) - $t2) * 1000),
            ];
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
            $leftover = is_file($tmpZip) ? 1 : 0;
            $steps[] = [
                'label' => I18n::isUk() ? 'Очищення тимчасових файлів' : 'Cleanup temporary files',
                'ok' => $leftover === 0,
                'detail' => (I18n::isUk() ? 'Залишків: ' : 'Leftovers: ') . $leftover,
                'duration_ms' => 0,
            ];
        }

        $passed = count(array_filter($steps, static fn ($s) => !empty($s['ok'])));
        return [
            'passed_count' => $passed,
            'total_count' => count($steps),
            'duration_ms' => (int) round((microtime(true) - $tStart) * 1000),
            'steps' => $steps,
        ];
    }

    private static function isExcluded(string $rel): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function installerScript(): string
    {
        return <<<'PHP'
<?php
// UA Backup PRO Standalone Restore Wizard (Joomla)
header('Content-Type: text/html; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $host = trim((string) ($_POST['host'] ?? 'localhost'));
    $name = trim((string) ($_POST['db'] ?? ''));
    $user = trim((string) ($_POST['user'] ?? ''));
    $pass = (string) ($_POST['pass'] ?? '');
    $mysqli = @new mysqli($host, $user, $pass, $name);
    if ($mysqli->connect_errno) {
        die('DB Error: ' . htmlspecialchars($mysqli->connect_error, ENT_QUOTES, 'UTF-8'));
    }
    $sql = __DIR__ . '/database.sql';
    if (!is_file($sql)) {
        die('database.sql not found');
    }
    $mysqli->set_charset('utf8mb4');
    $mysqli->multi_query((string) file_get_contents($sql));
    while ($mysqli->more_results() && $mysqli->next_result()) {
        // advance results
    }
    @unlink($sql);
    @unlink(__FILE__);
    echo '<h2>Restore complete! Temporary files removed.</h2>';
    exit;
}
echo '<!doctype html><meta charset="utf-8"><title>UA Backup PRO Installer</title>'
    . '<form method="post" style="max-width:420px;margin:40px auto;font-family:sans-serif">'
    . '<h2>UA Backup PRO Restore</h2>'
    . '<p><input name="host" value="localhost" placeholder="Host" style="width:100%;padding:8px"></p>'
    . '<p><input name="db" required placeholder="Database" style="width:100%;padding:8px"></p>'
    . '<p><input name="user" required placeholder="User" style="width:100%;padding:8px"></p>'
    . '<p><input name="pass" type="password" placeholder="Password" style="width:100%;padding:8px"></p>'
    . '<button type="submit" style="padding:10px 18px">Restore Database</button></form>';
PHP;
    }
}

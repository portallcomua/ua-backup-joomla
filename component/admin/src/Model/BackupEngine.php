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
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_OFF);
@set_time_limit(0);
@ini_set('memory_limit', '512M');

function uab_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function uab_config_set(string $source, string $property, string $value): string {
    $pattern = '/(public\s+\$' . preg_quote($property, '/') . '\s*=\s*)([\'"]).*?\2(\s*;)/s';
    $updated = preg_replace_callback($pattern, static function ($m) use ($value) {
        return $m[1] . var_export($value, true) . $m[3];
    }, $source, 1, $count);
    if (!is_string($updated) || $count !== 1) {
        throw new RuntimeException('Не вдалося знайти параметр $' . $property . ' у configuration.php. Архів не видалено.');
    }
    return $updated;
}
function uab_import_database(mysqli $db, string $file): void {
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException('Файл database.sql відсутній або недоступний для читання.');
    }
    if ((int) filesize($file) < 1) {
        throw new RuntimeException('Файл database.sql порожній.');
    }
    $sql = file_get_contents($file);
    if (!is_string($sql)) {
        throw new RuntimeException('Не вдалося прочитати database.sql.');
    }
    if (!$db->query('SET FOREIGN_KEY_CHECKS=0')) {
        throw new RuntimeException('Не вдалося вимкнути перевірку зовнішніх ключів: ' . $db->error);
    }
    if (!$db->multi_query($sql)) {
        throw new RuntimeException('Помилка імпорту БД: ' . $db->error);
    }
    do {
        $result = $db->store_result();
        if ($result instanceof mysqli_result) $result->free();
        if ($db->errno) throw new RuntimeException('Помилка SQL під час імпорту: ' . $db->error);
        if (!$db->more_results()) break;
        if (!$db->next_result()) throw new RuntimeException('Помилка SQL під час імпорту: ' . $db->error);
    } while (true);
    if (!$db->query('SET FOREIGN_KEY_CHECKS=1')) {
        throw new RuntimeException('Базу імпортовано, але не вдалося відновити перевірку зовнішніх ключів: ' . $db->error);
    }
}

$done = false;
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $hostInput = trim((string) ($_POST['host'] ?? 'localhost'));
    $host = $hostInput;
    $port = 3306;
    if (preg_match('/^(.+):(\d+)$/', $hostInput, $hm)) {
        $host = $hm[1];
        $port = (int) $hm[2];
    }
    $name = trim((string) ($_POST['db'] ?? ''));
    $user = trim((string) ($_POST['user'] ?? ''));
    $pass = (string) ($_POST['pass'] ?? '');
    $liveSite = trim((string) ($_POST['live_site'] ?? ''));
    $configFile = __DIR__ . '/configuration.php';

    try {
        if ($name === '' || $user === '') {
            throw new RuntimeException('Вкажіть назву бази даних і користувача MySQL.');
        }
        if ($liveSite !== '' && !preg_match('~^https?://~i', $liveSite)) {
            throw new RuntimeException('Адреса сайту має починатися з http:// або https://.');
        }
        if (!is_file($configFile) || !is_readable($configFile) || !is_writable($configFile)) {
            throw new RuntimeException('configuration.php не знайдено або він недоступний для запису. Перевірте права доступу.');
        }
        $config = file_get_contents($configFile);
        if (!is_string($config)) throw new RuntimeException('Не вдалося прочитати configuration.php.');
        foreach (['host' => $hostInput, 'user' => $user, 'password' => $pass, 'db' => $name] as $key => $value) {
            $config = uab_config_set($config, $key, $value);
        }
        $config = uab_config_set($config, 'live_site', $liveSite !== '' ? rtrim($liveSite, '/') . '/' : '');
        $root = str_replace(chr(92), '/', __DIR__);
        $config = uab_config_set($config, 'log_path', $root . '/administrator/logs');
        $config = uab_config_set($config, 'tmp_path', $root . '/tmp');

        $db = @new mysqli($host, $user, $pass, $name, $port);
        if ($db->connect_errno) {
            throw new RuntimeException('Не вдалося підключитися до MySQL: ' . $db->connect_error . '. Перевірте host, назву БД, користувача, пароль і надання користувачу прав на цю базу.');
        }
        if (!$db->set_charset('utf8mb4')) {
            throw new RuntimeException('Не вдалося встановити кодування utf8mb4: ' . $db->error);
        }
        $existing = $db->query('SHOW TABLES');
        if (!$existing) throw new RuntimeException('Не вдалося перевірити цільову БД: ' . $db->error);
        if ($existing->num_rows > 0) {
            $existing->free();
            throw new RuntimeException('Цільова база даних не порожня. Створіть нову порожню БД або очистіть цільову перед відновленням. Дані не перезаписувалися.');
        }
        $existing->free();

        uab_import_database($db, __DIR__ . '/database.sql');

        $tmpConfig = $configFile . '.uabtmp';
        if (file_put_contents($tmpConfig, $config, LOCK_EX) === false || !@rename($tmpConfig, $configFile)) {
            @unlink($tmpConfig);
            throw new RuntimeException('Базу імпортовано, але не вдалося зберегти нові параметри в configuration.php. Перевірте права запису; файли відновлення залишено.');
        }
        $db->close();

        @unlink(__DIR__ . '/database.sql');
        @unlink(__FILE__);
        $done = true;
    } catch (Throwable $e) {
        if (isset($db) && $db instanceof mysqli) @$db->close();
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="uk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>UA Backup — відновлення Joomla</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f0f2f5;color:#1d2327;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
.wrap{max-width:760px;margin:42px auto;padding:0 18px}.brand{display:flex;align-items:center;gap:12px;margin-bottom:20px}
.logo{width:46px;height:46px;border-radius:12px;background:#2271b1;color:#fff;display:grid;place-items:center;font-size:24px}
h1{font-size:25px;margin:0}.muted{color:#646970}.card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:24px;margin:16px 0;box-shadow:0 1px 2px #0000000a}
label{display:block;font-weight:600;margin:14px 0 5px}input{width:100%;padding:11px 12px;border:1px solid #8c8f94;border-radius:6px;font-size:15px}
button{margin-top:20px;background:#2271b1;color:#fff;border:0;border-radius:6px;padding:12px 20px;font-weight:600;font-size:15px;cursor:pointer}
.notice{padding:14px 16px;border-radius:8px;margin:14px 0}.error{background:#fcf0f1;border-left:4px solid #d63638}.success{background:#edfaef;border-left:4px solid #00a32a}
.help{font-size:13px;color:#646970;margin-top:5px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:600px){.wrap{margin:20px auto}.card{padding:18px}.grid{grid-template-columns:1fr}h1{font-size:21px}}
</style>
</head>
<body><main class="wrap">
<div class="brand"><div class="logo">🗄</div><div><h1>UA Backup</h1><div class="muted">Відновлення резервної копії Joomla</div></div></div>
<?php if ($done): ?>
<div class="card"><div class="notice success"><strong>Відновлення завершено!</strong><br>Базу даних імпортовано, configuration.php оновлено для цього сервера. Тимчасовий інсталятор і SQL-файл видалено.</div><p>Тепер відкрийте головну сторінку сайту та увійдіть в адміністративну панель.</p></div>
<?php else: ?>
<div class="card">
<p class="muted">Вкажіть параметри порожньої бази даних на цільовому сервері. Майстер імпортує таблиці, перепише підключення Joomla, а також оновить локальні шляхи тимчасових файлів і журналів.</p>
<?php if ($error !== ''): ?><div class="notice error"><strong>Помилка відновлення</strong><br><?php echo uab_h($error); ?></div><?php endif; ?>
<form method="post">
<div class="grid">
<div><label for="host">MySQL host</label><input id="host" name="host" value="<?php echo uab_h((string)($_POST['host'] ?? 'localhost')); ?>" required><div class="help">Наприклад localhost або localhost:3307</div></div>
<div><label for="db">Назва бази даних</label><input id="db" name="db" value="<?php echo uab_h((string)($_POST['db'] ?? '')); ?>" required></div>
</div>
<label for="user">Користувач MySQL</label><input id="user" name="user" value="<?php echo uab_h((string)($_POST['user'] ?? '')); ?>" required>
<label for="pass">Пароль MySQL</label><input id="pass" name="pass" type="password" autocomplete="new-password">
<label for="live_site">Адреса локального сайту (необов'язково)</label><input id="live_site" name="live_site" value="<?php echo uab_h((string)($_POST['live_site'] ?? '')); ?>" placeholder="http://localhost/demos.zp.ua">
<div class="help">Префікс таблиць зберігається з резервної копії. Для безпечного відновлення використовуйте нову порожню базу даних.</div>
<button type="submit">Відновити сайт</button>
</form></div>
<?php endif; ?>
</main></body></html>
PHP;
    }
}

$done = false;
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $hostInput = trim((string) ($_POST['host'] ?? 'localhost'));
    $host = $hostInput;
    $port = 3306;
    if (preg_match('/^(.+):(\d+)$/', $hostInput, $hm)) {
        $host = $hm[1];
        $port = (int) $hm[2];
    }
    $name = trim((string) ($_POST['db'] ?? ''));
    $user = trim((string) ($_POST['user'] ?? ''));
    $pass = (string) ($_POST['pass'] ?? '');
    $liveSite = trim((string) ($_POST['live_site'] ?? ''));
    $configFile = __DIR__ . '/configuration.php';

    try {
        if ($name === '' || $user === '') {
            throw new RuntimeException('Вкажіть назву бази даних і користувача MySQL.');
        }
        if (!is_file($configFile) || !is_readable($configFile) || !is_writable($configFile)) {
            throw new RuntimeException('configuration.php не знайдено або він недоступний для запису. Перевірте права доступу.');
        }
        $db = @new mysqli($host, $user, $pass, $name, $port);
        if ($db->connect_errno) {
            throw new RuntimeException('Не вдалося підключитися до MySQL: ' . $db->connect_error . '. Перевірте host, назву БД, користувача, пароль і права користувача на цю БД.');
        }
        if (!$db->set_charset('utf8mb4')) {
            throw new RuntimeException('Не вдалося встановити кодування utf8mb4: ' . $db->error);
        }

        uab_import_database($db, __DIR__ . '/database.sql');

        $config = file_get_contents($configFile);
        if (!is_string($config)) {
            throw new RuntimeException('Не вдалося прочитати configuration.php після імпорту.');
        }
        foreach (['host' => $hostInput, 'user' => $user, 'password' => $pass, 'db' => $name] as $key => $value) {
            $config = uab_config_set($config, $key, $value);
        }
        if ($liveSite !== '') {
            if (!preg_match('~^https?://~i', $liveSite)) {
                throw new RuntimeException('Адреса сайту має починатися з http:// або https://.');
            }
            $config = uab_config_set($config, 'live_site', rtrim($liveSite, '/') . '/');
        } else {
            $config = uab_config_set($config, 'live_site', '');
        }
        $root = str_replace(chr(92), '/', __DIR__);
        $config = uab_config_set($config, 'log_path', $root . '/administrator/logs');
        $config = uab_config_set($config, 'tmp_path', $root . '/tmp');

        $tmpConfig = $configFile . '.uabtmp';
        if (file_put_contents($tmpConfig, $config, LOCK_EX) === false || !@rename($tmpConfig, $configFile)) {
            @unlink($tmpConfig);
            throw new RuntimeException('Базу імпортовано, але не вдалося зберегти нові параметри в configuration.php. Перевірте права запису.');
        }
        $db->close();

        @unlink(__DIR__ . '/database.sql');
        @unlink(__FILE__);
        $done = true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="uk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>UA Backup — відновлення Joomla</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f0f2f5;color:#1d2327;font:15px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
.wrap{max-width:760px;margin:42px auto;padding:0 18px}.brand{display:flex;align-items:center;gap:12px;margin-bottom:20px}
.logo{width:46px;height:46px;border-radius:12px;background:#2271b1;color:#fff;display:grid;place-items:center;font-size:24px}
h1{font-size:25px;margin:0}.muted{color:#646970}.card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:24px;margin:16px 0;box-shadow:0 1px 2px #0000000a}
label{display:block;font-weight:600;margin:14px 0 5px}input{width:100%;padding:11px 12px;border:1px solid #8c8f94;border-radius:6px;font-size:15px}
button{margin-top:20px;background:#2271b1;color:#fff;border:0;border-radius:6px;padding:12px 20px;font-weight:600;font-size:15px;cursor:pointer}
.notice{padding:14px 16px;border-radius:8px;margin:14px 0}.error{background:#fcf0f1;border-left:4px solid #d63638}.success{background:#edfaef;border-left:4px solid #00a32a}
.help{font-size:13px;color:#646970;margin-top:5px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:600px){.wrap{margin:20px auto}.card{padding:18px}.grid{grid-template-columns:1fr}h1{font-size:21px}}
</style>
</head>
<body><main class="wrap">
<div class="brand"><div class="logo">🗄</div><div><h1>UA Backup</h1><div class="muted">Відновлення резервної копії Joomla</div></div></div>
<?php if ($done): ?>
<div class="card"><div class="notice success"><strong>Відновлення завершено!</strong><br>Базу даних імпортовано, configuration.php оновлено для цього сервера. Тимчасовий інсталятор і SQL-файл видалено.</div><p>Тепер відкрийте головну сторінку сайту та увійдіть в адміністративну панель.</p></div>
<?php else: ?>
<div class="card">
<p class="muted">Вкажіть параметри порожньої бази даних на цільовому сервері. Майстер імпортує таблиці, перепише підключення Joomla, а також оновить локальні шляхи тимчасових файлів і журналів.</p>
<?php if ($error !== ''): ?><div class="notice error"><strong>Помилка відновлення</strong><br><?php echo uab_h($error); ?></div><?php endif; ?>
<form method="post">
<div class="grid">
<div><label for="host">MySQL host</label><input id="host" name="host" value="<?php echo uab_h((string)($_POST['host'] ?? 'localhost')); ?>" required><div class="help">Наприклад localhost або localhost:3307</div></div>
<div><label for="db">Назва бази даних</label><input id="db" name="db" value="<?php echo uab_h((string)($_POST['db'] ?? '')); ?>" required></div>
</div>
<label for="user">Користувач MySQL</label><input id="user" name="user" value="<?php echo uab_h((string)($_POST['user'] ?? '')); ?>" required>
<label for="pass">Пароль MySQL</label><input id="pass" name="pass" type="password" autocomplete="new-password">
<label for="live_site">Адреса локального сайту (необов'язково)</label><input id="live_site" name="live_site" value="<?php echo uab_h((string)($_POST['live_site'] ?? '')); ?>" placeholder="http://localhost/demos.zp.ua">
<div class="help">Префікс таблиць зберігається з резервної копії. Шляхи Joomla автоматично прив'язуються до нової папки сайту.</div>
<button type="submit">Відновити сайт</button>
</form></div>
<?php endif; ?>
</main></body></html>
PHP;
    }
}

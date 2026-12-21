<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

final class Storage
{
    public static function dir(): string
    {
        $dir = JPATH_ADMINISTRATOR . '/cache/com_uabackup';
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

    public static function archiveDir(): string
    {
        $d = self::dir() . '/archives';
        if (!is_dir($d)) {
            @mkdir($d, 0750, true);
            @file_put_contents($d . '/index.html', '<!DOCTYPE html><title></title>');
        }
        return $d;
    }

    /** @return array<string, mixed> */
    public static function read(string $name, array $default = []): array
    {
        $file = self::dir() . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $name) . '.php';
        if (!is_file($file)) {
            return $default;
        }
        $raw = (string) @file_get_contents($file);
        $pos = strpos($raw, '__halt_compiler();');
        if ($pos === false) {
            return $default;
        }
        $json = trim(substr($raw, $pos + strlen('__halt_compiler();')));
        $data = json_decode($json, true);
        return is_array($data) ? $data : $default;
    }

    public static function write(string $name, array $data): void
    {
        $file = self::dir() . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $name) . '.php';
        $payload = "<?php defined('_JEXEC') or die; __halt_compiler();\n" . json_encode($data, JSON_UNESCAPED_UNICODE);
        file_put_contents($file, $payload, LOCK_EX);
        @chmod($file, 0600);
    }
}

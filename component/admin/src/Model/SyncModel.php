<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

final class SyncModel
{
    public static function ensureKey(): string
    {
        $cfg = Storage::read('sync_config', []);
        if (empty($cfg['key'])) {
            $cfg['key'] = bin2hex(random_bytes(24));
            $cfg['enabled'] = false;
            Storage::write('sync_config', $cfg);
        }
        return (string) $cfg['key'];
    }

    public static function regenerateKey(): string
    {
        $cfg = Storage::read('sync_config', []);
        $cfg['key'] = bin2hex(random_bytes(24));
        Storage::write('sync_config', $cfg);
        return (string) $cfg['key'];
    }

    public static function isEnabled(): bool
    {
        $cfg = Storage::read('sync_config', []);
        return !empty($cfg['enabled']) && PayBoxLicense::isPro();
    }
}

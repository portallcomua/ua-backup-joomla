<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Http\HttpFactory;

final class Updater
{
    public const CURRENT_VERSION = '1.2.1';
    private const VERSION_URL = 'https://raw.githubusercontent.com/portallcomua/ua-backup-joomla/main/version.json';

    /** @return array<string, mixed> */
    public static function check(bool $force = false): array
    {
        $cached = Storage::read('github_update_121', []);
        if (!$force && !empty($cached['checked']) && (time() - (int) $cached['checked']) < 21600) {
            return $cached;
        }
        $res = [
            'current' => self::CURRENT_VERSION,
            'latest' => self::CURRENT_VERSION,
            'has_update' => false,
            'download_url' => 'https://github.com/portallcomua/ua-backup-joomla/releases/latest',
            'checked' => time(),
        ];
        try {
            $resp = HttpFactory::getHttp()->get(self::VERSION_URL, ['Accept' => 'application/json'], 8);
            if ($resp->code === 200) {
                $d = json_decode((string) $resp->body, true);
                if (is_array($d) && !empty($d['version']) && preg_match('/^\d+\.\d+\.\d+/', (string) $d['version']) === 1) {
                    $res['latest'] = (string) $d['version'];
                    $res['has_update'] = version_compare($res['latest'], self::CURRENT_VERSION, '>');
                    if (!empty($d['package']) && str_starts_with(strtolower((string) $d['package']), 'https://github.com/portallcomua/')) {
                        $res['download_url'] = (string) $d['package'];
                    }
                }
            }
        } catch (\Throwable $e) {
        }
        Storage::write('github_update_121', $res);
        return $res;
    }
}

<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Uri\Uri;

final class PayBoxLicense
{
    public const API_BASE = 'https://uaserver.pp.ua/wp-json/upb/v1';
    public const SERVICE = 'ua-backup-joomla';

    public static function buyerEmail(): string
    {
        $app = Factory::getApplication();
        $identity = $app->getIdentity();
        $userEmail = trim((string) ($identity->email ?? ''));
        if (filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
            return strtolower($userEmail);
        }
        $cfg = $app->getConfig();
        $email = trim((string) $cfg->get('mailfrom', ''));
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
    }

    public static function siteDomain(): string
    {
        $host = (string) (parse_url(Uri::root(), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? ''));
        return strtolower(preg_replace('/^www\./i', '', $host));
    }

    /** @return array<string, mixed> */
    public static function serviceData(bool $force = false): array
    {
        $locale = I18n::isUk() ? 'uk_UA' : 'en_US';
        $cached = Storage::read('paybox_service_' . $locale, []);
        $hasOffer = !empty($cached['checkout_url']) || !empty($cached['url']) || !empty($cached['privat_url']);
        $ttl = $hasOffer ? 43200 : 300; // Check every 5 min until Freemius/Privat offer is configured in Pay Box
        if (!$force && !empty($cached['_checked']) && (time() - (int) $cached['_checked']) < $ttl) {
            return $cached;
        }
        try {
            $url = self::API_BASE . '/service?' . http_build_query(['service' => self::SERVICE, 'locale' => $locale]);
            $resp = HttpFactory::getHttp()->get($url, ['Accept' => 'application/json'], 10);
            if ($resp->code >= 200 && $resp->code < 300) {
                $data = json_decode((string) $resp->body, true);
                if (is_array($data)) {
                    $data['_checked'] = time();
                    Storage::write('paybox_service_' . $locale, $data);
                    return $data;
                }
            }
        } catch (\Throwable $e) {
        }
        return $cached;
    }

    public static function checkoutUrl(): string
    {
        $svc = self::serviceData(false);
        $base = (string) ($svc['checkout_url'] ?? $svc['url'] ?? '');
        if ($base === '' || !str_starts_with(strtolower($base), 'https://')) {
            return '';
        }
        $email = self::buyerEmail();
        $sep = str_contains($base, '?') ? '&' : '?';
        return $base . $sep . http_build_query(array_filter([
            'user_email' => $email,
            'readonly_user' => $email !== '' ? 'true' : null,
            'cancel_url' => rtrim(Uri::root(), '/') . '/administrator/index.php?option=com_uabackup',
        ]));
    }

    public static function privatUrl(): string
    {
        $svc = self::serviceData(false);
        if (empty($svc['privat_enabled'])) {
            return '';
        }
        $url = (string) ($svc['privat_url'] ?? '');
        return str_starts_with(strtolower($url), 'https://') ? $url : '';
    }

    public static function proPrice(): string
    {
        $svc = self::serviceData(false);
        return trim((string) ($svc['price'] ?? ''));
    }

    /** @return array<string, mixed> */
    public static function status(bool $force = false): array
    {
        $email = self::buyerEmail();
        $domain = self::siteDomain();
        $cached = Storage::read('paybox_status', []);
        $checked = (int) ($cached['checked'] ?? 0);
        $cacheMatches = hash_equals((string) ($cached['domain'] ?? ''), $domain)
            && strtolower((string) ($cached['email'] ?? '')) === $email;

        if (!$force && $cacheMatches && $checked > 0 && (time() - $checked) < 21600) {
            return $cached;
        }

        try {
            $resp = HttpFactory::getHttp()->post(
                self::API_BASE . '/license/status',
                ['service' => self::SERVICE, 'email' => $email, 'domain' => $domain],
                ['Accept' => 'application/json', 'User-Agent' => 'UA-Backup-Joomla/1.2.1'],
                10
            );
            $data = json_decode((string) $resp->body, true);
            if ($resp->code === 200 && is_array($data)) {
                $env = strtolower(trim((string) ($data['environment'] ?? 'production')));
                $isWhitelist = in_array($env, ['whitelist', 'allowlist'], true);
                $live = $isWhitelist || $env === '' || $env === '0' || in_array($env, ['production', 'live'], true);
                $valid = (!empty($data['valid']) || !empty($data['premium'])) && $live;
                $res = [
                    'valid' => $valid,
                    'status' => (string) ($data['state'] ?? $data['status'] ?? ($valid ? 'active' : 'free')),
                    'environment' => $env,
                    'email' => $email,
                    'domain' => $domain,
                    'checked' => time(),
                ];
                Storage::write('paybox_status', $res);
                return $res;
            }
        } catch (\Throwable $e) {
        }

        return $cacheMatches && !empty($cached['valid']) && $checked > 0 && (time() - $checked) <= 604800
            ? $cached
            : ['valid' => false, 'status' => 'free', 'email' => $email, 'domain' => $domain, 'checked' => time()];
    }

    public static function isPro(): bool
    {
        $c = Storage::read('paybox_status', []);
        return !empty($c['valid'])
            && hash_equals((string) ($c['domain'] ?? ''), self::siteDomain())
            && strtolower((string) ($c['email'] ?? '')) === self::buyerEmail()
            && (time() - (int) ($c['checked'] ?? 0)) <= 604800;
    }

    /** @return array<string, mixed> */
    public static function privatRequest(string $identity, string $email, string $crimea): array
    {
        try {
            $resp = HttpFactory::getHttp()->post(
                self::API_BASE . '/privat/request',
                json_encode(['service' => self::SERVICE, 'identity' => $identity, 'email' => $email, 'crimea' => $crimea]),
                ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                15
            );
            $data = json_decode((string) $resp->body, true);
            return is_array($data) ? $data : ['ok' => false, 'message' => 'Pay Box error'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}

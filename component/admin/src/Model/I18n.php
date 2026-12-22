<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Model;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

final class I18n
{
    public static function lang(): string
    {
        try {
            $tag = strtolower((string) Factory::getApplication()->getLanguage()->getTag());
        } catch (\Throwable $e) {
            $tag = 'en-gb';
        }
        return str_starts_with($tag, 'uk') ? 'uk' : 'en';
    }

    public static function isUk(): bool
    {
        return self::lang() === 'uk';
    }

    public static function t(string $key): string
    {
        $strings = [
            'title' => ['uk' => 'UA Backup PRO', 'en' => 'UA Backup PRO'],
            'subtitle' => [
                'uk' => 'Повний бекап Joomla (файли + БД в одному ZIP), відновлення та синхронізація PRO',
                'en' => 'Full Joomla backup (files + database in one ZIP), restore wizard & PRO sync',
            ],
            'tab_backups' => ['uk' => 'Резервні копії', 'en' => 'Backups'],
            'tab_restore' => ['uk' => 'Міграція / Відновлення', 'en' => 'Migrate / Restore'],
            'tab_sync' => ['uk' => 'Синхронізація (PRO)', 'en' => 'Sync (PRO)'],
            'tab_selftest' => ['uk' => 'Самотест', 'en' => 'Self-Test'],
            'tab_pro' => ['uk' => 'PRO і оновлення', 'en' => 'PRO & Updates'],
            'btn_create' => ['uk' => 'Створити повний бекап', 'en' => 'Create Full Backup'],
            'btn_download' => ['uk' => 'Скачати', 'en' => 'Download'],
            'btn_delete' => ['uk' => 'Видалити', 'en' => 'Delete'],
            'btn_selftest' => ['uk' => 'Запустити самотест бекапу', 'en' => 'Run Backup Self-Test'],
            'btn_verify_pay' => ['uk' => 'Перевірити оплату', 'en' => 'Verify Payment'],
            'btn_check_update' => ['uk' => 'Перевірити оновлення', 'en' => 'Check Updates'],
            'btn_buy_freemius' => ['uk' => 'Придбати PRO (Freemius)', 'en' => 'Buy PRO (Freemius)'],
            'pro_active' => ['uk' => 'PRO ліцензія активна для цього домену', 'en' => 'PRO license active for this domain'],
            'pro_free' => ['uk' => 'Активна редакція Free: до 5 збережених резервних копій. Видаляйте старі копії, щоб звільнити місце, або перейдіть на PRO для необмеженої кількості.', 'en' => 'Free edition: up to 5 stored backups. Delete older archives to free a slot, or upgrade to PRO for unlimited backups.'],
            'lang_badge' => ['uk' => 'Мова: Українська (авто)', 'en' => 'Language: English (auto for non-Ukrainian locales)'],
        ];
        $lang = self::lang();
        return $strings[$key][$lang] ?? $strings[$key]['en'] ?? $key;
    }
}

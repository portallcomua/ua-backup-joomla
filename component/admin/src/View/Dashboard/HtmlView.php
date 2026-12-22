<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\View\Dashboard;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseView;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Filter\InputFilter;
use UAServer\Component\UABackup\Administrator\Model\BackupEngine;
use UAServer\Component\UABackup\Administrator\Model\PayBoxLicense;
use UAServer\Component\UABackup\Administrator\Model\SyncModel;
use UAServer\Component\UABackup\Administrator\Model\Storage;
use UAServer\Component\UABackup\Administrator\Model\Updater;

final class HtmlView extends BaseView
{
    public array $backups = [];
    public int $freeBackupLimit = 5;
    public array $updateInfo = [];
    public bool $isPro = false;
    public string $checkoutUrl = '';
    public string $privatUrl = '';
    public string $proPrice = '';
    public string $projectAdHtml = '';
    public string $syncKey = '';

    private function loadProjectAd(): string
    {
        $cached = Storage::read('uapm_project_ad', []);
        if (!empty($cached['checked']) && (time() - (int) $cached['checked']) < 300) {
            return (string) ($cached['html'] ?? '');
        }
        $html = '';
        try {
            $response = HttpFactory::getHttp()->get(
                'https://uaserver.pp.ua/wp-json/uapm/v1/ad/ua-backup-joomla',
                ['Accept' => 'application/json'],
                6
            );
            if ($response->code >= 200 && $response->code < 300) {
                $payload = json_decode((string) $response->body, true);
                if (is_array($payload) && !empty($payload['active']) && isset($payload['html'])) {
                    $html = (string) InputFilter::getInstance()->clean((string) $payload['html'], 'html');
                }
            }
        } catch (\Throwable $e) {
        }
        Storage::write('uapm_project_ad', ['checked' => time(), 'html' => $html]);
        return $html;
    }

    /**
     * Repair the Joomla update-site association whenever the component dashboard opens.
     * This fixes older installations where the update site exists but is not linked to com_uabackup.
     */
    private function registerUpdateSite(): void
    {
        try {
            $db = Factory::getDbo();
            $name = 'UA Backup PRO Joomla';
            $url = 'https://raw.githubusercontent.com/portallcomua/ua-backup-joomla/main/update-manifest.xml';
            $query = $db->getQuery(true)
                ->select($db->quoteName('update_site_id'))
                ->from($db->quoteName('#__update_sites'))
                ->where($db->quoteName('location') . ' = ' . $db->quote($url));
            $siteId = (int) $db->setQuery($query)->loadResult();

            if ($siteId <= 0) {
                $query = $db->getQuery(true)
                    ->select($db->quoteName('update_site_id'))
                    ->from($db->quoteName('#__update_sites'))
                    ->where($db->quoteName('name') . ' = ' . $db->quote($name));
                $siteId = (int) $db->setQuery($query)->loadResult();
            }

            if ($siteId <= 0) {
                $site = (object) [
                    'name' => $name,
                    'type' => 'extension',
                    'location' => $url,
                    'enabled' => 1,
                    'last_check_timestamp' => 0,
                    'extra_query' => '',
                ];
                $db->insertObject('#__update_sites', $site, 'update_site_id');
                $siteId = (int) $site->update_site_id;
            } else {
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__update_sites'))
                    ->set($db->quoteName('name') . ' = ' . $db->quote($name))
                    ->set($db->quoteName('location') . ' = ' . $db->quote($url))
                    ->set($db->quoteName('enabled') . ' = 1')
                    ->where($db->quoteName('update_site_id') . ' = ' . $siteId);
                $db->setQuery($query)->execute();
            }

            $query = $db->getQuery(true)
                ->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_uabackup'));
            $extensionId = (int) $db->setQuery($query)->loadResult();

            if ($extensionId > 0) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__update_sites_extensions'))
                    ->where($db->quoteName('update_site_id') . ' = ' . $siteId)
                    ->where($db->quoteName('extension_id') . ' = ' . $extensionId);
                if ((int) $db->setQuery($query)->loadResult() === 0) {
                    $db->insertObject('#__update_sites_extensions', (object) [
                        'update_site_id' => $siteId,
                        'extension_id' => $extensionId,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            error_log('[UA Backup PRO] Dashboard update-site repair failed: ' . $e->getMessage());
        }
    }

    public function display($tpl = null): void
    {
        $this->registerUpdateSite();
        $this->backups = BackupEngine::listBackups();
        $this->updateInfo = Updater::check(false);
        // Refresh the cached Pay Box entitlement on the first dashboard visit too,
        // so a completed Freemius payment is reflected without requiring a manual click.
        PayBoxLicense::status(false);
        $this->isPro = PayBoxLicense::isPro();
        $this->checkoutUrl = PayBoxLicense::checkoutUrl();
        $this->privatUrl = PayBoxLicense::privatUrl();
        $this->proPrice = PayBoxLicense::proPrice();
        $this->syncKey = SyncModel::ensureKey();
        $this->projectAdHtml = $this->loadProjectAd();
        parent::display($tpl);
    }
}

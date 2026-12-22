<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\View\Dashboard;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseView;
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

    public function display($tpl = null): void
    {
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

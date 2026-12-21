<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\View\Dashboard;

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView as BaseView;
use UAServer\Component\UABackup\Administrator\Model\BackupEngine;
use UAServer\Component\UABackup\Administrator\Model\PayBoxLicense;
use UAServer\Component\UABackup\Administrator\Model\SyncModel;
use UAServer\Component\UABackup\Administrator\Model\Updater;

final class HtmlView extends BaseView
{
    public array $backups = [];
    public array $updateInfo = [];
    public bool $isPro = false;
    public string $checkoutUrl = '';
    public string $privatUrl = '';
    public string $proPrice = '';
    public string $syncKey = '';

    public function display($tpl = null): void
    {
        $this->backups = BackupEngine::listBackups();
        $this->updateInfo = Updater::check(false);
        $this->isPro = PayBoxLicense::isPro();
        $this->checkoutUrl = PayBoxLicense::checkoutUrl();
        $this->privatUrl = PayBoxLicense::privatUrl();
        $this->proPrice = PayBoxLicense::proPrice();
        $this->syncKey = SyncModel::ensureKey();
        parent::display($tpl);
    }
}

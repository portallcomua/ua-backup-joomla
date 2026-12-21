<?php
declare(strict_types=1);

namespace UAServer\Component\UABackup\Administrator\Controller;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use UAServer\Component\UABackup\Administrator\Model\BackupEngine;
use UAServer\Component\UABackup\Administrator\Model\PayBoxLicense;
use UAServer\Component\UABackup\Administrator\Model\SyncModel;
use UAServer\Component\UABackup\Administrator\Model\Updater;

class DisplayController extends BaseController
{
    protected $default_view = 'dashboard';

    private function auth(): void
    {
        $user = Factory::getApplication()->getIdentity();
        if ($user === null || !$user->authorise('core.admin', 'com_uabackup')) {
            throw new \RuntimeException('Forbidden', 403);
        }
    }

    private function out($data, bool $error = false, ?string $message = null): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        if ($message === null && $error && is_string($data)) {
            $message = $data;
        }
        echo new JsonResponse($data, $message, $error);
        $app->close();
    }

    private function token(): void
    {
        if (!Session::checkToken('post')) {
            $this->out('Invalid CSRF token', true);
        }
    }

    public function display($cachable = false, $urlparams = [])
    {
        $this->auth();
        parent::display($cachable, $urlparams);
        return $this;
    }

    public function backupStart(): void
    {
        $this->auth();
        $this->token();
        try {
            $this->out(BackupEngine::startBackup());
        } catch (\Throwable $e) {
            $this->out($e->getMessage(), true);
        }
    }

    public function backupStep(): void
    {
        $this->auth();
        $this->token();
        try {
            $runId = Factory::getApplication()->getInput()->post->getString('run_id', '');
            $this->out(BackupEngine::stepBackup($runId));
        } catch (\Throwable $e) {
            $this->out($e->getMessage(), true);
        }
    }

    public function backupCancel(): void
    {
        $this->auth();
        $this->token();
        try {
            $runId = Factory::getApplication()->getInput()->post->getString('run_id', '');
            $this->out(BackupEngine::cancelBackup($runId));
        } catch (\Throwable $e) {
            $this->out($e->getMessage(), true);
        }
    }

    public function createBackup(): void
    {
        $this->backupStart();
    }

    public function deleteBackup(): void
    {
        $this->auth();
        $this->token();
        try {
            BackupEngine::delete(Factory::getApplication()->getInput()->post->getString('name', ''));
            $this->out(['ok' => true]);
        } catch (\Throwable $e) {
            $this->out($e->getMessage(), true);
        }
    }

    public function download(): void
    {
        try {
            $this->auth();
            if (!Session::checkToken('get')) {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Invalid CSRF token.';
                exit;
            }
            $name = Factory::getApplication()->getInput()->getString('name', '');
            $path = BackupEngine::resolveArchivePath($name);
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            http_response_code($code === 403 ? 403 : 404);
            header('Content-Type: text/plain; charset=utf-8');
            echo $e->getMessage();
            exit;
        }

        clearstatcache(true, $path);
        $size = @filesize($path);
        $fp = @fopen($path, 'rb');
        if ($fp === false || $size === false) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Cannot open backup archive for reading.';
            exit;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', 'Off');
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $maxLevels = ob_get_level();
        while ($maxLevels-- > 0 && ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }

        $safeName = basename($path);
        if (!headers_sent()) {
            if (function_exists('header_remove')) {
                @header_remove('Content-Encoding');
                @header_remove('Content-Length');
                @header_remove('Content-Type');
                @header_remove('Cache-Control');
                @header_remove('Pragma');
            }
            http_response_code(200);
            header('Content-Description: File Transfer');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $safeName . '"');
            header('Content-Transfer-Encoding: binary');
            header('Content-Encoding: identity');
            header('X-Content-Type-Options: nosniff');
            header('X-Accel-Buffering: no');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
            header('Content-Length: ' . sprintf('%.0f', (float) $size));
        }

        $chunkSize = 1048576; // 1 MB chunks to avoid memory_limit / Apache proxy 500
        while (!feof($fp)) {
            $buffer = fread($fp, $chunkSize);
            if ($buffer === false) {
                break;
            }
            echo $buffer;
            flush();
            if (connection_aborted() === 1) {
                break;
            }
        }
        fclose($fp);
        exit;
    }

    public function runSelfTest(): void
    {
        $this->auth();
        $this->token();
        $this->out(BackupEngine::runSelfTest());
    }

    public function checkUpdate(): void
    {
        $this->auth();
        $this->token();
        $this->out(Updater::check(true));
    }

    public function checkLicense(): void
    {
        $this->auth();
        $this->token();
        $this->out(['license' => PayBoxLicense::status(true), 'checkout_url' => PayBoxLicense::checkoutUrl()]);
    }

    public function regenSyncKey(): void
    {
        $this->auth();
        $this->token();
        $this->out(['key' => SyncModel::regenerateKey()]);
    }
}

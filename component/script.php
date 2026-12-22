<?php
declare(strict_types=1);

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

class com_uabackupInstallerScript
{
    public function postflight(string $type, $parent): void
    {
        if ($type === 'uninstall') {
            return;
        }

        try {
            $container = Factory::getContainer();
            $db = $container->has(DatabaseInterface::class)
                ? $container->get(DatabaseInterface::class)
                : Factory::getDbo();

            $name = 'UA Backup PRO Joomla';
            $url = 'https://raw.githubusercontent.com/portallcomua/ua-backup-joomla/main/update-manifest.xml';

            $query = $db->getQuery(true)
                ->select($db->quoteName('update_site_id'))
                ->from($db->quoteName('#__update_sites'))
                ->where($db->quoteName('name') . ' = ' . $db->quote($name));
            $siteId = (int) $db->setQuery($query)->loadResult();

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

            $psr4Cache = JPATH_ADMINISTRATOR . '/cache/autoload_psr4.php';
            if (is_file($psr4Cache)) {
                @unlink($psr4Cache);
            }
        } catch (\Throwable $e) {
            // Keep installation safe, but leave a diagnostic in the PHP/Joomla error log.
            error_log('[UA Backup PRO] Update-site registration failed: ' . $e->getMessage());
        }
    }
}

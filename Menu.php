<?php

namespace Piwik\Plugins\SitePortableBackup;

use Piwik\Menu\MenuAdmin;
use Piwik\Piwik;

/**
 * Diese Klasse fügt das Plugin zum Admin-Menü hinzu
 */
class Menu extends \Piwik\Plugin\Menu
{
    /**
     * Fügt Menü-Einträge zum Admin-Bereich hinzu
     */
    public function configureAdminMenu(MenuAdmin $menu)
    {
        // Prüfen ob User Admin-Rechte für mindestens eine Site hat
        if (Piwik::isUserHasSomeAdminAccess()) {
            $menu->addPlatformItem(
                'Site Backup',                              // Menü-Text
                $this->urlForAction('index'),               // Link zur index-Action
                $order = 30,                                // Position im Menü (20=höher, 40=niedriger)
                $tooltip = 'Export and import site data'   // Tooltip beim Hover
            );
        }
    }
}
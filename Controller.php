<?php

namespace Piwik\Plugins\SitePortableBackup;

use Piwik\Plugin\Controller as BaseController;
use Piwik\View;
use Piwik\Piwik;
use Piwik\Common;
use Piwik\Notification;
use Piwik\Nonce;

class Controller extends BaseController
{
    public function index()
    {
        Piwik::checkUserHasSomeAdminAccess();
        
        $view = new View('@SitePortableBackup/index');
        $this->setGeneralVariablesView($view);
        
        // Nonces für CSRF-Schutz generieren und an View übergeben
        $view->nonce = Nonce::getNonce('SitePortableBackup.index'); // Für Export-Formular
        $view->importNonce = Nonce::getNonce('SitePortableBackup.import'); // Für Import-Formular
        
        // Liste der Webseiten holen, auf die der User Zugriff hat
        $view->sites = \Piwik\API\Request::processRequest('SitesManager.getSitesWithAdminAccess', []);
        
        return $view->render();
    }

    public function export()
    {
        // CSRF Token prüfen (Sicherheit)
        $nonce = Common::getRequestVar('nonce', null, 'string');
        if (!$nonce || !Nonce::verifyNonce('SitePortableBackup.index', $nonce)) {
            throw new \Exception('Invalid security token. Please refresh the page and try again.');
        }

        $idSite = Common::getRequestVar('idSite', 0, 'int');

        // Prüfen ob User Admin-Rechte für diese Site hat
        Piwik::checkUserHasAdminAccess($idSite);

        try {
            $manager = new BackupManager();
            $manager->streamExport($idSite);
        } catch (\Exception $e) {
            // Auch bei Fehlern JSONL-Format beibehalten, damit die Datei nicht korrupt wird
            // Prüfe ob Header bereits gesendet wurden
            if (!headers_sent()) {
                header('Content-Type: application/x-ndjson');
            }
            echo json_encode([
                'type' => 'error',
                'message' => 'Export fehlgeschlagen: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            exit;
        }
    }

    public function import()
    {
        Piwik::checkUserHasSuperUserAccess();
        
        // Verwende das index-Template, da Export und Import auf derselben Seite sind
        $view = new View('@SitePortableBackup/index');
        $this->setGeneralVariablesView($view);
        
        // Nonces für CSRF-Schutz generieren und an View übergeben
        $view->nonce = Nonce::getNonce('SitePortableBackup.index'); // Für Export-Formular
        $view->importNonce = Nonce::getNonce('SitePortableBackup.import'); // Für Import-Formular
        
        $view->sites = \Piwik\API\Request::processRequest('SitesManager.getSitesWithAdminAccess', []);
        return $view->render();
    }

    public function processImport()
    {
        // CSRF Token prüfen
        $nonce = Common::getRequestVar('nonce', null, 'string');
        if (!$nonce || !Nonce::verifyNonce('SitePortableBackup.import', $nonce)) {
            throw new \Exception('Invalid security token. Please refresh the page and try again.');
        }

        // Superuser-Rechte erforderlich für Import
        Piwik::checkUserHasSuperUserAccess();

        if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
            $notification = new Notification('Keine Datei hochgeladen oder Upload-Fehler');
            $notification->context = Notification::CONTEXT_ERROR;
            Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
            $this->redirectToIndex('SitePortableBackup', 'import');
            return;
        }

        $createNew = Common::getRequestVar('createNew', 0, 'int');
        
        // targetIdSite ist nur erforderlich, wenn createNew=0
        $targetIdSite = null;
        if (!$createNew) {
            // Nur wenn nicht "neue Site erstellen", dann targetIdSite aus Request holen
            if (isset($_POST['targetIdSite']) && $_POST['targetIdSite'] !== '') {
                $targetIdSite = Common::getRequestVar('targetIdSite', 0, 'int');
            }
            
            if (!$targetIdSite) {
                $notification = new Notification('Bitte wählen Sie eine Ziel-Site oder erstellen Sie eine neue');
                $notification->context = Notification::CONTEXT_ERROR;
                Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
                $this->redirectToIndex('SitePortableBackup', 'import');
                return;
            }
        }

        try {
            $tmpFile = $_FILES['backup_file']['tmp_name'];
            $manager = new BackupManager();
            
            $newIdSite = $manager->importBackup($tmpFile, $createNew ? null : $targetIdSite);

            $notification = new Notification(
                'Import erfolgreich abgeschlossen! Site-ID: ' . $newIdSite . 
                ' WICHTIG: Die Statistiken werden erst nach dem Neuberechnen der Archive angezeigt. ' .
                'Gehen Sie zu Einstellungen > System > Archiving oder warten Sie auf den Cron-Job.'
            );
            $notification->context = Notification::CONTEXT_SUCCESS;
            Notification\Manager::notify('SitePortableBackup_ImportSuccess', $notification);
            
        } catch (\Exception $e) {
            $notification = new Notification('Import fehlgeschlagen: ' . $e->getMessage());
            $notification->context = Notification::CONTEXT_ERROR;
            Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
        }

        $this->redirectToIndex('SitePortableBackup', 'import');
    }
}
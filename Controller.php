<?php

namespace Piwik\Plugins\SitePortableBackup;

use Piwik\Plugin\Controller as BaseController;
use Piwik\View;
use Piwik\Piwik;
use Piwik\Common;
use Piwik\Notification;
use Piwik\Nonce;
use Piwik\Log;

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
            $dateFrom = isset($_POST['dateFrom']) ? trim((string) $_POST['dateFrom']) : '';
            $dateTo = isset($_POST['dateTo']) ? trim((string) $_POST['dateTo']) : '';
            $manager->streamExport($idSite, array(
                'from' => $dateFrom,
                'to' => $dateTo,
                'compress' => !empty($_POST['compress'])
            ));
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
        $logger = Log::getInstance();
        
        try {
            $logger->info('[SitePortableBackup] processImport gestartet');
            
            // CSRF Token prüfen
            $nonce = Common::getRequestVar('nonce', null, 'string');
            $logger->info('[SitePortableBackup] Nonce erhalten: ' . ($nonce ? 'ja' : 'nein'));
            
            if (!$nonce || !Nonce::verifyNonce('SitePortableBackup.import', $nonce)) {
                $logger->error('[SitePortableBackup] CSRF-Token ungültig');
                throw new \Exception('Invalid security token. Please refresh the page and try again.');
            }

            // Superuser-Rechte erforderlich für Import
            $logger->info('[SitePortableBackup] Prüfe Superuser-Rechte');
            Piwik::checkUserHasSuperUserAccess();
            $logger->info('[SitePortableBackup] Superuser-Rechte OK');

            if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
                $errorCode = isset($_FILES['backup_file']['error']) ? $_FILES['backup_file']['error'] : 'DATEI_NICHT_GESETZT';
                $logger->error('[SitePortableBackup] Upload-Fehler: ' . $errorCode);
                $notification = new Notification('Keine Datei hochgeladen oder Upload-Fehler (Code: ' . $errorCode . ')');
                $notification->context = Notification::CONTEXT_ERROR;
                Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
                $this->redirectToIndex('SitePortableBackup', 'import');
                return;
            }

            $logger->info('[SitePortableBackup] Datei-Upload OK: ' . $_FILES['backup_file']['name'] . ' (' . $_FILES['backup_file']['size'] . ' Bytes)');

            $createNew = Common::getRequestVar('createNew', 0, 'int');
            $logger->info('[SitePortableBackup] createNew: ' . $createNew);
            
            // targetIdSite ist nur erforderlich, wenn createNew=0
            $targetIdSite = null;
            if (!$createNew) {
                // Nur wenn nicht "neue Site erstellen", dann targetIdSite aus Request holen
                if (isset($_POST['targetIdSite']) && $_POST['targetIdSite'] !== '') {
                    $targetIdSite = Common::getRequestVar('targetIdSite', 0, 'int');
                }
                
                $logger->info('[SitePortableBackup] targetIdSite: ' . ($targetIdSite ?: 'nicht gesetzt'));
                
                if (!$targetIdSite) {
                    $logger->error('[SitePortableBackup] targetIdSite fehlt');
                    $notification = new Notification('Bitte wählen Sie eine Ziel-Site oder erstellen Sie eine neue');
                    $notification->context = Notification::CONTEXT_ERROR;
                    Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
                    $this->redirectToIndex('SitePortableBackup', 'import');
                    return;
                }
            }

            $tmpFile = $_FILES['backup_file']['tmp_name'];
            $logger->info('[SitePortableBackup] Temp-Datei: ' . $tmpFile);
            $logger->info('[SitePortableBackup] Datei existiert: ' . (file_exists($tmpFile) ? 'ja' : 'nein'));
            $logger->info('[SitePortableBackup] Datei lesbar: ' . (is_readable($tmpFile) ? 'ja' : 'nein'));
            
            if (!file_exists($tmpFile)) {
                throw new \Exception('Temporäre Datei nicht gefunden: ' . $tmpFile);
            }
            
            if (!is_readable($tmpFile)) {
                throw new \Exception('Temporäre Datei nicht lesbar: ' . $tmpFile);
            }
            
            $manager = new BackupManager();
            $logger->info('[SitePortableBackup] BackupManager erstellt, starte importBackup');
            
            $newIdSite = $manager->importBackup($tmpFile, $createNew ? null : $targetIdSite);
            
            $logger->info('[SitePortableBackup] Import erfolgreich abgeschlossen, neue Site-ID: ' . $newIdSite);

            $notification = new Notification(
                'Import erfolgreich abgeschlossen! Site-ID: ' . $newIdSite . 
                ' WICHTIG: Die Statistiken werden erst nach dem Neuberechnen der Archive angezeigt. ' .
                'Gehen Sie zu Einstellungen > System > Archiving oder warten Sie auf den Cron-Job.'
            );
            $notification->context = Notification::CONTEXT_SUCCESS;
            Notification\Manager::notify('SitePortableBackup_ImportSuccess', $notification);
            
        } catch (\Exception $e) {
            $errorMsg = 'Import fehlgeschlagen: ' . $e->getMessage();
            $logger->error('[SitePortableBackup] Exception: ' . $errorMsg);
            $logger->error('[SitePortableBackup] Stack Trace: ' . $e->getTraceAsString());
            $logger->error('[SitePortableBackup] File: ' . $e->getFile() . ' Line: ' . $e->getLine());
            
            // Auch in PHP Error Log schreiben
            error_log('[SitePortableBackup] ERROR: ' . $errorMsg);
            error_log('[SitePortableBackup] Stack Trace: ' . $e->getTraceAsString());
            
            $notification = new Notification($errorMsg);
            $notification->context = Notification::CONTEXT_ERROR;
            Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
        } catch (\Error $e) {
            // PHP 7+ Fatal Errors abfangen
            $errorMsg = 'Fataler Fehler: ' . $e->getMessage();
            $logger->error('[SitePortableBackup] Fatal Error: ' . $errorMsg);
            $logger->error('[SitePortableBackup] Stack Trace: ' . $e->getTraceAsString());
            error_log('[SitePortableBackup] FATAL ERROR: ' . $errorMsg);
            
            $notification = new Notification($errorMsg);
            $notification->context = Notification::CONTEXT_ERROR;
            Notification\Manager::notify('SitePortableBackup_ImportError', $notification);
        }

        $this->redirectToIndex('SitePortableBackup', 'import');
    }
}

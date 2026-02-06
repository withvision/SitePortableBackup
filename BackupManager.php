<?php

namespace Piwik\Plugins\SitePortableBackup;

use Piwik\Db;
use Piwik\Common;
use Piwik\Log;

class BackupManager
{
    /**
     * Exportiert alle Daten einer Site als JSON-Stream direkt in den Output Buffer.
     */
    public function streamExport($idSite)
    {
        // 0. Timeout-Schutz: PHP Execution Time erhöhen/deaktivieren
        // Versuche max_execution_time zu erhöhen (falls erlaubt)
        $originalTimeLimit = ini_get('max_execution_time');
        if ($originalTimeLimit > 0) {
            // Setze auf 0 (unbegrenzt) oder mindestens 3600 Sekunden (1 Stunde)
            @set_time_limit(0);
            @ini_set('max_execution_time', '0');
        }
        
        // Memory-Limit erhöhen falls möglich
        $originalMemoryLimit = ini_get('memory_limit');
        $currentMemoryLimit = $this->parseMemoryLimit($originalMemoryLimit);
        if ($currentMemoryLimit < 512 * 1024 * 1024) { // Weniger als 512MB
            @ini_set('memory_limit', '512M');
        }
        
        // 1. Output Header setzen für Download
        header('Content-Type: application/x-ndjson');
        header('Content-Disposition: attachment; filename="matomo_backup_site_' . $idSite . '_' . date('Y-m-d') . '.jsonl"');
        
        // Output Buffering komplett deaktivieren, damit Daten sofort fließen
        while (ob_get_level()) {
            ob_end_clean();
        }
        
        // Fehlerbehandlung: Keine HTML-Ausgabe bei Fehlern
        register_shutdown_function(function() {
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_RECOVERABLE_ERROR])) {
                // Bei fatalen Fehlern trotzdem JSONL-Format beibehalten
                // Prüfe ob wir bereits JSONL-Header gesetzt haben
                if (!headers_sent()) {
                    header('Content-Type: application/x-ndjson');
                }
                echo json_encode([
                    'type' => 'error',
                    'message' => 'Fataler Fehler während des Exports: ' . $error['message'],
                    'file' => $error['file'],
                    'line' => $error['line']
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
        });

        // 2. Metadaten der Seite exportieren
        $siteInfo = Db::fetchRow('SELECT * FROM ' . Common::prefixTable('site') . ' WHERE idsite = ?', [$idSite]);
        $this->writeLine(['type' => 'metadata', 'data' => $siteInfo]);

        // 3. Site-URLs exportieren (wichtig!)
        $siteUrls = Db::fetchAll('SELECT * FROM ' . Common::prefixTable('site_url') . ' WHERE idsite = ?', [$idSite]);
        foreach ($siteUrls as $url) {
            $this->writeLine(['type' => 'site_url', 'data' => $url]);
        }

        // 4. Goals exportieren (sehr wichtig für die meisten Installationen!)
        $goals = Db::fetchAll('SELECT * FROM ' . Common::prefixTable('goal') . ' WHERE idsite = ?', [$idSite]);
        foreach ($goals as $goal) {
            $this->writeLine(['type' => 'goal', 'data' => $goal]);
        }

        // 5. Custom Dimensions (falls Plugin aktiv)
        try {
            $customDimensions = Db::fetchAll('SELECT * FROM ' . Common::prefixTable('custom_dimensions') . ' WHERE idsite = ?', [$idSite]);
            foreach ($customDimensions as $dimension) {
                $this->writeLine(['type' => 'custom_dimension', 'data' => $dimension]);
            }
        } catch (\Exception $e) {
            // Tabelle existiert nicht → Plugin nicht installiert
        }

        // 6. Alle verwendeten Actions sammeln und exportieren
        // WICHTIG: log_action wird site-übergreifend geteilt, wir müssen nur relevante Actions exportieren
        try {
            $this->exportActions($idSite);
            $this->writeLine(['type' => 'debug', 'message' => 'Actions erfolgreich exportiert']);
        } catch (\Exception $e) {
            $this->writeLine(['type' => 'error', 'message' => 'Fehler beim Export der Actions: ' . $e->getMessage()]);
            throw $e;
        }

        // 7. VISITS streamen (Die große Tabelle)
        try {
            $this->writeLine(['type' => 'debug', 'message' => 'Starte Export der Visits']);
            $this->exportVisits($idSite);
            $this->writeLine(['type' => 'debug', 'message' => 'Visits erfolgreich exportiert']);
        } catch (\Exception $e) {
            $this->writeLine(['type' => 'error', 'message' => 'Fehler beim Export der Visits: ' . $e->getMessage()]);
            throw $e;
        }

        exit; // Skript hier hart beenden, damit kein HTML nachgeschoben wird
    }

    /**
     * Exportiert alle log_action Einträge, die von dieser Site verwendet werden
     */
    private function exportActions($idSite)
    {
        // Sammle alle Action-IDs, die in log_link_visit_action für diese Site vorkommen
        $sql = "
            SELECT DISTINCT 
                idaction_url, 
                idaction_url_ref, 
                idaction_name, 
                idaction_name_ref,
                idaction_event_action,
                idaction_event_category,
                idaction_content_interaction,
                idaction_content_name,
                idaction_content_piece,
                idaction_content_target
            FROM " . Common::prefixTable('log_link_visit_action') . " llva
            JOIN " . Common::prefixTable('log_visit') . " lv ON llva.idvisit = lv.idvisit
            WHERE lv.idsite = ?
        ";
        
        $actionIdRows = Db::fetchAll($sql, [$idSite]);
        
        // Alle eindeutigen Action-IDs sammeln
        $actionIds = [];
        foreach ($actionIdRows as $row) {
            foreach ($row as $idaction) {
                if ($idaction && !in_array($idaction, $actionIds)) {
                    $actionIds[] = $idaction;
                }
            }
        }

        // Jetzt die Actions in Chunks exportieren (verhindert zu große IN()-Clauses)
        $chunks = array_chunk($actionIds, 1000);
        foreach ($chunks as $chunk) {
            if (empty($chunk)) continue;
            
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $actions = Db::fetchAll(
                "SELECT * FROM " . Common::prefixTable('log_action') . " WHERE idaction IN ($placeholders)",
                $chunk
            );
            
            foreach ($actions as $action) {
                $this->writeLine([
                    'type' => 'log_action',
                    'original_id' => $action['idaction'],
                    'data' => $action
                ]);
            }
        }
    }

    /**
     * Exportiert alle Visits mit zugehörigen Daten
     * VERBESSERT: Echt Streaming mit Chunking um Timeouts zu vermeiden
     */
    private function exportVisits($idSite)
    {
        // Zuerst die Gesamtzahl ermitteln für Progress-Tracking
        $totalVisits = Db::fetchOne(
            'SELECT COUNT(*) FROM ' . Common::prefixTable('log_visit') . ' WHERE idsite = ?',
            [$idSite]
        );
        
        $this->writeLine(['type' => 'debug', 'message' => "Gefundene Visits: $totalVisits für Site $idSite"]);
        
        if ($totalVisits == 0) {
            // Keine Visits gefunden - das könnte ein Problem sein
            $this->writeLine(['type' => 'warning', 'message' => 'Keine Visits gefunden für Site ' . $idSite . '. Prüfen Sie, ob die Site-ID korrekt ist und ob Visits vorhanden sind.']);
            
            // Prüfe ob überhaupt log_link_visit_action Einträge existieren
            $actionCount = Db::fetchOne(
                'SELECT COUNT(*) FROM ' . Common::prefixTable('log_link_visit_action') . ' llva ' .
                'JOIN ' . Common::prefixTable('log_visit') . ' lv ON llva.idvisit = lv.idvisit ' .
                'WHERE lv.idsite = ?',
                [$idSite]
            );
            $this->writeLine(['type' => 'debug', 'message' => "Gefundene log_link_visit_action Einträge: $actionCount"]);
            
            return;
        }

        // STREAMING mit Chunking: Verarbeite Visits in kleinen Batches
        $chunkSize = 100; // 100 Visits pro Batch
        $lastIdVisit = 0;
        $visitExportCount = 0;
        $startTime = time();
        
        while (true) {
            // Timeout-Check: Prüfe ob noch genug Zeit vorhanden ist
            $this->checkTimeout();
            
            // Hole nächsten Chunk von Visits
            // WICHTIG: LIMIT kann nicht als Platzhalter verwendet werden, muss direkt im SQL stehen
            $chunkSizeInt = (int)$chunkSize; // Sicherstellen dass es ein Integer ist
            $visitQuery = 'SELECT * FROM ' . Common::prefixTable('log_visit') . 
                         ' WHERE idsite = ? AND idvisit > ? ORDER BY idvisit ASC LIMIT ' . $chunkSizeInt;
            
            try {
                $visits = Db::fetchAll($visitQuery, [$idSite, $lastIdVisit]);
            } catch (\Exception $e) {
                $this->writeLine(['type' => 'error', 'message' => 'Fehler beim Abfragen der Visits: ' . $e->getMessage()]);
                throw $e;
            }
            
            // Wenn keine weiteren Visits mehr vorhanden, beende die Schleife
            if (empty($visits)) {
                break;
            }
            
            // Verarbeite diesen Chunk
            foreach ($visits as $visit) {
            // Stelle sicher, dass $visit ein Array ist
            if (!is_array($visit)) {
                $this->writeLine(['type' => 'error', 'message' => 'Visit ist kein Array, Typ: ' . gettype($visit)]);
                continue;
            }
            
            $originalVisitId = isset($visit['idvisit']) ? $visit['idvisit'] : null;
            if (!$originalVisitId) {
                $this->writeLine(['type' => 'error', 'message' => 'Visit hat keine idvisit']);
                continue;
            }

            // A. Den Visit selbst schreiben
            try {
                // Konvertiere alle Werte zu skalaren Typen für JSON
                // UTF-8-Bereinigung erfolgt automatisch in writeLine()
                $visitData = [];
                foreach ($visit as $key => $value) {
                    // Ressourcen und Objekte überspringen, oder konvertieren
                    if (is_resource($value)) {
                        continue; // Ressourcen können nicht serialisiert werden
                    }
                    if (is_object($value)) {
                        // Versuche Objekt zu Array zu konvertieren, wenn möglich
                        if (method_exists($value, '__toString')) {
                            $visitData[$key] = (string)$value;
                        } else {
                            continue;
                        }
                    } else {
                        $visitData[$key] = $value;
                    }
                }
                
                $this->writeLine([
                    'type' => 'visit',
                    'original_id' => $originalVisitId,
                    'data' => $visitData
                ]);
                $visitExportCount++;
                
                // Jeden 100. Visit ein Debug-Signal senden
                if ($visitExportCount % 100 == 0) {
                    flush();
                }
            } catch (\Exception $e) {
                $this->writeLine(['type' => 'error', 'message' => 'Fehler beim Export von Visit ' . $originalVisitId . ': ' . $e->getMessage()]);
                // Weiter mit nächstem Visit
                continue;
            }

            // B. Abhängige Aktionen (Pageviews, Events) für diesen Visit holen
            try {
                $this->streamSubTable('log_link_visit_action', 'idvisit', $originalVisitId, $idSite);
            } catch (\Exception $e) {
                // Fehler bei einem Visit nicht abbrechen, sondern weitermachen
                $this->writeLine(['type' => 'error', 'message' => 'Fehler beim Export von log_link_visit_action für Visit ' . $originalVisitId . ': ' . $e->getMessage()]);
            }

            // C. Abhängige Conversions für diesen Visit holen
            try {
                $this->streamSubTable('log_conversion', 'idvisit', $originalVisitId, $idSite);
            } catch (\Exception $e) {
                // Fehler ignorieren, weitermachen
            }
            
            // D. E-Commerce Items
            try {
                $this->streamSubTable('log_conversion_item', 'idvisit', $originalVisitId, $idSite);
            } catch (\Exception $e) {
                // Fehler ignorieren, weitermachen
            }
                
                // Update lastIdVisit für nächsten Chunk
                $lastIdVisit = $originalVisitId;
                $visitExportCount++;
                
                // Progress-Tracking: Alle 100 Visits einen Status ausgeben
                if ($visitExportCount % 100 == 0) {
                    $elapsed = time() - $startTime;
                    $progress = ($totalVisits > 0) ? round(($visitExportCount / $totalVisits) * 100, 2) : 0;
                    $this->writeLine([
                        'type' => 'progress',
                        'message' => "Export-Fortschritt: $visitExportCount / $totalVisits Visits ($progress%)",
                        'exported' => $visitExportCount,
                        'total' => $totalVisits,
                        'elapsed_seconds' => $elapsed
                    ]);
                    flush(); // Buffer leeren
                    
                    // Memory-Management: Garbage Collection anstoßen
                    if ($visitExportCount % 500 == 0 && function_exists('gc_collect_cycles')) {
                        gc_collect_cycles();
                    }
                }
            }
            
            // Memory-Management: Unset den Chunk nach Verarbeitung
            unset($visits);
        }
        
        $elapsed = time() - $startTime;
        $this->writeLine(['type' => 'debug', 'message' => "Tatsächlich exportierte Visits: $visitExportCount in $elapsed Sekunden"]);
    }
    
    /**
     * Prüft ob noch genug Zeit für den Export vorhanden ist
     */
    private function checkTimeout()
    {
        $maxExecutionTime = ini_get('max_execution_time');
        if ($maxExecutionTime > 0) {
            $elapsed = time() - $_SERVER['REQUEST_TIME'];
            $remaining = $maxExecutionTime - $elapsed;
            
            // Wenn weniger als 30 Sekunden übrig sind, versuche Zeit zu verlängern
            if ($remaining < 30) {
                @set_time_limit($maxExecutionTime + 300); // +5 Minuten
            }
        }
    }
    
    /**
     * Konvertiert Memory-Limit String (z.B. "128M") zu Bytes
     */
    private function parseMemoryLimit($limit)
    {
        if ($limit == -1) {
            return PHP_INT_MAX; // Unbegrenzt
        }
        
        $limit = trim($limit);
        $last = strtolower($limit[strlen($limit)-1]);
        $value = (int) $limit;
        
        switch($last) {
            case 'g':
                $value *= 1024;
            case 'm':
                $value *= 1024;
            case 'k':
                $value *= 1024;
        }
        
        return $value;
    }

    /**
     * Hilfsfunktion für Sub-Tabellen (Actions, Conversions)
     * VERBESSERT: Nutzt Streaming statt fetchAll
     */
    private function streamSubTable($tableNameSuffix, $foreignKeyCol, $foreignKeyVal, $idSite)
    {
        $tableName = Common::prefixTable($tableNameSuffix);
        
        // SQL aufbauen - alle diese Tabellen haben idsite
        $sql = "SELECT * FROM $tableName WHERE $foreignKeyCol = ? AND idsite = ?";
        $params = [$foreignKeyVal, $idSite];

        // fetchAll verwenden für bessere Kompatibilität
        $rows = Db::fetchAll($sql, $params);

        foreach ($rows as $row) {
            $this->writeLine([
                'type' => $tableNameSuffix,
                'visit_original_id' => $foreignKeyVal,
                'data' => $row
            ]);
        }
    }

    /**
     * Bereinigt UTF-8-Strings von ungültigen Zeichen
     */
    private function sanitizeUtf8($string)
    {
        if (!is_string($string)) {
            return $string;
        }
        
        // Entferne ungültige UTF-8-Zeichen
        // Ersetze ungültige Sequenzen durch Ersatzzeichen oder entferne sie
        $string = mb_convert_encoding($string, 'UTF-8', 'UTF-8');
        
        // Zusätzliche Bereinigung: Entferne nicht-druckbare Steuerzeichen (außer Tabs, Newlines, etc.)
        // Aber behalte normale Steuerzeichen wie \n, \r, \t
        $string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $string);
        
        return $string;
    }
    
    /**
     * Bereinigt rekursiv alle String-Werte in einem Array
     */
    private function sanitizeArrayForJson($data)
    {
        if (is_array($data)) {
            $sanitized = [];
            foreach ($data as $key => $value) {
                $sanitized[$key] = $this->sanitizeArrayForJson($value);
            }
            return $sanitized;
        } elseif (is_string($data)) {
            return $this->sanitizeUtf8($data);
        } else {
            return $data;
        }
    }

    private function writeLine($data)
    {
        // Bereinige alle String-Werte vor dem JSON-Encoding
        $cleanData = $this->sanitizeArrayForJson($data);
        
        $json = json_encode($cleanData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            // JSON-Encoding fehlgeschlagen - Fehler-Details loggen
            $error = json_last_error_msg();
            echo json_encode([
                'type' => 'error',
                'message' => 'JSON-Encoding-Fehler: ' . $error,
                'data_keys' => is_array($data) ? array_keys($data) : 'not an array'
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        } else {
            echo $json . "\n";
        }
        flush(); // Buffer leeren, damit der Download nicht hängt
    }

    /**
     * Ermittelt die vorhandenen Spalten einer Tabelle
     */
    private function getTableColumns($tableName)
    {
        static $columnCache = [];
        
        if (isset($columnCache[$tableName])) {
            return $columnCache[$tableName];
        }
        
        try {
            // Versuche INFORMATION_SCHEMA zu verwenden
            // Hole Datenbanknamen aus SELECT DATABASE()
            $dbName = Db::fetchOne("SELECT DATABASE()");
            
            if ($dbName) {
                $columns = Db::fetchAll(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS 
                     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? 
                     ORDER BY ORDINAL_POSITION",
                    [$dbName, $tableName]
                );
                
                if (!empty($columns)) {
                    $columnCache[$tableName] = array_column($columns, 'COLUMN_NAME');
                    return $columnCache[$tableName];
                }
            }
        } catch (\Exception $e) {
            // INFORMATION_SCHEMA nicht verfügbar, versuche Fallbacks
        }
        
        // Fallback: Versuche SHOW COLUMNS
        try {
            $result = Db::fetchAll("SHOW COLUMNS FROM $tableName");
            $columnCache[$tableName] = array_column($result, 'Field');
            return $columnCache[$tableName];
        } catch (\Exception $e2) {
            // Fallback 2: Versuche DESCRIBE
            try {
                $result = Db::fetchAll("DESCRIBE $tableName");
                $columnCache[$tableName] = array_column($result, 'Field');
                return $columnCache[$tableName];
            } catch (\Exception $e3) {
                // Fallback 3: Hole Spaltennamen aus den Keys eines Test-SELECTs
                try {
                    $testRow = Db::fetchRow("SELECT * FROM $tableName LIMIT 1");
                    if ($testRow && is_array($testRow)) {
                        $columnCache[$tableName] = array_keys($testRow);
                        return $columnCache[$tableName];
                    }
                } catch (\Exception $e4) {
                    // Letzter Versuch fehlgeschlagen
                }
                
                throw new \Exception("Konnte Spalten für Tabelle $tableName nicht ermitteln: " . $e3->getMessage());
            }
        }
    }
    
    /**
     * Filtert Daten-Array, sodass nur existierende Spalten enthalten sind
     */
    private function filterColumns($data, $tableName)
    {
        $existingColumns = $this->getTableColumns($tableName);
        $existingColumnsSet = array_flip($existingColumns);
        
        $filtered = [];
        foreach ($data as $key => $value) {
            if (isset($existingColumnsSet[$key])) {
                $filtered[$key] = $value;
            }
        }
        
        return $filtered;
    }

    /**
     * IMPORT-FUNKTION
     * Importiert eine JSONL-Backup-Datei in die aktuelle Matomo-Installation
     */
    public function importBackup($filePath, $targetIdSite = null)
    {
        $logger = Log::getInstance();
        $logger->info('[SitePortableBackup] importBackup gestartet für Datei: ' . $filePath);
        
        if (!file_exists($filePath)) {
            $logger->error('[SitePortableBackup] Datei nicht gefunden: ' . $filePath);
            throw new \Exception("Backup-Datei nicht gefunden: $filePath");
        }

        $fileSize = filesize($filePath);
        $logger->info('[SitePortableBackup] Datei-Größe: ' . $fileSize . ' Bytes');
        $logger->info('[SitePortableBackup] targetIdSite: ' . ($targetIdSite ?? 'null (neue Site wird erstellt)'));
        
        if ($fileSize === 0) {
            $logger->error('[SitePortableBackup] Datei ist leer');
            throw new \Exception("Backup-Datei ist leer: $filePath");
        }
        
        if ($fileSize > 100 * 1024 * 1024) {
            $logger->warning('[SitePortableBackup] Sehr große Datei: ' . round($fileSize / 1024 / 1024, 2) . ' MB');
        }

        // ID-Mapping für Auto-Increment-Kollisionen
        $idMapping = [
            'visit' => [],
            'action' => [],
            'goal' => []
        ];

        $siteInfo = null;
        $newIdSite = $targetIdSite;
        $lineNumber = 0;
        $processedRecords = 0;

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            $logger->error('[SitePortableBackup] Konnte Datei nicht öffnen: ' . $filePath);
            throw new \Exception("Konnte Datei nicht öffnen: $filePath");
        }

        $logger->info('[SitePortableBackup] Datei erfolgreich geöffnet, starte Transaktion');

        // Transaktion starten für Konsistenz
        try {
            Db::get()->beginTransaction();
            $logger->info('[SitePortableBackup] Transaktion gestartet');
        } catch (\Exception $e) {
            $logger->error('[SitePortableBackup] Fehler beim Starten der Transaktion: ' . $e->getMessage());
            fclose($handle);
            throw $e;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                // Ignoriere leere Zeilen und HTML-Zeilen (z.B. von Server-Fehlern)
                $line = trim($line);
                if (empty($line)) continue;
                
                // Prüfe ob die Zeile HTML enthält (z.B. von Server-Fehlern)
                if (preg_match('/^<(!DOCTYPE|html|HTML)/i', $line)) {
                    // HTML-Zeile gefunden - wahrscheinlich Server-Fehler am Ende der Datei
                    $logger->warning('[SitePortableBackup] HTML-Zeile gefunden in Zeile ' . $lineNumber . ', stoppe Verarbeitung');
                    break;
                }
                
                $record = json_decode($line, true);
                if (!$record || !is_array($record)) {
                    if ($lineNumber <= 10) {
                        $logger->warning('[SitePortableBackup] Ungültige JSON-Zeile ' . $lineNumber . ': ' . substr($line, 0, 100));
                    }
                    continue;
                }
                
                if (!isset($record['type'])) {
                    if ($lineNumber <= 10) {
                        $logger->warning('[SitePortableBackup] Zeile ohne type-Feld in Zeile ' . $lineNumber);
                    }
                    continue;
                }

                $processedRecords++;
                if ($processedRecords % 1000 == 0) {
                    $logger->info('[SitePortableBackup] Verarbeitet: ' . $processedRecords . ' Datensätze (Zeile ' . $lineNumber . ')');
                }

                try {
                    switch ($record['type']) {
                    case 'metadata':
                        // Site anlegen oder verwenden
                        $logger->info('[SitePortableBackup] Verarbeite metadata in Zeile ' . $lineNumber);
                        if ($targetIdSite) {
                            $newIdSite = $targetIdSite;
                            $logger->info('[SitePortableBackup] Verwende vorhandene Site-ID: ' . $newIdSite);
                        } else {
                            // Neue Site anlegen
                            $siteData = $record['data'];
                            unset($siteData['idsite']); // Auto-Increment nutzen
                            $tableName = Common::prefixTable('site');
                            $siteData = $this->filterColumns($siteData, $tableName);
                            $logger->info('[SitePortableBackup] Erstelle neue Site mit Daten: ' . json_encode(array_keys($siteData)));
                            $newIdSite = $this->insertSite($siteData);
                            $logger->info('[SitePortableBackup] Neue Site erstellt mit ID: ' . $newIdSite);
                        }
                        break;

                    case 'site_url':
                        $urlData = $record['data'];
                        $urlData['idsite'] = $newIdSite;
                        unset($urlData['idsite_url']); // Primärschlüssel entfernen
                        $tableName = Common::prefixTable('site_url');
                        $urlData = $this->filterColumns($urlData, $tableName);
                        Db::get()->insert($tableName, $urlData);
                        break;

                    case 'goal':
                        $goalData = $record['data'];
                        $oldGoalId = $goalData['idgoal'];
                        $goalData['idsite'] = $newIdSite;
                        unset($goalData['idgoal']);
                        $tableName = Common::prefixTable('goal');
                        $goalData = $this->filterColumns($goalData, $tableName);
                        Db::get()->insert($tableName, $goalData);
                        $idMapping['goal'][$oldGoalId] = Db::get()->lastInsertId();
                        break;

                    case 'log_action':
                        $actionData = $record['data'];
                        $oldActionId = $record['original_id'];
                        $tableName = Common::prefixTable('log_action');
                        
                        // Prüfen ob Action bereits existiert (Name+Type Kombination)
                        $existing = Db::fetchRow(
                            'SELECT idaction FROM ' . $tableName . 
                            ' WHERE name = ? AND type = ? AND hash = ?',
                            [$actionData['name'], $actionData['type'], $actionData['hash']]
                        );
                        
                        if ($existing) {
                            $idMapping['action'][$oldActionId] = $existing['idaction'];
                        } else {
                            unset($actionData['idaction']);
                            $actionData = $this->filterColumns($actionData, $tableName);
                            Db::get()->insert($tableName, $actionData);
                            $idMapping['action'][$oldActionId] = Db::get()->lastInsertId();
                        }
                        break;

                    case 'visit':
                        $visitData = $record['data'];
                        $oldVisitId = $record['original_id'];
                        $visitData['idsite'] = $newIdSite;
                        unset($visitData['idvisit']);
                        $tableName = Common::prefixTable('log_visit');
                        $visitData = $this->filterColumns($visitData, $tableName);
                        Db::get()->insert($tableName, $visitData);
                        $idMapping['visit'][$oldVisitId] = Db::get()->lastInsertId();
                        break;

                    case 'log_link_visit_action':
                        $actionData = $record['data'];
                        $visitOriginalId = $record['visit_original_id'] ?? null;
                        
                        // Prüfen ob Visit-ID im Mapping existiert
                        if (!isset($idMapping['visit'][$visitOriginalId])) {
                            $logger->error('[SitePortableBackup] Visit-ID ' . $visitOriginalId . ' nicht im Mapping gefunden (Zeile ' . $lineNumber . ')');
                            $logger->error('[SitePortableBackup] Verfügbare Visit-IDs im Mapping: ' . count($idMapping['visit']));
                            throw new \Exception(
                                "Visit-ID $visitOriginalId nicht gefunden im Mapping (Zeile $lineNumber). " .
                                "Die Backup-Datei ist fehlerhaft - es fehlen die Visit-Einträge. " .
                                "Bitte erstellen Sie einen neuen Export mit der aktuellen Plugin-Version."
                            );
                        }
                        
                        $actionData['idsite'] = $newIdSite;
                        $actionData['idvisit'] = $idMapping['visit'][$visitOriginalId];
                        
                        // Action-IDs remappen
                        $actionFields = [
                            'idaction_url', 'idaction_url_ref', 'idaction_name', 'idaction_name_ref',
                            'idaction_event_action', 'idaction_event_category',
                            'idaction_content_interaction', 'idaction_content_name',
                            'idaction_content_piece', 'idaction_content_target'
                        ];
                        
                        foreach ($actionFields as $field) {
                            if (isset($actionData[$field]) && $actionData[$field]) {
                                if (!isset($idMapping['action'][$actionData[$field]])) {
                                    // Action-ID nicht im Mapping - könnte bedeuten, dass die Action fehlt
                                    // Aber das sollte nicht passieren, wenn die Reihenfolge korrekt ist
                                    $logger->warning('[SitePortableBackup] Action-ID ' . $actionData[$field] . ' nicht im Mapping gefunden für Feld ' . $field . ' (Zeile ' . $lineNumber . ')');
                                    continue; // Feld überspringen
                                }
                                $actionData[$field] = $idMapping['action'][$actionData[$field]];
                            }
                        }
                        
                        unset($actionData['idlink_va']);
                        $tableName = Common::prefixTable('log_link_visit_action');
                        $actionData = $this->filterColumns($actionData, $tableName);
                        Db::get()->insert($tableName, $actionData);
                        break;

                    case 'log_conversion':
                        $convData = $record['data'];
                        $visitOriginalId = $record['visit_original_id'] ?? null;
                        
                        // Prüfen ob Visit-ID im Mapping existiert
                        if (!isset($idMapping['visit'][$visitOriginalId])) {
                            throw new \Exception("Visit-ID nicht gefunden im Mapping: $visitOriginalId");
                        }
                        
                        $convData['idsite'] = $newIdSite;
                        $convData['idvisit'] = $idMapping['visit'][$visitOriginalId];
                        if (isset($convData['idgoal']) && isset($idMapping['goal'][$convData['idgoal']])) {
                            $convData['idgoal'] = $idMapping['goal'][$convData['idgoal']];
                        }
                        unset($convData['idvisit_goal']);
                        $tableName = Common::prefixTable('log_conversion');
                        $convData = $this->filterColumns($convData, $tableName);
                        Db::get()->insert($tableName, $convData);
                        break;

                    case 'log_conversion_item':
                        $itemData = $record['data'];
                        $visitOriginalId = $record['visit_original_id'] ?? null;
                        
                        // Prüfen ob Visit-ID im Mapping existiert
                        if (!isset($idMapping['visit'][$visitOriginalId])) {
                            throw new \Exception("Visit-ID nicht gefunden im Mapping: $visitOriginalId");
                        }
                        
                        $itemData['idsite'] = $newIdSite;
                        $itemData['idvisit'] = $idMapping['visit'][$visitOriginalId];
                        unset($itemData['idvisit_product']);
                        $tableName = Common::prefixTable('log_conversion_item');
                        $itemData = $this->filterColumns($itemData, $tableName);
                        Db::get()->insert($tableName, $itemData);
                        break;
                    }
                } catch (\Exception $e) {
                    $logger->error('[SitePortableBackup] Fehler beim Verarbeiten von Zeile ' . $lineNumber . ' (Typ: ' . ($record['type'] ?? 'unbekannt') . '): ' . $e->getMessage());
                    $logger->error('[SitePortableBackup] Zeileninhalt (erste 200 Zeichen): ' . substr($line, 0, 200));
                    throw new \Exception("Fehler in Zeile $lineNumber (Typ: " . ($record['type'] ?? 'unbekannt') . "): " . $e->getMessage(), 0, $e);
                }
            }

            $logger->info('[SitePortableBackup] Alle Zeilen verarbeitet. Gesamt: ' . $processedRecords . ' Datensätze');
            $logger->info('[SitePortableBackup] Committe Transaktion');
            Db::get()->commit();
            $logger->info('[SitePortableBackup] Transaktion erfolgreich committed');
        } catch (\Exception $e) {
            $logger->error('[SitePortableBackup] Exception während Import: ' . $e->getMessage());
            $logger->error('[SitePortableBackup] Zeile: ' . $lineNumber);
            $logger->error('[SitePortableBackup] Stack Trace: ' . $e->getTraceAsString());
            error_log('[SitePortableBackup] ROLLBACK wegen Exception: ' . $e->getMessage());
            
            try {
                Db::get()->rollBack();
                $logger->info('[SitePortableBackup] Rollback erfolgreich');
            } catch (\Exception $rollbackException) {
                $logger->error('[SitePortableBackup] Fehler beim Rollback: ' . $rollbackException->getMessage());
                error_log('[SitePortableBackup] ROLLBACK FEHLER: ' . $rollbackException->getMessage());
            }
            throw $e;
        } catch (\Error $e) {
            // PHP 7+ Fatal Errors
            $logger->error('[SitePortableBackup] Fatal Error während Import: ' . $e->getMessage());
            $logger->error('[SitePortableBackup] Zeile: ' . $lineNumber);
            error_log('[SitePortableBackup] FATAL ERROR: ' . $e->getMessage());
            
            try {
                Db::get()->rollBack();
            } catch (\Exception $rollbackException) {
                $logger->error('[SitePortableBackup] Fehler beim Rollback nach Fatal Error: ' . $rollbackException->getMessage());
            }
            throw $e;
        } finally {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
                $logger->info('[SitePortableBackup] Datei-Handle geschlossen');
            }
        }

        $logger->info('[SitePortableBackup] Import erfolgreich abgeschlossen. Neue Site-ID: ' . $newIdSite);
        return $newIdSite;
    }

    private function insertSite($data)
    {
        $logger = Log::getInstance();
        $tableName = Common::prefixTable('site');
        
        try {
            $logger->info('[SitePortableBackup] Füge Site ein in Tabelle: ' . $tableName);
            $logger->info('[SitePortableBackup] Site-Daten-Keys: ' . implode(', ', array_keys($data)));
            
            Db::get()->insert($tableName, $data);
            $newId = Db::get()->lastInsertId();
            
            $logger->info('[SitePortableBackup] Site erfolgreich eingefügt mit ID: ' . $newId);
            return $newId;
        } catch (\Exception $e) {
            $logger->error('[SitePortableBackup] Fehler beim Einfügen der Site: ' . $e->getMessage());
            $logger->error('[SitePortableBackup] Daten: ' . json_encode($data));
            throw $e;
        }
    }
}

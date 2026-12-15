<?php

namespace Piwik\Plugins\SitePortableBackup;

use Piwik\Db;
use Piwik\Common;
use Piwik\Log;

class BackupManager
{
    /** @var array<string, bool> */
    private $warningsEmitted = array();

    /** @var resource|null */
    private $outputHandle = null;

    /** @var bool */
    private $outputIsGzip = false;

    /** @var bool */
    private $outputIsHttp = false;

    /** @var int */
    private $bytesWritten = 0;

    /** @var callable|null */
    private $progressCallback = null;

    /** @var string|null */
    private $rangeFromUtc = null;

    /** @var string|null */
    private $rangeToUtcExclusive = null;

    /** @var int */
    private $exportedVisits = 0;

    /** @var bool */
    private $exportShutdownRegistered = false;

    /**
     * Exportiert eine Site.
     * Ohne outputPath wird der Download in den HTTP-Response geschrieben und das Skript beendet.
     * Mit outputPath wird eine Datei geschrieben und eine Zusammenfassung zurückgegeben.
     *
     * @param int|string $idSite
     * @param array $options from, to (YYYY-MM-DD, Zeitzone der Site), compress, outputPath, progress
     * @return array|void
     */
    public function streamExport($idSite, array $options = array())
    {
        $this->raiseRuntimeLimits();
        $this->outputHandle = null;
        $this->outputIsGzip = false;
        $this->outputIsHttp = false;
        $this->bytesWritten = 0;
        $this->progressCallback = null;
        $this->rangeFromUtc = null;
        $this->rangeToUtcExclusive = null;
        $this->exportedVisits = 0;

        $from = isset($options['from']) ? trim((string) $options['from']) : '';
        $to = isset($options['to']) ? trim((string) $options['to']) : '';
        $outputPath = isset($options['outputPath']) ? trim((string) $options['outputPath']) : '';
        $compress = !empty($options['compress']) || ($outputPath !== '' && substr(strtolower($outputPath), -3) === '.gz');
        if (isset($options['progress']) && is_callable($options['progress'])) {
            $this->progressCallback = $options['progress'];
        }

        $siteTable = Common::prefixTable('site');
        $siteInfo = Db::fetchRow('SELECT * FROM ' . $this->quotedIdentifier($siteTable) . ' WHERE idsite = ?', array($idSite));
        if (empty($siteInfo)) {
            throw new \Exception('Site ' . (int) $idSite . ' wurde nicht gefunden');
        }

        $timezone = !empty($siteInfo['timezone']) ? $siteInfo['timezone'] : 'UTC';
        list($this->rangeFromUtc, $this->rangeToUtcExclusive) = $this->resolveDateRange($from, $to, $timezone);

        try {
            $this->openOutput($idSite, $compress, $outputPath, $from, $to);
            $this->registerExportShutdown();
            $this->writeExportBody($idSite, $siteInfo, $siteTable, $from, $to, $timezone);
            $this->closeOutput();
        } catch (\Exception $e) {
            $this->closeOutput();
            if ($this->outputIsHttp && headers_sent()) {
                exit(1);
            }
            throw $e;
        }

        if ($this->outputIsHttp) {
            exit(0);
        }

        return array(
            'idsite' => (int) $idSite,
            'visits' => (int) $this->exportedVisits,
            'output' => $outputPath,
            'compressed' => $compress,
            'from' => $from !== '' ? $from : null,
            'to' => $to !== '' ? $to : null
        );
    }

    private function writeExportBody($idSite, array $siteInfo, $siteTable, $from, $to, $timezone)
    {
        $pageViewTimeTable = Common::prefixTable('log_page_view_time');
        $this->writeLine(array(
            'type' => 'backup_header',
            'format' => 2,
            'plugin_version' => $this->getPluginVersion(),
            'matomo_version' => $this->getMatomoVersion(),
            'has_page_view_time' => $this->tableExists($pageViewTimeTable),
            'date_from' => $from !== '' ? $from : null,
            'date_to' => $to !== '' ? $to : null,
            'timezone' => $timezone
        ));

        $this->writeLine(array(
            'type' => 'metadata',
            'data' => $this->normalizeRow($siteInfo, $siteTable)
        ));

        $siteUrlTable = Common::prefixTable('site_url');
        $siteUrls = Db::fetchAll('SELECT * FROM ' . $this->quotedIdentifier($siteUrlTable) . ' WHERE idsite = ?', array($idSite));
        foreach ($siteUrls as $url) {
            $this->writeLine(array(
                'type' => 'site_url',
                'data' => $this->normalizeRow($url, $siteUrlTable)
            ));
        }

        $goalTable = Common::prefixTable('goal');
        $goals = Db::fetchAll('SELECT * FROM ' . $this->quotedIdentifier($goalTable) . ' WHERE idsite = ?', array($idSite));
        foreach ($goals as $goal) {
            $this->writeLine(array(
                'type' => 'goal',
                'data' => $this->normalizeRow($goal, $goalTable)
            ));
        }

        $customDimensionTable = Common::prefixTable('custom_dimensions');
        if ($this->tableExists($customDimensionTable)) {
            $customDimensions = Db::fetchAll(
                'SELECT * FROM ' . $this->quotedIdentifier($customDimensionTable) . ' WHERE idsite = ?',
                array($idSite)
            );
            foreach ($customDimensions as $dimension) {
                $this->writeLine(array(
                    'type' => 'custom_dimension',
                    'data' => $this->normalizeRow($dimension, $customDimensionTable)
                ));
            }
        }

        try {
            $this->exportActions($idSite);
            $this->writeLine(array('type' => 'debug', 'message' => 'Actions erfolgreich exportiert'));
        } catch (\Exception $e) {
            $this->writeLine(array('type' => 'error', 'message' => 'Fehler beim Export der Actions: ' . $e->getMessage()));
            throw $e;
        }

        try {
            $this->writeLine(array('type' => 'debug', 'message' => 'Starte Export der Visits'));
            $this->exportVisits($idSite);
            $this->writeLine(array('type' => 'debug', 'message' => 'Visits erfolgreich exportiert'));
        } catch (\Exception $e) {
            $this->writeLine(array('type' => 'error', 'message' => 'Fehler beim Export der Visits: ' . $e->getMessage()));
            throw $e;
        }
    }

    /**
     * Exportiert alle log_action-Einträge, die von dieser Site referenziert werden.
     * Spalten werden aus dem laufenden Schema gelesen, damit Matomo 6 und optionale
     * Dimensionen nicht auf einer fest verdrahteten Liste hängen bleiben.
     */
    private function exportActions($idSite)
    {
        $actionIds = $this->collectActionIds($idSite);
        $actionTable = Common::prefixTable('log_action');
        $chunks = array_chunk($actionIds, 1000);

        foreach ($chunks as $chunk) {
            if (empty($chunk)) {
                continue;
            }

            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $actions = Db::fetchAll(
                'SELECT * FROM ' . $this->quotedIdentifier($actionTable) . ' WHERE idaction IN (' . $placeholders . ')',
                $chunk
            );

            foreach ($actions as $action) {
                $this->writeLine(array(
                    'type' => 'log_action',
                    'original_id' => $action['idaction'],
                    'data' => $this->normalizeRow($action, $actionTable)
                ));
            }
        }
    }

    /**
     * @return array<int, int|string>
     */
    private function collectActionIds($idSite)
    {
        $ids = array();
        $tables = array(
            'log_link_visit_action',
            'log_visit',
            'log_conversion',
            'log_conversion_item',
            'log_page_view_time'
        );

        foreach ($tables as $suffix) {
            $table = Common::prefixTable($suffix);
            if (!$this->tableExists($table)) {
                continue;
            }

            $columns = $this->getTableColumns($table);
            $actionColumns = $this->getActionReferenceColumns($columns);
            if (empty($actionColumns) || !in_array('idsite', $columns, true)) {
                continue;
            }

            $select = array();
            foreach ($actionColumns as $column) {
                $select[] = $this->quotedIdentifier($column);
            }

            $visitTable = Common::prefixTable('log_visit');
            $hasRange = ($this->rangeFromUtc !== null || $this->rangeToUtcExclusive !== null);
            if ($suffix === 'log_visit') {
                list($timeSql, $timeParams) = $this->visitTimeSql('');
                $sql = 'SELECT DISTINCT ' . implode(', ', $select)
                    . ' FROM ' . $this->quotedIdentifier($table)
                    . ' WHERE idsite = ?' . $timeSql;
                $params = array_merge(array($idSite), $timeParams);
            } elseif ($hasRange) {
                list($timeSql, $timeParams) = $this->visitTimeSql('v');
                $sql = 'SELECT DISTINCT ' . implode(', ', $select)
                    . ' FROM ' . $this->quotedIdentifier($table) . ' t'
                    . ' INNER JOIN ' . $this->quotedIdentifier($visitTable) . ' v ON v.idvisit = t.idvisit AND v.idsite = t.idsite'
                    . ' WHERE t.idsite = ?' . $timeSql;
                $params = array_merge(array($idSite), $timeParams);
            } else {
                $sql = 'SELECT DISTINCT ' . implode(', ', $select)
                    . ' FROM ' . $this->quotedIdentifier($table)
                    . ' WHERE idsite = ?';
                $params = array($idSite);
            }
            $rows = Db::fetchAll($sql, $params);

            foreach ($rows as $row) {
                foreach ($row as $idaction) {
                    if ($idaction === null || $idaction === '' || $idaction === 0 || $idaction === '0') {
                        continue;
                    }
                    $ids[$idaction] = true;
                }
            }
        }

        return array_keys($ids);
    }

    private function exportVisits($idSite)
    {
        $visitTable = Common::prefixTable('log_visit');
        list($timeSql, $timeParams) = $this->visitTimeSql('');
        $totalVisits = Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $this->quotedIdentifier($visitTable) . ' WHERE idsite = ?' . $timeSql,
            array_merge(array($idSite), $timeParams)
        );

        $this->writeLine(array('type' => 'debug', 'message' => "Gefundene Visits: $totalVisits für Site $idSite"));

        if ($totalVisits == 0) {
            $rangeNote = ($this->rangeFromUtc !== null || $this->rangeToUtcExclusive !== null) ? ' im gewählten Zeitraum' : '';
            $this->writeLine(array(
                'type' => 'warning',
                'message' => 'Keine Visits gefunden für Site ' . $idSite . $rangeNote . '. Prüfen Sie, ob die Site-ID korrekt ist und ob Visits vorhanden sind.'
            ));

            $actionCount = 0;
            $linkTable = Common::prefixTable('log_link_visit_action');
            if ($this->tableExists($linkTable)) {
                list($linkTimeSql, $linkTimeParams) = $this->visitTimeSql('lv');
                $actionCount = Db::fetchOne(
                    'SELECT COUNT(*) FROM ' . $this->quotedIdentifier($linkTable) . ' llva '
                    . 'JOIN ' . $this->quotedIdentifier($visitTable) . ' lv ON llva.idvisit = lv.idvisit '
                    . 'WHERE lv.idsite = ?' . $linkTimeSql,
                    array_merge(array($idSite), $linkTimeParams)
                );
            }
            $this->writeLine(array('type' => 'debug', 'message' => "Gefundene log_link_visit_action Einträge: $actionCount"));
            $this->exportedVisits = 0;
            return 0;
        }

        $hasPageViewTime = $this->tableExists(Common::prefixTable('log_page_view_time'));
        $chunkSize = 100;
        $lastIdVisit = 0;
        $visitExportCount = 0;
        $startTime = time();

        while (true) {
            $this->checkTimeout();

            $visitQuery = 'SELECT * FROM ' . $this->quotedIdentifier($visitTable)
                . ' WHERE idsite = ? AND idvisit > ?' . $timeSql
                . ' ORDER BY idvisit ASC LIMIT ' . (int) $chunkSize;

            try {
                $visits = Db::fetchAll($visitQuery, array_merge(array($idSite, $lastIdVisit), $timeParams));
            } catch (\Exception $e) {
                $this->writeLine(array('type' => 'error', 'message' => 'Fehler beim Abfragen der Visits: ' . $e->getMessage()));
                throw $e;
            }

            if (empty($visits)) {
                break;
            }

            foreach ($visits as $visit) {
                if (!is_array($visit) || !isset($visit['idvisit']) || $visit['idvisit'] === '' || $visit['idvisit'] === null) {
                    throw new \Exception('Visit ohne idvisit, Export wird abgebrochen');
                }

                $originalVisitId = $visit['idvisit'];
                $lastIdVisit = $originalVisitId;

                try {
                    $this->writeLine(array(
                        'type' => 'visit',
                        'original_id' => $originalVisitId,
                        'data' => $this->normalizeRow($visit, $visitTable)
                    ));
                } catch (\Exception $e) {
                    $this->writeLine(array(
                        'type' => 'error',
                        'message' => 'Fehler beim Export von Visit ' . $originalVisitId . ': ' . $e->getMessage()
                    ));
                    continue;
                }

                $subTables = array('log_link_visit_action', 'log_conversion', 'log_conversion_item');
                if ($hasPageViewTime) {
                    $subTables[] = 'log_page_view_time';
                }
                foreach ($subTables as $subTable) {
                    try {
                        $this->streamSubTable($subTable, 'idvisit', $originalVisitId, $idSite);
                    } catch (\Exception $e) {
                        $this->writeLine(array(
                            'type' => 'error',
                            'message' => 'Fehler beim Export von ' . $subTable . ' für Visit ' . $originalVisitId . ': ' . $e->getMessage()
                        ));
                    }
                }

                $visitExportCount++;
                if ($visitExportCount % 100 == 0) {
                    $elapsed = time() - $startTime;
                    $progress = ($totalVisits > 0) ? round(($visitExportCount / $totalVisits) * 100, 2) : 0;
                    $this->writeLine(array(
                        'type' => 'progress',
                        'message' => "Export-Fortschritt: $visitExportCount / $totalVisits Visits ($progress%)",
                        'exported' => $visitExportCount,
                        'total' => $totalVisits,
                        'elapsed_seconds' => $elapsed
                    ));
                    $this->flushOutput();
                    $this->notifyProgress($visitExportCount, $totalVisits);

                    if ($visitExportCount % 500 == 0 && function_exists('gc_collect_cycles')) {
                        gc_collect_cycles();
                    }
                }
            }

            unset($visits);
        }

        $elapsed = time() - $startTime;
        $this->writeLine(array(
            'type' => 'debug',
            'message' => "Tatsächlich exportierte Visits: $visitExportCount in $elapsed Sekunden"
        ));
        if ($visitExportCount % 100 !== 0) {
            $this->notifyProgress($visitExportCount, $totalVisits);
        }
        $this->exportedVisits = $visitExportCount;
        return $visitExportCount;
    }

    private function checkTimeout()
    {
        $maxExecutionTime = ini_get('max_execution_time');
        if ($maxExecutionTime > 0) {
            $elapsed = time() - $_SERVER['REQUEST_TIME'];
            $remaining = $maxExecutionTime - $elapsed;

            if ($remaining < 30) {
                @set_time_limit($maxExecutionTime + 300);
            }
        }
    }

    private function parseMemoryLimit($limit)
    {
        if ($limit == -1) {
            return PHP_INT_MAX;
        }

        $limit = trim($limit);
        $last = strtolower($limit[strlen($limit) - 1]);
        $value = (int) $limit;

        switch ($last) {
            case 'g':
                $value *= 1024;
            case 'm':
                $value *= 1024;
            case 'k':
                $value *= 1024;
        }

        return $value;
    }

    private function streamSubTable($tableNameSuffix, $foreignKeyCol, $foreignKeyVal, $idSite)
    {
        $tableName = Common::prefixTable($tableNameSuffix);
        if (!$this->tableExists($tableName)) {
            return;
        }

        $sql = 'SELECT * FROM ' . $this->quotedIdentifier($tableName)
            . ' WHERE ' . $this->quotedIdentifier($foreignKeyCol) . ' = ? AND idsite = ?';
        $rows = Db::fetchAll($sql, array($foreignKeyVal, $idSite));

        foreach ($rows as $row) {
            $this->writeLine(array(
                'type' => $tableNameSuffix,
                'visit_original_id' => $foreignKeyVal,
                'data' => $this->normalizeRow($row, $tableName)
            ));
        }
    }

    private function normalizeRow($row, $tableName)
    {
        if (!is_array($row)) {
            return array();
        }

        $clean = array();
        foreach ($row as $key => $value) {
            if (is_resource($value)) {
                continue;
            }
            if (is_object($value)) {
                if (method_exists($value, '__toString')) {
                    $value = (string) $value;
                } else {
                    continue;
                }
            }
            $clean[$key] = $value;
        }

        return $this->encodeBinaryColumns($clean, $tableName);
    }

    /**
     * Binärspalten (idvisitor, config_id, location_ip) überleben json_encode nicht
     * als Rohbytes. Sie werden markiert und beim Import per UNHEX zurückgeschrieben.
     */
    private function encodeBinaryColumns(array $row, $tableName)
    {
        $binaryColumns = $this->getBinaryColumnMap($tableName);
        foreach ($row as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (isset($binaryColumns[$key])) {
                $row[$key] = array('__spb_bin' => base64_encode($value));
                continue;
            }
            if (!$this->isValidUtf8($value)) {
                $row[$key] = $this->sanitizeInvalidUtf8($value);
            }
        }
        return $row;
    }

    private function prepareForJson($data)
    {
        if (is_array($data)) {
            if ($this->isBinaryMarker($data)) {
                return $data;
            }
            $prepared = array();
            foreach ($data as $key => $value) {
                $prepared[$key] = $this->prepareForJson($value);
            }
            return $prepared;
        }

        if (is_string($data) && !$this->isValidUtf8($data)) {
            return $this->sanitizeInvalidUtf8($data);
        }

        return $data;
    }

    private function isBinaryMarker($data)
    {
        return is_array($data)
            && count($data) === 1
            && isset($data['__spb_bin'])
            && is_string($data['__spb_bin']);
    }

    private function isValidUtf8($string)
    {
        if (!is_string($string)) {
            return false;
        }
        return preg_match('//u', $string) === 1;
    }

    private function sanitizeInvalidUtf8($string)
    {
        if (!is_string($string) || $this->isValidUtf8($string)) {
            return $string;
        }
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($string, 'UTF-8', 'UTF-8');
            if (is_string($converted) && $this->isValidUtf8($converted)) {
                return $converted;
            }
        }
        return '';
    }

    private function writeLine($data)
    {
        $json = json_encode($this->prepareForJson($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $error = function_exists('json_last_error_msg') ? json_last_error_msg() : 'unbekannt';
            $json = json_encode(array(
                'type' => 'error',
                'message' => 'JSON-Encoding-Fehler: ' . $error
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $this->writeRaw($json . "\n");
    }

    private function writeRaw($chunk)
    {
        if (!$this->outputHandle) {
            echo $chunk;
            $this->bytesWritten += strlen($chunk);
            flush();
            return;
        }

        $written = $this->outputIsGzip
            ? @gzwrite($this->outputHandle, $chunk)
            : @fwrite($this->outputHandle, $chunk);
        if ($written === false) {
            throw new \Exception('Schreiben der Backup-Datei fehlgeschlagen');
        }
        $this->bytesWritten += strlen($chunk);
        if ($this->outputIsHttp && !$this->outputIsGzip) {
            fflush($this->outputHandle);
            flush();
        }
    }

    private function flushOutput()
    {
        if (!$this->outputHandle) {
            flush();
            return;
        }
        if ($this->outputIsGzip) {
            if (function_exists('gzflush')) {
                @gzflush($this->outputHandle);
            }
        } else {
            fflush($this->outputHandle);
        }
        if ($this->outputIsHttp) {
            flush();
        }
    }

    private function notifyProgress($exported, $total)
    {
        if ($this->progressCallback) {
            call_user_func($this->progressCallback, $exported, $total);
        }
    }

    private function visitTimeSql($alias)
    {
        $column = ($alias !== '' ? $alias . '.' : '') . 'visit_last_action_time';
        $sql = '';
        $params = array();
        if ($this->rangeFromUtc !== null) {
            $sql .= ' AND ' . $column . ' >= ?';
            $params[] = $this->rangeFromUtc;
        }
        if ($this->rangeToUtcExclusive !== null) {
            $sql .= ' AND ' . $column . ' < ?';
            $params[] = $this->rangeToUtcExclusive;
        }
        return array($sql, $params);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveDateRange($from, $to, $timezone)
    {
        $from = trim((string) $from);
        $to = trim((string) $to);
        if ($from === '' && $to === '') {
            return array(null, null);
        }

        if ($timezone === null || $timezone === '') {
            $timezone = 'UTC';
        }
        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception $e) {
            throw new \Exception('Unbekannte Zeitzone der Site: ' . $timezone);
        }

        $fromUtc = $from === '' ? null : $this->calendarDateToUtc($from, $tz, false);
        $toUtc = $to === '' ? null : $this->calendarDateToUtc($to, $tz, true);
        if ($fromUtc !== null && $toUtc !== null && strcmp($fromUtc, $toUtc) >= 0) {
            throw new \Exception('Das Startdatum liegt nach dem Enddatum.');
        }
        return array($fromUtc, $toUtc);
    }

    private function calendarDateToUtc($value, \DateTimeZone $tz, $exclusiveNextDay)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new \Exception('Ungültiges Datum (erwartet YYYY-MM-DD): ' . $value);
        }

        $dt = \DateTime::createFromFormat('!Y-m-d', $value, $tz);
        $errors = \DateTime::getLastErrors();
        if (!$dt || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new \Exception('Ungültiges Datum (erwartet YYYY-MM-DD): ' . $value);
        }
        if ($exclusiveNextDay) {
            $dt->modify('+1 day');
        }
        $dt->setTimezone(new \DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    }

    private function openOutput($idSite, $compress, $outputPath, $from, $to)
    {
        $this->outputIsGzip = (bool) $compress;
        $this->bytesWritten = 0;

        if ($outputPath === '') {
            $this->outputIsHttp = true;
            $filename = $this->buildExportFilename($idSite, $from, $to, $compress);
            if ($compress) {
                header('Content-Type: application/gzip');
            } else {
                header('Content-Type: application/x-ndjson');
            }
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            while (ob_get_level()) {
                ob_end_clean();
            }
            $target = 'php://output';
        } else {
            $this->outputIsHttp = false;
            if (is_dir($outputPath)) {
                throw new \Exception('Ziel ist ein Verzeichnis: ' . $outputPath);
            }
            $dir = dirname($outputPath);
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new \Exception('Zielverzeichnis ist nicht beschreibbar: ' . $dir);
            }
            $target = $outputPath;
        }

        if ($compress) {
            $this->outputHandle = @gzopen($target, 'wb6');
        } else {
            $this->outputHandle = @fopen($target, 'wb');
        }
        if (!$this->outputHandle) {
            throw new \Exception('Konnte die Backup-Ausgabe nicht öffnen');
        }
    }

    private function buildExportFilename($idSite, $from, $to, $compress)
    {
        $name = 'matomo_backup_site_' . (int) $idSite;
        if ($from !== '' || $to !== '') {
            $name .= '_' . ($from !== '' ? $from : 'start') . '_' . ($to !== '' ? $to : 'end');
        } else {
            $name .= '_' . date('Y-m-d');
        }
        $name .= $compress ? '.jsonl.gz' : '.jsonl';
        return $name;
    }

    private function closeOutput()
    {
        if (!$this->outputHandle) {
            return;
        }
        if ($this->outputIsGzip) {
            @gzclose($this->outputHandle);
        } else {
            @fclose($this->outputHandle);
        }
        $this->outputHandle = null;
    }

    private function registerExportShutdown()
    {
        if ($this->exportShutdownRegistered) {
            return;
        }
        $this->exportShutdownRegistered = true;
        register_shutdown_function(function () {
            $error = error_get_last();
            if (!$error || !in_array($error['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_RECOVERABLE_ERROR), true)) {
                return;
            }
            $payload = json_encode(array(
                'type' => 'error',
                'message' => 'Fataler Fehler während des Exports: ' . $error['message'],
                'file' => $error['file'],
                'line' => $error['line']
            ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            if ($this->outputHandle) {
                $this->writeRaw($payload);
                $this->closeOutput();
                return;
            }
            if (!headers_sent()) {
                header('Content-Type: application/x-ndjson');
            }
            echo $payload;
        });
    }

    private function openBackupReader($filePath)
    {
        $probe = @fopen($filePath, 'rb');
        if (!$probe) {
            throw new \Exception('Konnte Datei nicht öffnen: ' . $filePath);
        }
        $magic = fread($probe, 2);
        fclose($probe);
        $gzip = ($magic === "\x1f\x8b");

        $handle = $gzip ? @gzopen($filePath, 'rb') : @fopen($filePath, 'rb');
        if (!$handle) {
            throw new \Exception('Konnte Datei nicht öffnen: ' . $filePath);
        }
        return array('handle' => $handle, 'gzip' => $gzip);
    }

    private function readBackupLine($handle, $gzip)
    {
        $buffer = '';
        while (true) {
            $chunk = $gzip ? gzgets($handle, 1048576) : fgets($handle, 1048576);
            if ($chunk === false) {
                return $buffer === '' ? false : $buffer;
            }
            $buffer .= $chunk;
            $last = substr($chunk, -1);
            if ($last === "\n" || $last === "\r") {
                return $buffer;
            }
        }
    }

    private function closeBackupReader($handle, $gzip)
    {
        if (!$handle) {
            return;
        }
        if ($gzip) {
            @gzclose($handle);
        } else {
            @fclose($handle);
        }
    }

    private function getColumnMeta($tableName)
    {
        static $cache = array();

        $tableName = $this->assertIdentifier($tableName);
        if (isset($cache[$tableName])) {
            return $cache[$tableName];
        }

        $columns = array();
        try {
            $dbName = Db::fetchOne('SELECT DATABASE()');
            if ($dbName) {
                $rows = Db::fetchAll(
                    'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE
                     FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
                     ORDER BY ORDINAL_POSITION',
                    array($dbName, $tableName)
                );
                foreach ($rows as $row) {
                    $name = $this->rowValue($row, array('COLUMN_NAME'));
                    if ($name === null || $name === '') {
                        continue;
                    }
                    $nullable = $this->rowValue($row, array('IS_NULLABLE'));
                    $columns[] = array(
                        'name' => $name,
                        'type' => (string) $this->rowValue($row, array('DATA_TYPE')),
                        'nullable' => is_string($nullable) && strtoupper($nullable) === 'YES'
                    );
                }
            }
        } catch (\Exception $e) {
            $columns = array();
        }

        if (empty($columns)) {
            $rows = Db::fetchAll('SHOW COLUMNS FROM ' . $this->quotedIdentifier($tableName));
            foreach ($rows as $row) {
                $name = $this->rowValue($row, array('Field'));
                if ($name === null || $name === '') {
                    continue;
                }
                $nullable = $this->rowValue($row, array('Null'));
                $columns[] = array(
                    'name' => $name,
                    'type' => (string) $this->rowValue($row, array('Type')),
                    'nullable' => is_string($nullable) && strtoupper($nullable) === 'YES'
                );
            }
        }

        $cache[$tableName] = $columns;
        return $columns;
    }

    private function getTableColumns($tableName)
    {
        $names = array();
        foreach ($this->getColumnMeta($tableName) as $column) {
            $names[] = $column['name'];
        }
        if (empty($names)) {
            throw new \Exception('Konnte Spalten für Tabelle ' . $tableName . ' nicht ermitteln');
        }
        return $names;
    }

    private function getBinaryColumnMap($tableName)
    {
        $map = array();
        foreach ($this->getColumnMeta($tableName) as $column) {
            if ($this->isBinarySqlType($column['type'])) {
                $map[$column['name']] = true;
            }
        }
        return $map;
    }

    private function getNullableColumnMap($tableName)
    {
        $map = array();
        foreach ($this->getColumnMeta($tableName) as $column) {
            if (!empty($column['nullable'])) {
                $map[$column['name']] = true;
            }
        }
        return $map;
    }

    private function getActionReferenceColumns(array $columns)
    {
        $actionColumns = array();
        foreach ($columns as $column) {
            if (strpos($column, 'idaction') !== false) {
                $actionColumns[] = $column;
            }
        }
        return $actionColumns;
    }

    private function isBinarySqlType($type)
    {
        $type = strtolower(trim((string) $type));
        return preg_match('/^(varbinary|binary|longblob|mediumblob|tinyblob|blob)\b/', $type) === 1;
    }

    private function tableExists($tableName)
    {
        static $cache = array();

        try {
            $tableName = $this->assertIdentifier($tableName);
        } catch (\Exception $e) {
            return false;
        }

        if (isset($cache[$tableName])) {
            return $cache[$tableName];
        }

        try {
            $found = Db::fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                array($tableName)
            );
            $cache[$tableName] = (int) $found > 0;
            return $cache[$tableName];
        } catch (\Exception $e) {
            // information_schema kann gesperrt sein, dann SHOW TABLES.
        }

        try {
            $like = str_replace('_', '\\_', $tableName);
            $found = Db::fetchOne('SHOW TABLES LIKE ' . Db::get()->quote($like));
            $cache[$tableName] = !empty($found);
        } catch (\Exception $e) {
            $cache[$tableName] = false;
        }

        return $cache[$tableName];
    }

    private function rowValue(array $row, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }
        foreach ($row as $rowKey => $value) {
            foreach ($keys as $key) {
                if (strcasecmp((string) $rowKey, $key) === 0) {
                    return $value;
                }
            }
        }
        return null;
    }

    private function assertIdentifier($name)
    {
        $name = (string) $name;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \Exception('Ungültiger SQL-Bezeichner');
        }
        return $name;
    }

    private function quotedIdentifier($name)
    {
        return '`' . $this->assertIdentifier($name) . '`';
    }

    private function filterColumns($data, $tableName)
    {
        $existingColumns = array_flip($this->getTableColumns($tableName));
        $filtered = array();
        foreach ($data as $key => $value) {
            if (isset($existingColumns[$key])) {
                $filtered[$key] = $value;
            }
        }
        return $filtered;
    }

    private function decodeExportedValues($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        if ($this->isBinaryMarker($data)) {
            $decoded = base64_decode($data['__spb_bin'], true);
            return $decoded === false ? '' : $decoded;
        }

        $decoded = array();
        foreach ($data as $key => $value) {
            $decoded[$key] = $this->decodeExportedValues($value);
        }
        return $decoded;
    }

    private function applyBinaryExpressions(array $data, $tableName)
    {
        $binaryColumns = $this->getBinaryColumnMap($tableName);
        foreach ($data as $key => $value) {
            if (!isset($binaryColumns[$key]) || !is_string($value)) {
                continue;
            }
            $data[$key] = $this->binaryExpr($value);
        }
        return $data;
    }

    private function unhexExpressionSql($bytes)
    {
        return "UNHEX('" . bin2hex($bytes) . "')";
    }

    private function binaryExpr($bytes)
    {
        $sql = $this->unhexExpressionSql($bytes);
        if (class_exists('Zend_Db_Expr')) {
            return new \Zend_Db_Expr($sql);
        }
        return $bytes;
    }

    private function finalizeRow(array $data, $tableName)
    {
        $data = $this->filterColumns($data, $tableName);
        return $this->applyBinaryExpressions($data, $tableName);
    }

    /**
     * idgoal und idcustomdimension sind pro Site vergeben, nicht global AUTO_INCREMENT.
     * Freie Wunsch-IDs bleiben erhalten, belegte rutschen hinter das aktuelle Maximum.
     */
    private function allocateSequentialId($preferredId, array &$reserved, $currentMax)
    {
        $preferredId = (int) $preferredId;
        if ($preferredId > 0 && empty($reserved[$preferredId])) {
            $reserved[$preferredId] = true;
            return $preferredId;
        }

        $next = (int) $currentMax;
        foreach ($reserved as $id => $unused) {
            if ((int) $id > $next) {
                $next = (int) $id;
            }
        }
        $next++;
        $reserved[$next] = true;
        return $next;
    }

    private function remapActionReferences(array $data, $tableName, array $actionMap)
    {
        $nullable = $this->getNullableColumnMap($tableName);
        foreach ($data as $field => $value) {
            if (!is_string($field) || strpos($field, 'idaction') === false) {
                continue;
            }
            if ($value === null || $value === '' || $value === 0 || $value === '0') {
                continue;
            }
            if (isset($actionMap[$value])) {
                $data[$field] = $actionMap[$value];
                continue;
            }

            $this->warnOnce(
                'missing-action-' . $tableName . '-' . $field,
                'Action-ID ' . $value . ' für ' . $field . ' fehlt im Backup und wird geleert.'
            );
            $data[$field] = isset($nullable[$field]) ? null : 0;
        }
        return $data;
    }

    private function requireMappedId(array $map, $id, $label, $lineNumber)
    {
        if ($id === null || $id === '' || !isset($map[$id])) {
            throw new \Exception(
                $label . ' ' . $id . ' nicht gefunden im Mapping (Zeile ' . $lineNumber . '). '
                . 'Die Backup-Datei ist unvollständig. Bitte mit der aktuellen Plugin-Version neu exportieren.'
            );
        }
        return $map[$id];
    }

    /**
     * IMPORT-FUNKTION
     * Importiert eine JSONL-Backup-Datei in die aktuelle Matomo-Installation.
     */
    public function importBackup($filePath, $targetIdSite = null)
    {
        $logger = Log::getInstance();
        $this->warningsEmitted = array();
        $this->raiseRuntimeLimits();

        $logger->info('[SitePortableBackup] importBackup gestartet für Datei: ' . $filePath);

        if (!file_exists($filePath)) {
            $logger->error('[SitePortableBackup] Datei nicht gefunden: ' . $filePath);
            throw new \Exception("Backup-Datei nicht gefunden: $filePath");
        }

        $fileSize = filesize($filePath);
        $logger->info('[SitePortableBackup] Datei-Größe: ' . $fileSize . ' Bytes');
        $logger->info('[SitePortableBackup] targetIdSite: ' . ($targetIdSite ? $targetIdSite : 'null (neue Site wird erstellt)'));

        if ($fileSize === 0) {
            throw new \Exception("Backup-Datei ist leer: $filePath");
        }

        if ($fileSize > 100 * 1024 * 1024) {
            $logger->warning('[SitePortableBackup] Sehr große Datei: ' . round($fileSize / 1024 / 1024, 2) . ' MB');
        }

        $idMapping = array(
            'visit' => array(),
            'action' => array(),
            'goal' => array(),
            'link_va' => array()
        );
        $reservedGoalIds = array();
        $reservedDimensionIds = array();
        $newIdSite = $targetIdSite;
        $lineNumber = 0;
        $processedRecords = 0;

        $handle = null;
        $gzipReader = false;
        try {
            $opened = $this->openBackupReader($filePath);
            $handle = $opened['handle'];
            $gzipReader = !empty($opened['gzip']);
        } catch (\Exception $e) {
            $logger->error('[SitePortableBackup] ' . $e->getMessage());
            throw $e;
        }
        if ($gzipReader) {
            $logger->info('[SitePortableBackup] Gzip-Backup erkannt');
        }

        try {
            Db::get()->beginTransaction();
            $logger->info('[SitePortableBackup] Transaktion gestartet');
        } catch (\Exception $e) {
            $this->closeBackupReader($handle, $gzipReader);
            throw $e;
        }

        try {
            while (($line = $this->readBackupLine($handle, $gzipReader)) !== false) {
                $lineNumber++;
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (preg_match('/^<(!DOCTYPE|html|HTML)/i', $line)) {
                    $logger->warning('[SitePortableBackup] HTML-Zeile gefunden in Zeile ' . $lineNumber . ', stoppe Verarbeitung');
                    break;
                }

                $record = json_decode($line, true);
                if (!is_array($record) || !isset($record['type'])) {
                    if ($lineNumber <= 10) {
                        $logger->warning('[SitePortableBackup] Ungültige Zeile ' . $lineNumber);
                    }
                    continue;
                }

                if (isset($record['data']) && is_array($record['data'])) {
                    $record['data'] = $this->decodeExportedValues($record['data']);
                }

                $processedRecords++;
                if ($processedRecords % 1000 == 0) {
                    $logger->info('[SitePortableBackup] Verarbeitet: ' . $processedRecords . ' Datensätze (Zeile ' . $lineNumber . ')');
                }

                try {
                    switch ($record['type']) {
                        case 'backup_header':
                            $logger->info('[SitePortableBackup] Backup-Header: Format ' . (isset($record['format']) ? $record['format'] : '?')
                                . ', Plugin ' . (isset($record['plugin_version']) ? $record['plugin_version'] : '?')
                                . ', Matomo ' . (isset($record['matomo_version']) ? $record['matomo_version'] : '?'));
                            break;

                        case 'metadata':
                            $newIdSite = $this->importMetadata($record, $targetIdSite, $logger);
                            break;

                        case 'site_url':
                            $this->importSiteUrl($record, $newIdSite, $lineNumber);
                            break;

                        case 'goal':
                            $this->importGoal($record, $newIdSite, $lineNumber, $idMapping, $reservedGoalIds, $logger);
                            break;

                        case 'custom_dimension':
                            $this->importCustomDimension($record, $newIdSite, $lineNumber, $reservedDimensionIds);
                            break;

                        case 'log_action':
                            $this->importLogAction($record, $idMapping);
                            break;

                        case 'visit':
                            $this->importVisit($record, $newIdSite, $lineNumber, $idMapping);
                            break;

                        case 'log_link_visit_action':
                            $this->importLinkVisitAction($record, $newIdSite, $lineNumber, $idMapping, $logger);
                            break;

                        case 'log_conversion':
                            $this->importConversion($record, $newIdSite, $lineNumber, $idMapping);
                            break;

                        case 'log_conversion_item':
                            $this->importConversionItem($record, $newIdSite, $lineNumber, $idMapping);
                            break;

                        case 'log_page_view_time':
                            $this->importPageViewTime($record, $newIdSite, $lineNumber, $idMapping);
                            break;

                        case 'debug':
                        case 'progress':
                        case 'warning':
                        case 'error':
                            break;
                    }
                } catch (\Exception $e) {
                    $logger->error('[SitePortableBackup] Fehler beim Verarbeiten von Zeile ' . $lineNumber
                        . ' (Typ: ' . $record['type'] . '): ' . $e->getMessage());
                    throw new \Exception(
                        'Fehler in Zeile ' . $lineNumber . ' (Typ: ' . $record['type'] . '): ' . $e->getMessage(),
                        0,
                        $e
                    );
                }
            }

            $logger->info('[SitePortableBackup] Alle Zeilen verarbeitet. Gesamt: ' . $processedRecords . ' Datensätze');
            Db::get()->commit();
            $logger->info('[SitePortableBackup] Transaktion erfolgreich committed');
        } catch (\Exception $e) {
            $this->rollBackImport($logger, $e);
            throw $e;
        } catch (\Error $e) {
            $this->rollBackImport($logger, $e);
            throw $e;
        } finally {
            $this->closeBackupReader($handle, $gzipReader);
        }

        $logger->info('[SitePortableBackup] Import erfolgreich abgeschlossen. Site-ID: ' . $newIdSite);
        return $newIdSite;
    }

    private function importMetadata(array $record, $targetIdSite, $logger)
    {
        if ($targetIdSite) {
            $logger->info('[SitePortableBackup] Verwende vorhandene Site-ID: ' . $targetIdSite);
            return $targetIdSite;
        }

        $siteData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        unset($siteData['idsite']);
        $tableName = Common::prefixTable('site');
        $siteData = $this->finalizeRow($siteData, $tableName);
        $logger->info('[SitePortableBackup] Erstelle neue Site mit Feldern: ' . implode(', ', array_keys($siteData)));
        return $this->insertSite($siteData);
    }

    private function importSiteUrl(array $record, $newIdSite, $lineNumber)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $urlData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $urlData['idsite'] = $newIdSite;
        unset($urlData['idsite_url']);

        if (empty($urlData['url'])) {
            return;
        }

        $tableName = Common::prefixTable('site_url');
        $exists = Db::fetchOne(
            'SELECT COUNT(*) FROM ' . $this->quotedIdentifier($tableName) . ' WHERE idsite = ? AND url = ?',
            array($newIdSite, $urlData['url'])
        );
        if ((int) $exists > 0) {
            return;
        }

        Db::get()->insert($tableName, $this->finalizeRow($urlData, $tableName));
    }

    private function importGoal(array $record, $newIdSite, $lineNumber, array &$idMapping, array &$reservedGoalIds, $logger)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $goalData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        if (!isset($goalData['idgoal'])) {
            throw new \Exception('Goal ohne idgoal');
        }

        $oldGoalId = $goalData['idgoal'];
        $goalData['idsite'] = $newIdSite;
        $tableName = Common::prefixTable('goal');

        $existingGoalId = $this->findExistingGoalId($newIdSite, $goalData);
        if ($existingGoalId) {
            $idMapping['goal'][$oldGoalId] = $existingGoalId;
            $logger->info('[SitePortableBackup] Goal ' . $oldGoalId . ' wiederverwendet als ' . $existingGoalId);
            return;
        }

        $preferred = $oldGoalId;
        if ($this->recordExists($tableName, 'idgoal', $newIdSite, $preferred)) {
            $preferred = 0;
        }
        $max = (int) Db::fetchOne(
            'SELECT MAX(idgoal) FROM ' . $this->quotedIdentifier($tableName) . ' WHERE idsite = ?',
            array($newIdSite)
        );
        $newGoalId = $this->allocateSequentialId($preferred, $reservedGoalIds, $max);
        $goalData['idgoal'] = $newGoalId;

        Db::get()->insert($tableName, $this->finalizeRow($goalData, $tableName));
        $idMapping['goal'][$oldGoalId] = $newGoalId;
    }

    private function findExistingGoalId($idSite, array $goalData)
    {
        $tableName = Common::prefixTable('goal');
        $existing = Db::fetchOne(
            'SELECT idgoal FROM ' . $this->quotedIdentifier($tableName)
            . ' WHERE idsite = ? AND name = ? AND match_attribute = ? AND pattern = ? AND pattern_type = ?'
            . ' ORDER BY deleted ASC, idgoal ASC',
            array(
                $idSite,
                isset($goalData['name']) ? $goalData['name'] : '',
                isset($goalData['match_attribute']) ? $goalData['match_attribute'] : '',
                isset($goalData['pattern']) ? $goalData['pattern'] : '',
                isset($goalData['pattern_type']) ? $goalData['pattern_type'] : ''
            )
        );

        if ($existing === false || $existing === null || $existing === '') {
            return null;
        }
        return $existing;
    }

    private function importCustomDimension(array $record, $newIdSite, $lineNumber, array &$reservedDimensionIds)
    {
        $tableName = Common::prefixTable('custom_dimensions');
        if (!$this->tableExists($tableName)) {
            $this->warnOnce(
                'skip-custom-dimensions',
                'Tabelle custom_dimensions existiert nicht. Custom Dimensions werden übersprungen.'
            );
            return;
        }

        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $data = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $data['idsite'] = $newIdSite;

        if (isset($data['index'], $data['scope'])) {
            $existing = Db::fetchOne(
                'SELECT idcustomdimension FROM ' . $this->quotedIdentifier($tableName)
                . ' WHERE idsite = ? AND `scope` = ? AND `index` = ?',
                array($newIdSite, $data['scope'], $data['index'])
            );
            if ($existing !== false && $existing !== null && $existing !== '') {
                return;
            }
        }

        $preferred = isset($data['idcustomdimension']) ? $data['idcustomdimension'] : 0;
        if ($this->recordExists($tableName, 'idcustomdimension', $newIdSite, $preferred)) {
            $preferred = 0;
        }
        $max = (int) Db::fetchOne(
            'SELECT MAX(idcustomdimension) FROM ' . $this->quotedIdentifier($tableName) . ' WHERE idsite = ?',
            array($newIdSite)
        );
        $data['idcustomdimension'] = $this->allocateSequentialId($preferred, $reservedDimensionIds, $max);

        Db::get()->insert($tableName, $this->finalizeRow($data, $tableName));
    }

    private function importLogAction(array $record, array &$idMapping)
    {
        $actionData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        if (!isset($record['original_id'])) {
            throw new \Exception('log_action ohne original_id');
        }
        if (!isset($actionData['name'], $actionData['type'], $actionData['hash'])) {
            throw new \Exception('log_action ohne name, type oder hash');
        }

        $oldActionId = $record['original_id'];
        $tableName = Common::prefixTable('log_action');
        $existing = Db::fetchRow(
            'SELECT idaction FROM ' . $this->quotedIdentifier($tableName) . ' WHERE name = ? AND type = ? AND hash = ?',
            array($actionData['name'], $actionData['type'], $actionData['hash'])
        );

        if ($existing) {
            $idMapping['action'][$oldActionId] = $existing['idaction'];
            return;
        }

        unset($actionData['idaction']);
        Db::get()->insert($tableName, $this->finalizeRow($actionData, $tableName));
        $idMapping['action'][$oldActionId] = Db::get()->lastInsertId();
    }

    private function importVisit(array $record, $newIdSite, $lineNumber, array &$idMapping)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        if (!isset($record['original_id'])) {
            throw new \Exception('Visit ohne original_id');
        }

        $visitData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $oldVisitId = $record['original_id'];
        unset($visitData['idvisit']);
        $visitData['idsite'] = $newIdSite;

        $tableName = Common::prefixTable('log_visit');
        $visitData = $this->remapActionReferences($visitData, $tableName, $idMapping['action']);
        Db::get()->insert($tableName, $this->finalizeRow($visitData, $tableName));

        $idMapping['visit'] = array($oldVisitId => Db::get()->lastInsertId());
        $idMapping['link_va'] = array();
    }

    private function importLinkVisitAction(array $record, $newIdSite, $lineNumber, array &$idMapping, $logger)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $actionData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $visitOriginalId = isset($record['visit_original_id']) ? $record['visit_original_id'] : null;
        $oldLinkId = isset($actionData['idlink_va']) ? $actionData['idlink_va'] : null;

        $actionData['idsite'] = $newIdSite;
        $actionData['idvisit'] = $this->requireMappedId($idMapping['visit'], $visitOriginalId, 'Visit-ID', $lineNumber);
        $tableName = Common::prefixTable('log_link_visit_action');
        $actionData = $this->remapActionReferences($actionData, $tableName, $idMapping['action']);
        unset($actionData['idlink_va']);

        Db::get()->insert($tableName, $this->finalizeRow($actionData, $tableName));
        if ($oldLinkId !== null && $oldLinkId !== '' && $oldLinkId !== 0 && $oldLinkId !== '0') {
            $idMapping['link_va'][$oldLinkId] = Db::get()->lastInsertId();
        } else {
            $logger->warning('[SitePortableBackup] log_link_visit_action ohne idlink_va in Zeile ' . $lineNumber);
        }
    }

    private function importConversion(array $record, $newIdSite, $lineNumber, array &$idMapping)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $convData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $visitOriginalId = isset($record['visit_original_id']) ? $record['visit_original_id'] : null;

        $convData['idsite'] = $newIdSite;
        $convData['idvisit'] = $this->requireMappedId($idMapping['visit'], $visitOriginalId, 'Visit-ID', $lineNumber);

        if (isset($convData['idgoal']) && isset($idMapping['goal'][$convData['idgoal']])) {
            $convData['idgoal'] = $idMapping['goal'][$convData['idgoal']];
        }
        if (isset($convData['idlink_va']) && $convData['idlink_va'] !== null && $convData['idlink_va'] !== '' && $convData['idlink_va'] !== 0 && $convData['idlink_va'] !== '0') {
            if (isset($idMapping['link_va'][$convData['idlink_va']])) {
                $convData['idlink_va'] = $idMapping['link_va'][$convData['idlink_va']];
            } else {
                $convData['idlink_va'] = null;
            }
        }

        unset($convData['idvisit_goal']);
        $tableName = Common::prefixTable('log_conversion');
        $convData = $this->remapActionReferences($convData, $tableName, $idMapping['action']);
        Db::get()->insert($tableName, $this->finalizeRow($convData, $tableName));
    }

    private function importConversionItem(array $record, $newIdSite, $lineNumber, array &$idMapping)
    {
        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $itemData = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $visitOriginalId = isset($record['visit_original_id']) ? $record['visit_original_id'] : null;

        $itemData['idsite'] = $newIdSite;
        $itemData['idvisit'] = $this->requireMappedId($idMapping['visit'], $visitOriginalId, 'Visit-ID', $lineNumber);
        unset($itemData['idvisit_product']);

        $tableName = Common::prefixTable('log_conversion_item');
        $itemData = $this->remapActionReferences($itemData, $tableName, $idMapping['action']);
        Db::get()->insert($tableName, $this->finalizeRow($itemData, $tableName));
    }

    private function importPageViewTime(array $record, $newIdSite, $lineNumber, array &$idMapping)
    {
        $tableName = Common::prefixTable('log_page_view_time');
        if (!$this->tableExists($tableName)) {
            $this->warnOnce(
                'skip-page-view-time',
                'Tabelle log_page_view_time existiert nicht. Verweildauer-Zeilen werden übersprungen. '
                . 'Auf Matomo 4/5 bleibt die Zeit in time_spent_ref_action.'
            );
            return;
        }

        $newIdSite = $this->requireSiteId($newIdSite, $lineNumber);
        $data = isset($record['data']) && is_array($record['data']) ? $record['data'] : array();
        $visitOriginalId = isset($record['visit_original_id']) ? $record['visit_original_id'] : null;
        $oldLinkId = isset($data['idlink_va']) ? $data['idlink_va'] : null;

        $data['idsite'] = $newIdSite;
        $data['idvisit'] = $this->requireMappedId($idMapping['visit'], $visitOriginalId, 'Visit-ID', $lineNumber);
        $data['idlink_va'] = $this->requireMappedId($idMapping['link_va'], $oldLinkId, 'idlink_va', $lineNumber);
        unset($data['idpageviewtime']);

        $data = $this->remapActionReferences($data, $tableName, $idMapping['action']);
        Db::get()->insert($tableName, $this->finalizeRow($data, $tableName));
    }

    private function recordExists($tableName, $idColumn, $idSite, $id)
    {
        $id = (int) $id;
        if ($id <= 0) {
            return false;
        }

        $found = Db::fetchOne(
            'SELECT ' . $this->quotedIdentifier($idColumn)
            . ' FROM ' . $this->quotedIdentifier($tableName)
            . ' WHERE idsite = ? AND ' . $this->quotedIdentifier($idColumn) . ' = ?',
            array($idSite, $id)
        );

        return $found !== false && $found !== null && $found !== '';
    }

    private function requireSiteId($newIdSite, $lineNumber)
    {
        if (!$newIdSite) {
            throw new \Exception(
                'Keine Ziel-Site bekannt (Zeile ' . $lineNumber . '). Die Backup-Datei enthält keine Site-Metadaten.'
            );
        }
        return $newIdSite;
    }

    private function rollBackImport($logger, $e)
    {
        $logger->error('[SitePortableBackup] Import abgebrochen: ' . $e->getMessage());
        try {
            Db::get()->rollBack();
            $logger->info('[SitePortableBackup] Rollback erfolgreich');
        } catch (\Exception $rollbackException) {
            $logger->error('[SitePortableBackup] Fehler beim Rollback: ' . $rollbackException->getMessage());
        }
    }

    private function insertSite($data)
    {
        $logger = Log::getInstance();
        $tableName = Common::prefixTable('site');

        try {
            Db::get()->insert($tableName, $data);
            $newId = Db::get()->lastInsertId();
            $logger->info('[SitePortableBackup] Site erfolgreich eingefügt mit ID: ' . $newId);
            return $newId;
        } catch (\Exception $e) {
            $logger->error('[SitePortableBackup] Fehler beim Einfügen der Site: ' . $e->getMessage());
            throw $e;
        }
    }

    private function raiseRuntimeLimits()
    {
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $currentMemoryLimit = $this->parseMemoryLimit(ini_get('memory_limit'));
        if ($currentMemoryLimit < 512 * 1024 * 1024) {
            @ini_set('memory_limit', '512M');
        }
    }

    private function getPluginVersion()
    {
        $path = __DIR__ . '/plugin.json';
        if (!is_readable($path)) {
            return '0';
        }
        $info = json_decode(file_get_contents($path), true);
        if (is_array($info) && !empty($info['version'])) {
            return $info['version'];
        }
        return '0';
    }

    private function getMatomoVersion()
    {
        if (class_exists('\\Piwik\\Version')) {
            return \Piwik\Version::VERSION;
        }
        return null;
    }

    private function warnOnce($key, $message)
    {
        if (isset($this->warningsEmitted[$key])) {
            return;
        }
        $this->warningsEmitted[$key] = true;
        Log::getInstance()->warning('[SitePortableBackup] ' . $message);
    }
}

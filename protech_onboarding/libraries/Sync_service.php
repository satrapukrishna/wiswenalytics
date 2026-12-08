<?php
/**
 * Pull Protech TXN data and insert readings of REGISTERED, ACTIVE sensors only
 * into {logs_today} (NIFT newbms_device_sensor_logs_today). Safe to run repeatedly:
 * the unique key (DeviceProtechSensorID, TxnDate, TxnFrom, TxnTo) turns re-inserts
 * into no-ops. Every Protech call is logged in {api_batches}; its BatchID is stamped
 * on the rows it inserted.
 */
class Sync_service
{
    const DECIMAL_LIMIT = 99999999.9999; // NIFT logs_today readings are decimal(12,4)

    private $db;
    private $api;
    private $log;
    private $onboarding;
    private $cfg;

    public function __construct(Database $db, Protech_api $api, Sync_log_model $log, Protech_model $onboarding, array $cfg)
    {
        $this->db = $db;
        $this->api = $api;
        $this->log = $log;
        $this->onboarding = $onboarding;
        $this->cfg = $cfg;
    }

    /**
     * Sync one store (or every enabled store when $storeCode is null).
     * @param DateTime|null $date null = today (+ yesterday shortly after midnight)
     * @return array run results
     */
    public function sync($storeCode = null, DateTime $date = null, $trigger = 'CRON')
    {
        $this->log->reapStale();
        $stores = $this->enabledStores($storeCode);
        if ($storeCode !== null && !$stores) {
            throw new InvalidArgumentException("Store '$storeCode' is unknown, inactive or has sync switched off.");
        }
        $dates = $date ? [$date] : $this->defaultDates();
        $results = [];
        foreach ($stores as $store) {
            foreach ($dates as $d) {
                $results[] = $this->syncOne($store, $d, $trigger);
            }
        }
        return $results;
    }

    /** Today, plus yesterday during the catch-up window after midnight. */
    public function defaultDates()
    {
        $now = new DateTime();
        $minutes = (int) $now->format('G') * 60 + (int) $now->format('i');
        $catchup = isset($this->cfg['yesterday_catchup_minutes']) ? (int) $this->cfg['yesterday_catchup_minutes'] : 60;
        $dates = [];
        if ($minutes < $catchup) {
            $dates[] = new DateTime('yesterday');
        }
        $dates[] = new DateTime('today');
        return $dates;
    }

    private function enabledStores($storeCode)
    {
        $sql = 'SELECT sc.VendorStoreCodeID AS StoreCodeID, sc.StoreCode
                  FROM {stores} sc
                  JOIN {protech_stores} ps ON ps.VendorStoreCodeID = sc.VendorStoreCodeID
                 WHERE sc.VendorID = ? AND ps.SyncEnabled = 1 AND sc.IsActive = 1';
        $params = [$this->onboarding->vendorId()];
        if ($storeCode !== null) {
            $sql .= ' AND sc.StoreCode = ?';
            $params[] = $storeCode;
        }
        return $this->db->all($sql . ' ORDER BY sc.StoreCode', $params);
    }

    private function syncOne(array $store, DateTime $date, $trigger)
    {
        $code = $store['StoreCode'];
        $storeId = (int) $store['StoreCodeID'];
        $ymd = $date->format('Y-m-d');
        $counts = array_fill_keys(Sync_log_model::COUNT_COLS, 0);
        $lockName = 'protech_sync_' . $storeId;

        $runId = $this->log->start('SYNC', $code, $ymd, $trigger);
        if (!$this->db->lock($lockName, 0)) {
            $this->log->finish($runId, $counts, 'SKIPPED', 'Another sync for this store is running');
            return ['runId' => $runId, 'store' => $code, 'date' => $ymd, 'status' => 'SKIPPED', 'counts' => $counts, 'error' => 'Another sync for this store is running'];
        }

        $status = 'SUCCESS';
        $error = null;
        $batchId = null;
        try {
            $batchId = $this->log->batchStart($storeId, $ymd, json_encode(['StoreCode' => $code, 'QueryDate' => $date->format('d/m/Y'), 'Type' => 'TXN']));
            try {
                $rows = $this->api->fetch($code, $date);
            } catch (Throwable $e) {
                $call = $this->api->lastCall();
                $this->log->batchFinish($batchId, 'FAILED', $call['http'], 0, $e->getMessage());
                throw $e;
            }
            $call = $this->api->lastCall();
            $this->log->batchFinish($batchId, 'SUCCESS', $call['http'], count($rows));
            $payloadId = null;
            if (!empty($this->cfg['store_raw_payloads']) && $call['raw'] !== null) {
                $payloadId = $this->log->rawPayload($batchId, $storeId, $code, $call['raw']);
            }
            $counts['Fetched'] = count($rows);

            $sensorMap = [];
            foreach ($this->onboarding->registeredSensors($storeId) as $key => $s) {
                if ($s['IsActive']) {
                    $sensorMap[$key] = (int) $s['SensorID'];
                }
            }

            $batch = [];
            $latest = [];
            $invalidSamples = [];
            foreach ($rows as $raw) {
                $err = null;
                $r = Data_processor::reading($raw, $err);
                if ($r === null || !$this->inRange($r)) {
                    $counts['Invalid']++;
                    if (count($invalidSamples) < 5) {
                        $invalidSamples[] = $err ?: 'value out of range';
                    }
                    continue;
                }
                if (!isset($sensorMap[$r['key']])) {
                    $counts['Unregistered']++;
                    continue;
                }
                $sid = $sensorMap[$r['key']];
                $counts['Matched']++;
                $uk = $sid . '|' . $r['TxnDate'] . '|' . $r['TxnFrom'] . '|' . $r['TxnTo'];
                $batch[$uk] = [$batchId, $payloadId, $sid, $r['TxnDate'], $r['TxnFrom'], $r['TxnTo'], $r['PrvReading'], $r['CurReading'], $r['Consumption']];
                if (!isset($latest[$sid]) || $r['TxnDate'] > $latest[$sid]) {
                    $latest[$sid] = $r['TxnDate'];
                }
            }
            $counts['Duplicate'] += $counts['Matched'] - count($batch);

            $chunk = isset($this->cfg['insert_chunk']) ? max(1, (int) $this->cfg['insert_chunk']) : 500;
            foreach (array_chunk(array_values($batch), $chunk) as $rowsChunk) {
                try {
                    $inserted = $this->insertChunk($rowsChunk);
                    $counts['Inserted'] += $inserted;
                    $counts['Duplicate'] += count($rowsChunk) - $inserted;
                } catch (Throwable $e) {
                    $counts['Failed'] += count($rowsChunk);
                    $status = 'PARTIAL';
                    $error = 'Insert failed: ' . $e->getMessage();
                    $this->log->error('sync', "$code $ymd: $error");
                }
            }

            // NIFT keeps only LastTxnDate on the sensor; the latest value is read from logs_today.
            $upd = $this->db->pdo()->prepare($this->db->sql(
                'UPDATE {sensors} SET LastTxnDate = GREATEST(COALESCE(LastTxnDate, \'1970-01-01\'), ?) WHERE DeviceProtechSensorID = ?'
            ));
            foreach ($latest as $sid => $txnDate) {
                $upd->execute([$txnDate, $sid]);
            }

            if ($counts['Invalid'] && $error === null) {
                $error = 'Invalid rows skipped, e.g.: ' . implode('; ', array_unique($invalidSamples));
            }
        } catch (Throwable $e) {
            $status = 'FAILED';
            $error = $e->getMessage();
            $this->log->error('sync', "$code $ymd: $error");
        }

        try {
            $this->log->finish($runId, $counts, $status, $error, $batchId);
            $this->db->run('UPDATE {protech_stores} SET LastSyncAt = NOW(), LastSyncStatus = ? WHERE VendorStoreCodeID = ?', [$status, $storeId]);
        } finally {
            $this->db->unlock($lockName);
        }
        return ['runId' => $runId, 'batchId' => $batchId, 'store' => $code, 'date' => $ymd, 'status' => $status, 'counts' => $counts, 'error' => $error];
    }

    /** Multi-row insert; returns the number of NEW rows (duplicates report 0). */
    private function insertChunk(array $rows)
    {
        $sql = 'INSERT INTO {logs_today} (BatchID, RawPayloadID, DeviceProtechSensorID, TxnDate, TxnFrom, TxnTo, PrvReading, CurReading, Consumption) VALUES ' .
            implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')) .
            ' ON DUPLICATE KEY UPDATE DeviceProtechSensorID = DeviceProtechSensorID';
        $params = [];
        foreach ($rows as $row) {
            foreach ($row as $v) {
                $params[] = $v;
            }
        }
        return $this->db->run($sql, $params)->rowCount();
    }

    private function inRange(array $r)
    {
        foreach (['PrvReading', 'CurReading', 'Consumption'] as $f) {
            if (abs((float) $r[$f]) > self::DECIMAL_LIMIT) {
                return false;
            }
        }
        return true;
    }
}

<?php
/**
 * Daily rollup {logs_today} -> {logs_daily} (NIFT tables; rules in Data_processor::aggregate)
 * and purge of old raw rows. Idempotent: one row per (DeviceProtechSensorID, SummaryDate),
 * found and UPDATEd, otherwise INSERTed, under a per-store lock. (NIFT's own unique key is
 * (sensor, TxnFrom, TxnTo), which changes as a day fills, so it cannot drive the upsert.)
 */
class Rollup_service
{
    private $db;
    private $log;
    private $cfg;

    public function __construct(Database $db, Sync_log_model $log, array $cfg)
    {
        $this->db = $db;
        $this->log = $log;
        $this->cfg = $cfg;
    }

    /**
     * Roll up one date for every RollupEnabled store (or one store).
     * @param bool $purge also purge old raw rows afterwards (cron only)
     */
    public function rollup(DateTime $date = null, $storeCode = null, $trigger = 'CRON', $purge = false)
    {
        $this->log->reapStale();
        $date = $date ?: new DateTime('yesterday');
        $stores = $this->stores($storeCode);
        if ($storeCode !== null && !$stores) {
            throw new InvalidArgumentException("Store '$storeCode' is unknown, inactive or has rollup switched off.");
        }
        $results = [];
        foreach ($stores as $store) {
            $results[] = $this->rollupStore($store, $date, $trigger);
            if ($purge) {
                $p = $this->purge($store, $trigger);
                if ($p) {
                    $results[] = $p;
                }
            }
        }
        return $results;
    }

    private function stores($storeCode)
    {
        $sql = 'SELECT sc.VendorStoreCodeID AS StoreCodeID, sc.StoreCode
                  FROM {stores} sc
                  JOIN {protech_stores} ps ON ps.VendorStoreCodeID = sc.VendorStoreCodeID
                 WHERE ps.RollupEnabled = 1 AND sc.IsActive = 1';
        $params = [];
        if ($storeCode !== null) {
            $sql .= ' AND sc.StoreCode = ?';
            $params[] = $storeCode;
        }
        return $this->db->all($sql . ' ORDER BY sc.StoreCode', $params);
    }

    /** @return array SensorID => AggregationMode, for sensors included in daily rollups */
    private function sensorModes($storeId)
    {
        $rows = $this->db->all(
            'SELECT s.DeviceProtechSensorID AS SensorID, COALESCE(st.AggregationMode, \'SUM\') AS AggregationMode
               FROM {sensors} s
               JOIN {devices} d ON d.DeviceID = s.DeviceID
               LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID
              WHERE d.VendorStoreCodeID = ? AND s.ExcludeFromDaily = 0',
            [(int) $storeId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['SensorID']] = strtoupper($r['AggregationMode']);
        }
        return $out;
    }

    private function rollupStore(array $store, DateTime $date, $trigger)
    {
        $storeId = (int) $store['StoreCodeID'];
        $ymd = $date->format('Y-m-d');
        $counts = array_fill_keys(Sync_log_model::COUNT_COLS, 0);
        $runId = $this->log->start('ROLLUP', $store['StoreCode'], $ymd, $trigger);
        $status = 'SUCCESS';
        $error = null;
        $lock = 'protech_rollup_' . $storeId;
        if (!$this->db->lock($lock, 30)) {
            $this->log->finish($runId, $counts, 'SKIPPED', 'Another rollup for this store is running');
            return ['runId' => $runId, 'type' => 'ROLLUP', 'store' => $store['StoreCode'], 'date' => $ymd, 'status' => 'SKIPPED', 'counts' => $counts, 'error' => null];
        }
        try {
            $modes = $this->sensorModes($storeId);
            if ($modes) {
                $dayStart = $ymd . ' 00:00:00';
                $dayEnd = date('Y-m-d', strtotime($ymd . ' +1 day')) . ' 00:00:00';
                // Readings overlapping the day: TxnFrom < dayEnd AND TxnTo > dayStart.
                // TxnDate bound keeps the index range small (intervals are short).
                $rows = $this->db->all(
                    'SELECT DeviceProtechSensorID AS SensorID, TxnDate, TxnFrom, TxnTo, PrvReading, CurReading, Consumption
                       FROM {logs_today}
                      WHERE DeviceProtechSensorID IN (' . Database::intList(array_keys($modes)) . ')
                        AND TxnDate >= ? AND TxnDate < ? AND TxnFrom < ? AND TxnTo > ?
                      ORDER BY DeviceProtechSensorID, TxnDate, TxnFrom',
                    [$dayStart, date('Y-m-d H:i:s', strtotime($dayEnd . ' +1 day')), $dayEnd, $dayStart]
                );
                $counts['Fetched'] = count($rows);
                $bySensor = [];
                foreach ($rows as $r) {
                    $bySensor[(int) $r['SensorID']][] = $r;
                }

                $cols = ['TxnFrom', 'TxnTo', 'AggregationMode', 'Consumption', 'MinValue', 'MaxValue', 'LatestValue',
                         'State1Seconds', 'State0Seconds', 'EventCount', 'UnknownSeconds', 'RawData'];
                $this->db->transaction(function (Database $db) use ($bySensor, $modes, $ymd, $dayStart, $dayEnd, $cols, &$counts) {
                    $existing = [];
                    foreach ($db->all(
                        'SELECT DeviceProtechSensorID, MIN(DeviceSensorDailyLogID) AS ID FROM {logs_daily}
                          WHERE SummaryDate = ? AND DeviceProtechSensorID IN (' . Database::intList(array_keys($bySensor)) . ')
                          GROUP BY DeviceProtechSensorID',
                        [$ymd]
                    ) as $e) {
                        $existing[(int) $e['DeviceProtechSensorID']] = (int) $e['ID'];
                    }
                    $set = implode(', ', array_map(function ($c) { return "`$c` = ?"; }, $cols));
                    $upd = $db->pdo()->prepare($db->sql("UPDATE {logs_daily} SET $set WHERE DeviceSensorDailyLogID = ?"));
                    $ins = $db->pdo()->prepare($db->sql(
                        'INSERT INTO {logs_daily} (DeviceProtechSensorID, SummaryDate, `' . implode('`, `', $cols) . '`) VALUES (?, ?' .
                        str_repeat(', ?', count($cols)) . ')'
                    ));
                    foreach ($bySensor as $sid => $readings) {
                        $a = Data_processor::aggregate($readings, $modes[$sid], $dayStart, $dayEnd);
                        if ($a === null) {
                            continue; // nothing timestamped on this day
                        }
                        $counts['Matched']++;
                        $vals = [];
                        foreach ($cols as $c) {
                            $vals[] = $a[$c];
                        }
                        if (isset($existing[$sid])) {
                            $vals[] = $existing[$sid];
                            $upd->execute($vals);
                            $counts['Duplicate']++;
                        } else {
                            $ins->execute(array_merge([$sid, $ymd], $vals));
                            $counts['Inserted']++;
                        }
                    }
                });
            }
        } catch (Throwable $e) {
            $status = 'FAILED';
            $error = $e->getMessage();
            $this->log->error('rollup', $store['StoreCode'] . " $ymd: $error");
        } finally {
            $this->db->unlock($lock);
        }
        $this->log->finish($runId, $counts, $status, $error);
        return ['runId' => $runId, 'type' => 'ROLLUP', 'store' => $store['StoreCode'], 'date' => $ymd, 'status' => $status, 'counts' => $counts, 'error' => $error];
    }

    /**
     * Delete raw rows older than the retention window for this store's sensors,
     * after (re)rolling up each of those days so no data is lost.
     */
    private function purge(array $store, $trigger)
    {
        $days = isset($this->cfg['today_retention_days']) ? max(1, (int) $this->cfg['today_retention_days']) : 2;
        $cutoff = date('Y-m-d', strtotime("-$days day")) . ' 00:00:00';
        $ids = array_map('intval', $this->db->column(
            'SELECT s.DeviceProtechSensorID FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID WHERE d.VendorStoreCodeID = ?',
            [(int) $store['StoreCodeID']]
        ));
        if (!$ids) {
            return null;
        }
        $in = Database::intList($ids);
        $dates = $this->db->column("SELECT DISTINCT DATE(TxnDate) FROM {logs_today} WHERE DeviceProtechSensorID IN ($in) AND TxnDate < ? ORDER BY 1", [$cutoff]);
        if (!$dates) {
            return null;
        }
        $runId = $this->log->start('PURGE', $store['StoreCode'], end($dates), $trigger);
        $counts = array_fill_keys(Sync_log_model::COUNT_COLS, 0);
        try {
            foreach ($dates as $d) {
                if (!$this->log->lastRollupFor($d, $store['StoreCode'])) {
                    $res = $this->rollupStore($store, new DateTime($d), $trigger . ' (pre-purge)');
                    if ($res['status'] !== 'SUCCESS') {
                        $this->log->finish($runId, $counts, 'SKIPPED', "Rollup of $d failed - raw rows kept");
                        return null;
                    }
                }
            }
            $counts['Matched'] = $this->db->run("DELETE FROM {logs_today} WHERE DeviceProtechSensorID IN ($in) AND TxnDate < ?", [$cutoff])->rowCount();
            $this->log->finish($runId, $counts, 'SUCCESS', 'Deleted raw rows before ' . $cutoff);
            return ['runId' => $runId, 'type' => 'PURGE', 'store' => $store['StoreCode'], 'date' => end($dates), 'status' => 'SUCCESS', 'counts' => $counts, 'error' => null];
        } catch (Throwable $e) {
            $this->log->error('purge', $store['StoreCode'] . ': ' . $e->getMessage());
            $this->log->finish($runId, $counts, 'FAILED', $e->getMessage());
            return null;
        }
    }
}

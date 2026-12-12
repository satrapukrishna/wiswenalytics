<?php
/**
 * Current value of dummy / virtual sensors, manual updates, snapshots and history.
 *
 * Value of a dummy sensor (resolve()):
 *   INACTIVE sensor or device  -> no value (source INACTIVE)
 *   ValueMode DEFAULT          -> DefaultValue                                        (source DEFAULT)
 *   ValueMode MANUAL           -> ManualValue; DefaultValue until one is entered      (source MANUAL / DEFAULT)
 *   ValueMode MAPPED           -> the enabled mapping's source value, DIRECT or
 *                                 TRANSFORM (v x Multiplier + ValueOffset, optional clamp) (source MAPPED)
 *                                 source unavailable (disabled mapping, stale/inactive/missing source, loop):
 *                                 FallbackValue when FallbackEnabled (source FALLBACK), else no value (UNAVAILABLE)
 * Values outside MinimumValue..MaximumValue are flagged (OutOfRange), not changed.
 *
 * Writes only to {dummy_sensors} (manual value) and {dummy_readings} (history). Real sensors are read only.
 */
class Dummy_reading_service
{
    const SOURCES = ['DEFAULT', 'MANUAL', 'MAPPED', 'FALLBACK', 'UNAVAILABLE', 'INACTIVE'];
    const MAX_DEPTH = 10;

    private $db;
    private $cfg;
    /** @var Sensor_monitor_model */
    private $monitor;
    private $rows = [];

    public function __construct(Database $db, array $cfg, Sensor_monitor_model $monitor)
    {
        $this->db = $db;
        $this->cfg = $cfg + ['snapshot_minutes' => 5, 'retention_days' => 90, 'default_stale_minutes' => 120];
        $this->monitor = $monitor;
    }

    // ----------------------------------------------------------- resolution

    /**
     * @return array Value (float|null), Source, SourceRef, UpdatedAt, OutOfRange, Reason
     */
    public function resolve($sensorId, array $visited = [])
    {
        $s = $this->row($sensorId);
        if (!$s) {
            return $this->result(null, 'UNAVAILABLE', null, null, null, 'Dummy sensor D' . (int) $sensorId . ' not found');
        }
        return $this->resolveRow($s, $visited);
    }

    /**
     * Result of a mapping before it is saved (Virtual Sensor Mapping form).
     * @return array resolve() result + SourceValue
     */
    public function preview($targetId, array $in)
    {
        $t = $this->row($targetId);
        if (!$t) {
            throw new InvalidArgumentException('Choose the target dummy sensor');
        }
        $kind = strtoupper((string) (isset($in['SourceKind']) ? $in['SourceKind'] : ''));
        $source = (int) (isset($in['SourceSensorID']) ? $in['SourceSensorID'] : 0);
        if (!$source || !in_array($kind, ['DUMMY', 'ACTUAL'], true)) {
            throw new InvalidArgumentException('Choose the source sensor');
        }
        if ($kind === 'DUMMY' && ($loop = po_app('mappings')->cyclePath($targetId, $source))) {
            throw new DomainException('Circular mapping: ' . implode(' → ', $loop));
        }
        $method = strtoupper((string) (isset($in['Method']) ? $in['Method'] : 'DIRECT')) === 'TRANSFORM' ? 'TRANSFORM' : 'DIRECT';
        $num = function ($k, $d) use ($in) { return isset($in[$k]) && is_numeric($in[$k]) ? (float) $in[$k] : $d; };
        $fake = array_merge($t, [
            'Status' => 'ACTIVE', 'DeviceStatus' => 'ACTIVE', 'ValueMode' => 'MAPPED', 'MappingID' => -1, 'MappingEnabled' => 1,
            'SourceKind' => $kind, 'SourceSensorID' => $source, 'Method' => $method,
            'Multiplier' => $num('Multiplier', 1), 'ValueOffset' => $num('ValueOffset', 0), 'ClampToRange' => !empty($in['ClampToRange']) ? 1 : 0,
            'StaleMinutes' => (int) $num('StaleMinutes', (int) $this->cfg['default_stale_minutes']),
        ]);
        return $this->resolveRow($fake, []) + ['SourceValue' => null];
    }

    private function resolveRow(array $s, array $visited)
    {
        if ($s['Status'] !== 'ACTIVE' || $s['DeviceStatus'] !== 'ACTIVE') {
            return $this->result(null, 'INACTIVE', null, null, $s, 'Sensor or device is inactive');
        }
        $changed = $s['UpdatedDate'] ?: $s['CreatedDate'];
        switch ($s['ValueMode']) {
            case 'MANUAL':
                if ($s['ManualValue'] !== null) {
                    return $this->result((float) $s['ManualValue'], 'MANUAL', $s['ManualUpdatedBy'] ? 'by ' . $s['ManualUpdatedBy'] : null, $s['ManualUpdatedAt'], $s);
                }
                return $this->result((float) $s['DefaultValue'], 'DEFAULT', 'no manual value yet', $changed, $s);
            case 'MAPPED':
                $src = $this->mappedSource($s, $visited);
                if ($src['ok']) {
                    $v = $src['value'];
                    if ($s['Method'] === 'TRANSFORM') {
                        $v = $v * (float) $s['Multiplier'] + (float) $s['ValueOffset'];
                        if ((int) $s['ClampToRange']) {
                            if ($s['MinimumValue'] !== null) { $v = max($v, (float) $s['MinimumValue']); }
                            if ($s['MaximumValue'] !== null) { $v = min($v, (float) $s['MaximumValue']); }
                        }
                    }
                    return $this->result(round($v, 4), 'MAPPED', $src['ref'], $src['at'], $s) + ['SourceValue' => $src['value']];
                }
                if ((int) $s['FallbackEnabled'] && $s['FallbackValue'] !== null) {
                    return $this->result((float) $s['FallbackValue'], 'FALLBACK', $src['ref'], date('Y-m-d H:i:s'), $s, $src['reason']);
                }
                return $this->result(null, 'UNAVAILABLE', $src['ref'], null, $s, $src['reason']);
            default:
                return $this->result((float) $s['DefaultValue'], 'DEFAULT', null, $changed, $s);
        }
    }

    /** Value of the mapping source: ['ok', 'value', 'at', 'ref', 'reason'] */
    private function mappedSource(array $s, array $visited)
    {
        $no = function ($reason, $ref = null) { return ['ok' => false, 'value' => null, 'at' => null, 'ref' => $ref, 'reason' => $reason]; };
        if (!$s['MappingID']) {
            return $no('No mapping configured');
        }
        if (!(int) $s['MappingEnabled']) {
            return $no('Mapping is disabled');
        }
        $sid = (int) $s['SourceSensorID'];
        if ($s['SourceKind'] === 'DUMMY') {
            $visited[] = (int) $s['DummySensorID'];
            $ref = 'Dummy D' . $sid;
            if (in_array($sid, $visited, true) || count($visited) > self::MAX_DEPTH) {
                return $no('Circular or too deep mapping chain', $ref);
            }
            $r = $this->resolve($sid, $visited);
            $ref = 'Dummy D' . $sid . ($r['SensorName'] ? ' ' . $r['SensorName'] : '');
            if ($r['Value'] === null) {
                return $no('Source dummy sensor has no value (' . $r['Source'] . ')', $ref);
            }
            return ['ok' => true, 'value' => (float) $r['Value'], 'at' => $r['UpdatedAt'], 'ref' => $ref . ' [' . $r['Source'] . ']', 'reason' => null];
        }
        $a = $this->db->row(
            'SELECT s.DeviceProtechSensorID, s.SensorName, s.LineName, COALESCE(s.IsActive, 1) AS IsActive, s.LastTxnDate, d.IsActive AS DeviceActive,
                    d.DeviceName, ' . Sensor_model::lastReadingSql() . ' AS LastReading
               FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID WHERE s.DeviceProtechSensorID = ?',
            [$sid]
        );
        if (!$a) {
            return $no('Source sensor no longer exists', 'Actual #' . $sid);
        }
        $ref = 'Actual #' . $sid . ' ' . $a['SensorName'] . ($a['LineName'] !== '' ? ' / ' . $a['LineName'] : '') . ' · ' . $a['DeviceName'];
        if (!(int) $a['IsActive'] || !(int) $a['DeviceActive']) {
            return $no('Source sensor is inactive', $ref);
        }
        if (!$a['LastTxnDate'] || $a['LastReading'] === null) {
            return $no('Source sensor has no reading', $ref);
        }
        $age = (time() - strtotime($a['LastTxnDate'])) / 60;
        if ($age > (int) $s['StaleMinutes']) {
            return $no(sprintf('Source reading is %s old (limit %d min)', $this->monitor->duration($age), $s['StaleMinutes']), $ref);
        }
        return ['ok' => true, 'value' => (float) $a['LastReading'], 'at' => $a['LastTxnDate'], 'ref' => $ref, 'reason' => null];
    }

    private function result($value, $source, $ref, $at, $s, $reason = null)
    {
        $out = null;
        if ($value !== null && $s) {
            if ($s['MinimumValue'] !== null && $value < (float) $s['MinimumValue']) { $out = 'LOW'; }
            if ($s['MaximumValue'] !== null && $value > (float) $s['MaximumValue']) { $out = 'HIGH'; }
        }
        return ['Value' => $value, 'Source' => $source, 'SourceRef' => $ref, 'UpdatedAt' => $at, 'OutOfRange' => $out,
            'Reason' => $reason, 'SensorName' => $s ? $s['SensorName'] : null];
    }

    /** Sensor row with its mapping, cached per request. */
    private function row($id)
    {
        $id = (int) $id;
        if (!array_key_exists($id, $this->rows)) {
            $this->rows[$id] = $this->db->row(
                'SELECT ds.*, dd.Status AS DeviceStatus, dd.DeviceName, dd.DeviceCode, vm.MappingID, vm.SourceKind, vm.SourceSensorID, vm.Method,
                        vm.Multiplier, vm.ValueOffset, vm.ClampToRange, vm.StaleMinutes, vm.IsEnabled AS MappingEnabled
                   FROM {dummy_sensors} ds JOIN {dummy_devices} dd ON dd.DummyDeviceID = ds.DummyDeviceID
                   LEFT JOIN {virtual_mappings} vm ON vm.TargetSensorID = ds.DummySensorID WHERE ds.DummySensorID = ?',
                [$id]
            );
        }
        return $this->rows[$id];
    }

    public function forget()
    {
        $this->rows = [];
    }

    // --------------------------------------------------------- live status

    /** All dummy devices (optionally one) with every sensor resolved - Dummy Device Monitor. */
    public function overview($deviceId = null, $activeOnly = false)
    {
        $devices = po_app('dummy')->devices($activeOnly ? ['status' => 'ACTIVE'] : []);
        $out = [];
        foreach ($devices as $d) {
            if ($deviceId && (int) $d['DummyDeviceID'] !== (int) $deviceId) {
                continue;
            }
            $d['sensors'] = $this->sensorsResolved($d['DummyDeviceID']);
            $out[] = $d;
        }
        return ['devices' => $out, 'serverTime' => date('Y-m-d H:i:s')];
    }

    public function sensorsResolved($deviceId)
    {
        $rows = po_app('dummy')->sensors($deviceId);
        foreach ($rows as &$s) {
            $r = $this->resolve($s['DummySensorID']);
            $s += ['CurrentValue' => $r['Value'], 'ReadingSource' => $r['Source'], 'SourceRef' => $r['SourceRef'],
                'LastUpdated' => $r['UpdatedAt'], 'OutOfRange' => $r['OutOfRange'], 'Reason' => $r['Reason']];
        }
        return $rows;
    }

    /** Sensor Monitor: device header + sensors, same shape as Sensor_monitor_model::status() (IDs "D<id>"). */
    public function monitorStatus($deviceId)
    {
        $d = po_app('dummy')->requireDevice($deviceId);
        $summary = ['Sensors' => 0, 'Online' => 0, 'Offline' => 0, 'Disconnected' => 0, 'Simulated' => 0];
        $sensors = [];
        $last = null;
        foreach ($this->sensorsResolved($deviceId) as $s) {
            if ($s['Status'] !== 'ACTIVE') {
                continue;
            }
            $conn = $this->connectivity($s['ReadingSource']);
            $summary['Sensors']++;
            $summary[$conn === 'SIMULATED' ? 'Simulated' : ($conn === 'OFFLINE' ? 'Offline' : 'Disconnected')]++;
            if ($s['LastUpdated'] && (!$last || $s['LastUpdated'] > $last)) {
                $last = $s['LastUpdated'];
            }
            $sensors[] = $this->monitorSensor($s, $conn);
        }
        $device = ['DeviceID' => 'D' . $d['DummyDeviceID'], 'DeviceName' => $d['DeviceName'], 'DeviceCode' => $d['DeviceCode'], 'StoreCode' => $d['StoreCode'],
            'DeviceType' => $d['DeviceType'], 'CategoryName' => $d['CategoryName'], 'Kind' => 'DUMMY', 'LastReceived' => $last,
            'ConnectivityStatus' => 'SIMULATED', 'LastUpdatedText' => $last ? $this->ago($last) : 'No value'];
        return ['device' => $device, 'summary' => $summary, 'sensors' => $sensors, 'serverTime' => date('Y-m-d H:i:s')];
    }

    /** Sensor Monitor: readings of a dummy sensor in a window (from the history table), same shape as Sensor_monitor_model::readings(). */
    public function monitorReadings($sensorId, $range = '1D', $from = null, $to = null)
    {
        $s = po_app('dummy')->requireSensor($sensorId);
        $win = $this->monitor->window($range, $from, $to);
        $r = $this->resolve($sensorId);
        $s += ['CurrentValue' => $r['Value'], 'ReadingSource' => $r['Source'], 'SourceRef' => $r['SourceRef'], 'LastUpdated' => $r['UpdatedAt'], 'OutOfRange' => $r['OutOfRange']];
        $sensor = $this->monitorSensor($s, $this->connectivity($r['Source']));
        $h = $this->history($sensorId, $win['start'], $win['end']);
        $h['summary'] += ['ExpectedIntervalMinutes' => (int) $this->cfg['snapshot_minutes'], 'ExpectedIntervalSource' => 'SNAPSHOT',
            'MissingIntervals' => 0, 'TotalMissingMinutes' => 0, 'TotalMissingText' => '', 'MissingAtEndMinutes' => 0, 'MissingAtEndText' => ''];
        return ['filters' => $win, 'sensor' => $sensor] + $h;
    }

    private function monitorSensor(array $s, $conn)
    {
        return [
            'SensorID' => 'D' . $s['DummySensorID'], 'DeviceID' => 'D' . $s['DummyDeviceID'], 'Kind' => 'DUMMY',
            'SensorName' => $s['SensorName'], 'Label' => $s['SensorName'] . ($s['ParameterName'] ? ' · ' . $s['ParameterName'] : ''),
            'LineName' => $s['LineNumber'], 'MeterName' => $s['MeterNumber'], 'MeterSerial' => $s['MeterNumber'], 'LocationName' => '', 'UtilityName' => '',
            'SensorType' => $s['SensorType'], 'SensorTypeCode' => $s['SensorTypeCode'], 'AggregationMode' => $s['AggregationMode'],
            'UomName' => $s['Unit'], 'Multiplier' => 1, 'LastReading' => $s['CurrentValue'], 'LastTxnDate' => $s['LastUpdated'],
            'MinThreshold' => $s['MinimumValue'], 'MaxThreshold' => $s['MaximumValue'], 'IsStatus' => false,
            'ReadingSource' => $s['ReadingSource'], 'SourceRef' => $s['SourceRef'], 'OutOfRange' => $s['OutOfRange'],
            'ConnectivityStatus' => $conn, 'LastUpdatedText' => $s['LastUpdated'] ? $this->ago($s['LastUpdated']) : 'No value',
            'NoDataFor' => $s['ReadingSource'] === 'UNAVAILABLE' ? 'Source unavailable' : '',
            'DeviceName' => $s['DeviceName'], 'DeviceCode' => $s['DeviceCode'], 'StoreCode' => $s['StoreCode'],
        ];
    }

    /** Dummy sensors are SIMULATED; a mapped source that is down shows as OFFLINE (fallback) or DISCONNECTED. */
    private function connectivity($source)
    {
        return $source === 'FALLBACK' ? 'OFFLINE' : (in_array($source, ['UNAVAILABLE', 'INACTIVE'], true) ? 'DISCONNECTED' : 'SIMULATED');
    }

    private function ago($ts)
    {
        $m = max(0, (time() - strtotime($ts)) / 60);
        return $m < 1 ? 'Just now' : 'Updated ' . $this->monitor->duration($m) . ' ago';
    }

    // ------------------------------------------------------ manual values

    /**
     * Set the manual value of a sensor (must lie within min/max) and log it in the history.
     * @param bool $useManual also switch the sensor to ValueMode MANUAL
     */
    public function manualUpdate($sensorId, $value, $note, $user, $useManual = true)
    {
        $s = po_app('dummy')->requireSensor($sensorId);
        $v = Dummy_device_model::num($value, 'Value', false);
        Dummy_device_model::assertInRange($v, $s['MinimumValue'] === null ? null : (float) $s['MinimumValue'], $s['MaximumValue'] === null ? null : (float) $s['MaximumValue'], 'Value');
        $who = po_app('dummy')->who($user);
        $now = date('Y-m-d H:i:s');
        $this->db->transaction(function (Database $db) use ($s, $v, $note, $who, $now, $useManual) {
            $db->run(
                'UPDATE {dummy_sensors} SET ManualValue = ?, ManualUpdatedAt = ?, ManualUpdatedBy = ?' . ($useManual ? ", ValueMode = 'MANUAL'" : '') . ' WHERE DummySensorID = ?',
                [$v, $now, $who, (int) $s['DummySensorID']]
            );
            $this->log($s['DummySensorID'], $now, $v, 'MANUAL', 'by ' . $who, $note, $who);
        });
        $this->forget();
        return $this->resolve($sensorId);
    }

    /** Back to the default value (ValueMode DEFAULT; the last manual value is kept for reference). */
    public function resetToDefault($sensorId, $user)
    {
        $s = po_app('dummy')->requireSensor($sensorId);
        $who = po_app('dummy')->who($user);
        $this->db->run("UPDATE {dummy_sensors} SET ValueMode = 'DEFAULT', UpdatedBy = ? WHERE DummySensorID = ?", [$who, (int) $s['DummySensorID']]);
        $this->log($s['DummySensorID'], date('Y-m-d H:i:s'), (float) $s['DefaultValue'], 'DEFAULT', null, 'Reset to default', $who);
        $this->forget();
        return $this->resolve($sensorId);
    }

    // ------------------------------------------------- snapshots / history

    /**
     * Record the current value of every active dummy sensor (time rounded to the minute; re-runs in the same minute add nothing).
     * Rows get CreatedBy "snapshot:<user>" so they can be told apart from manual changes.
     * @return array ['sensors' => n, 'inserted' => n, 'at' => ts]
     */
    public function snapshot($user = 'cron')
    {
        $this->forget();
        $at = date('Y-m-d H:i:00');
        $ids = $this->db->column(
            "SELECT ds.DummySensorID FROM {dummy_sensors} ds JOIN {dummy_devices} dd ON dd.DummyDeviceID = ds.DummyDeviceID
              WHERE ds.Status = 'ACTIVE' AND dd.Status = 'ACTIVE' ORDER BY ds.DummySensorID"
        );
        $inserted = 0;
        foreach ($ids as $id) {
            $r = $this->resolve($id);
            $inserted += $this->log($id, $at, $r['Value'], $r['Source'], $r['SourceRef'], $r['Reason'], 'snapshot:' . $user);
        }
        return ['sensors' => count($ids), 'inserted' => $inserted, 'at' => $at];
    }

    /** Delete dummy history older than $days (only {dummy_readings}). */
    public function purge($days = null)
    {
        $days = max(1, (int) ($days ?: $this->cfg['retention_days']));
        return $this->db->run('DELETE FROM {dummy_readings} WHERE ReadingAt < ?', [date('Y-m-d 00:00:00', strtotime("-$days day"))])->rowCount();
    }

    /** Readings in [start, end], oldest first, in the monitor shape + Source / SourceRef, with min/max/avg. */
    public function history($sensorId, $start, $end)
    {
        $rows = $this->db->all(
            'SELECT ReadingAt, Value, Source, SourceRef, Note, CreatedBy FROM {dummy_readings} WHERE DummySensorID = ? AND ReadingAt BETWEEN ? AND ? ORDER BY ReadingAt',
            [(int) $sensorId, $start, $end]
        );
        $out = [];
        $vals = [];
        foreach ($rows as $r) {
            $v = $r['Value'] === null ? null : round((float) $r['Value'], 4);
            if ($v !== null) {
                $vals[] = $v;
            }
            $out[] = ['TxnDate' => $r['ReadingAt'], 'Reading' => $v, 'Consumption' => 0, 'MissingMinutes' => 0, 'MissingText' => '',
                'Source' => $r['Source'], 'SourceRef' => $r['SourceRef'], 'Note' => $r['Note'], 'By' => $r['CreatedBy']];
        }
        $n = count($out);
        return [
            'summary' => ['Readings' => $n, 'First' => $n ? $out[0]['TxnDate'] : null, 'Last' => $n ? $out[$n - 1]['TxnDate'] : null,
                'Min' => $vals ? min($vals) : null, 'Max' => $vals ? max($vals) : null, 'Avg' => $vals ? round(array_sum($vals) / count($vals), 4) : null],
            'readings' => $out,
        ];
    }

    /** @return int 1 when inserted, 0 when a row for that sensor + minute already exists */
    private function log($sensorId, $at, $value, $source, $ref, $note, $user)
    {
        return $this->db->run(
            'INSERT IGNORE INTO {dummy_readings} (DummySensorID, ReadingAt, Value, Source, SourceRef, Note, CreatedBy) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [(int) $sensorId, $at, $value, $source, $ref === null ? null : substr($ref, 0, 255), $note === null ? null : substr((string) $note, 0, 255), substr((string) $user, 0, 100)]
        )->rowCount();
    }
}

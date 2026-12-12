<?php
/**
 * Virtual sensor mappings: a dummy sensor (target) takes its value from a source sensor,
 * either another dummy sensor (SourceKind DUMMY) or a real onboarded sensor (SourceKind ACTUAL).
 *
 *  - One mapping per target sensor; each can be enabled / disabled.
 *  - Methods: DIRECT (source value as is) or TRANSFORM (value x Multiplier + ValueOffset, optional clamp to min/max).
 *  - Circular references are refused when saving (disabled mappings count too, so enabling one later is always safe).
 *  - Real sensors are only read; nothing is written to the shared NIFT tables.
 */
class Virtual_mapping_model
{
    const KINDS = ['DUMMY', 'ACTUAL'];
    const METHODS = ['DIRECT', 'TRANSFORM'];
    const MAX_CHAIN = 50;

    private $db;
    private $cfg;

    public function __construct(Database $db, array $cfg = [])
    {
        $this->db = $db;
        $this->cfg = $cfg + ['default_stale_minutes' => 120];
    }

    public function all()
    {
        $rows = $this->db->all(
            "SELECT vm.*, ts.SensorName AS TargetName, ts.Unit AS TargetUnit, ts.ValueMode AS TargetMode, ts.DummyDeviceID AS TargetDeviceID,
                    td.DeviceName AS TargetDevice, td.DeviceCode AS TargetDeviceCode, td.StoreCode AS TargetStore
               FROM {virtual_mappings} vm JOIN {dummy_sensors} ts ON ts.DummySensorID = vm.TargetSensorID
               JOIN {dummy_devices} td ON td.DummyDeviceID = ts.DummyDeviceID
              ORDER BY td.DeviceName, ts.SensorName"
        );
        foreach ($rows as &$r) {
            $r['SourceLabel'] = $this->sourceLabel($r['SourceKind'], $r['SourceSensorID']);
        }
        return $rows;
    }

    public function find($id)
    {
        return $this->db->row('SELECT * FROM {virtual_mappings} WHERE MappingID = ?', [(int) $id]);
    }

    public function forTarget($targetId)
    {
        return $this->db->row('SELECT * FROM {virtual_mappings} WHERE TargetSensorID = ?', [(int) $targetId]);
    }

    /**
     * Create or replace the mapping of a target sensor. Sets the target's ValueMode to MAPPED.
     * @return int MappingID
     */
    public function save(array $in, $user)
    {
        $data = $this->validate($in);
        $target = (int) $data['TargetSensorID'];
        $existing = $this->forTarget($target);
        $who = (new Dummy_device_model($this->db))->who($user);
        return $this->db->transaction(function (Database $db) use ($data, $target, $existing, $who) {
            if ($existing) {
                $db->update('virtual_mappings', $data + ['UpdatedBy' => $who], 'MappingID', (int) $existing['MappingID']);
                $id = (int) $existing['MappingID'];
            } else {
                $id = $db->insert('virtual_mappings', $data + ['CreatedBy' => $who]);
            }
            $db->run("UPDATE {dummy_sensors} SET ValueMode = 'MAPPED', UpdatedBy = ? WHERE DummySensorID = ?", [$who, $target]);
            return $id;
        });
    }

    public function setEnabled($id, $on)
    {
        if (!$this->find($id)) {
            throw new InvalidArgumentException('Mapping not found');
        }
        $this->db->run('UPDATE {virtual_mappings} SET IsEnabled = ? WHERE MappingID = ?', [$on ? 1 : 0, (int) $id]);
    }

    /** Remove a mapping; the target sensor goes back to its default value (ValueMode DEFAULT). */
    public function delete($id)
    {
        $m = $this->find($id);
        if (!$m) {
            throw new InvalidArgumentException('Mapping not found');
        }
        $this->db->transaction(function (Database $db) use ($m) {
            $db->run('DELETE FROM {virtual_mappings} WHERE MappingID = ?', [(int) $m['MappingID']]);
            $db->run("UPDATE {dummy_sensors} SET ValueMode = 'DEFAULT' WHERE DummySensorID = ? AND ValueMode = 'MAPPED'", [(int) $m['TargetSensorID']]);
        });
        return $m;
    }

    /**
     * Cycle check: follow the DUMMY sources starting at $sourceId; a cycle exists when the chain reaches $targetId.
     * @return string[]|null sensor labels of the loop ("A", "B", "A") or null when there is none
     */
    public function cyclePath($targetId, $sourceId)
    {
        $path = [(int) $targetId];
        $cur = (int) $sourceId;
        for ($i = 0; $i < self::MAX_CHAIN; $i++) {
            $path[] = $cur;
            if ($cur === (int) $targetId) {
                return array_map([$this, 'dummyLabel'], $path);
            }
            $m = $this->db->row("SELECT SourceSensorID FROM {virtual_mappings} WHERE TargetSensorID = ? AND SourceKind = 'DUMMY'", [$cur]);
            if (!$m) {
                return null;
            }
            $cur = (int) $m['SourceSensorID'];
        }
        // An existing loop not involving the target (cannot be created through save(), but refuse anyway).
        return array_map([$this, 'dummyLabel'], $path);
    }

    /**
     * Map several sensors of a dummy device at once: each dummy sensor -> the source device's sensor with the same
     * sensor name and line (falls back to the name alone when it is unique on the source device).
     * Preview when $apply is false; with $apply the matched pairs are saved (DIRECT, enabled) in one transaction.
     */
    public function mapDevice($dummyDeviceId, $sourceKind, $sourceDeviceId, $apply, $user)
    {
        $sourceKind = strtoupper((string) $sourceKind);
        if (!in_array($sourceKind, self::KINDS, true)) {
            throw new InvalidArgumentException('Source type must be DUMMY or ACTUAL');
        }
        $targets = $this->db->all('SELECT DummySensorID, SensorName, LineNumber FROM {dummy_sensors} WHERE DummyDeviceID = ? ORDER BY SensorName', [(int) $dummyDeviceId]);
        if (!$targets) {
            throw new InvalidArgumentException('The dummy device has no sensors');
        }
        if ($sourceKind === 'ACTUAL') {
            $sources = $this->db->all('SELECT DeviceProtechSensorID AS ID, SensorName, LineName AS Line FROM {sensors} WHERE DeviceID = ?', [(int) $sourceDeviceId]);
        } else {
            if ((int) $sourceDeviceId === (int) $dummyDeviceId) {
                throw new InvalidArgumentException('Choose a different source device');
            }
            $sources = $this->db->all('SELECT DummySensorID AS ID, SensorName, LineNumber AS Line FROM {dummy_sensors} WHERE DummyDeviceID = ?', [(int) $sourceDeviceId]);
        }
        if (!$sources) {
            throw new InvalidArgumentException('The source device has no sensors');
        }
        $key = function ($n, $l) { return strtolower(trim($n)) . '|' . strtolower(trim((string) $l)); };
        $byKey = [];
        $byName = [];
        foreach ($sources as $s) {
            $byKey[$key($s['SensorName'], $s['Line'])] = $s;
            $byName[strtolower(trim($s['SensorName']))][] = $s;
        }
        $pairs = [];
        $unmatched = [];
        foreach ($targets as $t) {
            $src = isset($byKey[$key($t['SensorName'], $t['LineNumber'])]) ? $byKey[$key($t['SensorName'], $t['LineNumber'])] : null;
            $n = strtolower(trim($t['SensorName']));
            if (!$src && isset($byName[$n]) && count($byName[$n]) === 1) {
                $src = $byName[$n][0];
            }
            if (!$src) {
                $unmatched[] = $t['SensorName'] . ($t['LineNumber'] !== '' ? ' / ' . $t['LineNumber'] : '');
                continue;
            }
            $old = $this->forTarget($t['DummySensorID']);
            $state = !$old ? 'NEW' : (($old['SourceKind'] === $sourceKind && (int) $old['SourceSensorID'] === (int) $src['ID']) ? 'SAME' : 'REPLACE');
            $error = null;
            if ($sourceKind === 'DUMMY' && ($loop = $this->cyclePath($t['DummySensorID'], $src['ID']))) {
                $error = 'circular: ' . implode(' → ', $loop);
            }
            $pairs[] = ['TargetSensorID' => (int) $t['DummySensorID'], 'TargetName' => $t['SensorName'], 'SourceSensorID' => (int) $src['ID'],
                'SourceName' => $src['SensorName'] . ($src['Line'] !== '' && $src['Line'] !== null ? ' / ' . $src['Line'] : ''), 'State' => $error ? 'ERROR' : $state, 'Error' => $error];
        }
        $saved = 0;
        if ($apply) {
            $this->db->transaction(function () use ($pairs, $sourceKind, $user, &$saved) {
                foreach ($pairs as $p) {
                    if ($p['State'] === 'NEW' || $p['State'] === 'REPLACE') {
                        $this->save(['TargetSensorID' => $p['TargetSensorID'], 'SourceKind' => $sourceKind, 'SourceSensorID' => $p['SourceSensorID'],
                            'Method' => 'DIRECT', 'IsEnabled' => 1], $user);
                        $saved++;
                    }
                }
            });
        }
        return ['pairs' => $pairs, 'unmatched' => $unmatched, 'saved' => $saved];
    }

    // ------------------------------------------------- source pickers (read only)

    /** Real devices of a store with sensor counts. */
    public function actualDevices($storeCodeId)
    {
        return $this->db->all(
            'SELECT d.DeviceID, d.DeviceName, d.DeviceCode, (SELECT COUNT(*) FROM {sensors} s WHERE s.DeviceID = d.DeviceID) AS SensorCount
               FROM {devices} d WHERE d.VendorStoreCodeID = ? ORDER BY d.DeviceName',
            [(int) $storeCodeId]
        );
    }

    /** Real sensors of a device with their latest reading (read only). */
    public function actualSensors($deviceId)
    {
        return $this->db->all(
            'SELECT s.DeviceProtechSensorID AS SensorID, s.SensorName, s.LineName, s.UomName, s.LastTxnDate, COALESCE(s.IsActive, 1) AS IsActive,
                    ' . Sensor_model::lastReadingSql() . ' AS LastReading
               FROM {sensors} s WHERE s.DeviceID = ? ORDER BY s.SensorName, s.LineName',
            [(int) $deviceId]
        );
    }

    /** Human label of a source sensor, e.g. "ACTUAL #123 Tank level / L1 · Pump room (0003)". */
    public function sourceLabel($kind, $id)
    {
        if ($kind === 'ACTUAL') {
            $r = $this->db->row(
                'SELECT s.SensorName, s.LineName, d.DeviceName, sc.StoreCode FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID
                   JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID WHERE s.DeviceProtechSensorID = ?',
                [(int) $id]
            );
            return $r ? "Actual #$id {$r['SensorName']}" . ($r['LineName'] !== '' ? " / {$r['LineName']}" : '') . " · {$r['DeviceName']} ({$r['StoreCode']})"
                : "Actual #$id (missing)";
        }
        return 'Dummy ' . $this->dummyLabel($id);
    }

    public function dummyLabel($id)
    {
        $r = $this->db->row(
            'SELECT ds.SensorName, dd.DeviceCode FROM {dummy_sensors} ds JOIN {dummy_devices} dd ON dd.DummyDeviceID = ds.DummyDeviceID WHERE ds.DummySensorID = ?',
            [(int) $id]
        );
        return $r ? "D$id {$r['SensorName']} ({$r['DeviceCode']})" : "D$id (missing)";
    }

    private function validate(array $in)
    {
        $g = function ($k, $d = '') use ($in) { return isset($in[$k]) ? trim((string) $in[$k]) : $d; };
        $target = (int) $g('TargetSensorID');
        if (!$target || !$this->db->value('SELECT 1 FROM {dummy_sensors} WHERE DummySensorID = ?', [$target])) {
            throw new InvalidArgumentException('Choose the target (destination) dummy sensor');
        }
        $kind = strtoupper($g('SourceKind'));
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Source type must be DUMMY or ACTUAL');
        }
        $source = (int) $g('SourceSensorID');
        if (!$source) {
            throw new InvalidArgumentException('Choose the source sensor');
        }
        if ($kind === 'ACTUAL') {
            if (!$this->db->value('SELECT 1 FROM {sensors} WHERE DeviceProtechSensorID = ?', [$source])) {
                throw new InvalidArgumentException('Source sensor not found');
            }
        } else {
            if ($source === $target) {
                throw new InvalidArgumentException('A sensor cannot be mapped to itself');
            }
            if (!$this->db->value('SELECT 1 FROM {dummy_sensors} WHERE DummySensorID = ?', [$source])) {
                throw new InvalidArgumentException('Source dummy sensor not found');
            }
            if ($loop = $this->cyclePath($target, $source)) {
                throw new DomainException('Circular mapping refused: ' . implode(' → ', $loop));
            }
        }
        $method = strtoupper($g('Method', 'DIRECT') ?: 'DIRECT');
        if (!in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException('Method must be DIRECT or TRANSFORM');
        }
        $mult = $method === 'TRANSFORM' ? Dummy_device_model::num($g('Multiplier', '1'), 'Multiplier', false) : 1.0;
        $off = $method === 'TRANSFORM' ? Dummy_device_model::num($g('ValueOffset', '0') === '' ? '0' : $g('ValueOffset', '0'), 'Offset', false) : 0.0;
        $stale = $g('StaleMinutes') === '' ? (int) $this->cfg['default_stale_minutes'] : $g('StaleMinutes');
        if (!ctype_digit((string) $stale) || (int) $stale < 1 || (int) $stale > 525600) {
            throw new InvalidArgumentException('Stale minutes: 1 to 525600');
        }
        return [
            'TargetSensorID' => $target, 'SourceKind' => $kind, 'SourceSensorID' => $source, 'Method' => $method,
            'Multiplier' => $mult, 'ValueOffset' => $off, 'ClampToRange' => !empty($in['ClampToRange']) && $method === 'TRANSFORM' ? 1 : 0,
            'StaleMinutes' => (int) $stale, 'IsEnabled' => array_key_exists('IsEnabled', $in) ? (!empty($in['IsEnabled']) ? 1 : 0) : 1,
        ];
    }
}

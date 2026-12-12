<?php
/**
 * Dummy (simulated) devices and sensors - for testing, demos and simulation without Protech hardware.
 *
 * Writes ONLY to the module tables {dummy_devices}, {dummy_sensors}, {virtual_mappings}, {dummy_readings}.
 * Shared NIFT tables (categories, device types, sensor types) are read for dropdowns, never written.
 * Dummy device/sensor IDs are shown as "D<id>" wherever they sit next to real devices (Sensor Monitor).
 */
class Dummy_device_model
{
    const STATUSES = ['ACTIVE', 'INACTIVE'];
    const MODES = ['DEFAULT', 'MANUAL', 'MAPPED'];

    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** "D12" -> 12, anything else -> null (real IDs are plain integers). */
    public static function dummyId($value)
    {
        return preg_match('/^D(\d{1,10})$/', (string) $value, $m) ? (int) $m[1] : null;
    }

    // ------------------------------------------------------------- devices

    /** @param array $f store, category, type, status, q */
    public function devices(array $f = [])
    {
        $w = ['1 = 1'];
        $p = [];
        if (!empty($f['store'])) { $w[] = 'dd.StoreCode = ?'; $p[] = (string) $f['store']; }
        if (!empty($f['category'])) { $w[] = 'dd.CategoryID = ?'; $p[] = (int) $f['category']; }
        if (!empty($f['type'])) { $w[] = 'dd.DeviceTypeID = ?'; $p[] = (int) $f['type']; }
        if (!empty($f['status'])) { $w[] = 'dd.Status = ?'; $p[] = (string) $f['status']; }
        if (!empty($f['q'])) {
            $w[] = '(dd.DeviceName LIKE ? OR dd.DeviceCode LIKE ? OR dd.StationId LIKE ?)';
            $q = '%' . $f['q'] . '%';
            array_push($p, $q, $q, $q);
        }
        return $this->db->all($this->deviceSelect() . ' WHERE ' . implode(' AND ', $w) . ' ORDER BY dd.StoreCode, dd.DeviceName', $p);
    }

    public function device($id)
    {
        return $this->db->row($this->deviceSelect() . ' WHERE dd.DummyDeviceID = ?', [(int) $id]);
    }

    public function requireDevice($id)
    {
        $d = $this->device($id);
        if (!$d) {
            throw new InvalidArgumentException('Dummy device not found');
        }
        return $d;
    }

    /** Store codes used by dummy devices. */
    public function storeCodes()
    {
        return $this->db->column('SELECT DISTINCT StoreCode FROM {dummy_devices} ORDER BY StoreCode');
    }

    /** @return int new id */
    public function createDevice(array $in, $user)
    {
        $data = $this->validateDevice($in);
        $data['DeviceCode'] = $this->nextCode($data['StoreCode']);
        $data['IsDummy'] = 1;
        $data['CreatedBy'] = $this->who($user);
        return $this->db->insert('dummy_devices', $data);
    }

    public function updateDevice($id, array $in, $user)
    {
        $this->requireDevice($id);
        $data = $this->validateDevice($in);
        $data['UpdatedBy'] = $this->who($user);
        $this->db->update('dummy_devices', $data, 'DummyDeviceID', (int) $id);
    }

    /**
     * Delete a dummy device with its sensors, their mappings and reading history.
     * Refused while a sensor of ANOTHER dummy device takes its value from one of these sensors.
     */
    public function deleteDevice($id)
    {
        $d = $this->requireDevice($id);
        $ids = $this->db->column('SELECT DummySensorID FROM {dummy_sensors} WHERE DummyDeviceID = ?', [(int) $id]);
        $this->assertNoDependents($ids);
        $this->db->transaction(function (Database $db) use ($id, $ids) {
            if ($ids) {
                $in = Database::intList($ids);
                $db->run("DELETE FROM {dummy_readings} WHERE DummySensorID IN ($in)");
                $db->run("DELETE FROM {virtual_mappings} WHERE TargetSensorID IN ($in)");
                $db->run("DELETE FROM {dummy_sensors} WHERE DummySensorID IN ($in)");
            }
            $db->run('DELETE FROM {dummy_devices} WHERE DummyDeviceID = ?', [(int) $id]);
        });
        return $d;
    }

    // ------------------------------------------------------------- sensors

    public function sensors($deviceId = null, $activeOnly = false)
    {
        $w = ['1 = 1'];
        $p = [];
        if ($deviceId) { $w[] = 'ds.DummyDeviceID = ?'; $p[] = (int) $deviceId; }
        if ($activeOnly) { $w[] = "ds.Status = 'ACTIVE' AND dd.Status = 'ACTIVE'"; }
        return $this->db->all($this->sensorSelect() . ' WHERE ' . implode(' AND ', $w) . ' ORDER BY dd.DeviceName, ds.MeterNumber, ds.LineNumber, ds.SensorName', $p);
    }

    public function sensor($id)
    {
        return $this->db->row($this->sensorSelect() . ' WHERE ds.DummySensorID = ?', [(int) $id]);
    }

    public function requireSensor($id)
    {
        $s = $this->sensor($id);
        if (!$s) {
            throw new InvalidArgumentException('Dummy sensor not found');
        }
        return $s;
    }

    /**
     * Create (id null) or update a sensor of a dummy device.
     * @return int sensor id
     */
    public function saveSensor($deviceId, array $in, $user, $id = null)
    {
        $this->requireDevice($deviceId);
        $old = $id ? $this->requireSensor($id) : null;
        if ($old && (int) $old['DummyDeviceID'] !== (int) $deviceId) {
            throw new InvalidArgumentException('Sensor belongs to another device');
        }
        $data = $this->validateSensor($in, $old);
        $dup = $this->db->value(
            'SELECT DummySensorID FROM {dummy_sensors} WHERE DummyDeviceID = ? AND MeterNumber = ? AND LineNumber = ? AND SensorName = ?' . ($id ? ' AND DummySensorID <> ' . (int) $id : ''),
            [(int) $deviceId, $data['MeterNumber'], $data['LineNumber'], $data['SensorName']]
        );
        if ($dup) {
            throw new InvalidArgumentException("This device already has a sensor '{$data['SensorName']}' on meter '{$data['MeterNumber']}' line '{$data['LineNumber']}'");
        }
        if ($id) {
            $data['UpdatedBy'] = $this->who($user);
            $this->db->update('dummy_sensors', $data, 'DummySensorID', (int) $id);
            return (int) $id;
        }
        $data['DummyDeviceID'] = (int) $deviceId;
        $data['CreatedBy'] = $this->who($user);
        return $this->db->insert('dummy_sensors', $data);
    }

    /**
     * Quick add: one sensor per line "Name, Default, Unit[, Min, Max, Meter, Line, Parameter, SensorTypeCode]".
     * All lines are validated first; nothing is saved when one is wrong.
     * @return int number of sensors created
     */
    public function quickAdd($deviceId, $text, $user)
    {
        $this->requireDevice($deviceId);
        $rows = [];
        foreach (preg_split('/\R/', (string) $text) as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $c = array_map('trim', str_getcsv($line));
            $typeId = null;
            if (isset($c[8]) && $c[8] !== '') {
                $typeId = $this->db->value('SELECT DeviceSensorTypeID FROM {sensor_types} WHERE SensorTypeCode = ?', [$c[8]]);
                if (!$typeId) {
                    throw new InvalidArgumentException('Line ' . ($n + 1) . ": unknown sensor type code '{$c[8]}'");
                }
            }
            $rows[$n + 1] = [
                'SensorName' => $c[0], 'DefaultValue' => isset($c[1]) ? $c[1] : '', 'Unit' => isset($c[2]) ? $c[2] : '',
                'MinimumValue' => isset($c[3]) ? $c[3] : '', 'MaximumValue' => isset($c[4]) ? $c[4] : '',
                'MeterNumber' => isset($c[5]) ? $c[5] : '', 'LineNumber' => isset($c[6]) ? $c[6] : '',
                'ParameterName' => isset($c[7]) ? $c[7] : '', 'DeviceSensorTypeID' => $typeId, 'Status' => 'ACTIVE',
            ];
        }
        if (!$rows) {
            throw new InvalidArgumentException('Enter at least one sensor line');
        }
        return $this->db->transaction(function () use ($rows, $deviceId, $user) {
            foreach ($rows as $n => $r) {
                try {
                    $this->saveSensor($deviceId, $r, $user);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException("Line $n: " . $e->getMessage());
                }
            }
            return count($rows);
        });
    }

    /**
     * Default value configuration grid: [sensorId => [DefaultValue, Unit, MinimumValue, MaximumValue, ValueMode, FallbackEnabled, FallbackValue]]
     * All rows are validated; saved in one transaction.
     */
    public function saveDefaults($deviceId, array $rows, $user)
    {
        $this->requireDevice($deviceId);
        return $this->db->transaction(function () use ($deviceId, $rows, $user) {
            $n = 0;
            foreach ($rows as $sid => $r) {
                $s = $this->requireSensor($sid);
                if ((int) $s['DummyDeviceID'] !== (int) $deviceId) {
                    throw new InvalidArgumentException('Sensor belongs to another device');
                }
                $in = array_merge($s, array_intersect_key((array) $r, array_flip(['DefaultValue', 'Unit', 'MinimumValue', 'MaximumValue', 'ValueMode', 'FallbackValue'])));
                $in['FallbackEnabled'] = !empty($r['FallbackEnabled']);
                try {
                    $this->saveSensor($deviceId, $in, $user, $sid);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException($s['SensorName'] . ': ' . $e->getMessage());
                }
                $n++;
            }
            return $n;
        });
    }

    /** Delete one sensor with its mapping and readings (refused while other sensors map to it). */
    public function deleteSensor($id)
    {
        $s = $this->requireSensor($id);
        $this->assertNoDependents([(int) $id]);
        $this->db->transaction(function (Database $db) use ($id) {
            $db->run('DELETE FROM {dummy_readings} WHERE DummySensorID = ?', [(int) $id]);
            $db->run('DELETE FROM {virtual_mappings} WHERE TargetSensorID = ?', [(int) $id]);
            $db->run('DELETE FROM {dummy_sensors} WHERE DummySensorID = ?', [(int) $id]);
        });
        return $s;
    }

    // ------------------------------------------------------- monitor rows

    /** Dummy devices of a store code in the Sensor Monitor device-list shape (IDs "D<id>"). */
    public function monitorDevices($storeCode, $categoryId = null, $typeId = null)
    {
        $w = ["dd.StoreCode = ?", "dd.Status = 'ACTIVE'"];
        $p = [(string) $storeCode];
        if ($categoryId) { $w[] = 'dd.CategoryID = ?'; $p[] = (int) $categoryId; }
        if ($typeId) { $w[] = 'dd.DeviceTypeID = ?'; $p[] = (int) $typeId; }
        $rows = $this->db->all(
            "SELECT CONCAT('D', dd.DummyDeviceID) AS DeviceID, dd.DeviceName, dd.DeviceCode, dd.DeviceTypeID, t.DeviceType, dd.CategoryID, c.CategoryName,
                    (SELECT COUNT(*) FROM {dummy_sensors} s WHERE s.DummyDeviceID = dd.DummyDeviceID AND s.Status = 'ACTIVE') AS SensorCount,
                    NULL AS LastReceived, 'DUMMY' AS Kind
               FROM {dummy_devices} dd LEFT JOIN {device_types} t ON t.DeviceTypeID = dd.DeviceTypeID LEFT JOIN {categories} c ON c.CategoryID = dd.CategoryID
              WHERE " . implode(' AND ', $w) . ' ORDER BY dd.DeviceName',
            $p
        );
        foreach ($rows as &$r) {
            $r['SensorCount'] = (int) $r['SensorCount'];
        }
        return $rows;
    }

    // ------------------------------------------------------------- helpers

    /** Name of the user for Created/UpdatedBy (CLI: "cli"). */
    public function who($user)
    {
        if (is_array($user)) {
            $user = isset($user['name']) ? $user['name'] : (isset($user['id']) ? $user['id'] : '');
        }
        $user = trim((string) $user);
        return substr($user === '' ? 'system' : $user, 0, 100);
    }

    /** Refuse when a sensor outside $ids takes its value from one of $ids. */
    private function assertNoDependents(array $ids)
    {
        if (!$ids) {
            return;
        }
        $in = Database::intList($ids);
        $deps = $this->db->all(
            "SELECT ds.SensorName, dd.DeviceName, dd.DeviceCode
               FROM {virtual_mappings} vm JOIN {dummy_sensors} ds ON ds.DummySensorID = vm.TargetSensorID
               JOIN {dummy_devices} dd ON dd.DummyDeviceID = ds.DummyDeviceID
              WHERE vm.SourceKind = 'DUMMY' AND vm.SourceSensorID IN ($in) AND vm.TargetSensorID NOT IN ($in)"
        );
        if ($deps) {
            $names = array_map(function ($d) { return "{$d['SensorName']} ({$d['DeviceCode']})"; }, $deps);
            throw new DomainException('Still used as the mapping source of: ' . implode(', ', $names) . '. Remove or change those mappings first.');
        }
    }

    private function nextCode($storeCode)
    {
        $base = 'DMY-' . strtoupper($storeCode) . '-';
        $codes = $this->db->column('SELECT DeviceCode FROM {dummy_devices} WHERE DeviceCode LIKE ?', [str_replace(['%', '_'], ['\%', '\_'], $base) . '%']);
        $max = 0;
        foreach ($codes as $c) {
            if (preg_match('/-(\d+)$/', $c, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        return $base . sprintf('%04d', $max + 1);
    }

    private function validateDevice(array $in)
    {
        $g = function ($k) use ($in) { return trim((string) (isset($in[$k]) ? $in[$k] : '')); };
        $store = Protech_model::validStoreCode($g('StoreCode'));
        $name = $g('DeviceName');
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('Device name is required (max 255 characters)');
        }
        $station = $g('StationId');
        if (strlen($station) > 50) {
            throw new InvalidArgumentException('Station ID: max 50 characters');
        }
        $cat = (int) $g('CategoryID');
        $type = (int) $g('DeviceTypeID');
        if (!$cat || !$this->db->value('SELECT 1 FROM {categories} WHERE CategoryID = ?', [$cat])) {
            throw new InvalidArgumentException('Choose a category');
        }
        if (!$type) {
            throw new InvalidArgumentException('Choose a device type');
        }
        $typeCat = $this->db->value('SELECT CategoryID FROM {device_types} WHERE DeviceTypeID = ?', [$type]);
        if ($typeCat === null) {
            throw new InvalidArgumentException('Device type not found');
        }
        if ((int) $typeCat !== $cat) {
            throw new InvalidArgumentException('The device type does not belong to the chosen category');
        }
        $status = strtoupper($g('Status') ?: 'ACTIVE');
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Status must be ACTIVE or INACTIVE');
        }
        return [
            'StoreCode' => $store, 'DeviceName' => $name, 'StationId' => $station === '' ? null : $station,
            'CategoryID' => $cat, 'DeviceTypeID' => $type,
            'Description' => substr($g('Description'), 0, 2000) ?: null, 'Status' => $status,
        ];
    }

    private function validateSensor(array $in, $old = null)
    {
        $g = function ($k) use ($in) { return trim((string) (isset($in[$k]) ? $in[$k] : '')); };
        $name = $g('SensorName');
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('Sensor name is required (max 255 characters)');
        }
        foreach (['MeterNumber' => 50, 'LineNumber' => 50, 'ParameterName' => 100, 'Unit' => 45] as $k => $max) {
            if (strlen($g($k)) > $max) {
                throw new InvalidArgumentException("$k: max $max characters");
            }
        }
        $type = (int) $g('DeviceSensorTypeID');
        if ($type && !$this->db->value('SELECT 1 FROM {sensor_types} WHERE DeviceSensorTypeID = ?', [$type])) {
            throw new InvalidArgumentException('Sensor type not found');
        }
        $min = self::num($g('MinimumValue'), 'Minimum value', true);
        $max = self::num($g('MaximumValue'), 'Maximum value', true);
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('Minimum value must not be greater than the maximum value');
        }
        $default = self::num($g('DefaultValue'), 'Default value', false);
        self::assertInRange($default, $min, $max, 'Default value');
        $fbOn = !empty($in['FallbackEnabled']);
        $fb = self::num($g('FallbackValue'), 'Fallback value', !$fbOn);
        if ($fb !== null) {
            self::assertInRange($fb, $min, $max, 'Fallback value');
        }
        $mode = strtoupper($g('ValueMode') ?: 'DEFAULT');
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Value mode must be DEFAULT, MANUAL or MAPPED');
        }
        if ($mode === 'MAPPED' && (!$old || !$this->db->value('SELECT 1 FROM {virtual_mappings} WHERE TargetSensorID = ?', [(int) $old['DummySensorID']]))) {
            throw new InvalidArgumentException('Value mode MAPPED needs a mapping: create it under Virtual Sensor Mapping');
        }
        if ($mode === 'MANUAL' && $old && $old['ManualValue'] !== null) {
            self::assertInRange((float) $old['ManualValue'], $min, $max, 'The current manual value');
        }
        $status = strtoupper($g('Status') ?: 'ACTIVE');
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Status must be ACTIVE or INACTIVE');
        }
        return [
            'SensorName' => $name, 'DeviceSensorTypeID' => $type ?: null,
            'MeterNumber' => $g('MeterNumber'), 'LineNumber' => $g('LineNumber'),
            'ParameterName' => $g('ParameterName') === '' ? null : $g('ParameterName'),
            'Unit' => $g('Unit') === '' ? null : $g('Unit'),
            'MinimumValue' => $min, 'MaximumValue' => $max, 'DefaultValue' => $default,
            'ValueMode' => $mode, 'FallbackEnabled' => $fbOn ? 1 : 0, 'FallbackValue' => $fb, 'Status' => $status,
        ];
    }

    /** Numeric input -> float (null when empty and allowed). */
    public static function num($v, $label, $nullable)
    {
        $v = is_string($v) ? trim($v) : $v;
        if ($v === '' || $v === null) {
            if ($nullable) {
                return null;
            }
            throw new InvalidArgumentException("$label is required");
        }
        if (!is_numeric($v) || abs((float) $v) >= 1e14) {
            throw new InvalidArgumentException("$label must be a number");
        }
        return round((float) $v, 4);
    }

    public static function assertInRange($v, $min, $max, $label)
    {
        if (($min !== null && $v < (float) $min) || ($max !== null && $v > (float) $max)) {
            throw new InvalidArgumentException(sprintf('%s %s is outside the range %s … %s', $label, self::fmt($v),
                $min === null ? '−∞' : self::fmt($min), $max === null ? '∞' : self::fmt($max)));
        }
    }

    public static function fmt($v)
    {
        return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    }

    private function deviceSelect()
    {
        return "SELECT dd.DummyDeviceID, dd.DeviceCode, dd.StoreCode, dd.DeviceName, dd.StationId, dd.CategoryID, dd.DeviceTypeID, dd.Description,
                       dd.Status, dd.IsDummy, dd.CreatedBy, dd.CreatedDate, dd.UpdatedBy, dd.UpdatedDate, c.CategoryName, t.DeviceType,
                       (SELECT COUNT(*) FROM {dummy_sensors} s WHERE s.DummyDeviceID = dd.DummyDeviceID) AS SensorCount,
                       (SELECT COUNT(*) FROM {dummy_sensors} s WHERE s.DummyDeviceID = dd.DummyDeviceID AND s.Status = 'ACTIVE') AS ActiveSensors
                  FROM {dummy_devices} dd LEFT JOIN {categories} c ON c.CategoryID = dd.CategoryID
                  LEFT JOIN {device_types} t ON t.DeviceTypeID = dd.DeviceTypeID";
    }

    private function sensorSelect()
    {
        return "SELECT ds.*, dd.DeviceName, dd.DeviceCode, dd.StoreCode, dd.Status AS DeviceStatus, st.SensorType, st.SensorTypeCode, st.AggregationMode,
                       vm.MappingID, vm.SourceKind, vm.SourceSensorID, vm.Method, vm.IsEnabled AS MappingEnabled
                  FROM {dummy_sensors} ds JOIN {dummy_devices} dd ON dd.DummyDeviceID = ds.DummyDeviceID
                  LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = ds.DeviceSensorTypeID
                  LEFT JOIN {virtual_mappings} vm ON vm.TargetSensorID = ds.DummySensorID";
    }
}

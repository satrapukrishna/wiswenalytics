<?php
/** Sensors and sensor types (NIFT {sensors} / {sensor_types}): configuration + mapping. */
class Sensor_model
{
    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * SQL expression for a sensor's latest reading: the today row at LastTxnDate (unique index),
     * falling back to the latest daily LatestValue once raw rows were purged.
     */
    public static function lastReadingSql($alias = 's')
    {
        return "COALESCE(
            (SELECT lt.CurReading FROM {logs_today} lt WHERE lt.DeviceProtechSensorID = $alias.DeviceProtechSensorID AND lt.TxnDate = $alias.LastTxnDate ORDER BY lt.TxnTo DESC LIMIT 1),
            (SELECT ld.LatestValue FROM {logs_daily} ld WHERE ld.DeviceProtechSensorID = $alias.DeviceProtechSensorID ORDER BY ld.SummaryDate DESC LIMIT 1))";
    }

    /** Sensor columns aliased to the names used by the pages. */
    private function select()
    {
        return 'SELECT s.DeviceProtechSensorID AS SensorID, s.DeviceID, s.DeviceMeterDetailID AS MeterID, s.DeviceSensorTypeID AS SensorTypeID,
                       s.SensorName, s.LineName, s.SensorModel, s.UomName, s.UomScale, s.UomGraph, s.Multiplier,
                       s.MinThresholdValue AS MinThreshold, s.MaxThresholdValue AS MaxThreshold, s.ExcludeFromDaily, s.LastTxnDate,
                       COALESCE(s.IsActive, 1) AS IsActive, s.CreatedBy, s.CreatedDate, ' . self::lastReadingSql() . ' AS LastReading,
                       st.SensorType, st.SensorTypeCode, st.AggregationMode,
                       d.DeviceName, d.DeviceCode, d.IsActive AS DeviceActive, d.VendorStoreCodeID AS StoreCodeID, sc.StoreCode,
                       t.DeviceType, c.CategoryName,
                       m.StationId, m.StationName, m.UtilityName, m.UtilityID, m.LocationName, m.LocationGroup,
                       m.MeterName, m.MeterSerial, m.MeterType, m.OnboardingLineName
                  FROM {sensors} s
                  JOIN {devices} d ON d.DeviceID = s.DeviceID
                  JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID
                  JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
                  LEFT JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID
                  LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID
                  LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID';
    }

    /**
     * Sensor list.
     * @param array $f store, category, type (device type), sensor_type, device, status ('active'|'inactive'|'untyped'), q
     */
    public function search(array $f = [], $limit = 1000)
    {
        $w = [];
        $p = [];
        if (!empty($f['store'])) { $w[] = 'd.VendorStoreCodeID = ?'; $p[] = (int) $f['store']; }
        if (!empty($f['category'])) { $w[] = 't.CategoryID = ?'; $p[] = (int) $f['category']; }
        if (!empty($f['type'])) { $w[] = 'd.DeviceTypeID = ?'; $p[] = (int) $f['type']; }
        if (!empty($f['sensor_type'])) { $w[] = 's.DeviceSensorTypeID = ?'; $p[] = (int) $f['sensor_type']; }
        if (!empty($f['device'])) { $w[] = 's.DeviceID = ?'; $p[] = (int) $f['device']; }
        if (isset($f['status']) && $f['status'] === 'active') { $w[] = 'COALESCE(s.IsActive, 1) = 1 AND d.IsActive = 1'; }
        if (isset($f['status']) && $f['status'] === 'inactive') { $w[] = '(s.IsActive = 0 OR d.IsActive = 0)'; }
        if (isset($f['status']) && $f['status'] === 'untyped') { $w[] = 's.DeviceSensorTypeID IS NULL'; }
        if (!empty($f['q'])) {
            $w[] = '(s.SensorName LIKE ? OR d.DeviceName LIKE ? OR m.LocationName LIKE ? OR m.MeterSerial LIKE ?)';
            for ($i = 0; $i < 4; $i++) {
                $p[] = '%' . $f['q'] . '%';
            }
        }
        return $this->db->all(
            $this->select() . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . '
              ORDER BY sc.StoreCode, d.DeviceName, m.MeterSerial, s.LineName, s.SensorName
              LIMIT ' . (int) $limit,
            $p
        );
    }

    public function find($id)
    {
        return $this->db->row($this->select() . ' WHERE s.DeviceProtechSensorID = ?', [(int) $id]);
    }

    /** Update mapping/configuration of one or many sensors. */
    public function updateMapping(array $sensorIds, array $in, $user = 0)
    {
        $data = [];
        if (array_key_exists('SensorTypeID', $in)) {
            $st = $in['SensorTypeID'] === '' || $in['SensorTypeID'] === null ? null : (int) $in['SensorTypeID'];
            if ($st !== null && !$this->db->value('SELECT 1 FROM {sensor_types} WHERE DeviceSensorTypeID = ?', [$st])) {
                throw new InvalidArgumentException('Unknown sensor type');
            }
            $data['DeviceSensorTypeID'] = $st;
        }
        if (array_key_exists('UomName', $in)) {
            $data['UomName'] = substr(trim((string) $in['UomName']), 0, 45) ?: null;
        }
        if (array_key_exists('Multiplier', $in)) {
            if (!is_numeric($in['Multiplier']) || (float) $in['Multiplier'] == 0) {
                throw new InvalidArgumentException('Multiplier must be a non-zero number');
            }
            $data['Multiplier'] = $in['Multiplier'];
        }
        // NIFT thresholds are NOT NULL: 0 means "not set".
        foreach (['MinThreshold' => 'MinThresholdValue', 'MaxThreshold' => 'MaxThresholdValue'] as $k => $col) {
            if (array_key_exists($k, $in)) {
                if ($in[$k] !== '' && $in[$k] !== null && !is_numeric($in[$k])) {
                    throw new InvalidArgumentException("$k must be a number");
                }
                $data[$col] = $in[$k] === '' || $in[$k] === null ? 0 : $in[$k];
            }
        }
        foreach (['ExcludeFromDaily', 'IsActive'] as $k) {
            if (array_key_exists($k, $in)) {
                $data[$k] = $in[$k] ? 1 : 0;
            }
        }
        if (!$data) {
            throw new InvalidArgumentException('Nothing to update');
        }
        $ids = array_filter(array_map('intval', $sensorIds));
        if (!$ids) {
            throw new InvalidArgumentException('No sensors selected');
        }
        $data['UpdatedBy'] = (int) $user;
        $set = [];
        $params = [];
        foreach ($data as $k => $v) {
            $set[] = "`$k` = ?";
            $params[] = $v;
        }
        return $this->db->run('UPDATE {sensors} SET ' . implode(', ', $set) . ' WHERE DeviceProtechSensorID IN (' . Database::intList($ids) . ')', $params)->rowCount();
    }

    // ---------------------------------------------------------- sensor types

    public function types($activeOnly = false)
    {
        return $this->db->all(
            'SELECT st.DeviceSensorTypeID AS SensorTypeID, st.SensorTypeCode, st.SensorType, st.AggregationMode, st.IsCumulative, st.IsActive,
                    (SELECT COUNT(*) FROM {sensors} s WHERE s.DeviceSensorTypeID = st.DeviceSensorTypeID) AS SensorCount
               FROM {sensor_types} st' . ($activeOnly ? ' WHERE st.IsActive = 1' : '') . ' ORDER BY st.AggregationMode, st.SensorType'
        );
    }

    public function type($id)
    {
        return $this->db->row(
            'SELECT DeviceSensorTypeID AS SensorTypeID, SensorTypeCode, SensorType, AggregationMode, IsCumulative, IsActive
               FROM {sensor_types} WHERE DeviceSensorTypeID = ?',
            [(int) $id]
        );
    }

    public function saveType(array $in, $user, $id = null)
    {
        $code = strtolower(trim((string) (isset($in['SensorTypeCode']) ? $in['SensorTypeCode'] : '')));
        $name = trim((string) (isset($in['SensorType']) ? $in['SensorType'] : ''));
        $mode = strtoupper((string) (isset($in['AggregationMode']) ? $in['AggregationMode'] : 'SUM'));
        if (!preg_match('/^[a-z0-9_]{1,50}$/', $code)) {
            throw new InvalidArgumentException('Code: 1-50 lowercase letters, digits or _');
        }
        if ($name === '') {
            throw new InvalidArgumentException('Name is required');
        }
        if (!in_array($mode, ['SUM', 'LEVEL', 'STATUS'], true)) {
            throw new InvalidArgumentException('Aggregation must be SUM, LEVEL or STATUS');
        }
        if ($this->db->value('SELECT 1 FROM {sensor_types} WHERE SensorTypeCode = ? AND DeviceSensorTypeID <> ?', [$code, (int) $id])) {
            throw new InvalidArgumentException("Sensor type code '$code' already exists");
        }
        $data = [
            'SensorTypeCode'  => $code,
            'SensorType'      => substr($name, 0, 255),
            'AggregationMode' => $mode,
            'IsCumulative'    => !empty($in['IsCumulative']) ? 1 : 0,
            'IsActive'        => !empty($in['IsActive']) ? 1 : 0,
        ];
        if ($id) {
            $data['UpdatedBy'] = (int) $user;
            $this->db->update('sensor_types', $data, 'DeviceSensorTypeID', (int) $id);
            return (int) $id;
        }
        $data['CreatedBy'] = (int) $user;
        return $this->db->insert('sensor_types', $data);
    }
}

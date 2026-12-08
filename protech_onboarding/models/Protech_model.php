<?php
/**
 * Store codes, Protech sensor discovery and registration (NIFT BMS tables).
 * Registration path: {stores} (vendor_storecodes, vendor PROTECH) -> {devices} -> {meters} -> {sensors}.
 * Module flags per store (sync / rollup / last sync) live in {protech_stores}.
 */
class Protech_model
{
    const VENDOR_CODE = 'PROTECH';

    private $db;
    private $api;
    private $rules;
    private $vendorId = null;

    public function __construct(Database $db, Protech_api $api, array $rules)
    {
        $this->db = $db;
        $this->api = $api;
        $this->rules = $rules;
    }

    // ------------------------------------------------------------ store codes

    public static function validStoreCode($code)
    {
        $code = trim((string) $code);
        if ($code === '' || !preg_match('/^[A-Za-z0-9_\-]{1,50}$/', $code)) {
            throw new InvalidArgumentException('Invalid store code');
        }
        return $code;
    }

    /** VendorID of PROTECH (created by database/install.php). */
    public function vendorId()
    {
        if ($this->vendorId === null) {
            $this->vendorId = (int) $this->db->value('SELECT VendorID FROM {vendors} WHERE VendorCode = ?', [self::VENDOR_CODE]);
            if (!$this->vendorId) {
                throw new RuntimeException('Vendor PROTECH is missing - run php database/install.php');
            }
        }
        return $this->vendorId;
    }

    /** Store columns, aliased to the names used by the pages. */
    private function storeSelect()
    {
        return 'SELECT sc.VendorStoreCodeID AS StoreCodeID, sc.StoreCode, sc.IsActive, ps.StoreName,
                       COALESCE(ps.SyncEnabled, 0) AS SyncEnabled, COALESCE(ps.RollupEnabled, 0) AS RollupEnabled,
                       ps.LastSyncAt, ps.LastSyncStatus, (ps.ProtechStoreID IS NOT NULL) AS IsManaged
                  FROM {stores} sc LEFT JOIN {protech_stores} ps ON ps.VendorStoreCodeID = sc.VendorStoreCodeID';
    }

    /** All Protech store codes with device/sensor counts. */
    public function stores($activeOnly = false)
    {
        $rows = $this->db->all(
            $this->storeSelect() . ' WHERE sc.VendorID = ?' . ($activeOnly ? ' AND sc.IsActive = 1' : '') . ' ORDER BY sc.StoreCode',
            [$this->vendorId()]
        );
        foreach ($rows as &$r) {
            $c = $this->db->row(
                'SELECT COUNT(DISTINCT CASE WHEN d.IsActive = 1 THEN d.DeviceID END) AS ActiveDevices,
                        COUNT(CASE WHEN d.IsActive = 1 AND COALESCE(s.IsActive, 1) = 1 THEN s.DeviceProtechSensorID END) AS ActiveSensors,
                        MAX(s.LastTxnDate) AS LastReadingAt
                   FROM {devices} d LEFT JOIN {sensors} s ON s.DeviceID = d.DeviceID
                  WHERE d.VendorStoreCodeID = ?',
                [$r['StoreCodeID']]
            );
            $r += $c;
        }
        unset($r);
        return $rows;
    }

    public function storeByCode($code)
    {
        return $this->db->row($this->storeSelect() . ' WHERE sc.VendorID = ? AND sc.StoreCode = ?', [$this->vendorId(), $code]);
    }

    public function storeById($id)
    {
        return $this->db->row($this->storeSelect() . ' WHERE sc.VendorID = ? AND sc.VendorStoreCodeID = ?', [$this->vendorId(), (int) $id]);
    }

    /** Update StoreName / SyncEnabled / RollupEnabled (module table) and IsActive (store code). */
    public function updateStore($id, array $data, $user = 0)
    {
        $store = $this->storeById($id);
        if (!$store) {
            throw new InvalidArgumentException('Unknown store');
        }
        if (array_key_exists('IsActive', $data)) {
            $this->db->run('UPDATE {stores} SET IsActive = ?, UpdatedBy = ? WHERE VendorStoreCodeID = ?', [$data['IsActive'] ? 1 : 0, (int) $user, (int) $id]);
        }
        $flags = [
            'StoreName'     => array_key_exists('StoreName', $data) ? (substr(trim((string) $data['StoreName']), 0, 150) ?: null) : $store['StoreName'],
            'SyncEnabled'   => array_key_exists('SyncEnabled', $data) ? ($data['SyncEnabled'] ? 1 : 0) : (int) $store['SyncEnabled'],
            'RollupEnabled' => array_key_exists('RollupEnabled', $data) ? ($data['RollupEnabled'] ? 1 : 0) : (int) $store['RollupEnabled'],
        ];
        $this->db->run(
            'INSERT INTO {protech_stores} (VendorStoreCodeID, StoreName, SyncEnabled, RollupEnabled, CreatedBy) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE StoreName = VALUES(StoreName), SyncEnabled = VALUES(SyncEnabled), RollupEnabled = VALUES(RollupEnabled)',
            [(int) $id, $flags['StoreName'], $flags['SyncEnabled'], $flags['RollupEnabled'], (int) $user]
        );
        return $this->storeById($id);
    }

    /**
     * Registered sensors of a store keyed by identity key.
     * IsActive = sensor, meter and device all active.
     */
    public function registeredSensors($storeCodeId)
    {
        $rows = $this->db->all(
            'SELECT s.DeviceProtechSensorID AS SensorID, s.DeviceID, s.DeviceMeterDetailID AS MeterID, s.SensorName, s.LineName,
                    s.DeviceSensorTypeID AS SensorTypeID, s.UomName, s.LastTxnDate, COALESCE(s.IsActive, 1) AS SensorActive,
                    m.StationId, m.StationName, m.UtilityName, m.UtilityID, m.UtilityGroup, m.LocationName, m.LocationGroup,
                    m.MeterName, m.MeterSerial, m.MeterType, m.IsActive AS MeterActive,
                    d.DeviceCode, d.DeviceName, d.DeviceTypeID, d.IsActive AS DeviceActive
               FROM {sensors} s
               JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID
               JOIN {devices} d ON d.DeviceID = s.DeviceID
              WHERE m.VendorStoreCodeID = ?',
            [(int) $storeCodeId]
        );
        $out = [];
        foreach ($rows as $r) {
            $key = Data_processor::sensorKey($r['StationId'], $r['UtilityID'], $r['LocationName'], $r['MeterSerial'], $r['MeterType'], $r['LineName'], $r['SensorName']);
            $r['IsActive'] = (int) ($r['SensorActive'] && $r['MeterActive'] && $r['DeviceActive']);
            if (!isset($out[$key]) || (!$out[$key]['IsActive'] && $r['IsActive'])) {
                $out[$key] = $r;
            }
        }
        return $out;
    }

    // -------------------------------------------------------------- discovery

    /**
     * Fetch Protech data for a store and list its distinct sensors with status:
     * ONBOARDED, ONBOARDED_NO_DATA, INACTIVE, PARTIAL (meter known), PENDING.
     */
    public function discover($storeCode, DateTime $date = null)
    {
        $storeCode = self::validStoreCode($storeCode);
        $explicit = $date !== null;
        $date = $date ?: new DateTime('today');
        $rows = $this->api->fetch($storeCode, $date);
        if (!$rows && !$explicit) {
            $date = new DateTime('yesterday');
            $rows = $this->api->fetch($storeCode, $date);
        }

        $P = 'Data_processor';
        $sensors = [];
        foreach ($rows as $r) {
            if ($P::s($P::f($r, 'StationId')) === '' || $P::s($P::f($r, 'LineConnected')) === '') {
                continue;
            }
            $key = $P::sensorKeyFromRow($r);
            $ts = (string) $P::parseDate($P::f($r, 'TxnDate')) . ' ' . (string) $P::parseTime($P::f($r, 'TxnTime'));
            if (!isset($sensors[$key])) {
                $sensors[$key] = ['key' => $key];
                foreach (['StationId', 'StationName', 'UtilityName', 'UtilityId', 'UtilityGroup', 'LocationName', 'LocationGroup',
                    'MeterName', 'MeterSerial', 'MeterType', 'LineName', 'LineConnected', 'UomName', 'UomScale', 'UomGraph', 'Multiplier'] as $f) {
                    $sensors[$key][$f] = $P::s($P::f($r, $f));
                }
                $sensors[$key] += ['Readings' => 0, 'LatestAt' => '', 'LatestReading' => '', 'LatestConsumption' => ''];
            }
            $sensors[$key]['Readings']++;
            if ($ts >= $sensors[$key]['LatestAt']) {
                $sensors[$key]['LatestAt'] = $ts;
                $sensors[$key]['LatestReading'] = $P::s($P::f($r, 'CurReading'));
                $sensors[$key]['LatestConsumption'] = $P::s($P::f($r, 'Consumption'));
            }
        }

        $store = $this->storeByCode($storeCode);
        $registered = $store ? $this->registeredSensors($store['StoreCodeID']) : [];
        $meters = [];
        foreach ($registered as $reg) {
            $meters[$P::meterKey($reg['StationId'], $reg['UtilityID'], $reg['LocationName'], $reg['MeterSerial'], $reg['MeterType'])] = true;
        }
        list($sensorTypeIds, $deviceTypeIds) = $this->typeIdMaps();

        foreach ($sensors as $key => &$s) {
            if (isset($registered[$key])) {
                $this->applyRegistered($s, $registered[$key], $s['Readings'] > 0);
            } else {
                $mk = $P::meterKey($s['StationId'], $s['UtilityId'], $s['LocationName'], $s['MeterSerial'], $s['MeterType']);
                $s['Status'] = isset($meters[$mk]) ? 'PARTIAL' : 'PENDING';
                $sug = $this->suggest($s);
                $s['DeviceTypeID'] = $sug['device_type'] && isset($deviceTypeIds[$sug['device_type']]) ? $deviceTypeIds[$sug['device_type']] : null;
                $s['SensorTypeID'] = $sug['sensor_type'] && isset($sensorTypeIds[$sug['sensor_type']]) ? $sensorTypeIds[$sug['sensor_type']] : null;
            }
        }
        unset($s);

        // Registered sensors that sent nothing for the date are still listed.
        foreach ($registered as $key => $reg) {
            if (isset($sensors[$key])) {
                continue;
            }
            $s = ['key' => $key, 'StationId' => $P::s($reg['StationId']), 'StationName' => $P::s($reg['StationName']),
                'UtilityName' => $P::s($reg['UtilityName']), 'UtilityId' => $P::s($reg['UtilityID']), 'UtilityGroup' => $P::s($reg['UtilityGroup']),
                'LocationName' => $P::s($reg['LocationName']), 'LocationGroup' => $P::s($reg['LocationGroup']),
                'MeterName' => $P::s($reg['MeterName']), 'MeterSerial' => $P::s($reg['MeterSerial']), 'MeterType' => $P::s($reg['MeterType']),
                'LineName' => $P::s($reg['LineName']), 'LineConnected' => $P::s($reg['SensorName']), 'UomName' => $P::s($reg['UomName']),
                'UomScale' => '', 'UomGraph' => '', 'Multiplier' => '',
                'Readings' => 0, 'LatestAt' => '', 'LatestReading' => '', 'LatestConsumption' => ''];
            $this->applyRegistered($s, $reg, false);
            $sensors[$key] = $s;
        }

        $summary = ['ONBOARDED' => 0, 'ONBOARDED_NO_DATA' => 0, 'INACTIVE' => 0, 'PARTIAL' => 0, 'PENDING' => 0];
        foreach ($sensors as $s) {
            $summary[$s['Status']]++;
        }
        $list = array_values($sensors);
        usort($list, function ($a, $b) {
            return strnatcasecmp($a['UtilityName'] . '|' . $a['LocationName'] . '|' . $a['MeterSerial'] . '|' . $a['LineName'] . '|' . $a['LineConnected'],
                $b['UtilityName'] . '|' . $b['LocationName'] . '|' . $b['MeterSerial'] . '|' . $b['LineName'] . '|' . $b['LineConnected']);
        });

        return [
            'storeCode'   => $storeCode,
            'storeCodeId' => $store ? (int) $store['StoreCodeID'] : null,
            'queryDate'   => $date->format('Y-m-d'),
            'rowCount'    => count($rows),
            'summary'     => $summary,
            'sensors'     => $list,
        ];
    }

    private function applyRegistered(array &$s, array $reg, $hasData)
    {
        $s['Status'] = !$reg['IsActive'] ? 'INACTIVE' : ($hasData ? 'ONBOARDED' : 'ONBOARDED_NO_DATA');
        $s['SensorID'] = (int) $reg['SensorID'];
        $s['DeviceID'] = (int) $reg['DeviceID'];
        $s['DeviceCode'] = $reg['DeviceCode'];
        $s['DeviceName'] = $reg['DeviceName'];
        $s['DeviceTypeID'] = $reg['DeviceTypeID'];
        $s['SensorTypeID'] = $reg['SensorTypeID'];
        $s['LastTxnDate'] = $reg['LastTxnDate'];
    }

    /** Apply suggestion rules. @return array ['sensor_type'=>code|null, 'device_type'=>code|null] */
    public function suggest(array $sensor)
    {
        foreach ($this->rules as $rule) {
            $val = isset($sensor[$rule['field']]) ? (string) $sensor[$rule['field']] : '';
            if ($val !== '' && @preg_match($rule['regex'], $val)) {
                return [
                    'sensor_type' => isset($rule['sensor_type']) ? $rule['sensor_type'] : null,
                    'device_type' => isset($rule['device_type']) ? $rule['device_type'] : null,
                ];
            }
        }
        return ['sensor_type' => null, 'device_type' => null];
    }

    private function typeIdMaps()
    {
        $st = [];
        foreach ($this->db->all('SELECT DeviceSensorTypeID, SensorTypeCode FROM {sensor_types} WHERE IsActive = 1') as $t) {
            $st[$t['SensorTypeCode']] = (int) $t['DeviceSensorTypeID'];
        }
        $dt = [];
        foreach ($this->db->all('SELECT DeviceTypeID, DeviceTypeCode FROM {device_types} WHERE IsActive = 1') as $t) {
            $dt[$t['DeviceTypeCode']] = (int) $t['DeviceTypeID'];
        }
        return [$st, $dt];
    }


    // ----------------------------------------------------------- registration

    /**
     * Register selected sensors.
     * @param array $discovered  server-side copy of discover() sensors keyed by 'key' (trusted)
     * @param array $selections  [['key', 'DeviceTypeID', 'SensorTypeID'?, 'DeviceName'?], ...]
     * @param bool  $groupByMeter false = one device per Protech line, true = one device per meter
     * @param int   $user Wenalytics user id (CreatedBy)
     */
    public function register($storeCode, array $discovered, array $selections, $groupByMeter, $user)
    {
        $storeCode = self::validStoreCode($storeCode);
        $user = (int) $user;
        if (!$selections) {
            throw new InvalidArgumentException('No sensors selected');
        }
        $deviceTypes = [];
        foreach ($this->db->all('SELECT DeviceTypeID, DeviceTypeCode, DeviceType FROM {device_types} WHERE IsActive = 1') as $t) {
            $deviceTypes[(int) $t['DeviceTypeID']] = $t;
        }
        $sensorTypes = [];
        foreach ($this->db->all('SELECT DeviceSensorTypeID FROM {sensor_types} WHERE IsActive = 1') as $t) {
            $sensorTypes[(int) $t['DeviceSensorTypeID']] = true;
        }

        $items = [];
        foreach ($selections as $sel) {
            $key = isset($sel['key']) ? (string) $sel['key'] : '';
            if (!isset($discovered[$key])) {
                throw new InvalidArgumentException('A selected sensor is not in the last fetch - fetch the store again.');
            }
            $s = $discovered[$key];
            $dt = isset($sel['DeviceTypeID']) ? (int) $sel['DeviceTypeID'] : 0;
            $needsType = !in_array($s['Status'], ['INACTIVE', 'ONBOARDED', 'ONBOARDED_NO_DATA'], true);
            if ($needsType && !isset($deviceTypes[$dt])) {
                throw new InvalidArgumentException('Choose a device type for ' . $this->label($s));
            }
            $st = isset($sel['SensorTypeID']) && $sel['SensorTypeID'] !== '' && $sel['SensorTypeID'] !== null ? (int) $sel['SensorTypeID'] : null;
            if ($st !== null && !isset($sensorTypes[$st])) {
                throw new InvalidArgumentException('Unknown sensor type for ' . $this->label($s));
            }
            $items[] = [
                's'          => $s,
                'deviceType' => isset($deviceTypes[$dt]) ? $deviceTypes[$dt] : null,
                'sensorType' => $st,
                'deviceName' => isset($sel['DeviceName']) ? substr(trim((string) $sel['DeviceName']), 0, 255) : '',
            ];
        }
        $vendorId = $this->vendorId();

        return $this->db->transaction(function (Database $db) use ($storeCode, $items, $groupByMeter, $user, $vendorId) {
            // Store code (NIFT table) + module flags. A store code that already existed (e.g. synced by
            // the NIFT BMS cron) gets sync/rollup OFF so it is not pulled twice; a new one gets them ON.
            $storeId = (int) $db->value('SELECT VendorStoreCodeID FROM {stores} WHERE VendorID = ? AND StoreCode = ?', [$vendorId, $storeCode]);
            $preExisting = (bool) $storeId;
            if (!$storeId) {
                $storeId = $db->insert('stores', ['VendorID' => $vendorId, 'StoreCode' => $storeCode, 'IsActive' => 1, 'CreatedBy' => $user]);
            } else {
                $db->run('UPDATE {stores} SET IsActive = 1 WHERE VendorStoreCodeID = ? AND IsActive <> 1', [$storeId]);
            }
            $flag = $preExisting ? 0 : 1;
            $db->run(
                'INSERT INTO {protech_stores} (VendorStoreCodeID, SyncEnabled, RollupEnabled, CreatedBy) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE VendorStoreCodeID = VendorStoreCodeID',
                [$storeId, $flag, $flag, $user]
            );
            $syncAuto = $db->pdo()->lastInsertId() ? $flag : null; // null = flags were already set before

            $registered = $this->registeredSensors($storeId);
            $counts = ['registered' => 0, 'reactivated' => 0, 'already' => 0, 'devices_created' => 0];
            $results = [];
            $meterCache = [];

            foreach ($items as $it) {
                $s = $it['s'];
                if (isset($registered[$s['key']])) {
                    $reg = $registered[$s['key']];
                    if ($reg['IsActive']) {
                        $status = 'already';
                    } else {
                        $db->run('UPDATE {sensors} SET IsActive = 1, UpdatedBy = ? WHERE DeviceProtechSensorID = ?', [$user, $reg['SensorID']]);
                        $db->run('UPDATE {meters} SET IsActive = 1 WHERE DeviceMeterDetailID = ?', [$reg['MeterID']]);
                        $db->run('UPDATE {devices} SET IsActive = 1, UpdatedBy = ? WHERE DeviceID = ?', [$user, $reg['DeviceID']]);
                        $status = 'reactivated';
                    }
                    $counts[$status]++;
                    $results[] = ['key' => $s['key'], 'label' => $this->label($s), 'status' => $status, 'SensorID' => (int) $reg['SensorID']];
                    continue;
                }

                $line = $groupByMeter ? '' : $s['LineName'];
                $utility = $this->utilityId($s['UtilityId']);
                $mk = Data_processor::meterKey($s['StationId'], $s['UtilityId'], $s['LocationName'], $s['MeterSerial'], $s['MeterType']) . Data_processor::SEP . $line;
                if (!isset($meterCache[$mk])) {
                    // Null-safe match: NIFT meter columns are nullable.
                    $meter = $db->row(
                        'SELECT DeviceMeterDetailID AS MeterID, DeviceID, IsActive FROM {meters}
                          WHERE VendorStoreCodeID = ? AND StationId <=> ? AND UtilityID <=> ? AND LocationName <=> ?
                            AND MeterSerial <=> ? AND MeterType <=> ? AND OnboardingLineName = ?
                          ORDER BY IsActive DESC, DeviceMeterDetailID LIMIT 1',
                        [$storeId, $this->nul($s['StationId']), $utility, $this->nul($s['LocationName']),
                            $this->nul($s['MeterSerial']), $this->nul($s['MeterType']), $line]
                    );
                    if (!$meter) {
                        if (!$it['deviceType']) {
                            throw new InvalidArgumentException('Choose a device type for ' . $this->label($s));
                        }
                        $deviceId = $this->createDevice($db, $storeId, $it, $groupByMeter, $user);
                        $counts['devices_created']++;
                        $meterId = $db->insert('meters', [
                            'DeviceID'           => $deviceId,
                            'VendorStoreCodeID'  => $storeId,
                            'StationId'          => $this->nul($s['StationId']),
                            'StationName'        => $this->nul($s['StationName']),
                            'UtilityName'        => $this->nul($s['UtilityName']),
                            'UtilityID'          => $utility,
                            'UtilityGroup'       => $this->nul($s['UtilityGroup']),
                            'LocationName'       => $this->nul($s['LocationName']),
                            'LocationGroup'      => $this->nul($s['LocationGroup']),
                            'MeterName'          => $this->nul($s['MeterName']),
                            'MeterSerial'        => $this->nul($s['MeterSerial']),
                            'MeterType'          => $this->nul($s['MeterType']),
                            'OnboardingLineName' => $line,
                            'CreatedBy'          => $user,
                        ]);
                        $meter = ['MeterID' => $meterId, 'DeviceID' => $deviceId];
                    } elseif (!(int) $meter['IsActive']) {
                        $db->run('UPDATE {meters} SET IsActive = 1 WHERE DeviceMeterDetailID = ?', [$meter['MeterID']]);
                        $db->run('UPDATE {devices} SET IsActive = 1 WHERE DeviceID = ?', [$meter['DeviceID']]);
                    }
                    $meterCache[$mk] = $meter;
                }
                $meter = $meterCache[$mk];

                $db->run(
                    'INSERT INTO {sensors} (DeviceID, DeviceMeterDetailID, DeviceSensorTypeID, SensorName, LineName, UomName, UomScale, UomGraph, Multiplier, CreatedBy)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE DeviceProtechSensorID = LAST_INSERT_ID(DeviceProtechSensorID), IsActive = 1',
                    [$meter['DeviceID'], $meter['MeterID'], $it['sensorType'], $s['LineConnected'], $s['LineName'],
                        $this->nul($s['UomName']), $this->nul($s['UomScale']), $this->nul($s['UomGraph']),
                        is_numeric($s['Multiplier']) && (float) $s['Multiplier'] != 0 ? $s['Multiplier'] : 1, $user]
                );
                $sensorId = (int) $db->pdo()->lastInsertId();
                $counts['registered']++;
                $results[] = ['key' => $s['key'], 'label' => $this->label($s), 'status' => 'registered', 'SensorID' => $sensorId];
            }

            $counts['sync_auto_enabled'] = $syncAuto;
            return ['storeCodeId' => $storeId, 'counts' => $counts, 'results' => $results];
        });
    }

    /** NIFT UtilityID is INT NULL. */
    private function utilityId($v)
    {
        $v = trim((string) $v);
        return ($v !== '' && is_numeric($v)) ? (int) $v : null;
    }

    private function nul($v)
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }

    private function createDevice(Database $db, $storeId, array $it, $groupByMeter, $user)
    {
        $s = $it['s'];
        if ($it['deviceName'] !== '') {
            $name = $it['deviceName'];
        } elseif ($groupByMeter) {
            $name = sprintf('%s - %s - %s [%s]', $s['UtilityName'], $s['LocationName'], $s['MeterName'] ?: $s['MeterSerial'], $s['MeterSerial']);
        } else {
            $name = sprintf('%s - %s - %s [%s/%s]', $s['UtilityName'], $s['LocationName'], $s['LineConnected'], $s['MeterSerial'], $s['LineName']);
        }
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 255) : substr($name, 0, 255);
        $prefix = substr($it['deviceType']['DeviceTypeCode'], 0, 40);
        for ($i = 0; $i < 20; $i++) {
            $code = $prefix . '-' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
            if (!$db->value('SELECT 1 FROM {devices} WHERE DeviceCode = ?', [$code])) {
                return $db->insert('devices', [
                    'VendorStoreCodeID' => $storeId,
                    'DeviceTypeID'      => (int) $it['deviceType']['DeviceTypeID'],
                    'DeviceCode'        => $code,
                    'DeviceName'        => $name,
                    'CreatedBy'         => $user,
                ]);
            }
        }
        throw new RuntimeException('Could not generate a unique DeviceCode');
    }

    private function label(array $s)
    {
        return trim($s['UtilityName'] . ' / ' . $s['LocationName'] . ' / ' . $s['MeterSerial'] . ' / ' . $s['LineName'] . ' / ' . $s['LineConnected']);
    }
}

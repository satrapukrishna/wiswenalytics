<?php
/**
 * Export / import of CONFIGURATION (not readings): categories, device types, sensor types and the
 * per-sensor mapping (type, UOM, multiplier, thresholds, exclude, active).
 *
 * Records are matched by natural keys - never by IDs - so a file moves between servers and prefixes:
 *   categories   CategoryCode
 *   device_types DeviceTypeCode (+ CategoryCode as a field)
 *   sensor_types SensorTypeCode
 *   sensors      StoreCode + meter identity + SensorName + LineName  (only sensors already onboarded on the
 *                target are configured; import never creates stores, devices or sensors)
 *
 * Import never deletes. By default it only reports; with $apply it inserts NEW items; with $updateExisting
 * it also overwrites DIFFERENT items. Everything is written in one transaction.
 */
class Config_transfer
{
    const FORMAT = 'protech-onboarding-config';
    const FORMAT_VERSION = 1;
    const SECTIONS = ['categories', 'device_types', 'sensor_types', 'sensors'];
    const METER_KEY = ['StationId', 'UtilityID', 'LocationName', 'MeterSerial', 'MeterType', 'OnboardingLineName'];
    const SENSOR_FIELDS = ['SensorTypeCode', 'UomName', 'UomScale', 'UomGraph', 'Multiplier', 'MinThresholdValue', 'MaxThresholdValue', 'ExcludeFromDaily', 'IsActive'];
    const NUMERIC = ['DisplayOrder', 'IsActive', 'IsCumulative', 'Multiplier', 'MinThresholdValue', 'MaxThresholdValue', 'ExcludeFromDaily'];

    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    // ---------------------------------------------------------------- export

    /**
     * @param array       $sections subset of SECTIONS
     * @param string|null $store    limit the sensors section to one store code
     */
    public function export(array $sections = self::SECTIONS, $store = null)
    {
        $sections = array_values(array_intersect(self::SECTIONS, $sections));
        $out = ['meta' => [
            'format'         => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'schema_version' => (new Migrator($this->db))->schemaVersion(),
            'client_code'    => (string) po_config('client.client_code', ''),
            'client_name'    => (string) po_config('client.client_name', ''),
            'table_prefix'   => $this->db->prefix(),
            'exported_at'    => date('c'),
            'sections'       => $sections,
        ]];
        if (in_array('categories', $sections, true)) {
            $out['categories'] = $this->db->all(
                'SELECT CategoryCode, CategoryName, Description, DisplayOrder, IsActive FROM {categories} ORDER BY DisplayOrder, CategoryCode'
            );
        }
        if (in_array('device_types', $sections, true)) {
            $out['device_types'] = $this->db->all(
                'SELECT t.DeviceTypeCode, c.CategoryCode, t.DeviceType, t.DisplayOrder, t.IsActive
                   FROM {device_types} t LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID ORDER BY c.CategoryCode, t.DisplayOrder, t.DeviceTypeCode'
            );
        }
        if (in_array('sensor_types', $sections, true)) {
            $out['sensor_types'] = $this->db->all(
                'SELECT SensorTypeCode, SensorType, IsCumulative, AggregationMode, IsActive FROM {sensor_types} ORDER BY SensorTypeCode'
            );
        }
        if (in_array('sensors', $sections, true)) {
            $p = [Protech_model::VENDOR_CODE];
            $w = '';
            if ($store !== null && $store !== '') {
                $w = ' AND sc.StoreCode = ?';
                $p[] = (string) $store;
            }
            $out['sensors'] = array_map([$this, 'castSensor'], $this->db->all(
                'SELECT sc.StoreCode, m.StationId, m.UtilityID, m.LocationName, m.MeterSerial, m.MeterType, m.OnboardingLineName,
                        s.SensorName, s.LineName, st.SensorTypeCode, s.UomName, s.UomScale, s.UomGraph, s.Multiplier,
                        s.MinThresholdValue, s.MaxThresholdValue, s.ExcludeFromDaily, COALESCE(s.IsActive, 1) AS IsActive
                   FROM {sensors} s
                   JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID
                   JOIN {devices} d ON d.DeviceID = s.DeviceID
                   JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
                   JOIN {vendors} v ON v.VendorID = sc.VendorID AND v.VendorCode = ?
                   LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID
                  WHERE 1 = 1' . $w . '
                  ORDER BY sc.StoreCode, m.MeterSerial, s.LineName, s.SensorName',
                $p
            ));
        }
        return $out;
    }

    private function castSensor(array $r)
    {
        $r['UtilityID'] = $r['UtilityID'] === null ? null : (int) $r['UtilityID'];
        foreach (['Multiplier', 'MinThresholdValue', 'MaxThresholdValue'] as $k) {
            $r[$k] = $r[$k] === null ? null : (float) $r[$k];
        }
        $r['ExcludeFromDaily'] = (int) $r['ExcludeFromDaily'];
        $r['IsActive'] = (int) $r['IsActive'];
        return $r;
    }

    // ---------------------------------------------------------------- import

    /** Validate the file header; returns the decoded document. */
    public function parse($json)
    {
        $doc = json_decode((string) $json, true);
        if (!is_array($doc) || !isset($doc['meta']['format']) || $doc['meta']['format'] !== self::FORMAT) {
            throw new InvalidArgumentException('Not a Protech onboarding configuration file');
        }
        if ((int) $doc['meta']['format_version'] !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException('Unsupported file format version ' . (int) $doc['meta']['format_version'] . ' (this code reads ' . self::FORMAT_VERSION . ')');
        }
        $target = (new Migrator($this->db))->schemaVersion();
        if ((int) $doc['meta']['schema_version'] > $target) {
            throw new InvalidArgumentException('The file comes from schema version ' . (int) $doc['meta']['schema_version'] .
                " but this database is at version $target: run php database/migrate.php up first");
        }
        return $doc;
    }

    /**
     * Compare (and optionally write) a parsed document.
     * @return array section => ['new'=>n,'same'=>n,'different'=>n,'not_found'=>n,'invalid'=>n,'written'=>n,'items'=>[[status,key,detail]]]
     */
    public function import(array $doc, array $sections = self::SECTIONS, $apply = false, $updateExisting = false)
    {
        $sections = array_values(array_intersect(self::SECTIONS, $sections, array_keys($doc)));
        $this->setFileContext($doc, $sections);
        $run = function () use ($doc, $sections, $apply, $updateExisting) {
            $report = [];
            // order matters: device types need categories, sensors need sensor types
            foreach (self::SECTIONS as $sec) {
                if (in_array($sec, $sections, true)) {
                    $report[$sec] = $this->{'import' . str_replace('_', '', ucwords($sec, '_'))}((array) $doc[$sec], $apply, $updateExisting);
                }
            }
            return $report;
        };
        return $apply ? $this->db->transaction($run) : $run();
    }

    private function blank()
    {
        return ['new' => 0, 'same' => 0, 'different' => 0, 'not_found' => 0, 'invalid' => 0, 'written' => 0, 'items' => []];
    }

    private function note(array &$r, $status, $key, $detail = '')
    {
        $r[$status === 'updated' ? 'different' : $status]++;
        $r['items'][] = [$status, $key, $detail];
    }

    /** Field differences between target row and file row: field => [target, file]. */
    private function diff(array $target, array $file, array $fields)
    {
        $d = [];
        foreach ($fields as $f) {
            if (!array_key_exists($f, $file)) {
                continue; // field not in the file: keep the target value
            }
            $a = $target[$f];
            $b = $file[$f];
            $same = in_array($f, self::NUMERIC, true)
                ? ($a === null && $b === null) || ($a !== null && $b !== null && abs((float) $a - (float) $b) < 0.00005)
                : (string) $a === (string) $b && ($a === null) === ($b === null);
            if (!$same) {
                $d[$f] = [$a, $b];
            }
        }
        return $d;
    }

    private function diffText(array $d)
    {
        $p = [];
        foreach ($d as $f => $v) {
            $p[] = $f . ': ' . json_encode($v[0]) . ' -> ' . json_encode($v[1]);
        }
        return implode('; ', $p);
    }

    private function importCategories(array $rows, $apply, $update)
    {
        $r = $this->blank();
        $model = new Category_model($this->db);
        $fields = ['CategoryName', 'Description', 'DisplayOrder', 'IsActive'];
        foreach ($rows as $row) {
            $code = strtoupper(trim((string) (isset($row['CategoryCode']) ? $row['CategoryCode'] : '')));
            $cur = $this->db->row('SELECT CategoryID, CategoryCode, CategoryName, Description, DisplayOrder, IsActive FROM {categories} WHERE CategoryCode = ?', [$code]);
            try {
                if (!$cur) {
                    if ($apply) {
                        $model->create($row, 0);
                        $r['written']++;
                    }
                    $this->note($r, 'new', $code);
                    continue;
                }
                $d = $this->diff($cur, $row, $fields);
                if (!$d) {
                    $this->note($r, 'same', $code);
                } elseif ($apply && $update) {
                    $model->update($cur['CategoryID'], array_merge($cur, $row, ['CategoryCode' => $cur['CategoryCode']]), 0);
                    $r['written']++;
                    $this->note($r, 'updated', $code, $this->diffText($d));
                } else {
                    $this->note($r, 'different', $code, $this->diffText($d));
                }
            } catch (InvalidArgumentException $e) {
                $this->note($r, 'invalid', $code, $e->getMessage());
            }
        }
        return $r;
    }

    private function importDeviceTypes(array $rows, $apply, $update)
    {
        $r = $this->blank();
        $model = new Device_type_model($this->db);
        $fields = ['CategoryCode', 'DeviceType', 'DisplayOrder', 'IsActive'];
        foreach ($rows as $row) {
            $code = strtoupper(trim((string) (isset($row['DeviceTypeCode']) ? $row['DeviceTypeCode'] : '')));
            $catCode = strtoupper(trim((string) (isset($row['CategoryCode']) ? $row['CategoryCode'] : '')));
            $catId = (int) $this->db->value('SELECT CategoryID FROM {categories} WHERE CategoryCode = ?', [$catCode]);
            $cur = $this->db->row(
                'SELECT t.DeviceTypeID, t.DeviceTypeCode, c.CategoryCode, t.CategoryID, t.DeviceType, t.DisplayOrder, t.IsActive
                   FROM {device_types} t LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID WHERE t.DeviceTypeCode = ?',
                [$code]
            );
            if (!$catId && !$this->inFile('categories', $catCode, $apply)) {
                $this->note($r, 'invalid', $code, "category '$catCode' does not exist on this server");
                continue;
            }
            try {
                $in = $row + ['CategoryID' => $catId];
                $in['CategoryID'] = $catId;
                if (!$cur) {
                    if ($apply) {
                        $model->create($in, 0);
                        $r['written']++;
                    }
                    $this->note($r, 'new', $code);
                    continue;
                }
                $d = $this->diff($cur, $row, $fields);
                if (!$d) {
                    $this->note($r, 'same', $code);
                } elseif ($apply && $update) {
                    $model->update($cur['DeviceTypeID'], array_merge($cur, $in, ['DeviceTypeCode' => $cur['DeviceTypeCode']]), 0);
                    $r['written']++;
                    $this->note($r, 'updated', $code, $this->diffText($d));
                } else {
                    $this->note($r, 'different', $code, $this->diffText($d));
                }
            } catch (InvalidArgumentException $e) {
                $this->note($r, 'invalid', $code, $e->getMessage());
            }
        }
        return $r;
    }

    /**
     * Codes the file itself would add (imported sections only). In a dry run nothing is inserted yet, so a
     * device type may reference a category - or a sensor a sensor type - that only exists in the file.
     */
    private $fileCodes = ['categories' => [], 'sensor_types' => []];

    private function setFileContext(array $doc, array $sections)
    {
        $this->fileCodes = ['categories' => [], 'sensor_types' => []];
        if (in_array('categories', $sections, true)) {
            foreach ((array) $doc['categories'] as $c) {
                $this->fileCodes['categories'][strtoupper((string) (isset($c['CategoryCode']) ? $c['CategoryCode'] : ''))] = true;
            }
        }
        if (in_array('sensor_types', $sections, true)) {
            foreach ((array) $doc['sensor_types'] as $t) {
                $this->fileCodes['sensor_types'][strtolower((string) (isset($t['SensorTypeCode']) ? $t['SensorTypeCode'] : ''))] = true;
            }
        }
    }

    /** In a dry run, a reference that only the file provides counts as resolvable. */
    private function inFile($kind, $code, $apply)
    {
        return !$apply && isset($this->fileCodes[$kind][$code]);
    }

    private function importSensorTypes(array $rows, $apply, $update)
    {
        $r = $this->blank();
        $model = new Sensor_model($this->db);
        $fields = ['SensorType', 'IsCumulative', 'AggregationMode', 'IsActive'];
        foreach ($rows as $row) {
            $code = strtolower(trim((string) (isset($row['SensorTypeCode']) ? $row['SensorTypeCode'] : '')));
            $cur = $this->db->row(
                'SELECT DeviceSensorTypeID, SensorTypeCode, SensorType, IsCumulative, AggregationMode, IsActive FROM {sensor_types} WHERE SensorTypeCode = ?',
                [$code]
            );
            try {
                if (!$cur) {
                    if ($apply) {
                        $model->saveType($row, 0);
                        $r['written']++;
                    }
                    $this->note($r, 'new', $code);
                    continue;
                }
                $d = $this->diff($cur, $row, $fields);
                if (!$d) {
                    $this->note($r, 'same', $code);
                } elseif ($apply && $update) {
                    $model->saveType(array_merge($cur, $row, ['SensorTypeCode' => $cur['SensorTypeCode']]), 0, (int) $cur['DeviceSensorTypeID']);
                    $r['written']++;
                    $this->note($r, 'updated', $code, $this->diffText($d));
                } else {
                    $this->note($r, 'different', $code, $this->diffText($d));
                }
            } catch (InvalidArgumentException $e) {
                $this->note($r, 'invalid', $code, $e->getMessage());
            }
        }
        return $r;
    }

    private function sensorKey(array $s)
    {
        $parts = [strtolower((string) $s['StoreCode'])];
        foreach (self::METER_KEY as $k) {
            $v = isset($s[$k]) ? $s[$k] : null;
            $parts[] = $k === 'UtilityID' ? ($v === null || $v === '' ? null : (int) $v) : ($v === null ? null : strtolower((string) $v));
        }
        $parts[] = strtolower((string) $s['SensorName']);
        $parts[] = strtolower((string) $s['LineName']);
        return json_encode($parts);
    }

    private function sensorLabel(array $s)
    {
        return $s['StoreCode'] . ' / ' . $s['LocationName'] . ' / ' . $s['MeterSerial'] . ' / ' . $s['LineName'] . ' / ' . $s['SensorName'];
    }

    private function importSensors(array $rows, $apply, $update)
    {
        $r = $this->blank();
        $target = [];
        foreach ($this->export(['sensors'])['sensors'] as $s) {
            $target[$this->sensorKey($s)] = $s;
        }
        $ids = [];
        foreach ($this->db->all(
            'SELECT s.DeviceProtechSensorID, sc.StoreCode, m.StationId, m.UtilityID, m.LocationName, m.MeterSerial, m.MeterType, m.OnboardingLineName, s.SensorName, s.LineName
               FROM {sensors} s JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID
               JOIN {devices} d ON d.DeviceID = s.DeviceID JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
               JOIN {vendors} v ON v.VendorID = sc.VendorID AND v.VendorCode = ?',
            [Protech_model::VENDOR_CODE]
        ) as $s) {
            $ids[$this->sensorKey($s)] = (int) $s['DeviceProtechSensorID'];
        }
        $types = [];
        foreach ($this->db->all('SELECT DeviceSensorTypeID, SensorTypeCode FROM {sensor_types}') as $t) {
            $types[strtolower($t['SensorTypeCode'])] = (int) $t['DeviceSensorTypeID'];
        }
        $model = new Sensor_model($this->db);
        foreach ($rows as $row) {
            if (!isset($row['StoreCode'], $row['SensorName'], $row['LineName'])) {
                $this->note($r, 'invalid', json_encode($row), 'missing StoreCode / SensorName / LineName');
                continue;
            }
            $key = $this->sensorKey($row);
            $label = $this->sensorLabel($row);
            if (!isset($target[$key])) {
                $this->note($r, 'not_found', $label, 'not onboarded on this server - onboard the store first');
                continue;
            }
            $tc = isset($row['SensorTypeCode']) && $row['SensorTypeCode'] !== null ? strtolower((string) $row['SensorTypeCode']) : null;
            if ($tc !== null && !isset($types[$tc]) && !$this->inFile('sensor_types', $tc, $apply)) {
                $this->note($r, 'invalid', $label, "sensor type '$tc' does not exist on this server");
                continue;
            }
            $d = $this->diff($target[$key], $row, self::SENSOR_FIELDS);
            if (!$d) {
                $this->note($r, 'same', $label);
                continue;
            }
            if (!($apply && $update)) {
                $this->note($r, 'different', $label, $this->diffText($d));
                continue;
            }
            try {
                $in = [];
                $map = ['SensorTypeCode' => 'SensorTypeID', 'MinThresholdValue' => 'MinThreshold', 'MaxThresholdValue' => 'MaxThreshold'];
                foreach (array_keys($d) as $f) {
                    if ($f === 'SensorTypeCode') {
                        $in['SensorTypeID'] = $tc === null ? '' : $types[$tc];
                    } elseif (in_array($f, ['UomScale', 'UomGraph'], true)) {
                        continue;
                    } else {
                        $in[isset($map[$f]) ? $map[$f] : $f] = $row[$f];
                    }
                }
                if ($in) {
                    $model->updateMapping([$ids[$key]], $in, 0);
                }
                foreach (['UomScale', 'UomGraph'] as $f) {
                    if (isset($d[$f])) {
                        $this->db->run("UPDATE {sensors} SET `$f` = ? WHERE DeviceProtechSensorID = ?", [$row[$f] === null ? null : substr((string) $row[$f], 0, 45), $ids[$key]]);
                    }
                }
                $r['written']++;
                $this->note($r, 'updated', $label, $this->diffText($d));
            } catch (InvalidArgumentException $e) {
                $this->note($r, 'invalid', $label, $e->getMessage());
            }
        }
        return $r;
    }
}

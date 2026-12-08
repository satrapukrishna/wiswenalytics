<?php
/**
 * Reports for the Reports page and Excel export.
 *   daily : one row per sensor per day from {logs_daily} (up to MAX_DAILY_DAYS)
 *   raw   : every reading in the period (daily RawData + today), with missing-data gaps
 */
class Report_model
{
    const KINDS = ['daily' => 'Daily summary', 'raw' => 'Raw readings'];
    const MAX_DAILY_DAYS = 366;

    private $db;
    private $monitor;

    public function __construct(Database $db, Sensor_monitor_model $monitor)
    {
        $this->db = $db;
        $this->monitor = $monitor;
    }

    /** Validate filters. @return array normalised filters incl. fromDate/toDate */
    public function filters(array $in, $maxRawDays)
    {
        $kind = isset($in['kind']) && isset(self::KINDS[$in['kind']]) ? $in['kind'] : 'daily';
        if (empty($in['store'])) {
            throw new InvalidArgumentException('Choose a store');
        }
        $to = po_date(isset($in['to']) ? $in['to'] : null) ?: new DateTime('today');
        $from = po_date(isset($in['from']) ? $in['from'] : null) ?: (clone $to)->modify('-6 day');
        if ($from > $to) {
            throw new InvalidArgumentException('From date must not be after to date');
        }
        $days = $from->diff($to)->days + 1;
        $max = $kind === 'raw' ? (int) $maxRawDays : self::MAX_DAILY_DAYS;
        if ($days > $max) {
            throw new InvalidArgumentException(self::KINDS[$kind] . " is limited to $max days");
        }
        $f = ['kind' => $kind, 'fromDate' => $from->format('Y-m-d'), 'toDate' => $to->format('Y-m-d')];
        foreach (['store', 'category', 'type', 'device', 'sensor'] as $k) {
            $f[$k] = isset($in[$k]) && $in[$k] !== '' ? (int) $in[$k] : null;
        }
        return $f;
    }

    /** Sensors matching the filters (active devices/sensors only). */
    public function sensors(array $f)
    {
        $w = ['d.VendorStoreCodeID = ?', 'COALESCE(s.IsActive, 1) = 1', 'd.IsActive = 1'];
        $p = [$f['store']];
        if ($f['category']) { $w[] = 't.CategoryID = ?'; $p[] = $f['category']; }
        if ($f['type']) { $w[] = 'd.DeviceTypeID = ?'; $p[] = $f['type']; }
        if ($f['device']) { $w[] = 's.DeviceID = ?'; $p[] = $f['device']; }
        if ($f['sensor']) { $w[] = 's.DeviceProtechSensorID = ?'; $p[] = $f['sensor']; }
        return $this->db->all(
            'SELECT s.DeviceProtechSensorID AS SensorID, s.SensorName, s.LineName, s.UomName, s.LastTxnDate,
                    st.SensorType, st.AggregationMode, d.DeviceID, d.DeviceCode, d.DeviceName, sc.StoreCode,
                    t.DeviceType, c.CategoryName, m.DeviceMeterDetailID AS MeterID, m.MeterName, m.MeterSerial, m.LocationName
               FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID
               JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
               LEFT JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID
               JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID
              WHERE ' . implode(' AND ', $w) . '
              ORDER BY d.DeviceName, m.MeterSerial, s.LineName, s.SensorName',
            $p
        );
    }

    public function headers($kind)
    {
        if ($kind === 'raw') {
            return [
                ['Store Code', 'Device ID', 'Device Name', 'Location', 'Meter', 'Sensor Name', 'UOM', 'Reading Timestamp', 'Sensor Reading', 'Consumption', 'Missing Data Before'],
                ['string', 'string', 'string', 'string', 'string', 'string', 'string', 'datetime', 'number', 'number', 'string'],
            ];
        }
        return [
            ['Store Code', 'Device ID', 'Device Name', 'Category', 'Device Type', 'Location', 'Meter', 'Sensor Name', 'Sensor Type', 'UOM', 'Date',
                'Readings', 'Consumption', 'Min', 'Max', 'Latest', 'ON (h)', 'OFF (h)', 'Unknown (h)', 'ON Events'],
            ['string', 'string', 'string', 'string', 'string', 'string', 'string', 'string', 'string', 'string', 'date',
                'int', 'number', 'number', 'number', 'number', 'number', 'number', 'number', 'int'],
        ];
    }

    /**
     * Stream report rows (arrays matching headers()) to $emit; stops after $limit rows.
     * @return int rows emitted
     */
    public function each(array $f, callable $emit, $limit = PHP_INT_MAX)
    {
        $sensors = $this->sensors($f);
        $n = 0;
        if (!$sensors) {
            return 0;
        }
        $label = function ($s) {
            return $s['SensorName'];
        };
        if ($f['kind'] === 'raw') {
            $end = min(strtotime($f['toDate'] . ' 23:59:59'), time());
            foreach ($sensors as $s) {
                $win = ['start' => $f['fromDate'] . ' 00:00:00', 'end' => date('Y-m-d H:i:s', $end)];
                $a = $this->monitor->analyse($s['SensorID'], $this->monitor->load($s['SensorID'], $win['start'], $win['end']), $win);
                foreach ($a['readings'] as $r) {
                    if ($n >= $limit) {
                        return $n;
                    }
                    $emit([$s['StoreCode'], $s['DeviceCode'], $s['DeviceName'], $s['LocationName'], $s['MeterName'] ?: $s['MeterSerial'],
                        $label($s), $s['UomName'], $r['TxnDate'], $r['Reading'], $r['Consumption'], $r['MissingText']]);
                    $n++;
                }
            }
            return $n;
        }
        $bySensor = [];
        foreach ($sensors as $s) {
            $bySensor[(int) $s['SensorID']] = $s;
        }
        $hours = function ($sec) {
            return $sec === null ? null : round($sec / 3600, 2);
        };
        $stmt = $this->db->run(
            'SELECT DeviceProtechSensorID AS SensorID, SummaryDate, COALESCE(JSON_LENGTH(RawData), 0) AS ReadingCount, Consumption,
                    `MinValue`, `MaxValue`, LatestValue, State1Seconds, State0Seconds, UnknownSeconds, EventCount
               FROM {logs_daily}
              WHERE DeviceProtechSensorID IN (' . Database::intList(array_keys($bySensor)) . ') AND SummaryDate BETWEEN ? AND ?
              ORDER BY SummaryDate, DeviceProtechSensorID',
            [$f['fromDate'], $f['toDate']]
        );
        while (($r = $stmt->fetch()) && $n < $limit) {
            $s = $bySensor[(int) $r['SensorID']];
            $emit([$s['StoreCode'], $s['DeviceCode'], $s['DeviceName'], $s['CategoryName'], $s['DeviceType'], $s['LocationName'],
                $s['MeterName'] ?: $s['MeterSerial'], $label($s), $s['SensorType'], $s['UomName'], $r['SummaryDate'],
                $r['ReadingCount'], $r['Consumption'], $r['MinValue'], $r['MaxValue'], $r['LatestValue'],
                $hours($r['State1Seconds']), $hours($r['State0Seconds']), $hours($r['UnknownSeconds']), $r['EventCount']]);
            $n++;
        }
        $stmt->closeCursor();
        return $n;
    }
}

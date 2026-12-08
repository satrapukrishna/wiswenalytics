<?php
/**
 * Sensor Monitor - port of the NIFT Mumbai BMS sensor monitor
 * (wissuperadmin2.0/API/bmssensormonitor.php) on the same NIFT newbms_* tables.
 *
 *  - Connectivity: ONLINE <= online_minutes, OFFLINE <= offline_minutes, else DISCONNECTED.
 *  - Readings in a window = {logs_daily}.RawData (past days) + {logs_today},
 *    merged by TxnDate (the raw today row wins).
 *  - Expected interval = median gap (gaps <= 6 h, >= 10 gaps; else widen 7 days back; else default).
 *  - Missing data per reading = gap - expected, when gap > 1.5 x expected.
 */
class Sensor_monitor_model
{
    const RANGES = ['1D' => 1, '7D' => 7, '15D' => 15, '30D' => 30];
    const STATUS_CODES = ['fs', 'vs', 'motor_status', 'motor_trip_status', 'unit_status', 'water_status'];

    private $db;
    private $cfg;

    public function __construct(Database $db, array $cfg)
    {
        $this->db = $db;
        $this->cfg = $cfg + ['online_minutes' => 120, 'offline_minutes' => 1440, 'default_interval_min' => 10, 'max_range_days' => 31];
    }

    // ------------------------------------------------------------ selectors

    public function devices($storeId, $categoryId = null, $typeId = null)
    {
        $w = ['d.VendorStoreCodeID = ?', 'd.IsActive = 1'];
        $p = [(int) $storeId];
        if ($categoryId) { $w[] = 't.CategoryID = ?'; $p[] = (int) $categoryId; }
        if ($typeId) { $w[] = 'd.DeviceTypeID = ?'; $p[] = (int) $typeId; }
        return $this->db->all(
            'SELECT d.DeviceID, d.DeviceName, d.DeviceCode, d.DeviceTypeID, t.DeviceType, t.CategoryID, c.CategoryName,
                    (SELECT COUNT(*) FROM {sensors} s WHERE s.DeviceID = d.DeviceID AND COALESCE(s.IsActive, 1) = 1) AS SensorCount,
                    (SELECT MAX(s.LastTxnDate) FROM {sensors} s WHERE s.DeviceID = d.DeviceID AND COALESCE(s.IsActive, 1) = 1) AS LastReceived
               FROM {devices} d LEFT JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID
              WHERE ' . implode(' AND ', $w) . ' ORDER BY d.DeviceName',
            $p
        );
    }

    // --------------------------------------------------------- live status

    /** Device header + sensors with latest reading and connectivity. */
    public function status($deviceId)
    {
        $device = $this->device($deviceId);
        $sensors = $this->db->all(
            'SELECT s.DeviceProtechSensorID AS SensorID, s.SensorName, s.LineName, s.UomName, s.Multiplier, s.LastTxnDate,
                    ' . Sensor_model::lastReadingSql() . ' AS LastReading,
                    s.MinThresholdValue AS MinThreshold, s.MaxThresholdValue AS MaxThreshold, st.SensorType, st.SensorTypeCode, st.AggregationMode,
                    m.DeviceMeterDetailID AS MeterID, m.MeterName, m.MeterSerial, m.LocationName, m.UtilityName
               FROM {sensors} s
               JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID
               LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID
              WHERE s.DeviceID = ? AND COALESCE(s.IsActive, 1) = 1
              ORDER BY m.MeterSerial, s.LineName, s.SensorName',
            [(int) $deviceId]
        );
        $now = time();
        $summary = ['Sensors' => count($sensors), 'Online' => 0, 'Offline' => 0, 'Disconnected' => 0];
        $deviceLast = null;
        foreach ($sensors as &$s) {
            $s['Label'] = $s['SensorName'];
            $s['IsStatus'] = $this->isStatusSensor($s);
            $c = $this->connectivity($s['LastTxnDate'], $now);
            $s['ConnectivityStatus'] = $c['status'];
            $s['LastUpdatedText'] = $c['text'];
            $s['NoDataFor'] = $c['minutes'] === null ? 'No data received' : ($c['status'] === 'ONLINE' ? '' : $this->duration($c['minutes']));
            $summary[ucfirst(strtolower($c['status']))]++;
            if ($s['LastTxnDate'] && (!$deviceLast || $s['LastTxnDate'] > $deviceLast)) {
                $deviceLast = $s['LastTxnDate'];
            }
        }
        unset($s);
        $c = $this->connectivity($deviceLast, $now);
        $device['LastReceived'] = $deviceLast;
        $device['ConnectivityStatus'] = $c['status'];
        $device['LastUpdatedText'] = $c['text'];
        return ['device' => $device, 'summary' => $summary, 'sensors' => $sensors, 'serverTime' => date('Y-m-d H:i:s')];
    }

    // ------------------------------------------------------------- readings

    /**
     * Readings of one sensor in a window, with stats and gap analysis.
     * @param string $range 1D | 7D | 15D | 30D | CUSTOM
     */
    public function readings($sensorId, $range = '1D', $from = null, $to = null)
    {
        $sensor = $this->sensor($sensorId);
        $win = $this->window($range, $from, $to);
        $readings = $this->load($sensorId, $win['start'], $win['end']);
        return ['filters' => $win, 'sensor' => $sensor] + $this->analyse($sensorId, $readings, $win);
    }

    /** Daily rollup rows of a sensor (history view). */
    public function history($sensorId, $from, $to)
    {
        $sensor = $this->sensor($sensorId);
        $rows = $this->db->all(
            'SELECT SummaryDate, TxnFrom, TxnTo, AggregationMode, COALESCE(JSON_LENGTH(RawData), 0) AS ReadingCount, Consumption,
                    `MinValue`, `MaxValue`, LatestValue, State1Seconds, State0Seconds, EventCount, UnknownSeconds
               FROM {logs_daily} WHERE DeviceProtechSensorID = ? AND SummaryDate BETWEEN ? AND ? ORDER BY SummaryDate DESC',
            [(int) $sensorId, $from, $to]
        );
        foreach ($rows as &$r) {
            foreach (['State1Seconds' => 'OnText', 'State0Seconds' => 'OffText', 'UnknownSeconds' => 'UnknownText'] as $k => $t) {
                $r[$t] = $r[$k] === null ? '' : $this->duration((int) $r[$k] / 60);
            }
        }
        unset($r);
        return ['sensor' => $sensor, 'rows' => $rows];
    }

    /** Resolve a period to [start, end] (end capped at now). */
    public function window($range, $from = null, $to = null)
    {
        $range = strtoupper((string) $range ?: '1D');
        $now = new DateTime();
        if (isset(self::RANGES[$range])) {
            $days = self::RANGES[$range];
            $fromD = (new DateTime('today'))->modify('-' . ($days - 1) . ' day');
            $toD = new DateTime('today');
        } elseif ($range === 'CUSTOM') {
            $fromD = po_date($from);
            $toD = po_date($to);
            if (!$fromD || !$toD) {
                throw new InvalidArgumentException('Choose a from and to date');
            }
            if ($fromD > $toD) {
                throw new InvalidArgumentException('From date must not be after to date');
            }
            $max = (int) $this->cfg['max_range_days'];
            if ($fromD->diff($toD)->days + 1 > $max) {
                throw new InvalidArgumentException("Custom range is limited to $max days");
            }
        } else {
            throw new InvalidArgumentException('Unknown range');
        }
        $end = new DateTime($toD->format('Y-m-d') . ' 23:59:59');
        if ($end > $now) {
            $end = $now;
        }
        return [
            'range' => $range,
            'fromDate' => $fromD->format('Y-m-d'),
            'toDate' => $toD->format('Y-m-d'),
            'start' => $fromD->format('Y-m-d') . ' 00:00:00',
            'end' => $end->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Readings between two timestamps, oldest first: [['TxnDate', 'Reading', 'Consumption'], ...]
     */
    public function load($sensorId, $start, $end)
    {
        $map = [];
        $daily = $this->db->all(
            'SELECT RawData FROM {logs_daily} WHERE DeviceProtechSensorID = ? AND SummaryDate BETWEEN ? AND ?',
            [(int) $sensorId, substr($start, 0, 10), substr($end, 0, 10)]
        );
        foreach ($daily as $d) {
            foreach ($this->decodeRaw($d['RawData']) as $r) {
                if ($r['TxnDate'] >= $start && $r['TxnDate'] <= $end) {
                    $map[$r['TxnDate']] = $r;
                }
            }
        }
        $stmt = $this->db->run(
            'SELECT TxnDate, CurReading, Consumption FROM {logs_today} WHERE DeviceProtechSensorID = ? AND TxnDate BETWEEN ? AND ?',
            [(int) $sensorId, $start, $end]
        );
        while ($r = $stmt->fetch()) {
            $map[$r['TxnDate']] = ['TxnDate' => $r['TxnDate'], 'Reading' => (float) $r['CurReading'], 'Consumption' => (float) $r['Consumption']];
        }
        ksort($map);
        return array_values($map);
    }

    /** Stats + per-reading missing minutes. */
    public function analyse($sensorId, array $readings, array $win)
    {
        list($expected, $source) = $this->expectedInterval($sensorId, $readings, $win['start']);
        $threshold = $expected * 1.5;
        $prev = $this->lastReadingBefore($sensorId, $win['start']);
        $prevTs = $prev ? strtotime($prev) : strtotime($win['start']);
        $missingCount = 0;
        $missingTotal = 0;
        $sum = 0.0;
        $min = null;
        $max = null;
        $out = [];
        foreach ($readings as $r) {
            $ts = strtotime($r['TxnDate']);
            $gap = ($ts - $prevTs) / 60;
            $miss = $gap > $threshold ? (int) round($gap - $expected) : 0;
            if ($miss > 0) {
                $missingCount++;
                $missingTotal += $miss;
            }
            $v = (float) $r['Reading'];
            $sum += $v;
            $min = $min === null ? $v : min($min, $v);
            $max = $max === null ? $v : max($max, $v);
            $out[] = ['TxnDate' => $r['TxnDate'], 'Reading' => round($v, 4), 'Consumption' => round((float) $r['Consumption'], 4),
                'MissingMinutes' => $miss, 'MissingText' => $miss ? $this->duration($miss) : ''];
            $prevTs = $ts;
        }
        $n = count($out);
        $endGap = $n ? (int) floor((strtotime($win['end']) - $prevTs) / 60) : (int) floor((strtotime($win['end']) - strtotime($win['start'])) / 60);
        $atEnd = $endGap > $threshold ? $endGap : 0;
        return [
            'summary' => [
                'Readings' => $n,
                'First' => $n ? $out[0]['TxnDate'] : null,
                'Last' => $n ? $out[$n - 1]['TxnDate'] : null,
                'Min' => $min, 'Max' => $max, 'Avg' => $n ? round($sum / $n, 4) : null,
                'ExpectedIntervalMinutes' => $expected, 'ExpectedIntervalSource' => $source,
                'MissingIntervals' => $missingCount,
                'TotalMissingMinutes' => $missingTotal, 'TotalMissingText' => $missingTotal ? $this->duration($missingTotal) : '',
                'MissingAtEndMinutes' => $atEnd, 'MissingAtEndText' => $atEnd ? $this->duration($atEnd) : '',
            ],
            'readings' => $out,
        ];
    }

    // ------------------------------------------------------------- helpers

    public function connectivity($last, $now = null)
    {
        $now = $now ?: time();
        if (!$last) {
            return ['status' => 'DISCONNECTED', 'minutes' => null, 'text' => 'No data received'];
        }
        $mins = max(0, (int) floor(($now - strtotime($last)) / 60));
        $status = $mins <= $this->cfg['online_minutes'] ? 'ONLINE' : ($mins <= $this->cfg['offline_minutes'] ? 'OFFLINE' : 'DISCONNECTED');
        return ['status' => $status, 'minutes' => $mins, 'text' => $mins < 1 ? 'Just now' : 'Updated ' . $this->duration($mins) . ' ago'];
    }

    /** 45 -> "45m", 135 -> "2h 15m", 4560 -> "3d 4h" */
    public function duration($minutes)
    {
        $m = (int) round($minutes);
        if ($m < 60) {
            return $m . 'm';
        }
        if ($m < 1440) {
            return intdiv($m, 60) . 'h' . ($m % 60 ? ' ' . ($m % 60) . 'm' : '');
        }
        $d = intdiv($m, 1440);
        $h = intdiv($m % 1440, 60);
        return $d . 'd' . ($h ? ' ' . $h . 'h' : '');
    }

    public function device($deviceId)
    {
        $d = $this->db->row(
            'SELECT d.DeviceID, d.DeviceName, d.DeviceCode, d.VendorStoreCodeID AS StoreCodeID, sc.StoreCode, t.DeviceType, c.CategoryName
               FROM {devices} d JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
               LEFT JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID
              WHERE d.DeviceID = ?',
            [(int) $deviceId]
        );
        if (!$d) {
            throw new InvalidArgumentException('Device not found');
        }
        return $d;
    }

    public function sensor($sensorId)
    {
        $s = $this->db->row(
            'SELECT s.DeviceProtechSensorID AS SensorID, s.DeviceID, s.SensorName, s.LineName, s.UomName, s.Multiplier, s.LastTxnDate,
                    ' . Sensor_model::lastReadingSql() . ' AS LastReading,
                    s.MinThresholdValue AS MinThreshold, s.MaxThresholdValue AS MaxThreshold, st.SensorType, st.SensorTypeCode, st.AggregationMode,
                    d.DeviceName, d.DeviceCode, sc.StoreCode, m.DeviceMeterDetailID AS MeterID, m.MeterName, m.MeterSerial, m.LocationName, m.UtilityName
               FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
               JOIN {meters} m ON m.DeviceMeterDetailID = s.DeviceMeterDetailID LEFT JOIN {sensor_types} st ON st.DeviceSensorTypeID = s.DeviceSensorTypeID
              WHERE s.DeviceProtechSensorID = ?',
            [(int) $sensorId]
        );
        if (!$s) {
            throw new InvalidArgumentException('Sensor not found');
        }
        $s['Label'] = $s['SensorName'];
        $s['IsStatus'] = $this->isStatusSensor($s);
        $c = $this->connectivity($s['LastTxnDate']);
        $s['ConnectivityStatus'] = $c['status'];
        $s['LastUpdatedText'] = $c['text'];
        return $s;
    }

    private function isStatusSensor(array $s)
    {
        return (isset($s['AggregationMode']) && $s['AggregationMode'] === 'STATUS')
            || in_array(isset($s['SensorTypeCode']) ? $s['SensorTypeCode'] : '', self::STATUS_CODES, true);
    }

    private function expectedInterval($sensorId, array $readings, $start)
    {
        $m = $this->medianGap($readings);
        if ($m !== null) {
            return [$m, 'DETECTED'];
        }
        $before = $this->load($sensorId, date('Y-m-d H:i:s', strtotime($start . ' -7 day')), $start);
        $m = $this->medianGap(array_merge($before, $readings));
        if ($m !== null) {
            return [$m, 'DETECTED_HISTORY'];
        }
        return [(int) $this->cfg['default_interval_min'], 'DEFAULT'];
    }

    private function medianGap(array $readings)
    {
        $gaps = [];
        $prev = null;
        foreach ($readings as $r) {
            $ts = strtotime($r['TxnDate']);
            if ($prev !== null) {
                $g = ($ts - $prev) / 60;
                if ($g > 0 && $g <= 360) {
                    $gaps[] = $g;
                }
            }
            $prev = $ts;
        }
        if (count($gaps) < 10) {
            return null;
        }
        sort($gaps);
        $n = count($gaps);
        $med = $n % 2 ? $gaps[intdiv($n, 2)] : ($gaps[$n / 2 - 1] + $gaps[$n / 2]) / 2;
        return max(1, (int) round($med));
    }

    private function lastReadingBefore($sensorId, $start)
    {
        $t = $this->db->value('SELECT MAX(TxnDate) FROM {logs_today} WHERE DeviceProtechSensorID = ? AND TxnDate < ?', [(int) $sensorId, $start]);
        $raw = $this->db->value(
            'SELECT RawData FROM {logs_daily} WHERE DeviceProtechSensorID = ? AND SummaryDate < ? ORDER BY SummaryDate DESC LIMIT 1',
            [(int) $sensorId, substr($start, 0, 10) . ' 00:00:01']
        );
        foreach ($this->decodeRaw($raw) as $r) {
            if ($r['TxnDate'] < $start && (!$t || $r['TxnDate'] > $t)) {
                $t = $r['TxnDate'];
            }
        }
        return $t;
    }

    private function decodeRaw($raw)
    {
        $list = $raw ? json_decode($raw, true) : null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $r) {
            if (!empty($r['TxnDate'])) {
                $out[] = ['TxnDate' => $r['TxnDate'], 'Reading' => (float) (isset($r['CurReading']) ? $r['CurReading'] : 0),
                    'Consumption' => (float) (isset($r['Consumption']) ? $r['Consumption'] : 0)];
            }
        }
        return $out;
    }
}

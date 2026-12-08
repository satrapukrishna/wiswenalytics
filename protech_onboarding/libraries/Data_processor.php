<?php
/**
 * Protech row processing (validation, normalisation, identity keys) and the
 * daily aggregation rules.
 *
 * Identity of a Protech sensor everywhere (discovery, registration, sync):
 *   StationId | UtilityId | LocationName | MeterSerial | MeterType | LineName | LineConnected
 * All parts are trimmed, because real Protech data carries stray spaces.
 *
 * Daily rules were reverse-engineered from the NIFT Mumbai daily table and
 * reproduce 1,579 of its 1,582 historical rows exactly:
 *   - RawData     : every reading whose [TxnFrom, TxnTo] overlaps day D, ordered by TxnDate.
 *   - Consumption : SUM(Consumption) of readings whose TxnDate falls on D.
 *   - LatestValue : CurReading of the last reading whose TxnDate falls on D.
 *   - LEVEL / SUM : Min/Max of CurReading on D; TxnFrom/TxnTo = min TxnFrom / max TxnTo of RawData.
 *   - STATUS      : TxnFrom = D 00:00, TxnTo = D+1 00:00. A reading whose Prv and Cur state agree
 *                   (>0 = 1) counts its interval (clipped to D) toward that state; a changing reading
 *                   counts as unknown and a 0->1 change is one event; uncovered time is unknown.
 */
class Data_processor
{
    const SEP = "\x1F";

    /** Trim + stringify; null stays ''. */
    public static function s($v)
    {
        if ($v === null) {
            return '';
        }
        return trim((string) $v);
    }

    /** Meter identity key (without the line). */
    public static function meterKey($stationId, $utilityId, $location, $meterSerial, $meterType)
    {
        return implode(self::SEP, [
            self::s($stationId),
            self::normInt($utilityId),
            self::s($location),
            self::s($meterSerial),
            self::s($meterType),
        ]);
    }

    /** Sensor identity key = meter key + LineName + LineConnected. */
    public static function sensorKey($stationId, $utilityId, $location, $meterSerial, $meterType, $lineName, $lineConnected)
    {
        return self::meterKey($stationId, $utilityId, $location, $meterSerial, $meterType)
            . self::SEP . self::s($lineName) . self::SEP . self::s($lineConnected);
    }

    public static function sensorKeyFromRow(array $r)
    {
        return self::sensorKey(
            self::f($r, 'StationId'),
            self::f($r, 'UtilityId'),
            self::f($r, 'LocationName'),
            self::f($r, 'MeterSerial'),
            self::f($r, 'MeterType'),
            self::f($r, 'LineName'),
            self::f($r, 'LineConnected')
        );
    }

    public static function meterKeyFromRow(array $r)
    {
        return self::meterKey(
            self::f($r, 'StationId'),
            self::f($r, 'UtilityId'),
            self::f($r, 'LocationName'),
            self::f($r, 'MeterSerial'),
            self::f($r, 'MeterType')
        );
    }

    /** Case-tolerant field getter (Protech occasionally varies casing, e.g. UtilityID). */
    public static function f(array $r, $name)
    {
        if (array_key_exists($name, $r)) {
            return $r[$name];
        }
        foreach ($r as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    private static function normInt($v)
    {
        $v = self::s($v);
        return ($v !== '' && is_numeric($v)) ? (string) (int) $v : $v;
    }

    /**
     * Normalise a reading row.
     * @return array|null [ 'key', 'TxnDate', 'TxnFrom', 'TxnTo', 'PrvReading', 'CurReading', 'Consumption' ]
     *                    or null when the row is unusable (with $error set).
     */
    public static function reading(array $r, &$error = null)
    {
        $error = null;
        foreach (['StationId', 'LineConnected', 'TxnDate', 'TxnTime'] as $req) {
            if (self::s(self::f($r, $req)) === '') {
                $error = 'missing ' . $req;
                return null;
            }
        }

        $date = self::parseDate(self::f($r, 'TxnDate'));
        if ($date === null) {
            $error = 'bad TxnDate ' . self::s(self::f($r, 'TxnDate'));
            return null;
        }
        $txnTime = self::parseTime(self::f($r, 'TxnTime'));
        if ($txnTime === null) {
            $error = 'bad TxnTime ' . self::s(self::f($r, 'TxnTime'));
            return null;
        }
        $toTime = self::parseTime(self::f($r, 'ToTime'));
        if ($toTime === null) {
            $toTime = $txnTime;
        }
        // Protech sends junk like '61:62:83' for FromTime; fall back to ToTime.
        $fromTime = self::parseTime(self::f($r, 'FromTime'));
        if ($fromTime === null) {
            $fromTime = $toTime;
        }

        $txn = $date . ' ' . $txnTime;
        // Interval end is on the TxnDate unless it lies after the transaction time (previous day).
        $toDate = $toTime > $txnTime ? self::prevDay($date) : $date;
        $to = $toDate . ' ' . $toTime;
        // Interval start crosses midnight when FromTime is after ToTime.
        $fromDate = $fromTime > $toTime ? self::prevDay($toDate) : $toDate;
        $from = $fromDate . ' ' . $fromTime;

        return [
            'key'         => self::sensorKeyFromRow($r),
            'TxnDate'     => $txn,
            'TxnFrom'     => $from,
            'TxnTo'       => $to,
            'PrvReading'  => self::num(self::f($r, 'PrvReading')),
            'CurReading'  => self::num(self::f($r, 'CurReading')),
            'Consumption' => self::num(self::f($r, 'Consumption')),
        ];
    }

    /** Accepts dd-mm-YYYY, dd/mm/YYYY, YYYY-mm-dd (optionally followed by a time). Returns Y-m-d. */
    public static function parseDate($v)
    {
        $v = self::s($v);
        if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/', $v, $m)) {
            list(, $d, $mo, $y) = $m;
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) {
            list(, $y, $mo, $d) = $m;
        } else {
            return null;
        }
        if (!checkdate((int) $mo, (int) $d, (int) $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /** Accepts H:i or H:i:s (24h). Returns H:i:s or null if out of range. */
    public static function parseTime($v)
    {
        $v = self::s($v);
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $v, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $i = (int) $m[2];
        $s = isset($m[3]) ? (int) $m[3] : 0;
        if ($h > 23 || $i > 59 || $s > 59) {
            return null;
        }
        return sprintf('%02d:%02d:%02d', $h, $i, $s);
    }

    private static function prevDay($ymd)
    {
        return date('Y-m-d', strtotime($ymd . ' -1 day'));
    }

    private static function num($v)
    {
        $v = self::s($v);
        if ($v === '' || !is_numeric($v)) {
            return '0';
        }
        return $v;
    }

    /**
     * Build the daily row for one sensor.
     * @param array $readings rows overlapping the day, ordered by TxnDate
     * @return array|null column => value (without sensor id / SummaryDate)
     */
    public static function aggregate(array $readings, $mode, $dayStart, $dayEnd)
    {
        $inDay = [];
        foreach ($readings as $r) {
            if ($r['TxnDate'] >= $dayStart && $r['TxnDate'] < $dayEnd) {
                $inDay[] = $r;
            }
        }
        if (!$inDay) {
            return null;
        }

        $consumption = 0.0;
        $cur = [];
        foreach ($inDay as $r) {
            $consumption += (float) $r['Consumption'];
            $cur[] = (float) $r['CurReading'];
        }
        $latest = end($inDay)['CurReading'];

        $raw = [];
        foreach ($readings as $r) {
            $raw[] = [
                'TxnDate'     => $r['TxnDate'],
                'TxnFrom'     => $r['TxnFrom'],
                'TxnTo'       => $r['TxnTo'],
                'PrvReading'  => (string) $r['PrvReading'],
                'CurReading'  => (string) $r['CurReading'],
                'Consumption' => (string) $r['Consumption'],
            ];
        }

        $row = [
            'ReadingCount'    => count($inDay),
            'Consumption'     => round($consumption, 4),
            'RawData'         => json_encode($raw),
            'AggregationMode' => $mode,
            'LatestValue'     => $latest,
            'MinValue'        => null,
            'MaxValue'        => null,
            'State1Seconds'   => null,
            'State0Seconds'   => null,
            'EventCount'      => null,
            'UnknownSeconds'  => null,
        ];

        if ($mode === 'STATUS') {
            $ds = strtotime($dayStart);
            $de = strtotime($dayEnd);
            $state = [0, 0];
            $unknown = 0;
            $events = 0;
            $covered = 0;
            foreach ($readings as $r) {
                $from = max($ds, strtotime($r['TxnFrom']));
                $to = min($de, strtotime($r['TxnTo']));
                $len = max(0, $to - $from);
                $covered += $len;
                $prev = (float) $r['PrvReading'] > 0 ? 1 : 0;
                $now = (float) $r['CurReading'] > 0 ? 1 : 0;
                if ($prev === $now) {
                    $state[$now] += $len;
                } else {
                    $unknown += $len;
                    if ($now === 1) {
                        $events++;
                    }
                }
            }
            $daySeconds = $de - $ds;
            $unknown += max(0, $daySeconds - $covered);
            $row['TxnFrom'] = $dayStart;
            $row['TxnTo'] = $dayEnd;
            $row['State1Seconds'] = $state[1];
            $row['State0Seconds'] = $state[0];
            $row['EventCount'] = $events;
            $row['UnknownSeconds'] = $unknown;
        } else {
            $minFrom = $readings[0]['TxnFrom'];
            $maxTo = $readings[0]['TxnTo'];
            foreach ($readings as $r) {
                if ($r['TxnFrom'] < $minFrom) {
                    $minFrom = $r['TxnFrom'];
                }
                if ($r['TxnTo'] > $maxTo) {
                    $maxTo = $r['TxnTo'];
                }
            }
            $row['TxnFrom'] = $minFrom;
            $row['TxnTo'] = $maxTo;
            $row['MinValue'] = min($cur);
            $row['MaxValue'] = max($cur);
        }
        return $row;
    }

}

<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Mumbai Data Loss report.
 *
 * Reads the live table and the backup tables of protech_bms (same columns), merges them
 * chronologically per sensor, drops readings present in more than one table and finds
 * missing-data intervals against each sensor's inferred reporting interval.
 * SELECT-only: nothing in protech_bms is modified.
 *
 * All timestamps are handled as wall-clock IST values encoded as UTC epoch seconds
 * (strtotime(... UTC) / gmdate) so the server's PHP timezone/DST never shifts them.
 */
class Data_loss_model extends CI_Model {

	const STATION_ID   = '2021000076';
	const SENSOR_TABLE = 'hardware_station_consumption_data_mumbai_live';
	const CHUNK_DAYS   = 7;
	const GAP_FACTOR   = 1.5;
	const DEFAULT_STEP = 600;

	// Same columns in every table, so one mapping/processing path serves all of them.
	public $source_tables = array(
		'hardware_station_consumption_data_mumbai_live'                => 'Live',
		'hardware_station_consumption_data_mumbai_bkpjune26To28Oct2026' => 'Backup Jun 26 - Oct 28 2026',
		'hardware_station_consumption_data_mumbai_feb3rdtojune25_2026'  => 'Backup Feb 3 - Jun 25 2026',
	);

	private $steps = array(300, 600, 900, 1200, 1800, 3600);
	private $rdb;
	private $source_labels = array(); // source bitmask => "Live + Backup ..."

	function __construct(){
		parent::__construct();
		// Separate read-only connection when configured; never touches the default group.
		$group = file_exists(APPPATH.'config/report_db.php') ? 'report' : 'default';
		$this->rdb = $this->load->database($group, TRUE);
	}

	function get_utilities(){
		$sql = "SELECT DISTINCT TRIM(UtilityName) u FROM ".self::SENSOR_TABLE." WHERE StationId=?
				UNION SELECT DISTINCT TRIM(UtilityName) FROM hardware_station_consumption_data_mumbai_live WHERE StationId=?
				ORDER BY 1";
		$out = array();
		$q = $this->rdb->query($sql, array(self::STATION_ID, self::STATION_ID));
		if ($q) {
			foreach ($q->result_array() as $r) {
				if ($r['u'] !== '') $out[$r['u']] = $r['u'];
			}
		}
		return $out;
	}

	/**
	 * Builds the full report for [$from 00:00:00, $to 23:59:59] (capped at now).
	 */
	function build_report($from, $to, $utility = '', callable $on_interval = null){
		$p0  = strtotime($from.' 00:00:00 UTC');
		$p1  = strtotime($to.' 00:00:00 UTC') + 86400;
		$now = $this->now_ist();
		if ($p1 > $now) $p1 = $now;

		$tables  = $this->table_ranges();
		$sensors = $this->sensor_master($utility);
		$ts      = array();   // sensor key => packed (ts, device span + 1, source bit) triples
		$tstat   = array();   // table => stats inside the period
		$bit     = 1;
		foreach ($tables as $t => $info) {
			$tstat[$t] = array('rows' => 0, 'min' => null, 'max' => null, 'days' => array(), 'bit' => $bit);
			$bit <<= 1;
		}
		$this->source_labels = array();
		for ($mask = 1; $mask < $bit; $mask++) {
			$names = array();
			foreach ($tables as $t => $info) {
				if ($mask & $tstat[$t]['bit']) $names[] = $info['label'];
			}
			$this->source_labels[$mask] = implode(' + ', $names);
		}
		$interval_counts = array('On time' => 0, 'Early' => 0, 'Delayed' => 0, 'Gap' => 0, 'Boundary' => 0);

		// Stream each table in 7-day chunks (small queries, no long scans on prod).
		for ($c = $p0; $c < $p1; $c += self::CHUNK_DAYS * 86400) {
			$d0 = gmdate('Y-m-d', $c);
			$d1 = gmdate('Y-m-d', min($c + self::CHUNK_DAYS * 86400, $p1) - 1);
			foreach ($tables as $t => $info) {
				if (!$info['exists'] || $info['max_date'] === null
					|| $info['max_date'] < $d0 || $info['min_date'] > $d1) {
					continue;
				}
				$this->stream_chunk($t, $d0, $d1, $utility, $p0, $p1, $sensors, $ts, $tstat[$t]);
			}
		}

		$period_days = array();
		for ($d = $p0; $d < $p1; $d += 86400) $period_days[] = gmdate('Y-m-d', $d);

		$summary = array();
		$gaps    = array();
		$daily   = array();
		$day_unique = array_fill_keys($period_days, 0);
		$raw_total = 0; $unique_total = 0;

		foreach ($sensors as $key => $meta) {
			// One reading per timestamp: rows found in several tables are merged,
			// keeping every source and the first known device span.
			$byTs = array();
			if (isset($ts[$key])) {
				$raw = unpack('N*', $ts[$key]);
				$cnt = count($raw);
				$raw_total += intdiv($cnt, 3);
				for ($i = 1; $i <= $cnt; $i += 3) {
					$t = $raw[$i];
					if (!isset($byTs[$t])) {
						$byTs[$t] = array($raw[$i + 1], $raw[$i + 2]);
					} else {
						$byTs[$t][1] |= $raw[$i + 2];
						if ($byTs[$t][0] === 0) $byTs[$t][0] = $raw[$i + 1];
					}
				}
				unset($raw);
				ksort($byTs, SORT_NUMERIC);
			}
			$list = array_keys($byTs);
			$unique_total += count($list);

			$step = $this->infer_step($list);
			$assumed = $step === null;
			if ($assumed) $step = self::DEFAULT_STEP;
			$limit = $step * self::GAP_FACTOR;

			$day_recv = array_fill_keys($period_days, 0);
			$day_miss = array_fill_keys($period_days, 0);
			foreach ($list as $t) {
				$day = gmdate('Y-m-d', $t);
				$day_recv[$day]++;
				$day_unique[$day]++;
			}

			$sgaps = array();
			$n = count($list);
			if ($n === 0) {
				$sgaps[] = array($p0, $p1, (int) floor(($p1 - $p0) / $step), 'No data in period');
			} else {
				if ($list[0] - $p0 > $limit) {
					$sgaps[] = array($p0, $list[0], (int) floor(($list[0] - $p0) / $step), 'Before first reading');
				}
				for ($i = 1; $i < $n; $i++) {
					$delta = $list[$i] - $list[$i - 1];
					if ($delta > $limit) {
						$sgaps[] = array($list[$i - 1], $list[$i], max(1, (int) round($delta / $step) - 1), '');
					}
				}
				if ($p1 - $list[$n - 1] > $limit) {
					$sgaps[] = array($list[$n - 1], $p1, (int) floor(($p1 - $list[$n - 1]) / $step), 'After last reading');
				}
			}

			$missing = 0; $downtime = 0; $longest = 0;
			foreach ($sgaps as $g) {
				list($gs, $ge, $m, $note) = $g;
				$missing  += $m;
				$downtime += $ge - $gs;
				$longest   = max($longest, $ge - $gs);
				// Spread the missing slots over the days they fall in: evenly inside a gap,
				// on the sensor's step grid for gaps touching a period boundary.
				$slot = ($ge - $gs) / ($m + 1);
				for ($k = 1; $k <= $m; $k++) {
					if ($note === '') {
						$at = (int) ($gs + $k * $slot);
					} elseif ($note === 'Before first reading') {
						$at = $ge - $k * $step;
					} else {
						$at = $gs + ($note === 'No data in period' ? $k - 1 : $k) * $step;
					}
					$day = gmdate('Y-m-d', min(max($at, $p0), $p1 - 1));
					if (isset($day_miss[$day])) $day_miss[$day]++;
				}
				$gaps[] = $meta + array(
					'gap_start' => gmdate('Y-m-d H:i:s', $gs),
					'gap_end'   => gmdate('Y-m-d H:i:s', $ge),
					'duration'  => round(($ge - $gs) / 60, 1),
					'missing'   => $m,
					'step'      => $step / 60,
					'note'      => $note,
				);
			}

			// Every interval: period start -> first reading, each consecutive pair, last -> period end.
			$st = array('On time' => 0, 'Early' => 0, 'Delayed' => 0, 'Gap' => 0, 'Boundary' => 0);
			$isum = 0; $imin = null; $imax = 0; $dsum = 0; $dcnt = 0;
			if ($n === 0) {
				$row = $this->interval_row($meta, $p0, $p1, $step, 0, 0, 'No data in period');
				$st[$row['status']]++;
				if ($on_interval) $on_interval($row);
			} else {
				$row = $this->interval_row($meta, $p0, $list[0], $step, 0, $byTs[$list[0]][1], 'Period start to first reading');
				$st[$row['status']]++;
				if ($on_interval) $on_interval($row);
				for ($i = 1; $i < $n; $i++) {
					$cur = $byTs[$list[$i]];
					$row = $this->interval_row($meta, $list[$i - 1], $list[$i], $step, $cur[0], $cur[1], '');
					$st[$row['status']]++;
					$d = $list[$i] - $list[$i - 1];
					$isum += $d;
					$imin = $imin === null ? $d : min($imin, $d);
					$imax = max($imax, $d);
					if ($row['device_diff'] !== '') { $dsum += $row['device_diff']; $dcnt++; }
					if ($on_interval) $on_interval($row);
				}
				$row = $this->interval_row($meta, $list[$n - 1], $p1, $step, 0, $byTs[$list[$n - 1]][1], 'Last reading to period end');
				$st[$row['status']]++;
				if ($on_interval) $on_interval($row);
			}
			foreach ($st as $k => $v) $interval_counts[$k] += $v;

			$expected = (int) floor(($p1 - $p0) / $step);
			$summary[] = $meta + array(
				'avg_interval' => $n > 1 ? round($isum / ($n - 1) / 60, 2) : '',
				'min_interval' => $n > 1 ? round($imin / 60, 2) : '',
				'max_interval' => $n > 1 ? round($imax / 60, 2) : '',
				'on_time'      => $st['On time'],
				'early'        => $st['Early'],
				'delayed'      => $st['Delayed'],
				'gap_intervals'=> $st['Gap'],
				'avg_device_diff' => $dcnt ? round($dsum / $dcnt, 2) : '',
				'step'      => $step / 60,
				'assumed'   => $assumed,
				'expected'  => $expected,
				'received'  => $n,
				'missing'   => $missing,
				'loss_pct'  => $expected > 0 ? round(min(100, $missing * 100 / $expected), 2) : 0,
				'gap_count' => count($sgaps),
				'longest'   => round($longest / 60, 1),
				'downtime'  => round($downtime / 3600, 2),
				'first'     => $n ? gmdate('Y-m-d H:i:s', $list[0]) : '',
				'last'      => $n ? gmdate('Y-m-d H:i:s', $list[$n - 1]) : '',
			);

			foreach ($period_days as $day) {
				$dstart = strtotime($day.' 00:00:00 UTC');
				$exp = (int) floor((min($dstart + 86400, $p1) - $dstart) / $step);
				$daily[] = $meta + array(
					'date'     => $day,
					'expected' => $exp,
					'received' => $day_recv[$day],
					'missing'  => $day_miss[$day],
					'loss_pct' => $exp > 0 ? round(min(100, $day_miss[$day] * 100 / $exp), 2) : 0,
				);
			}
		}

		// Coverage: per table and per day, so uncovered parts of the period are explicit.
		$coverage = array();
		foreach ($tables as $t => $info) {
			$s = $tstat[$t];
			$coverage[] = array(
				'table'       => $t,
				'label'       => $info['label'],
				'exists'      => $info['exists'],
				'table_from'  => $info['min_date'],
				'table_to'    => $info['max_date'],
				'period_from' => $s['min'] !== null ? gmdate('Y-m-d H:i:s', $s['min']) : '',
				'period_to'   => $s['max'] !== null ? gmdate('Y-m-d H:i:s', $s['max']) : '',
				'rows'        => $s['rows'],
				'days'        => count($s['days']),
			);
		}
		$day_cov = array();
		$uncovered = array();
		foreach ($period_days as $day) {
			$row = array('date' => $day);
			$any = 0;
			foreach ($tables as $t => $info) {
				$row[$t] = isset($tstat[$t]['days'][$day]) ? $tstat[$t]['days'][$day] : 0;
				$any += $row[$t];
			}
			$row['unique'] = $day_unique[$day];
			$day_cov[] = $row;
			if ($any === 0) $uncovered[] = $day;
		}

		usort($summary, function($a, $b){ return $b['loss_pct'] <=> $a['loss_pct']; });

		return array(
			'from'       => gmdate('Y-m-d H:i:s', $p0),
			'to'         => gmdate('Y-m-d H:i:s', $p1),
			'utility'    => $utility,
			'tables'     => $tables,
			'summary'    => $summary,
			'gaps'       => $gaps,
			'daily'      => $daily,
			'coverage'   => $coverage,
			'day_cov'    => $day_cov,
			'uncovered'  => $uncovered,
			'raw_rows'   => $raw_total,
			'unique_rows'=> $unique_total,
			'duplicates' => $raw_total - $unique_total,
			'intervals'  => $interval_counts,
			'generated'  => gmdate('Y-m-d H:i:s', $now),
		);
	}

	private function now_ist(){
		$q = $this->rdb->query("SELECT DATE_ADD(UTC_TIMESTAMP(), INTERVAL 330 MINUTE) n");
		$r = $q ? $q->row_array() : null;
		return $r ? strtotime($r['n'].' UTC') : time() + 19800;
	}

	private function table_ranges(){
		$out = array();
		foreach ($this->source_tables as $t => $label) {
			$info = array('label' => $label, 'exists' => $this->rdb->table_exists($t), 'min_date' => null, 'max_date' => null);
			if ($info['exists']) {
				$q = $this->rdb->query("SELECT MIN(TxnDate) mn, MAX(TxnDate) mx FROM `$t` WHERE StationId=?", array(self::STATION_ID));
				$r = $q ? $q->row_array() : null;
				if ($r) {
					$info['min_date'] = $r['mn'];
					$info['max_date'] = $r['mx'];
				}
			}
			$out[$t] = $info;
		}
		return $out;
	}

	private function sensor_key($u, $l, $s, $c){
		return $u."\x1f".$l."\x1f".$s."\x1f".$c;
	}

	private function sensor_meta($r){
		return array(
			'utility'  => $r['u'],
			'location' => $r['l'],
			'group'    => (string) $r['g'],
			'meter'    => (string) $r['m'],
			'serial'   => $r['s'],
			'line'     => $r['c'],
		);
	}

	// Registered sensors; ones seen only in the data are added while streaming.
	private function sensor_master($utility){
		$out = array();
		if (!$this->rdb->table_exists(self::SENSOR_TABLE)) return $out;
		$sql = "SELECT TRIM(UtilityName) u, TRIM(LocationName) l, TRIM(MeterSerial) s, TRIM(LineConnected) c,
					TRIM(MeterName) m, TRIM(LocationGroup) g
				FROM ".self::SENSOR_TABLE." WHERE StationId=?".($utility !== '' ? " AND TRIM(UtilityName)=?" : '');
		$q = $this->rdb->query($sql, $utility !== '' ? array(self::STATION_ID, $utility) : array(self::STATION_ID));
		if ($q) {
			foreach ($q->result_array() as $r) {
				$out[$this->sensor_key($r['u'], $r['l'], $r['s'], $r['c'])] = $this->sensor_meta($r);
			}
		}
		return $out;
	}

	private function stream_chunk($t, $d0, $d1, $utility, $p0, $p1, &$sensors, &$ts, &$stat){
		$sql = "SELECT TRIM(UtilityName) u, TRIM(LocationName) l, TRIM(MeterSerial) s, TRIM(LineConnected) c,
					TRIM(MeterName) m, TRIM(LocationGroup) g, TxnDate d, TxnTime tm, FromTime ft, ToTime tt
				FROM `$t` WHERE StationId=? AND TxnDate BETWEEN ? AND ?".($utility !== '' ? " AND TRIM(UtilityName)=?" : '');
		$bind = array(self::STATION_ID, $d0, $d1);
		if ($utility !== '') $bind[] = $utility;
		$q = $this->rdb->query($sql, $bind);
		if (!$q) {
			$err = $this->rdb->error();
			throw new RuntimeException("Query failed on $t ($d0..$d1): ".$err['message']);
		}
		while ($r = $q->unbuffered_row('array')) {
			$at = strtotime($r['d'].' '.$r['tm'].' UTC');
			if ($at === false || $at < $p0 || $at >= $p1) continue;
			$key = $this->sensor_key($r['u'], $r['l'], $r['s'], $r['c']);
			if (!isset($sensors[$key])) $sensors[$key] = $this->sensor_meta($r);
			if (!isset($ts[$key])) $ts[$key] = '';
			// Device-reported span (ToTime - FromTime, wraps past midnight); stored +1 so 0 = unknown.
			$f = $this->time_secs($r['ft']);
			$e = $this->time_secs($r['tt']);
			$span = ($f === null || $e === null) ? 0 : (($e - $f + 86400) % 86400) + 1;
			$ts[$key] .= pack('NNN', $at, $span, $stat['bit']);
			$stat['rows']++;
			$stat['min'] = $stat['min'] === null ? $at : min($stat['min'], $at);
			$stat['max'] = $stat['max'] === null ? $at : max($stat['max'], $at);
			$day = $r['d'];
			$stat['days'][$day] = isset($stat['days'][$day]) ? $stat['days'][$day] + 1 : 1;
		}
		$q->free_result();
	}

	/**
	 * One interval row: actual vs expected spacing and the device's own reported span.
	 * $span is the stored device span + 1 (0 = unknown); $note marks period-boundary rows.
	 */
	private function interval_row($meta, $prev, $cur, $step, $span, $src, $note){
		$actual = $cur - $prev;
		$limit  = $step * self::GAP_FACTOR;
		$tol    = $step * 0.1;
		if ($note !== '') {
			$status  = $actual > $limit ? 'Gap' : 'Boundary';
			$missing = $actual > $limit ? (int) floor($actual / $step) : 0;
		} else {
			if ($actual > $limit)            $status = 'Gap';
			elseif ($actual > $step + $tol)  $status = 'Delayed';
			elseif ($actual < $step - $tol)  $status = 'Early';
			else                             $status = 'On time';
			$missing = $status === 'Gap' ? max(1, (int) round($actual / $step) - 1) : 0;
		}
		$device = ($note === '' && $span > 0) ? round(($span - 1) / 60, 2) : '';
		return $meta + array(
			'prev'        => gmdate('Y-m-d H:i:s', $prev),
			'cur'         => gmdate('Y-m-d H:i:s', $cur),
			'actual'      => round($actual / 60, 2),
			'expected'    => $step / 60,
			'difference'  => round(($actual - $step) / 60, 2),
			'missing'     => $missing,
			'status'      => $status,
			'device'      => $device,
			'device_diff' => $device === '' ? '' : round($device - $actual / 60, 2),
			'source'      => $src && isset($this->source_labels[$src]) ? $this->source_labels[$src] : '',
			'note'        => $note,
		);
	}

	private function time_secs($v){
		if ($v === null || !preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', trim($v), $m)) return null;
		return $m[1] * 3600 + $m[2] * 60 + (isset($m[3]) ? (int) $m[3] : 0);
	}

	// Median spacing between consecutive readings, snapped to a standard step.
	private function infer_step($list){
		$n = count($list);
		if ($n < 3) return null;
		$deltas = array();
		for ($i = 1; $i < $n; $i++) {
			$deltas[] = $list[$i] - $list[$i - 1];
		}
		sort($deltas, SORT_NUMERIC);
		$median = $deltas[intdiv(count($deltas), 2)];
		$best = $this->steps[0];
		foreach ($this->steps as $s) {
			if (abs($s - $median) < abs($best - $median)) $best = $s;
		}
		return $best;
	}
}

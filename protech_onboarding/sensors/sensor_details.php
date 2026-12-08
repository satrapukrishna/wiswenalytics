<?php
/** One sensor: configuration, recent raw readings and recent daily summaries. */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$id = (int) po_get('id');
$s = po_app('sensors')->find($id);
if (!$s) {
    po_flash('warning', 'Sensor not found.');
    po_redirect('sensors/');
}
$db = po_app('db');
$monitor = po_app('monitor');
$c = $monitor->connectivity($s['LastTxnDate']);
$recent = $db->all(
    'SELECT TxnDate, TxnFrom, TxnTo, PrvReading, CurReading, Consumption, BatchID, CreatedDate
       FROM {logs_today} WHERE DeviceProtechSensorID = ? ORDER BY TxnDate DESC LIMIT 50',
    [$id]
);
$daily = $monitor->history($id, date('Y-m-d', strtotime('-30 day')), date('Y-m-d'))['rows'];
$fmt = function ($v) {
    return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
};
$label = $s['SensorName'];
po_layout_start('Sensor · ' . $label, 'sensors');
?>
<?= po_flash() ?>
<div class="row g-3">
  <div class="col-lg-4">
    <div class="card mb-3">
      <div class="card-header d-flex align-items-center"><strong>Configuration</strong> <span class="ms-2"><?= po_active_badge($s['IsActive']) ?> <?= po_badge_status($c['status']) ?></span>
        <a class="btn btn-sm btn-outline-primary ms-auto" href="<?= po_h(po_url('sensors/sensor_mapping.php?id=' . $id)) ?>"><i class="bi bi-sliders"></i> Edit</a></div>
      <div class="card-body small">
        <dl class="row mb-0">
          <?php foreach ([
              'Sensor' => $s['SensorName'], 'Sensor type' => $s['SensorType'] ? $s['SensorType'] . ' (' . $s['AggregationMode'] . ')' : 'not set',
              'UOM' => $s['UomName'], 'Multiplier' => $fmt($s['Multiplier']), 'Thresholds' => (float) $s['MinThreshold'] || (float) $s['MaxThreshold'] ? $fmt($s['MinThreshold']) . ' – ' . $fmt($s['MaxThreshold']) : 'not set',
              'Daily summary' => $s['ExcludeFromDaily'] ? 'Excluded' : 'Included',
              'Latest' => $fmt($s['LastReading']) . ' ' . $s['UomName'], 'Received' => ($s['LastTxnDate'] ?: '–') . ' · ' . $c['text'],
              'Store' => $s['StoreCode'], 'Device' => $s['DeviceCode'] . ' · ' . $s['DeviceName'], 'Category / type' => $s['CategoryName'] . ' › ' . $s['DeviceType'],
              'Station' => $s['StationId'] . ' ' . $s['StationName'], 'Utility' => $s['UtilityName'] . ($s['UtilityID'] !== null ? ' #' . $s['UtilityID'] : ''),
              'Location' => $s['LocationName'] . ($s['LocationGroup'] ? ' (' . $s['LocationGroup'] . ')' : ''), 'Meter' => $s['MeterName'],
              'Serial / type' => $s['MeterSerial'] . ' / ' . $s['MeterType'], 'Line' => $s['LineName'], 'Created' => $s['CreatedDate'] . ((int) $s['CreatedBy'] ? ' · user #' . (int) $s['CreatedBy'] : ''),
          ] as $k => $val): ?>
            <dt class="col-5 text-muted fw-normal"><?= po_h($k) ?></dt><dd class="col-7 mb-1"><?= po_h($val) ?></dd>
          <?php endforeach; ?>
        </dl>
      </div>
      <div class="card-footer">
        <a class="btn btn-sm btn-dark" href="<?= po_h(po_url('sensor_monitor/?store=' . (int) $s['StoreCodeID'] . '&device=' . (int) $s['DeviceID'] . '&sensor=' . $id)) ?>"><i class="bi bi-graph-up"></i> Open in Sensor Monitor</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= po_h(po_url('onboarding/device_details.php?id=' . (int) $s['DeviceID'])) ?>">Device</a>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="card mb-3">
      <div class="card-header"><strong>Latest raw readings</strong> <span class="small text-muted">(last 50 kept in the today log)</span></div>
      <div class="table-responsive" style="max-height:360px">
        <table class="table table-sm mb-0">
          <thead><tr><th>Timestamp</th><th>From</th><th>To</th><th class="text-end">Previous</th><th class="text-end">Current</th><th class="text-end">Consumption</th><th>Batch</th></tr></thead>
          <tbody>
          <?php if (!$recent): ?><tr><td colspan="7" class="text-center text-muted py-3">No raw readings yet - they appear after the next sync.</td></tr><?php endif; ?>
          <?php foreach ($recent as $r): ?>
            <tr><td class="text-nowrap"><?= po_h($r['TxnDate']) ?></td><td class="small"><?= po_h(substr($r['TxnFrom'], 11)) ?></td><td class="small"><?= po_h(substr($r['TxnTo'], 11)) ?></td>
              <td class="text-end"><?= $fmt($r['PrvReading']) ?></td><td class="text-end"><?= $fmt($r['CurReading']) ?></td><td class="text-end"><?= $fmt($r['Consumption']) ?></td>
              <td class="small"><?= $r['BatchID'] ? '<a href="' . po_h(po_url('dashboard/sync_logs.php#batches')) . '">#' . (int) $r['BatchID'] . '</a>' : '' ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><strong>Daily summaries</strong> <span class="small text-muted">(last 30 days)</span></div>
      <div class="table-responsive" style="max-height:360px">
        <table class="table table-sm mb-0">
          <thead><tr><th>Date</th><th class="text-end">Readings</th><th class="text-end">Consumption</th><th class="text-end">Min</th><th class="text-end">Max</th>
            <th class="text-end">Latest</th><th>ON</th><th>OFF</th><th class="text-end">Events</th></tr></thead>
          <tbody>
          <?php if (!$daily): ?><tr><td colspan="9" class="text-center text-muted py-3">No daily summaries yet - they are built every night.</td></tr><?php endif; ?>
          <?php foreach ($daily as $d): ?>
            <tr><td><?= po_h($d['SummaryDate']) ?></td><td class="text-end"><?= (int) $d['ReadingCount'] ?></td><td class="text-end"><?= $fmt($d['Consumption']) ?></td>
              <td class="text-end"><?= $fmt($d['MinValue']) ?></td><td class="text-end"><?= $fmt($d['MaxValue']) ?></td><td class="text-end"><?= $fmt($d['LatestValue']) ?></td>
              <td class="small"><?= po_h($d['OnText']) ?></td><td class="small"><?= po_h($d['OffText']) ?></td><td class="text-end"><?= $d['EventCount'] === null ? '' : (int) $d['EventCount'] ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php po_layout_end();

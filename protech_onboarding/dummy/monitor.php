<?php
/** 7. Dummy Device Monitor: current value, source and last update of every dummy sensor; history chart per sensor. */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
$init = [
    'page' => 'monitor',
    'device' => (int) po_get('device') ?: '',
    'devices' => array_map(function ($d) { return ['id' => (int) $d['DummyDeviceID'], 'label' => $d['DeviceName'] . ' (' . $d['DeviceCode'] . ')']; }, po_app('dummy')->devices()),
    'snapshotMinutes' => (int) po_config('dummy.snapshot_minutes', 5),
    'maxDays' => (int) po_config('monitor.max_range_days', 31),
];
po_layout_start('Dummy Device Management', 'dummy', ['js' => ['dummy.js'], 'chart' => true]);
po_dummy_tabs('monitor', $init['device']);
?>
<script>window.PO_INIT = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<div class="card card-body py-2 mb-3">
  <div class="row g-2 align-items-end">
    <div class="col-md-5"><label class="form-label small mb-0">Dummy device</label><select class="form-select form-select-sm" id="fDevice"></select></div>
    <div class="col-md-7 d-flex gap-1 align-items-end">
      <button class="btn btn-sm btn-outline-secondary" id="btnRefresh"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
      <button class="btn btn-sm btn-outline-primary" id="btnSnapshot" title="Record the current value of every active dummy sensor now"><i class="bi bi-camera"></i> Record snapshot now</button>
      <span class="small text-muted ms-2" id="srvTime"></span>
    </div>
  </div>
  <div class="small text-muted mt-1">Values refresh every minute. History is recorded every <?= (int) $init['snapshotMinutes'] ?> min by <code>cron/dummy_snapshot_cron.php</code> and on every manual update.
    Sources: <?= po_source_badge('DEFAULT') ?> <?= po_source_badge('MANUAL') ?> <?= po_source_badge('MAPPED') ?> <?= po_source_badge('FALLBACK') ?> <?= po_source_badge('UNAVAILABLE') ?></div>
</div>
<div id="cards" class="row g-3 mb-3"><div class="col-12 text-muted">Loading…</div></div>

<div class="card d-none" id="detail">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <strong id="sTitle"></strong> <span id="sSource"></span>
    <div class="btn-group btn-group-sm ms-auto" id="ranges">
      <button class="btn btn-outline-primary active" data-r="1D">Today</button>
      <button class="btn btn-outline-primary" data-r="7D">7 days</button>
      <button class="btn btn-outline-primary" data-r="30D">30 days</button>
    </div>
  </div>
  <div class="card-body">
    <div class="row g-2 mb-3 small" id="stats"></div>
    <div class="po-chart mb-3"><canvas id="chart"></canvas></div>
    <div class="table-responsive" style="max-height:40vh"><table class="table table-sm mb-0" id="histTable">
      <thead><tr><th>Time</th><th class="text-end">Value</th><th>Source</th><th>Source detail</th><th>Note</th><th>By</th></tr></thead><tbody></tbody></table></div>
  </div>
</div>
<?php po_layout_end();

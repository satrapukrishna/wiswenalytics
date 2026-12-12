<?php
require __DIR__ . '/../core/bootstrap.php';
$stores = po_app('onboarding')->stores();
// Store codes used only by dummy devices (value "code:XXX")
$known = array_column($stores, 'StoreCode');
foreach (po_app('dummy')->storeCodes() as $code) {
    if (!in_array($code, $known, true)) {
        $stores[] = ['StoreCodeID' => 'code:' . $code, 'StoreCode' => $code, 'StoreName' => 'dummy devices only'];
    }
}
$init = [
    'stores'      => $stores,
    'kind'        => strtoupper((string) po_get('kind', 'ALL')),
    'categories'  => po_app('categories')->all(true),
    'deviceTypes' => po_app('device_types')->all(true),
    'store'       => po_get('store'),
    'device'      => po_get('device'),
    'sensor'      => po_get('sensor'),
    'maxDays'     => (int) po_config('monitor.max_range_days', 31),
    'pageSize'    => (int) po_config('monitor.page_size', 100),
    'online'      => (int) po_config('monitor.online_minutes', 120),
    'offline'     => (int) po_config('monitor.offline_minutes', 1440),
];
po_layout_start('Sensor Monitor', 'monitor', ['js' => ['monitor.js'], 'chart' => true]);
?>
<script>window.PO_INIT = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

<div class="card card-body mb-3 py-2">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Store</label><select class="form-select form-select-sm" id="fStore"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Category</label><select class="form-select form-select-sm" id="fCategory"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Device type</label><select class="form-select form-select-sm" id="fType"></select></div>
    <div class="col-6 col-md-1"><label class="form-label small mb-0">Devices</label><select class="form-select form-select-sm" id="fKind" title="Actual = Protech hardware, Dummy = simulated">
      <option value="ALL">All</option><option value="ACTUAL">Actual</option><option value="DUMMY">Dummy</option></select></div>
    <div class="col-6 col-md-3"><label class="form-label small mb-0">Device</label><select class="form-select form-select-sm" id="fDevice"></select></div>
    <div class="col-12 col-md-2 d-flex gap-1">
      <button class="btn btn-sm btn-outline-secondary flex-fill" id="btnRefresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
      <button class="btn btn-sm btn-success" id="btnExportDevice" title="Excel: every sensor of this device for the selected period" disabled><i class="bi bi-file-earmark-excel"></i></button>
    </div>
  </div>
  <div class="small text-muted mt-1">ONLINE ≤ <?= (int) $init['online'] ?> min since the last reading · OFFLINE ≤ <?= round($init['offline'] / 60) ?> h · otherwise DISCONNECTED. The table refreshes every minute.
    Dummy devices (<span class="badge text-bg-dark">DUMMY</span>) are simulated: their reading source shows whether a value is the default, a manual value or a mapped sensor's reading.</div>
</div>

<div class="card mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <strong id="devTitle">Choose a store and device</strong> <span id="devStatus"></span>
    <span class="small text-muted ms-auto" id="devSummary"></span>
  </div>
  <div class="table-responsive" style="max-height:40vh">
    <table class="table table-sm table-hover mb-0" id="liveTable">
      <thead><tr><th>Sensor</th><th>Meter</th><th>Line</th><th>Type</th><th class="text-end">Latest</th><th>UOM</th><th>Reading source</th><th>Last updated</th><th>No data for</th><th>Status</th></tr></thead>
      <tbody><tr><td colspan="10" class="text-center text-muted py-3">No device selected.</td></tr></tbody>
    </table>
  </div>
</div>

<div class="card d-none" id="detail">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <strong id="sTitle"></strong> <span id="sStatus"></span>
    <div class="btn-group btn-group-sm ms-auto" id="ranges">
      <button class="btn btn-outline-primary active" data-r="1D">Today</button>
      <button class="btn btn-outline-primary" data-r="7D">7 days</button>
      <button class="btn btn-outline-primary" data-r="15D">15 days</button>
      <button class="btn btn-outline-primary" data-r="30D">30 days</button>
      <button class="btn btn-outline-primary" data-r="CUSTOM">Custom</button>
    </div>
    <div class="d-none align-items-center gap-1" id="customBox">
      <input type="date" class="form-control form-control-sm" id="cFrom" max="<?= date('Y-m-d') ?>">
      <input type="date" class="form-control form-control-sm" id="cTo" max="<?= date('Y-m-d') ?>">
      <button class="btn btn-sm btn-primary" id="cGo">Go</button>
    </div>
    <button class="btn btn-sm btn-success" id="btnExportSensor"><i class="bi bi-file-earmark-excel"></i> Excel</button>
  </div>
  <div class="card-body">
    <div class="row g-2 mb-3 small" id="stats"></div>
    <ul class="nav nav-tabs mb-2">
      <li class="nav-item"><button class="nav-link active" data-tab="chart">Chart</button></li>
      <li class="nav-item"><button class="nav-link" data-tab="table">Readings</button></li>
      <li class="nav-item"><button class="nav-link" data-tab="history">Daily summary</button></li>
    </ul>
    <div data-pane="chart"><div class="po-chart"><canvas id="chart"></canvas></div></div>
    <div data-pane="table" class="d-none">
      <div class="table-responsive"><table class="table table-sm mb-2" id="readTable">
        <thead><tr><th>#</th><th>Reading timestamp</th><th class="text-end">Reading</th><th class="text-end">Consumption</th><th>Missing data before</th></tr></thead>
        <tbody></tbody></table></div>
      <div class="d-flex align-items-center small" id="pager"></div>
    </div>
    <div data-pane="history" class="d-none">
      <div class="table-responsive"><table class="table table-sm mb-0" id="histTable">
        <thead><tr><th>Date</th><th class="text-end">Readings</th><th class="text-end">Consumption</th><th class="text-end">Min</th><th class="text-end">Max</th>
          <th class="text-end">Latest</th><th>ON</th><th>OFF</th><th>Unknown</th><th class="text-end">Events</th></tr></thead>
        <tbody></tbody></table></div>
    </div>
  </div>
</div>
<?php po_layout_end();

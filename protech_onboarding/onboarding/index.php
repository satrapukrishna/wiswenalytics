<?php
require __DIR__ . '/../core/bootstrap.php';

$init = [
    'stores'      => po_app('onboarding')->stores(),
    'deviceTypes' => po_app('device_types')->all(true),
    'sensorTypes' => po_app('sensors')->types(true),
    'store'       => po_get('store'),
];
po_layout_start('Device Onboarding', 'onboarding', ['js' => ['onboarding.js']]);
?>
<script>window.PO_INIT = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

<div class="card mb-3">
  <div class="card-body">
    <form class="row g-2 align-items-end" id="storeForm" autocomplete="off">
      <div class="col-sm-4 col-lg-3">
        <label class="form-label small mb-0" for="storeCode">Protech store code</label>
        <input class="form-control" id="storeCode" list="storeList" placeholder="e.g. 0003" required maxlength="50">
        <datalist id="storeList"></datalist>
      </div>
      <div class="col-sm-4 col-lg-2">
        <label class="form-label small mb-0" for="queryDate">Data date <span class="text-muted">(optional)</span></label>
        <input class="form-control" type="date" id="queryDate" max="<?= date('Y-m-d') ?>">
      </div>
      <div class="col-sm-4 col-lg-2">
        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-cloud-download"></i> Fetch sensors</button>
      </div>
      <div class="col-lg-5 small text-muted" id="storeHint">Enter a store code to fetch its sensors from Protech, then select and register them.</div>
    </form>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <strong>Sensors</strong> <span class="small text-muted" id="sensorMeta"></span>
      <div class="btn-group btn-group-sm ms-auto" id="statusFilter">
        <button class="btn btn-outline-secondary active" data-f="ALL">All</button>
        <button class="btn btn-outline-secondary" data-f="PENDING">Not onboarded</button>
        <button class="btn btn-outline-secondary" data-f="ONBOARDED">Onboarded</button>
      </div>
      <input class="form-control form-control-sm" style="max-width:220px" id="search" placeholder="Search…">
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
      <span class="small"><b id="selCount">0</b> selected</span>
      <select class="form-select form-select-sm w-auto" id="bulkDeviceType"></select>
      <select class="form-select form-select-sm w-auto" id="bulkSensorType"></select>
      <div class="form-check form-switch small m-0" title="Off: one device per Protech line (recommended). On: all lines of a meter become one device.">
        <input class="form-check-input" type="checkbox" id="groupByMeter"><label class="form-check-label" for="groupByMeter">One device per meter</label>
      </div>
      <button class="btn btn-sm btn-success ms-auto" id="btnRegister" disabled><i class="bi bi-check2-circle"></i> Register selected</button>
    </div>
  </div>
  <div class="table-responsive po-scroll">
    <table class="table table-sm table-hover mb-0" id="sensorTable">
      <thead><tr>
        <th><input type="checkbox" class="form-check-input" id="selAll"></th><th>Status</th><th>Station</th><th>Utility</th><th>Location</th>
        <th>Meter</th><th>Serial / Type</th><th>Line</th><th>Sensor</th><th>UOM</th><th class="text-end">Latest</th><th>At</th>
        <th class="text-end">Rows</th><th>Device type</th><th>Sensor type</th><th>Device name</th>
      </tr></thead>
      <tbody><tr><td colspan="16" class="text-center text-muted py-4">No store fetched yet.</td></tr></tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

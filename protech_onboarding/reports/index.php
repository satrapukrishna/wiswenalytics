<?php
require __DIR__ . '/../core/bootstrap.php';
$init = [
    'stores'      => po_app('onboarding')->stores(),
    'categories'  => po_app('categories')->all(true),
    'deviceTypes' => po_app('device_types')->all(true),
    'maxRawDays'  => (int) po_config('monitor.max_range_days', 31),
];
po_layout_start('Reports', 'reports', ['js' => ['reports.js']]);
?>
<script>window.PO_INIT = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<form class="card card-body mb-3 py-2" id="repForm" autocomplete="off">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Report</label>
      <select class="form-select form-select-sm" id="rKind"><option value="daily">Daily summary</option><option value="raw">Raw readings</option></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Store *</label><select class="form-select form-select-sm" id="rStore" required></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Category</label><select class="form-select form-select-sm" id="rCategory"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Device type</label><select class="form-select form-select-sm" id="rType"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Device</label><select class="form-select form-select-sm" id="rDevice"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Sensor</label><select class="form-select form-select-sm" id="rSensor"></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">From</label><input type="date" class="form-control form-control-sm" id="rFrom" max="<?= date('Y-m-d') ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">To</label><input type="date" class="form-control form-control-sm" id="rTo" max="<?= date('Y-m-d') ?>"></div>
    <div class="col-12 col-md-4 d-flex gap-1">
      <button type="button" class="btn btn-sm btn-outline-secondary" data-preset="0">Today</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-preset="6">Last 7 days</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-preset="29">Last 30 days</button>
    </div>
    <div class="col-12 col-md-4 d-flex gap-1 justify-content-md-end">
      <button class="btn btn-sm btn-primary"><i class="bi bi-table"></i> Preview</button>
      <button type="button" class="btn btn-sm btn-success" id="btnExport"><i class="bi bi-file-earmark-excel"></i> Export Excel</button>
    </div>
  </div>
  <div class="small text-muted mt-1">Daily summary: up to 366 days, built nightly from raw readings. Raw readings: up to <?= (int) $init['maxRawDays'] ?> days, with missing-data gaps.</div>
</form>
<div class="card">
  <div class="card-header"><strong>Preview</strong> <span class="small text-muted" id="repMeta">Choose filters and press Preview.</span></div>
  <div class="table-responsive po-scroll"><table class="table table-sm table-hover mb-0" id="repTable"><thead></thead><tbody></tbody></table></div>
</div>
<?php po_layout_end();

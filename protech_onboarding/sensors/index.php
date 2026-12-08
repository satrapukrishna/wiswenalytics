<?php
/** All sensors with filters; select some to edit their mapping. */
require __DIR__ . '/../core/bootstrap.php';
$f = ['store' => po_get('store'), 'category' => po_get('category'), 'type' => po_get('type'), 'sensor_type' => po_get('sensor_type'),
    'device' => po_get('device'), 'status' => po_get('status'), 'q' => po_get('q')];
$limit = 2000;
$rows = po_app('sensors')->search($f, $limit + 1);
$more = count($rows) > $limit;
$rows = array_slice($rows, 0, $limit);
$stores = po_app('onboarding')->stores();
$cats = po_app('categories')->all();
$types = po_app('device_types')->all(false, $f['category']);
$sensorTypes = po_app('sensors')->types();
$monitor = po_app('monitor');
$sel = function ($list, $id, $label, $cur, $empty = 'All') {
    $o = '<option value="">' . po_h($empty) . '</option>';
    foreach ($list as $r) {
        $o .= '<option value="' . po_h($r[$id]) . '"' . ((string) $cur === (string) $r[$id] ? ' selected' : '') . '>' . po_h($r[$label]) . '</option>';
    }
    return $o;
};
po_layout_start('Sensors', 'sensors');
?>
<?= po_flash() ?>
<form class="card card-body mb-3 py-2" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md"><label class="form-label small mb-0">Store</label>
      <select class="form-select form-select-sm" name="store" onchange="this.form.submit()"><?= $sel($stores, 'StoreCodeID', 'StoreCode', $f['store']) ?></select></div>
    <div class="col-6 col-md"><label class="form-label small mb-0">Category</label>
      <select class="form-select form-select-sm" name="category" onchange="this.form.submit()"><?= $sel($cats, 'CategoryID', 'CategoryName', $f['category']) ?></select></div>
    <div class="col-6 col-md"><label class="form-label small mb-0">Device type</label>
      <select class="form-select form-select-sm" name="type" onchange="this.form.submit()"><?= $sel($types, 'DeviceTypeID', 'DeviceType', $f['type']) ?></select></div>
    <div class="col-6 col-md"><label class="form-label small mb-0">Sensor type</label>
      <select class="form-select form-select-sm" name="sensor_type" onchange="this.form.submit()"><?= $sel($sensorTypes, 'SensorTypeID', 'SensorType', $f['sensor_type']) ?></select></div>
    <div class="col-6 col-md"><label class="form-label small mb-0">Status</label>
      <select class="form-select form-select-sm" name="status" onchange="this.form.submit()">
        <?php foreach (['' => 'All', 'active' => 'Active', 'inactive' => 'Inactive', 'untyped' => 'No sensor type'] as $k => $v): ?>
          <option value="<?= $k ?>" <?= (string) $f['status'] === (string) $k ? 'selected' : '' ?>><?= $v ?></option>
        <?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md"><label class="form-label small mb-0">Search</label>
      <input class="form-control form-control-sm" name="q" value="<?= po_h($f['q']) ?>"></div>
    <?php if ($f['device']): ?><input type="hidden" name="device" value="<?= (int) $f['device'] ?>"><?php endif; ?>
    <div class="col-auto"><button class="btn btn-sm btn-primary"><i class="bi bi-search"></i></button>
      <a class="btn btn-sm btn-outline-secondary" href="<?= po_h(po_url('sensors/')) ?>">Reset</a></div>
  </div>
</form>

<form method="get" action="<?= po_h(po_url('sensors/sensor_mapping.php')) ?>" class="card">
  <div class="card-header d-flex align-items-center">
    <strong><?= count($rows) ?><?= $more ? '+' : '' ?></strong>&nbsp;sensor(s)<?= $more ? ' <span class="small text-muted">&nbsp;(first ' . $limit . ' shown - narrow the filter)</span>' : '' ?>
    <button class="btn btn-sm btn-primary ms-auto" id="btnMap" disabled><i class="bi bi-sliders"></i> Edit mapping of <span id="nSel">0</span> selected</button>
  </div>
  <div class="table-responsive po-scroll">
    <table class="table table-sm table-hover mb-0" id="tbl">
      <thead><tr><th><input type="checkbox" class="form-check-input" id="all"></th><th>Store</th><th>Device</th><th>Location / Meter</th><th>Line</th>
        <th>Sensor</th><th>Sensor type</th><th>UOM</th><th class="text-end">×</th><th class="text-end">Latest</th><th>Received</th><th>Connectivity</th><th>Status</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="13" class="text-center text-muted py-3">No sensors found.</td></tr><?php endif; ?>
      <?php foreach ($rows as $s): $c = $monitor->connectivity($s['LastTxnDate']); ?>
        <tr>
          <td><input type="checkbox" class="form-check-input pick" name="ids[]" value="<?= (int) $s['SensorID'] ?>"></td>
          <td><?= po_h($s['StoreCode']) ?></td>
          <td class="small"><a href="<?= po_h(po_url('onboarding/device_details.php?id=' . (int) $s['DeviceID'])) ?>"><?= po_h($s['DeviceCode']) ?></a>
            <div class="text-muted"><?= po_h($s['DeviceType']) ?></div></td>
          <td class="small"><?= po_h($s['LocationName']) ?><div class="text-muted"><?= po_h($s['MeterName'] ?: $s['MeterSerial']) ?></div></td>
          <td><?= po_h($s['LineName']) ?></td>
          <td><a href="<?= po_h(po_url('sensors/sensor_details.php?id=' . (int) $s['SensorID'])) ?>"><?= po_h($s['SensorName']) ?></a></td>
          <td class="small"><?= $s['SensorType'] ? po_h($s['SensorType']) : '<span class="text-warning">not set</span>' ?></td>
          <td><?= po_h($s['UomName']) ?></td><td class="text-end small"><?= (float) $s['Multiplier'] ?></td>
          <td class="text-end"><?= $s['LastReading'] === null ? '' : (float) $s['LastReading'] ?></td>
          <td class="small text-nowrap"><?= po_h($s['LastTxnDate'] ?: '–') ?></td>
          <td><?= po_badge_status($c['status']) ?></td>
          <td><?= po_active_badge($s['IsActive'] && $s['DeviceActive']) ?><?= $s['ExcludeFromDaily'] ? ' <span class="badge text-bg-light border" title="Excluded from daily summary">no daily</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</form>
<script>
(function () {
  var tbl = document.getElementById('tbl'), all = document.getElementById('all'), btn = document.getElementById('btnMap'), n = document.getElementById('nSel');
  function upd() { var c = tbl.querySelectorAll('.pick:checked').length; n.textContent = c; btn.disabled = !c; }
  tbl.addEventListener('change', function (e) { if (e.target.classList.contains('pick')) upd(); });
  all.addEventListener('change', function () { tbl.querySelectorAll('.pick').forEach(function (x) { x.checked = all.checked; }); upd(); });
})();
</script>
<?php po_layout_end();

<?php
/** Onboarded devices per store, with activate / deactivate. */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$devices = po_app('devices');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    try {
        $d = $devices->update((int) po_in('DeviceID'), ['IsActive' => (int) po_in('IsActive')], Auth::userId());
        po_flash('success', 'Device ' . $d['DeviceCode'] . ' ' . ($d['IsActive'] ? 'activated' : 'deactivated - its sensors are no longer synced') . '.');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
    header('Location: ' . po_url('onboarding/device_list.php') . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
    exit;
}

$f = ['store' => po_get('store'), 'category' => po_get('category'), 'type' => po_get('type'), 'status' => po_get('status'), 'q' => po_get('q')];
$rows = $devices->search($f);
$stores = po_app('onboarding')->stores();
$cats = po_app('categories')->all();
$types = po_app('device_types')->all(false, $f['category']);
$sel = function ($list, $id, $label, $cur) {
    $o = '<option value="">All</option>';
    foreach ($list as $r) {
        $o .= '<option value="' . po_h($r[$id]) . '"' . ((string) $cur === (string) $r[$id] ? ' selected' : '') . '>' . po_h($r[$label]) . '</option>';
    }
    return $o;
};

po_layout_start('Devices', 'devices');
?>
<?= po_flash() ?>
<form class="card card-body mb-3 py-2" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Store</label>
      <select class="form-select form-select-sm" name="store" onchange="this.form.submit()"><?= $sel($stores, 'StoreCodeID', 'StoreCode', $f['store']) ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Category</label>
      <select class="form-select form-select-sm" name="category" onchange="this.form.submit()"><?= $sel($cats, 'CategoryID', 'CategoryName', $f['category']) ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Device type</label>
      <select class="form-select form-select-sm" name="type" onchange="this.form.submit()"><?= $sel($types, 'DeviceTypeID', 'DeviceType', $f['type']) ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Status</label>
      <select class="form-select form-select-sm" name="status" onchange="this.form.submit()">
        <option value="">All</option>
        <option value="active" <?= $f['status'] === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $f['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
      </select></div>
    <div class="col-8 col-md-3"><label class="form-label small mb-0">Search</label>
      <input class="form-control form-control-sm" name="q" value="<?= po_h($f['q']) ?>" placeholder="Name or code"></div>
    <div class="col-4 col-md-1"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-search"></i></button></div>
  </div>
</form>

<div class="card">
  <div class="card-header"><strong><?= count($rows) ?></strong> device(s)
    <a class="btn btn-sm btn-primary float-end" href="<?= po_h(po_url('onboarding/')) ?>"><i class="bi bi-plus-circle"></i> Onboard sensors</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>Store</th><th>Device code</th><th>Name</th><th>Category › Type</th><th class="text-end">Meters</th>
        <th class="text-end">Sensors</th><th>Last reading</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="9" class="text-center text-muted py-3">No devices found.</td></tr><?php endif; ?>
      <?php foreach ($rows as $d): ?>
        <tr>
          <td><?= po_h($d['StoreCode']) ?></td>
          <td><a href="<?= po_h(po_url('onboarding/device_details.php?id=' . (int) $d['DeviceID'])) ?>"><?= po_h($d['DeviceCode']) ?></a></td>
          <td><?= po_h($d['DeviceName']) ?></td>
          <td class="small"><?= po_h($d['CategoryName']) ?> › <?= po_h($d['DeviceType']) ?></td>
          <td class="text-end"><?= (int) $d['MeterCount'] ?></td><td class="text-end"><?= (int) $d['SensorCount'] ?></td>
          <td class="small text-nowrap"><?= po_h($d['LastReadingAt'] ?: '–') ?></td>
          <td><?= po_active_badge($d['IsActive']) ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-dark" title="Sensor monitor" href="<?= po_h(po_url('sensor_monitor/?store=' . (int) $d['StoreCodeID'] . '&device=' . (int) $d['DeviceID'])) ?>"><i class="bi bi-activity"></i></a>
            <form method="post" class="d-inline" data-confirm="<?= $d['IsActive'] ? 'Deactivate this device? Its sensors stop syncing.' : 'Activate this device?' ?>">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
              <input type="hidden" name="DeviceID" value="<?= (int) $d['DeviceID'] ?>">
              <input type="hidden" name="IsActive" value="<?= $d['IsActive'] ? 0 : 1 ?>">
              <button class="btn btn-sm <?= $d['IsActive'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $d['IsActive'] ? 'Deactivate' : 'Activate' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

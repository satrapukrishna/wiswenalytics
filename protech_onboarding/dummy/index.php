<?php
/** 1. Dummy Device List */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
$f = ['store' => po_get('store'), 'category' => po_get('category'), 'type' => po_get('type'), 'status' => po_get('status'), 'q' => po_get('q')];
$rows = po_app('dummy')->devices($f);
$cats = po_app('categories')->all();
$types = po_app('device_types')->all();
$stores = po_app('dummy')->storeCodes();
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('list');
?>
<?= po_flash() ?>
<form class="card card-body py-2 mb-3" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Store code</label>
      <select class="form-select form-select-sm" name="store"><option value="">All</option>
        <?php foreach ($stores as $s): ?><option <?= $f['store'] === $s ? 'selected' : '' ?>><?= po_h($s) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Category</label>
      <select class="form-select form-select-sm" name="category"><option value="">All</option>
        <?php foreach ($cats as $c): ?><option value="<?= (int) $c['CategoryID'] ?>" <?= (string) $f['category'] === (string) $c['CategoryID'] ? 'selected' : '' ?>><?= po_h($c['CategoryName']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Device type</label>
      <select class="form-select form-select-sm" name="type"><option value="">All</option>
        <?php foreach ($types as $t): ?><option value="<?= (int) $t['DeviceTypeID'] ?>" <?= (string) $f['type'] === (string) $t['DeviceTypeID'] ? 'selected' : '' ?>><?= po_h($t['DeviceType']) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Status</label>
      <select class="form-select form-select-sm" name="status"><option value="">All</option>
        <?php foreach (Dummy_device_model::STATUSES as $s): ?><option <?= $f['status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
    <div class="col-8 col-md-2"><label class="form-label small mb-0">Search</label>
      <input class="form-control form-control-sm" name="q" value="<?= po_h($f['q']) ?>" placeholder="Name, code, station"></div>
    <div class="col-4 col-md-2"><button class="btn btn-sm btn-outline-primary w-100"><i class="bi bi-funnel"></i> Filter</button></div>
  </div>
</form>

<div class="card">
  <div class="card-header d-flex align-items-center"><strong>Dummy devices</strong> <span class="text-muted small ms-2"><?= count($rows) ?></span>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= po_h(po_url('dummy/add.php')) ?>"><i class="bi bi-plus"></i> Add dummy device</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 align-middle">
      <thead><tr><th></th><th>Code</th><th>Device name</th><th>Store</th><th>Station ID</th><th>Category</th><th>Device type</th><th class="text-end">Sensors</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="10" class="text-center text-muted py-3">No dummy devices<?= array_filter($f) ? ' match the filter' : '' ?>. <a href="<?= po_h(po_url('dummy/add.php')) ?>">Add one</a>.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): $id = (int) $r['DummyDeviceID']; ?>
        <tr>
          <td><span class="badge text-bg-dark" title="Dummy device (IsDummy = 1)">DUMMY</span></td>
          <td><code><?= po_h($r['DeviceCode']) ?></code></td>
          <td><strong><?= po_h($r['DeviceName']) ?></strong><?php if ($r['Description']): ?><div class="small text-muted text-truncate" style="max-width:260px"><?= po_h($r['Description']) ?></div><?php endif; ?></td>
          <td><?= po_h($r['StoreCode']) ?></td><td><?= po_h($r['StationId']) ?></td>
          <td><?= po_h($r['CategoryName']) ?></td><td><?= po_h($r['DeviceType']) ?></td>
          <td class="text-end"><a href="<?= po_h(po_url('dummy/sensors.php?device=' . $id)) ?>"><?= (int) $r['ActiveSensors'] ?> / <?= (int) $r['SensorCount'] ?></a></td>
          <td><?= po_active_badge($r['Status'] === 'ACTIVE') ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-primary" title="Edit" href="<?= po_h(po_url('dummy/edit.php?id=' . $id)) ?>"><i class="bi bi-pencil"></i></a>
            <a class="btn btn-sm btn-outline-secondary" title="Sensors" href="<?= po_h(po_url('dummy/sensors.php?device=' . $id)) ?>"><i class="bi bi-broadcast"></i></a>
            <a class="btn btn-sm btn-outline-secondary" title="Manual reading update" href="<?= po_h(po_url('dummy/manual.php?device=' . $id)) ?>"><i class="bi bi-pencil-square"></i></a>
            <a class="btn btn-sm btn-outline-success" title="Monitor" href="<?= po_h(po_url('dummy/monitor.php?device=' . $id)) ?>"><i class="bi bi-activity"></i></a>
            <form method="post" action="<?= po_h(po_url('dummy/delete.php')) ?>" class="d-inline"
                  data-confirm="Delete dummy device <?= po_h($r['DeviceName']) ?> with its <?= (int) $r['SensorCount'] ?> sensor(s), their mappings and reading history? Real devices are not affected.">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
              <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

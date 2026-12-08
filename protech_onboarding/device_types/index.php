<?php
require __DIR__ . '/../core/bootstrap.php';
$category = po_get('category');
$rows = po_app('device_types')->all(false, $category);
$cats = po_app('categories')->all();
$sensorTypes = po_app('sensors')->types();
po_layout_start('Device Types', 'device_types');
?>
<?= po_flash() ?>
<div class="card mb-3">
  <div class="card-header d-flex align-items-center gap-2"><strong>Device types</strong>
    <form method="get" class="ms-2"><select class="form-select form-select-sm" name="category" onchange="this.form.submit()">
      <option value="">All categories</option>
      <?php foreach ($cats as $c): ?><option value="<?= (int) $c['CategoryID'] ?>" <?= (string) $category === (string) $c['CategoryID'] ? 'selected' : '' ?>><?= po_h($c['CategoryName']) ?></option><?php endforeach; ?>
    </select></form>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= po_h(po_url('device_types/add.php' . ($category ? '?category=' . (int) $category : ''))) ?>"><i class="bi bi-plus"></i> Add device type</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>Category</th><th>Order</th><th>Code</th><th>Name</th><th class="text-end">Devices</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-3">No device types.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr><td><?= po_h($r['CategoryName']) ?></td><td><?= (int) $r['DisplayOrder'] ?></td><td><code><?= po_h($r['DeviceTypeCode']) ?></code></td>
          <td><?= po_h($r['DeviceType']) ?></td>
          <td class="text-end"><a href="<?= po_h(po_url('onboarding/device_list.php?type=' . (int) $r['DeviceTypeID'])) ?>"><?= (int) $r['DeviceCount'] ?></a></td>
          <td><?= po_active_badge($r['IsActive']) ?></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= po_h(po_url('device_types/edit.php?id=' . (int) $r['DeviceTypeID'])) ?>"><i class="bi bi-pencil"></i></a></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card" id="sensor-types">
  <div class="card-header d-flex align-items-center"><strong>Sensor types</strong>
    <span class="small text-muted ms-2">The aggregation mode decides how daily summaries are built.</span>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= po_h(po_url('device_types/sensor_type.php')) ?>"><i class="bi bi-plus"></i> Add sensor type</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>Code</th><th>Name</th><th>Aggregation</th><th>Cumulative</th><th class="text-end">Sensors</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($sensorTypes as $t): ?>
        <tr><td><code><?= po_h($t['SensorTypeCode']) ?></code></td><td><?= po_h($t['SensorType']) ?></td>
          <td><span class="badge text-bg-light border"><?= po_h($t['AggregationMode']) ?></span></td><td><?= $t['IsCumulative'] ? 'Yes' : '' ?></td>
          <td class="text-end"><a href="<?= po_h(po_url('sensors/?sensor_type=' . (int) $t['SensorTypeID'])) ?>"><?= (int) $t['SensorCount'] ?></a></td>
          <td><?= po_active_badge($t['IsActive']) ?></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= po_h(po_url('device_types/sensor_type.php?id=' . (int) $t['SensorTypeID'])) ?>"><i class="bi bi-pencil"></i></a></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

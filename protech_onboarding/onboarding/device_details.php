<?php
/** One device: edit, meters, sensors with latest reading and connectivity. */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$devices = po_app('devices');
$id = (int) po_get('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    try {
        $devices->update($id, [
            'DeviceName'   => po_in('DeviceName'),
            'DeviceTypeID' => po_in('DeviceTypeID'),
            'IsActive'     => po_in('IsActive') ? 1 : 0,
        ], Auth::userId());
        po_flash('success', 'Device saved.');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
    po_redirect('onboarding/device_details.php?id=' . $id);
}

$device = $devices->find($id);
if (!$device) {
    po_flash('warning', 'Device not found.');
    po_redirect('onboarding/device_list.php');
}
$status = po_app('monitor')->status($id);
$meters = $devices->meters($id);
$types = po_app('device_types')->all();

po_layout_start('Device ' . $device['DeviceCode'], 'devices');
?>
<?= po_flash() ?>
<div class="row g-3">
  <div class="col-lg-4">
    <form class="card" method="post">
      <div class="card-header"><strong>Device</strong> <?= po_active_badge($device['IsActive']) ?> <?= po_badge_status($status['device']['ConnectivityStatus']) ?></div>
      <div class="card-body">
        <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
        <dl class="row small mb-2">
          <dt class="col-4">Code</dt><dd class="col-8"><?= po_h($device['DeviceCode']) ?></dd>
          <dt class="col-4">Store</dt><dd class="col-8"><?= po_h($device['StoreCode']) ?></dd>
          <dt class="col-4">Category</dt><dd class="col-8"><?= po_h($device['CategoryName']) ?></dd>
          <dt class="col-4">Last data</dt><dd class="col-8"><?= po_h($status['device']['LastReceived'] ?: '–') ?> <span class="text-muted"><?= po_h($status['device']['LastUpdatedText']) ?></span></dd>
          <dt class="col-4">Created</dt><dd class="col-8"><?= po_h($device['CreatedDate']) ?> <span class="text-muted"><?= (int) $device['CreatedBy'] ? 'user #' . (int) $device['CreatedBy'] : '' ?></span></dd>
        </dl>
        <label class="form-label small mb-0">Name</label>
        <input class="form-control form-control-sm mb-2" name="DeviceName" maxlength="255" required value="<?= po_h($device['DeviceName']) ?>">
        <label class="form-label small mb-0">Device type</label>
        <select class="form-select form-select-sm mb-2" name="DeviceTypeID">
          <?php foreach ($types as $t): ?>
            <option value="<?= (int) $t['DeviceTypeID'] ?>" <?= (int) $t['DeviceTypeID'] === (int) $device['DeviceTypeID'] ? 'selected' : '' ?>><?= po_h($t['CategoryName'] . ' › ' . $t['DeviceType']) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-check form-switch mb-2">
          <input class="form-check-input" type="checkbox" name="IsActive" value="1" id="act" <?= $device['IsActive'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="act">Active (synced)</label>
        </div>
        <button class="btn btn-sm btn-primary"><i class="bi bi-save"></i> Save</button>
        <a class="btn btn-sm btn-outline-dark" href="<?= po_h(po_url('sensor_monitor/?store=' . (int) $device['StoreCodeID'] . '&device=' . $id)) ?>"><i class="bi bi-activity"></i> Monitor</a>
      </div>
    </form>
  </div>
  <div class="col-lg-8">
    <div class="card mb-3">
      <div class="card-header"><strong>Meters</strong></div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Station</th><th>Utility</th><th>Location</th><th>Meter</th><th>Serial</th><th>Type</th><th>Line</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($meters as $m): ?>
          <tr><td title="<?= po_h($m['StationName']) ?>"><?= po_h($m['StationId']) ?></td><td><?= po_h($m['UtilityName']) ?></td>
            <td><?= po_h($m['LocationName']) ?></td><td><?= po_h($m['MeterName']) ?></td><td><?= po_h($m['MeterSerial']) ?></td>
            <td><?= po_h($m['MeterType']) ?></td><td><?= po_h($m['OnboardingLineName'] ?: 'all') ?></td><td><?= po_active_badge($m['IsActive']) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    </div>
    <div class="card">
      <div class="card-header"><strong>Sensors</strong>
        <span class="small text-muted"><?= (int) $status['summary']['Online'] ?> online · <?= (int) $status['summary']['Offline'] ?> offline · <?= (int) $status['summary']['Disconnected'] ?> disconnected</span></div>
      <div class="table-responsive"><table class="table table-sm table-hover mb-0">
        <thead><tr><th>Sensor</th><th>Line</th><th>Type</th><th class="text-end">Latest</th><th>UOM</th><th>Received</th><th>Status</th></tr></thead>
        <tbody>
        <?php if (!$status['sensors']): ?><tr><td colspan="7" class="text-center text-muted py-3">No active sensors.</td></tr><?php endif; ?>
        <?php foreach ($status['sensors'] as $s): ?>
          <tr><td><a href="<?= po_h(po_url('sensors/sensor_details.php?id=' . (int) $s['SensorID'])) ?>"><?= po_h($s['Label']) ?></a>
</td>
            <td><?= po_h($s['LineName']) ?></td><td class="small"><?= po_h($s['SensorType'] ?: '–') ?></td>
            <td class="text-end"><?= $s['LastReading'] === null ? '' : po_h(rtrim(rtrim(number_format((float) $s['LastReading'], 4, '.', ''), '0'), '.')) ?></td>
            <td><?= po_h($s['UomName']) ?></td><td class="small text-nowrap"><?= po_h($s['LastTxnDate'] ?: '–') ?></td>
            <td><?= po_badge_status($s['ConnectivityStatus']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
  </div>
</div>
<?php po_layout_end();

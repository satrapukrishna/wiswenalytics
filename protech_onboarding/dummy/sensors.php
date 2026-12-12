<?php
/** 3. Dummy Sensor Configuration: sensors of a dummy device (add / edit / delete / quick add). */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$dm = po_app('dummy');
$deviceId = (int) po_get('device');
$device = $deviceId ? $dm->device($deviceId) : null;
$editId = (int) po_get('edit');
$blank = ['DummySensorID' => '', 'SensorName' => '', 'DeviceSensorTypeID' => '', 'MeterNumber' => '', 'LineNumber' => '', 'ParameterName' => '',
    'DefaultValue' => '', 'Unit' => '', 'MinimumValue' => '', 'MaximumValue' => '', 'ValueMode' => 'DEFAULT', 'FallbackEnabled' => 0, 'FallbackValue' => '', 'Status' => 'ACTIVE'];
$form = $blank;
if ($device && $editId) {
    $s = $dm->sensor($editId);
    if ($s && (int) $s['DummyDeviceID'] === $deviceId) {
        $form = array_intersect_key($s, $blank);
    }
}
$quick = '';

if ($device && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $action = po_in('action');
    try {
        if ($action === 'delete') {
            $s = $dm->deleteSensor((int) po_in('id'));
            po_flash('success', "Sensor {$s['SensorName']} deleted with its mapping and history.");
            po_redirect('dummy/sensors.php?device=' . $deviceId);
        } elseif ($action === 'quick') {
            $quick = (string) po_in('lines');
            $n = $dm->quickAdd($deviceId, $quick, po_dummy_user());
            po_flash('success', "$n sensor(s) added.");
            po_redirect('dummy/sensors.php?device=' . $deviceId);
        } else {
            $form = array_merge($blank, array_intersect_key($_POST, $blank), ['FallbackEnabled' => !empty($_POST['FallbackEnabled']) ? 1 : 0]);
            $id = (int) po_in('DummySensorID') ?: null;
            $dm->saveSensor($deviceId, $_POST, po_dummy_user(), $id);
            po_flash('success', 'Sensor ' . trim((string) po_in('SensorName')) . ($id ? ' saved.' : ' added.'));
            po_redirect('dummy/sensors.php?device=' . $deviceId);
        }
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    } catch (DomainException $e) {
        po_flash('warning', $e->getMessage());
    }
}
$types = po_app('sensors')->types(true);
$sensors = $device ? po_app('dummy_readings')->sensorsResolved($deviceId) : [];
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('sensors', $deviceId);
po_dummy_device_picker($dm->devices(), $deviceId, 'sensors.php');
echo po_flash();
if (!$device): ?>
  <div class="text-muted">Choose a dummy device to configure its sensors.</div>
<?php po_layout_end(); return; endif; ?>

<div class="card mb-3">
  <div class="card-header d-flex align-items-center"><strong>Sensors of <?= po_h($device['DeviceName']) ?></strong> <code class="ms-2"><?= po_h($device['DeviceCode']) ?></code>
    <span class="badge text-bg-dark ms-2">DUMMY</span>
    <a class="btn btn-sm btn-outline-success ms-auto" href="<?= po_h(po_url('dummy/monitor.php?device=' . $deviceId)) ?>"><i class="bi bi-activity"></i> Monitor</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 align-middle">
      <thead><tr><th>Sensor</th><th>Type</th><th>Meter</th><th>Line</th><th>Parameter</th><th class="text-end">Default</th><th>Unit</th><th class="text-end">Min … Max</th>
        <th>Value mode</th><th class="text-end">Current</th><th>Source</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$sensors): ?><tr><td colspan="13" class="text-center text-muted py-3">No sensors yet. Add them below.</td></tr><?php endif; ?>
      <?php foreach ($sensors as $s): ?>
        <tr class="<?= $editId === (int) $s['DummySensorID'] ? 'table-active' : '' ?>">
          <td><strong><?= po_h($s['SensorName']) ?></strong> <span class="text-muted small">D<?= (int) $s['DummySensorID'] ?></span></td>
          <td class="small"><?= po_h($s['SensorType']) ?></td><td><?= po_h($s['MeterNumber']) ?></td><td><?= po_h($s['LineNumber']) ?></td><td class="small"><?= po_h($s['ParameterName']) ?></td>
          <td class="text-end"><?= po_num_txt($s['DefaultValue']) ?></td><td><?= po_h($s['Unit']) ?></td>
          <td class="text-end small text-nowrap"><?= po_num_txt($s['MinimumValue']) ?> … <?= po_num_txt($s['MaximumValue']) ?></td>
          <td class="small"><?= po_h($s['ValueMode']) ?><?= (int) $s['FallbackEnabled'] ? '<div class="text-muted">fallback ' . po_num_txt($s['FallbackValue']) . '</div>' : '' ?></td>
          <td class="text-end fw-semibold<?= $s['OutOfRange'] ? ' text-danger' : '' ?>"><?= po_num_txt($s['CurrentValue']) ?></td>
          <td><?= po_source_badge($s['ReadingSource'], trim($s['SourceRef'] . ' ' . $s['Reason'])) ?></td>
          <td><?= po_active_badge($s['Status'] === 'ACTIVE') ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-primary" href="<?= po_h(po_url('dummy/sensors.php?device=' . $deviceId . '&edit=' . (int) $s['DummySensorID'])) ?>#sensorForm"><i class="bi bi-pencil"></i></a>
            <form method="post" class="d-inline" data-confirm="Delete sensor <?= po_h($s['SensorName']) ?> with its mapping and reading history?">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['DummySensorID'] ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="row g-3">
  <div class="col-xl-7">
    <form class="card" method="post" id="sensorForm" action="<?= po_h(po_url('dummy/sensors.php?device=' . $deviceId . ($form['DummySensorID'] ? '&edit=' . (int) $form['DummySensorID'] : ''))) ?>">
      <div class="card-header"><strong><?= $form['DummySensorID'] ? 'Edit sensor D' . (int) $form['DummySensorID'] : 'Add sensor' ?></strong></div>
      <div class="card-body">
        <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="save">
        <input type="hidden" name="DummySensorID" value="<?= po_h($form['DummySensorID']) ?>">
        <div class="row g-2">
          <div class="col-sm-6"><label class="form-label small mb-0">Sensor name *</label><input class="form-control form-control-sm" name="SensorName" required maxlength="255" value="<?= po_h($form['SensorName']) ?>"></div>
          <div class="col-sm-6"><label class="form-label small mb-0">Sensor type</label>
            <select class="form-select form-select-sm" name="DeviceSensorTypeID"><option value="">–</option>
              <?php foreach ($types as $t): ?><option value="<?= (int) $t['SensorTypeID'] ?>" <?= (string) $form['DeviceSensorTypeID'] === (string) $t['SensorTypeID'] ? 'selected' : '' ?>><?= po_h($t['SensorType'] . ' (' . $t['SensorTypeCode'] . ')') ?></option><?php endforeach; ?>
            </select></div>
          <div class="col-4"><label class="form-label small mb-0">Meter number</label><input class="form-control form-control-sm" name="MeterNumber" maxlength="50" value="<?= po_h($form['MeterNumber']) ?>"></div>
          <div class="col-4"><label class="form-label small mb-0">Line number</label><input class="form-control form-control-sm" name="LineNumber" maxlength="50" value="<?= po_h($form['LineNumber']) ?>"></div>
          <div class="col-4"><label class="form-label small mb-0">Parameter name</label><input class="form-control form-control-sm" name="ParameterName" maxlength="100" value="<?= po_h($form['ParameterName']) ?>"></div>
          <div class="col-6 col-sm-3"><label class="form-label small mb-0">Default value *</label><input class="form-control form-control-sm" name="DefaultValue" required inputmode="decimal" value="<?= po_h(po_num_txt($form['DefaultValue'])) ?>"></div>
          <div class="col-6 col-sm-3"><label class="form-label small mb-0">Unit</label><input class="form-control form-control-sm" name="Unit" maxlength="45" value="<?= po_h($form['Unit']) ?>" placeholder="°C, %, LPM, kWh"></div>
          <div class="col-6 col-sm-3"><label class="form-label small mb-0">Minimum value</label><input class="form-control form-control-sm" name="MinimumValue" inputmode="decimal" value="<?= po_h(po_num_txt($form['MinimumValue'])) ?>"></div>
          <div class="col-6 col-sm-3"><label class="form-label small mb-0">Maximum value</label><input class="form-control form-control-sm" name="MaximumValue" inputmode="decimal" value="<?= po_h(po_num_txt($form['MaximumValue'])) ?>"></div>
          <div class="col-sm-4"><label class="form-label small mb-0">Value mode</label>
            <select class="form-select form-select-sm" name="ValueMode">
              <option value="DEFAULT" <?= $form['ValueMode'] === 'DEFAULT' ? 'selected' : '' ?>>Always use the default value</option>
              <option value="MANUAL" <?= $form['ValueMode'] === 'MANUAL' ? 'selected' : '' ?>>Manual reading (dashboard)</option>
              <option value="MAPPED" <?= $form['ValueMode'] === 'MAPPED' ? 'selected' : '' ?>>Mapped sensor's reading</option>
            </select></div>
          <div class="col-sm-4 d-flex align-items-end"><div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" name="FallbackEnabled" value="1" id="fbOn" <?= (int) $form['FallbackEnabled'] ? 'checked' : '' ?>>
            <label class="form-check-label small" for="fbOn">Fallback when the mapped source is unavailable</label></div></div>
          <div class="col-sm-2"><label class="form-label small mb-0">Fallback value</label><input class="form-control form-control-sm" name="FallbackValue" inputmode="decimal" value="<?= po_h(po_num_txt($form['FallbackValue'])) ?>"></div>
          <div class="col-sm-2"><label class="form-label small mb-0">Sensor status</label>
            <select class="form-select form-select-sm" name="Status"><?php foreach (Dummy_device_model::STATUSES as $st): ?><option <?= $form['Status'] === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="form-text">Mapped mode needs a mapping (Virtual Sensor Mapping tab). Values outside min … max are refused for default, fallback and manual values.</div>
      </div>
      <div class="card-footer">
        <button class="btn btn-sm btn-primary"><i class="bi bi-save"></i> <?= $form['DummySensorID'] ? 'Save sensor' : 'Add sensor' ?></button>
        <?php if ($form['DummySensorID']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= po_h(po_url('dummy/sensors.php?device=' . $deviceId)) ?>">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
  <div class="col-xl-5">
    <form class="card" method="post">
      <div class="card-header"><strong>Quick add (several sensors)</strong></div>
      <div class="card-body">
        <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="quick">
        <textarea class="form-control form-control-sm font-monospace" name="lines" rows="6" placeholder="Temperature, 25, °C, -10, 60&#10;Water Level, 75, %, 0, 100&#10;Flow Meter, 120, LPM&#10;Energy Meter, 450, kWh"><?= po_h($quick) ?></textarea>
        <div class="form-text">One sensor per line: <code>Name, Default, Unit[, Min, Max, Meter, Line, Parameter, SensorTypeCode]</code>. Nothing is saved if a line is wrong.</div>
      </div>
      <div class="card-footer"><button class="btn btn-sm btn-primary"><i class="bi bi-plus"></i> Add all</button></div>
    </form>
  </div>
</div>
<?php po_layout_end();

<?php
/** 5. Default Value Configuration: edit default / fallback / range / mode of every sensor of a device in one grid. */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$dm = po_app('dummy');
$deviceId = (int) po_get('device');
$device = $deviceId ? $dm->device($deviceId) : null;
$posted = null;

if ($device && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $posted = isset($_POST['rows']) && is_array($_POST['rows']) ? $_POST['rows'] : [];
    try {
        $n = $dm->saveDefaults($deviceId, $posted, po_dummy_user());
        po_flash('success', "Default values of $n sensor(s) saved.");
        po_redirect('dummy/defaults.php?device=' . $deviceId);
    } catch (InvalidArgumentException $e) {
        po_flash('danger', 'Nothing saved. ' . $e->getMessage());
    }
}
$sensors = $device ? po_app('dummy_readings')->sensorsResolved($deviceId) : [];
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('defaults', $deviceId);
po_dummy_device_picker($dm->devices(), $deviceId, 'defaults.php');
echo po_flash();
if (!$device): ?>
  <div class="text-muted">Choose a dummy device to configure its default values.</div>
<?php po_layout_end(); return; endif; ?>

<form class="card" method="post">
  <div class="card-header d-flex align-items-center"><strong>Default values · <?= po_h($device['DeviceName']) ?></strong> <code class="ms-2"><?= po_h($device['DeviceCode']) ?></code></div>
  <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead><tr><th>Sensor</th><th style="width:110px">Default *</th><th style="width:90px">Unit</th><th style="width:100px">Min</th><th style="width:100px">Max</th>
        <th style="width:190px">Value mode</th><th>Fallback</th><th style="width:100px">Fallback value</th><th class="text-end">Current</th><th>Source</th></tr></thead>
      <tbody>
      <?php if (!$sensors): ?><tr><td colspan="10" class="text-center text-muted py-3">No sensors. <a href="<?= po_h(po_url('dummy/sensors.php?device=' . $deviceId)) ?>">Add sensors</a>.</td></tr><?php endif; ?>
      <?php foreach ($sensors as $s):
          $id = (int) $s['DummySensorID'];
          $v = $posted && isset($posted[$id]) ? array_merge($s, $posted[$id], ['FallbackEnabled' => !empty($posted[$id]['FallbackEnabled'])]) : $s;
          $n = 'rows[' . $id . ']'; ?>
        <tr>
          <td><strong><?= po_h($s['SensorName']) ?></strong><div class="small text-muted"><?= po_h(trim($s['MeterNumber'] . ' ' . $s['LineNumber'] . ' ' . $s['ParameterName'])) ?></div></td>
          <td><input class="form-control form-control-sm" name="<?= $n ?>[DefaultValue]" required inputmode="decimal" value="<?= po_h(po_num_txt($v['DefaultValue'])) ?>"></td>
          <td><input class="form-control form-control-sm" name="<?= $n ?>[Unit]" maxlength="45" value="<?= po_h($v['Unit']) ?>"></td>
          <td><input class="form-control form-control-sm" name="<?= $n ?>[MinimumValue]" inputmode="decimal" value="<?= po_h(po_num_txt($v['MinimumValue'])) ?>"></td>
          <td><input class="form-control form-control-sm" name="<?= $n ?>[MaximumValue]" inputmode="decimal" value="<?= po_h(po_num_txt($v['MaximumValue'])) ?>"></td>
          <td><select class="form-select form-select-sm" name="<?= $n ?>[ValueMode]">
            <option value="DEFAULT" <?= $v['ValueMode'] === 'DEFAULT' ? 'selected' : '' ?>>Default value</option>
            <option value="MANUAL" <?= $v['ValueMode'] === 'MANUAL' ? 'selected' : '' ?>>Manual reading</option>
            <option value="MAPPED" <?= $v['ValueMode'] === 'MAPPED' ? 'selected' : '' ?> <?= $s['MappingID'] ? '' : 'disabled' ?>>Mapped sensor<?= $s['MappingID'] ? '' : ' (no mapping)' ?></option>
          </select></td>
          <td><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" name="<?= $n ?>[FallbackEnabled]" value="1" <?= (int) $v['FallbackEnabled'] ? 'checked' : '' ?>></div></td>
          <td><input class="form-control form-control-sm" name="<?= $n ?>[FallbackValue]" inputmode="decimal" value="<?= po_h(po_num_txt($v['FallbackValue'])) ?>"></td>
          <td class="text-end fw-semibold<?= $s['OutOfRange'] ? ' text-danger' : '' ?>"><?= po_num_txt($s['CurrentValue']) ?> <span class="small text-muted"><?= po_h($s['Unit']) ?></span></td>
          <td><?= po_source_badge($s['ReadingSource'], trim($s['SourceRef'] . ' ' . $s['Reason'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($sensors): ?>
  <div class="card-footer d-flex align-items-center"><button class="btn btn-sm btn-primary"><i class="bi bi-save"></i> Save all</button>
    <span class="small text-muted ms-3">All rows are checked first; nothing is saved when one is wrong.</span></div>
  <?php endif; ?>
</form>
<?php po_layout_end();

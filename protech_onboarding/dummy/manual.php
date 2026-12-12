<?php
/** 6. Manual Reading Update: set a manual value per dummy sensor (logged in the history) or go back to the default. */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$dm = po_app('dummy');
$rs = po_app('dummy_readings');
$deviceId = (int) po_get('device');
$device = $deviceId ? $dm->device($deviceId) : null;

if ($device && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $sid = (int) po_in('sensor');
    try {
        $s = $dm->requireSensor($sid);
        if ((int) $s['DummyDeviceID'] !== $deviceId) {
            throw new InvalidArgumentException('Sensor belongs to another device');
        }
        if (po_in('action') === 'reset') {
            $rs->resetToDefault($sid, po_dummy_user());
            po_flash('success', "{$s['SensorName']}: back to the default value " . po_num_txt($s['DefaultValue']) . '.');
        } else {
            $r = $rs->manualUpdate($sid, po_in('value'), trim((string) po_in('note')), po_dummy_user(), !empty($_POST['use_manual']));
            po_flash('success', "{$s['SensorName']}: manual value " . po_num_txt(po_in('value')) . ' saved' .
                ($r['Source'] === 'MANUAL' ? ' and in use.' : " (the sensor still uses its {$r['Source']} value; tick \"use it\" to switch)."));
        }
        po_redirect('dummy/manual.php?device=' . $deviceId);
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$sensors = $device ? $rs->sensorsResolved($deviceId) : [];
$recent = $device ? po_app('db')->all(
    'SELECT r.ReadingAt, r.Value, r.Source, r.Note, r.CreatedBy, s.SensorName, s.Unit FROM {dummy_readings} r JOIN {dummy_sensors} s ON s.DummySensorID = r.DummySensorID
      WHERE s.DummyDeviceID = ? AND r.CreatedBy NOT LIKE \'snapshot:%\' ORDER BY r.ReadingAt DESC LIMIT 20',
    [$deviceId]
) : [];
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('manual', $deviceId);
po_dummy_device_picker($dm->devices(), $deviceId, 'manual.php');
echo po_flash();
if (!$device): ?>
  <div class="text-muted">Choose a dummy device to update its readings.</div>
<?php po_layout_end(); return; endif; ?>

<div class="card mb-3">
  <div class="card-header"><strong>Manual readings · <?= po_h($device['DeviceName']) ?></strong> <code class="ms-2"><?= po_h($device['DeviceCode']) ?></code></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead><tr><th>Sensor</th><th class="text-end">Current</th><th>Source</th><th>Last updated</th><th class="text-end">Range</th><th style="min-width:420px">New manual value</th><th></th></tr></thead>
      <tbody>
      <?php if (!$sensors): ?><tr><td colspan="7" class="text-center text-muted py-3">No sensors.</td></tr><?php endif; ?>
      <?php foreach ($sensors as $s): $id = (int) $s['DummySensorID']; ?>
        <tr class="<?= $s['Status'] !== 'ACTIVE' ? 'text-muted' : '' ?>">
          <td><strong><?= po_h($s['SensorName']) ?></strong> <span class="small text-muted"><?= po_h($s['ValueMode']) ?> mode</span>
            <?php if ($s['ManualValue'] !== null): ?><div class="small text-muted">last manual <?= po_num_txt($s['ManualValue']) ?> · <?= po_h($s['ManualUpdatedAt']) ?> · <?= po_h($s['ManualUpdatedBy']) ?></div><?php endif; ?></td>
          <td class="text-end fw-semibold<?= $s['OutOfRange'] ? ' text-danger' : '' ?>"><?= po_num_txt($s['CurrentValue']) ?> <span class="small text-muted"><?= po_h($s['Unit']) ?></span></td>
          <td><?= po_source_badge($s['ReadingSource'], trim($s['SourceRef'] . ' ' . $s['Reason'])) ?></td>
          <td class="small text-nowrap"><?= po_h($s['LastUpdated']) ?></td>
          <td class="text-end small text-nowrap"><?= po_num_txt($s['MinimumValue']) ?> … <?= po_num_txt($s['MaximumValue']) ?></td>
          <td>
            <form method="post" class="d-flex gap-1 align-items-center">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="sensor" value="<?= $id ?>">
              <input class="form-control form-control-sm" style="max-width:110px" name="value" required inputmode="decimal" placeholder="Value"
                     <?= $s['MinimumValue'] !== null ? 'data-min="' . po_h($s['MinimumValue']) . '"' : '' ?>>
              <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="Note (optional)">
              <div class="form-check form-check-inline small mb-0 text-nowrap" title="Switch the sensor to MANUAL mode so this value is used">
                <input class="form-check-input" type="checkbox" name="use_manual" value="1" id="um<?= $id ?>" <?= $s['ValueMode'] === 'MAPPED' ? '' : 'checked' ?>>
                <label class="form-check-label" for="um<?= $id ?>">use it</label></div>
              <button class="btn btn-sm btn-primary"><i class="bi bi-check2"></i></button>
            </form>
          </td>
          <td>
            <?php if ($s['ValueMode'] === 'MANUAL'): ?>
            <form method="post" data-confirm="Use the default value <?= po_h(po_num_txt($s['DefaultValue'])) ?> again for <?= po_h($s['SensorName']) ?>?">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="sensor" value="<?= $id ?>"><input type="hidden" name="action" value="reset">
              <button class="btn btn-sm btn-outline-secondary text-nowrap" title="Back to the default value"><i class="bi bi-arrow-counterclockwise"></i> Default</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><strong>Recent manual changes</strong></div>
  <div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Time</th><th>Sensor</th><th class="text-end">Value</th><th>Source</th><th>Note</th><th>By</th></tr></thead>
    <tbody>
    <?php if (!$recent): ?><tr><td colspan="6" class="text-center text-muted py-3">No manual changes yet.</td></tr><?php endif; ?>
    <?php foreach ($recent as $r): ?>
      <tr><td class="small"><?= po_h($r['ReadingAt']) ?></td><td><?= po_h($r['SensorName']) ?></td><td class="text-end"><?= po_num_txt($r['Value']) ?> <span class="small text-muted"><?= po_h($r['Unit']) ?></span></td>
        <td><?= po_source_badge($r['Source']) ?></td><td class="small"><?= po_h($r['Note']) ?></td><td class="small"><?= po_h($r['CreatedBy']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>
<?php po_layout_end();

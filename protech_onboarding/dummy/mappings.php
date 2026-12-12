<?php
/** 4. Virtual Sensor Mapping: source sensor (dummy or real) -> dummy sensor, with enable/disable and live preview. */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$mp = po_app('mappings');
$db = po_app('db');
$blank = ['MappingID' => '', 'TargetSensorID' => (int) po_get('target') ?: '', 'SourceKind' => 'ACTUAL', 'SourceSensorID' => '', 'Method' => 'DIRECT',
    'Multiplier' => 1, 'ValueOffset' => 0, 'ClampToRange' => 0, 'StaleMinutes' => (int) po_config('dummy.default_stale_minutes', 120), 'IsEnabled' => 1];
$form = $blank;
if ($editId = (int) po_get('edit')) {
    $m = $mp->find($editId);
    if ($m) {
        $form = array_intersect_key($m, $blank);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $action = po_in('action');
    try {
        if ($action === 'delete') {
            $m = $mp->delete((int) po_in('id'));
            po_flash('success', 'Mapping removed; the sensor uses its default value again.');
        } elseif ($action === 'toggle') {
            $mp->setEnabled((int) po_in('id'), (bool) po_in('on'));
            po_flash('success', 'Mapping ' . (po_in('on') ? 'enabled.' : 'disabled; the sensor uses its fallback value when enabled, otherwise shows UNAVAILABLE.'));
        } else {
            $form = array_merge($blank, array_intersect_key($_POST, $blank), ['ClampToRange' => !empty($_POST['ClampToRange']) ? 1 : 0, 'IsEnabled' => !empty($_POST['IsEnabled']) ? 1 : 0]);
            $mp->save($form, po_dummy_user());
            po_flash('success', 'Mapping saved; the target sensor now uses the mapped value.');
        }
        po_redirect('dummy/mappings.php');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    } catch (DomainException $e) {
        po_flash('danger', $e->getMessage());
    }
}

// Where the current ACTUAL source sits (to pre-fill store / device pickers).
$srcStore = '';
$srcDevice = '';
if ($form['SourceKind'] === 'ACTUAL' && $form['SourceSensorID']) {
    $r = $db->row('SELECT s.DeviceID, d.VendorStoreCodeID FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID WHERE s.DeviceProtechSensorID = ?', [(int) $form['SourceSensorID']]);
    if ($r) {
        $srcStore = $r['VendorStoreCodeID'];
        $srcDevice = $r['DeviceID'];
    }
}
$rows = $mp->all();
$dummySensors = po_app('dummy')->sensors();
$dummyDevices = po_app('dummy')->devices();
$init = [
    'page' => 'mappings', 'form' => $form, 'srcStore' => $srcStore, 'srcDevice' => $srcDevice,
    'stores' => po_app('onboarding')->stores(),
    'dummySensors' => array_map(function ($s) {
        return ['id' => (int) $s['DummySensorID'], 'device' => (int) $s['DummyDeviceID'], 'label' => $s['DeviceName'] . ' (' . $s['DeviceCode'] . ') · ' . $s['SensorName'] . ($s['Unit'] ? ' [' . $s['Unit'] . ']' : '')];
    }, $dummySensors),
    'dummyDevices' => array_map(function ($d) { return ['id' => (int) $d['DummyDeviceID'], 'label' => $d['DeviceName'] . ' (' . $d['DeviceCode'] . ')']; }, $dummyDevices),
];
po_layout_start('Dummy Device Management', 'dummy', ['js' => ['dummy.js']]);
po_dummy_tabs('mappings');
echo po_flash();
?>
<script>window.PO_INIT = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

<div class="card mb-3">
  <div class="card-header"><strong>Virtual sensor mappings</strong> <span class="small text-muted ms-2">source sensor → destination dummy sensor</span></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 align-middle">
      <thead><tr><th>Destination (dummy)</th><th>Source</th><th>Method</th><th class="text-end">Stale after</th><th class="text-end">Current</th><th>Source now</th><th>Enabled</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-3">No mappings yet.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): $cur = po_app('dummy_readings')->resolve($r['TargetSensorID']); ?>
        <tr class="<?= (int) $r['IsEnabled'] ? '' : 'text-muted' ?>">
          <td><strong><?= po_h($r['TargetName']) ?></strong> <span class="small text-muted">D<?= (int) $r['TargetSensorID'] ?></span>
            <div class="small text-muted"><?= po_h($r['TargetDevice'] . ' · ' . $r['TargetDeviceCode']) ?><?= $r['TargetMode'] !== 'MAPPED' ? ' · <span class="text-warning">mode ' . po_h($r['TargetMode']) . ' (mapping not used)</span>' : '' ?></div></td>
          <td class="small"><span class="badge <?= $r['SourceKind'] === 'ACTUAL' ? 'text-bg-success' : 'text-bg-dark' ?>"><?= $r['SourceKind'] ?></span> <?= po_h($r['SourceLabel']) ?></td>
          <td class="small"><?= po_h($r['Method']) ?><?php if ($r['Method'] === 'TRANSFORM'): ?><div class="text-muted">× <?= po_num_txt($r['Multiplier']) ?> + <?= po_num_txt($r['ValueOffset']) ?><?= (int) $r['ClampToRange'] ? ', clamped' : '' ?></div><?php endif; ?></td>
          <td class="text-end small"><?= $r['SourceKind'] === 'ACTUAL' ? (int) $r['StaleMinutes'] . ' min' : '–' ?></td>
          <td class="text-end fw-semibold"><?= po_num_txt($cur['Value']) ?> <span class="small text-muted"><?= po_h($r['TargetUnit']) ?></span></td>
          <td><?= po_source_badge($cur['Source'], trim($cur['SourceRef'] . ' ' . $cur['Reason'])) ?><?php if ($cur['Reason']): ?><div class="small text-muted"><?= po_h($cur['Reason']) ?></div><?php endif; ?></td>
          <td><form method="post"><input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= (int) $r['MappingID'] ?>"><input type="hidden" name="on" value="<?= (int) $r['IsEnabled'] ? 0 : 1 ?>">
            <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" <?= (int) $r['IsEnabled'] ? 'checked' : '' ?> onchange="this.form.submit()" title="Enable / disable"></div></form></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-primary" href="<?= po_h(po_url('dummy/mappings.php?edit=' . (int) $r['MappingID'])) ?>#mapForm"><i class="bi bi-pencil"></i></a>
            <form method="post" class="d-inline" data-confirm="Remove the mapping of <?= po_h($r['TargetName']) ?>? The sensor goes back to its default value.">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $r['MappingID'] ?>">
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
    <form class="card" method="post" id="mapForm" action="<?= po_h(po_url('dummy/mappings.php')) ?>">
      <div class="card-header"><strong><?= $form['MappingID'] ? 'Edit mapping' : 'Add mapping' ?></strong></div>
      <div class="card-body">
        <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="action" value="save">
        <div class="row g-2">
          <div class="col-12"><label class="form-label small mb-0">Destination dummy sensor *</label>
            <select class="form-select form-select-sm" name="TargetSensorID" id="mTarget" required></select></div>
          <div class="col-sm-3"><label class="form-label small mb-0">Source type *</label>
            <select class="form-select form-select-sm" name="SourceKind" id="mKind">
              <option value="ACTUAL">Existing onboarded sensor</option><option value="DUMMY">Another dummy sensor</option></select></div>
          <div class="col-sm-3 src-actual"><label class="form-label small mb-0">Store</label><select class="form-select form-select-sm" id="mStore"></select></div>
          <div class="col-sm-6 src-actual"><label class="form-label small mb-0">Device</label><select class="form-select form-select-sm" id="mDevice"></select></div>
          <div class="col-sm-9"><label class="form-label small mb-0">Source sensor *</label>
            <select class="form-select form-select-sm" name="SourceSensorID" id="mSource" required></select></div>
          <div class="col-sm-4"><label class="form-label small mb-0">Method</label>
            <select class="form-select form-select-sm" name="Method" id="mMethod">
              <option value="DIRECT">Direct value mapping</option><option value="TRANSFORM">Value transformation</option></select></div>
          <div class="col-4 col-sm-2 tf"><label class="form-label small mb-0">× Multiplier</label><input class="form-control form-control-sm" name="Multiplier" id="mMult" inputmode="decimal"></div>
          <div class="col-4 col-sm-2 tf"><label class="form-label small mb-0">+ Offset</label><input class="form-control form-control-sm" name="ValueOffset" id="mOff" inputmode="decimal"></div>
          <div class="col-4 col-sm-4 tf d-flex align-items-end"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="ClampToRange" value="1" id="mClamp">
            <label class="form-check-label small" for="mClamp">Clamp to sensor min / max</label></div></div>
          <div class="col-sm-4 src-actual"><label class="form-label small mb-0">Unavailable when older than (min)</label>
            <input class="form-control form-control-sm" name="StaleMinutes" id="mStale" type="number" min="1" max="525600"></div>
          <div class="col-sm-4 d-flex align-items-end"><div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="IsEnabled" value="1" id="mOn">
            <label class="form-check-label small" for="mOn">Mapping enabled</label></div></div>
        </div>
        <div class="alert alert-light border small mt-3 mb-0" id="mPreview">Choose a destination and a source to see the resulting value.</div>
      </div>
      <div class="card-footer">
        <button class="btn btn-sm btn-primary"><i class="bi bi-save"></i> Save mapping</button>
        <?php if ($form['MappingID']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= po_h(po_url('dummy/mappings.php')) ?>">Cancel</a><?php endif; ?>
        <span class="small text-muted ms-2">Circular mappings (A → B → A) are refused.</span>
      </div>
    </form>
  </div>
  <div class="col-xl-5">
    <div class="card">
      <div class="card-header"><strong>Map a whole device</strong></div>
      <div class="card-body">
        <div class="small text-muted mb-2">Maps every sensor of a dummy device to the sensor of a source device with the same name and line (direct mapping, enabled).</div>
        <div class="row g-2">
          <div class="col-12"><label class="form-label small mb-0">Dummy device (destination)</label><select class="form-select form-select-sm" id="bTarget"></select></div>
          <div class="col-sm-5"><label class="form-label small mb-0">Source type</label>
            <select class="form-select form-select-sm" id="bKind"><option value="ACTUAL">Onboarded device</option><option value="DUMMY">Dummy device</option></select></div>
          <div class="col-sm-7 bsrc-actual"><label class="form-label small mb-0">Store</label><select class="form-select form-select-sm" id="bStore"></select></div>
          <div class="col-12"><label class="form-label small mb-0">Source device</label><select class="form-select form-select-sm" id="bSource"></select></div>
        </div>
        <div class="mt-2 small" id="bResult"></div>
      </div>
      <div class="card-footer d-flex gap-1">
        <button class="btn btn-sm btn-outline-primary" id="bPreview" type="button"><i class="bi bi-eye"></i> Preview</button>
        <button class="btn btn-sm btn-primary" id="bApply" type="button" disabled><i class="bi bi-check2-all"></i> Apply</button>
      </div>
    </div>
  </div>
</div>
<?php po_layout_end();

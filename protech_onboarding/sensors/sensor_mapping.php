<?php
/**
 * Edit sensor mapping / configuration for one or many sensors (?ids[]=1&ids[]=2 or ?id=1).
 * Single sensor: every field is saved. Several: only fields ticked "change" are saved.
 */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$model = po_app('sensors');
$ids = array_values(array_filter(array_map('intval', (array) (isset($_REQUEST['ids']) ? $_REQUEST['ids'] : [po_get('id')]))));
if (!$ids) {
    po_flash('warning', 'Select at least one sensor.');
    po_redirect('sensors/');
}
$ids = array_slice($ids, 0, 2000);
$fields = ['SensorTypeID', 'UomName', 'Multiplier', 'MinThreshold', 'MaxThreshold', 'ExcludeFromDaily', 'IsActive'];
$single = count($ids) === 1;
$first = $model->find($ids[0]);
if (!$first) {
    po_flash('warning', 'Sensor not found.');
    po_redirect('sensors/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $in = [];
    foreach ($fields as $k) {
        if ($single || !empty($_POST['apply'][$k])) {
            $in[$k] = in_array($k, ['ExcludeFromDaily', 'IsActive'], true) ? !empty($_POST[$k]) : (isset($_POST[$k]) ? $_POST[$k] : '');
        }
    }
    try {
        $n = $model->updateMapping($ids, $in, Auth::userId());
        po_flash('success', 'Saved ' . count($in) . ' field(s) on ' . count($ids) . ' sensor(s)' . ($n < count($ids) ? ' (' . $n . ' changed)' : '') . '.');
        po_redirect($single ? 'sensors/sensor_details.php?id=' . $ids[0] : 'sensors/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}

$types = $model->types();
$v = $single ? $first : ['SensorTypeID' => '', 'UomName' => '', 'Multiplier' => 1, 'MinThreshold' => 0, 'MaxThreshold' => 0, 'ExcludeFromDaily' => 0, 'IsActive' => 1];
$apply = function ($k) use ($single) {
    return $single ? '' : '<input class="form-check-input me-1" type="checkbox" name="apply[' . $k . ']" value="1" title="Change this field on all selected sensors">';
};
$title = $single ? 'Sensor mapping · ' . $first['SensorName'] : 'Sensor mapping · ' . count($ids) . ' sensors';
po_layout_start($title, 'sensors');
?>
<?= po_flash() ?>
<form class="card" method="post" style="max-width:760px">
  <div class="card-header"><strong><?= po_h($title) ?></strong>
    <?php if ($single): ?><div class="small text-muted"><?= po_h($first['StoreCode'] . ' · ' . $first['DeviceCode'] . ' · ' . $first['LocationName'] . ' · ' . $first['MeterSerial'] . ' / ' . $first['LineName'] . ' · ' . $first['SensorName']) ?></div>
    <?php else: ?><div class="small text-muted">Tick the fields to change on all selected sensors; other fields stay as they are.</div><?php endif; ?>
  </div>
  <div class="card-body">
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <?php foreach ($ids as $i): ?><input type="hidden" name="ids[]" value="<?= (int) $i ?>"><?php endforeach; ?>
    <div class="row g-3">
      <div class="col-sm-6"><label class="form-label small mb-0"><?= $apply('SensorTypeID') ?>Sensor type</label>
        <select class="form-select" name="SensorTypeID"><option value="">— not set —</option>
          <?php foreach ($types as $t): ?><option value="<?= (int) $t['SensorTypeID'] ?>" <?= (string) $v['SensorTypeID'] === (string) $t['SensorTypeID'] ? 'selected' : '' ?>><?= po_h($t['SensorType'] . ' · ' . $t['AggregationMode']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-sm-6"><label class="form-label small mb-0"><?= $apply('UomName') ?>UOM</label>
        <input class="form-control" name="UomName" maxlength="45" value="<?= po_h($v['UomName']) ?>"></div>
      <div class="col-sm-4"><label class="form-label small mb-0"><?= $apply('Multiplier') ?>Multiplier</label>
        <input class="form-control" name="Multiplier" type="number" step="any" value="<?= po_h((float) $v['Multiplier']) ?>"></div>
      <div class="col-sm-2"><label class="form-label small mb-0"><?= $apply('MinThreshold') ?>Min</label>
        <input class="form-control" name="MinThreshold" type="number" step="any" value="<?= po_h((float) $v['MinThreshold']) ?>"></div>
      <div class="col-sm-2"><label class="form-label small mb-0"><?= $apply('MaxThreshold') ?>Max</label>
        <input class="form-control" name="MaxThreshold" type="number" step="any" value="<?= po_h((float) $v['MaxThreshold']) ?>"></div>
      <div class="col-sm-6"><?= $apply('IsActive') ?><div class="form-check form-switch d-inline-block">
        <input class="form-check-input" type="checkbox" name="IsActive" value="1" id="act" <?= $v['IsActive'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="act">Active (readings are synced)</label></div></div>
      <div class="col-sm-6"><?= $apply('ExcludeFromDaily') ?><div class="form-check form-switch d-inline-block">
        <input class="form-check-input" type="checkbox" name="ExcludeFromDaily" value="1" id="exc" <?= $v['ExcludeFromDaily'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="exc">Exclude from daily summary</label></div></div>
    </div>
    <p class="small text-muted mt-3 mb-0">Thresholds: 0 means "not set" (as in the NIFT BMS). The multiplier and UOM are stored for display and reports; synced readings are kept exactly as Protech sends them.</p>
  </div>
  <div class="card-footer">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
    <a class="btn btn-outline-secondary" href="<?= po_h(po_url($single ? 'sensors/sensor_details.php?id=' . $ids[0] : 'sensors/')) ?>">Cancel</a>
  </div>
</form>
<?php po_layout_end();

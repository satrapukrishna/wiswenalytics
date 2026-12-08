<?php
/** Add / edit a sensor type (?id= to edit). */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$model = po_app('sensors');
$id = (int) po_get('id');
$row = ['SensorTypeCode' => '', 'SensorType' => '', 'AggregationMode' => 'LEVEL', 'IsCumulative' => 0, 'IsActive' => 1];
if ($id) {
    $found = $model->type($id);
    if (!$found) {
        po_flash('warning', 'Sensor type not found.');
        po_redirect('device_types/');
    }
    $row = $found;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row), ['IsActive' => !empty($_POST['IsActive']), 'IsCumulative' => !empty($_POST['IsCumulative'])]);
    try {
        $model->saveType($_POST, Auth::userId(), $id ?: null);
        po_flash('success', 'Sensor type saved.');
        po_redirect('device_types/#sensor-types');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$title = $id ? 'Edit sensor type ' . $row['SensorTypeCode'] : 'Add sensor type';
po_layout_start($title, 'device_types');
?>
<?= po_flash() ?>
<form class="card" method="post" style="max-width:640px">
  <div class="card-header"><strong><?= po_h($title) ?></strong></div>
  <div class="card-body">
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <div class="row g-2">
      <div class="col-sm-5"><label class="form-label small mb-0">Code *</label>
        <input class="form-control" name="SensorTypeCode" required maxlength="50" pattern="[A-Za-z0-9_]{1,50}" value="<?= po_h($row['SensorTypeCode']) ?>"></div>
      <div class="col-sm-7"><label class="form-label small mb-0">Name *</label>
        <input class="form-control" name="SensorType" required maxlength="255" value="<?= po_h($row['SensorType']) ?>"></div>
      <div class="col-sm-5"><label class="form-label small mb-0">Daily aggregation *</label>
        <select class="form-select" name="AggregationMode">
          <?php foreach (['SUM' => 'SUM – consumption (kWh, run hours, flow)', 'LEVEL' => 'LEVEL – min / max / latest', 'STATUS' => 'STATUS – 0/1 on/off time'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= $row['AggregationMode'] === $k ? 'selected' : '' ?>><?= po_h($v) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-sm-7 d-flex flex-column justify-content-end">
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="IsCumulative" value="1" id="cum" <?= $row['IsCumulative'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="cum">Cumulative counter</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="IsActive" value="1" id="act" <?= $row['IsActive'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="act">Active</label></div>
      </div>
    </div>
  </div>
  <div class="card-footer">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
    <a class="btn btn-outline-secondary" href="<?= po_h(po_url('device_types/#sensor-types')) ?>">Cancel</a>
  </div>
</form>
<?php po_layout_end();

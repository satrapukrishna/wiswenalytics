<?php
/** Shared add/edit form of a dummy device. Expects $row, $title. */
defined('PO_ROOT') || exit;
$cats = po_app('categories')->all();
$types = po_app('device_types')->all();
$storeList = array_unique(array_merge(array_column(po_app('onboarding')->stores(), 'StoreCode'), po_app('dummy')->storeCodes()));
sort($storeList);
?>
<?= po_flash() ?>
<form class="card" method="post" style="max-width:760px">
  <div class="card-header d-flex align-items-center"><strong><?= po_h($title) ?></strong>
    <?php if (!empty($row['DeviceCode'])): ?><code class="ms-2"><?= po_h($row['DeviceCode']) ?></code><?php endif; ?></div>
  <div class="card-body">
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <div class="row g-2">
      <div class="col-sm-4"><label class="form-label small mb-0">Store code *</label>
        <input class="form-control" name="StoreCode" required maxlength="50" pattern="[A-Za-z0-9_\-]{1,50}" list="storeCodes" value="<?= po_h($row['StoreCode']) ?>">
        <datalist id="storeCodes"><?php foreach ($storeList as $s): ?><option value="<?= po_h($s) ?>"><?php endforeach; ?></datalist>
        <div class="form-text">An existing Protech store, or any code (e.g. DEMO1).</div></div>
      <div class="col-sm-8"><label class="form-label small mb-0">Device name *</label>
        <input class="form-control" name="DeviceName" required maxlength="255" value="<?= po_h($row['DeviceName']) ?>"></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Device station ID</label>
        <input class="form-control" name="StationId" maxlength="50" value="<?= po_h($row['StationId']) ?>"></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Category *</label>
        <select class="form-select" name="CategoryID" id="fCat" required><option value="">Choose…</option>
          <?php foreach ($cats as $c): ?><option value="<?= (int) $c['CategoryID'] ?>" <?= (string) $row['CategoryID'] === (string) $c['CategoryID'] ? 'selected' : '' ?>><?= po_h($c['CategoryName']) ?><?= $c['IsActive'] ? '' : ' (inactive)' ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Device type *</label>
        <select class="form-select" name="DeviceTypeID" id="fType" required><option value="">Choose…</option>
          <?php foreach ($types as $t): ?><option value="<?= (int) $t['DeviceTypeID'] ?>" data-cat="<?= (int) $t['CategoryID'] ?>" <?= (string) $row['DeviceTypeID'] === (string) $t['DeviceTypeID'] ? 'selected' : '' ?>><?= po_h($t['DeviceType']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-12"><label class="form-label small mb-0">Device description</label>
        <textarea class="form-control" name="Description" rows="2" maxlength="2000"><?= po_h($row['Description']) ?></textarea></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Device status</label>
        <select class="form-select" name="Status"><?php foreach (Dummy_device_model::STATUSES as $s): ?><option <?= $row['Status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-8 d-flex align-items-end"><div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" checked disabled id="isDummy">
        <label class="form-check-label" for="isDummy">Dummy device indicator <span class="badge text-bg-dark">DUMMY</span>
          <span class="text-muted small">always on: simulated, never sent to Protech</span></label></div></div>
    </div>
  </div>
  <div class="card-footer">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
    <a class="btn btn-outline-secondary" href="<?= po_h(po_url('dummy/')) ?>">Cancel</a>
  </div>
</form>
<script>
(function () {
  var cat = document.getElementById('fCat'), type = document.getElementById('fType');
  function filter() {
    Array.prototype.forEach.call(type.options, function (o) { if (o.value) o.hidden = !!cat.value && o.dataset.cat !== cat.value; });
    if (type.selectedOptions[0] && type.selectedOptions[0].hidden) type.value = '';
  }
  cat.onchange = filter; filter();
})();
</script>

<?php
/** Shared add/edit form. Expects $row, $title, $cats. */
defined('PO_ROOT') || exit;
?>
<?= po_flash() ?>
<form class="card" method="post" style="max-width:640px">
  <div class="card-header"><strong><?= po_h($title) ?></strong></div>
  <div class="card-body">
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <div class="row g-2">
      <div class="col-sm-6"><label class="form-label small mb-0">Category *</label>
        <select class="form-select" name="CategoryID" required><option value="">Choose…</option>
          <?php foreach ($cats as $c): ?>
            <option value="<?= (int) $c['CategoryID'] ?>" <?= (int) $c['CategoryID'] === (int) $row['CategoryID'] ? 'selected' : '' ?>><?= po_h($c['CategoryName']) ?><?= $c['IsActive'] ? '' : ' (inactive)' ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="col-sm-6"><label class="form-label small mb-0">Code * <span class="text-muted">(device code prefix)</span></label>
        <input class="form-control" name="DeviceTypeCode" required maxlength="20" pattern="[A-Za-z0-9]{1,20}" value="<?= po_h($row['DeviceTypeCode']) ?>"></div>
      <div class="col-12"><label class="form-label small mb-0">Name *</label>
        <input class="form-control" name="DeviceType" required maxlength="255" value="<?= po_h($row['DeviceType']) ?>"></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Display order</label>
        <input class="form-control" type="number" name="DisplayOrder" value="<?= (int) $row['DisplayOrder'] ?>"></div>
      <div class="col-sm-8 d-flex align-items-end"><div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" name="IsActive" value="1" id="act" <?= $row['IsActive'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="act">Active <span class="text-muted small">(inactive types cannot be chosen when onboarding)</span></label></div></div>
    </div>
  </div>
  <div class="card-footer">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
    <a class="btn btn-outline-secondary" href="<?= po_h(po_url('device_types/')) ?>">Cancel</a>
  </div>
</form>

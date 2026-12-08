<?php
/** Shared add/edit form. Expects $row (array) and $title. */
defined('PO_ROOT') || exit;
?>
<?= po_flash() ?>
<form class="card" method="post" style="max-width:640px">
  <div class="card-header"><strong><?= po_h($title) ?></strong></div>
  <div class="card-body">
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <div class="row g-2">
      <div class="col-sm-4"><label class="form-label small mb-0">Code *</label>
        <input class="form-control" name="CategoryCode" required maxlength="30" pattern="[A-Za-z0-9_]{1,30}" value="<?= po_h($row['CategoryCode']) ?>"></div>
      <div class="col-sm-8"><label class="form-label small mb-0">Name *</label>
        <input class="form-control" name="CategoryName" required maxlength="100" value="<?= po_h($row['CategoryName']) ?>"></div>
      <div class="col-12"><label class="form-label small mb-0">Description</label>
        <input class="form-control" name="Description" maxlength="255" value="<?= po_h($row['Description']) ?>"></div>
      <div class="col-sm-4"><label class="form-label small mb-0">Display order</label>
        <input class="form-control" type="number" name="DisplayOrder" value="<?= (int) $row['DisplayOrder'] ?>"></div>
      <div class="col-sm-8 d-flex align-items-end"><div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" name="IsActive" value="1" id="act" <?= $row['IsActive'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="act">Active</label></div></div>
    </div>
  </div>
  <div class="card-footer">
    <button class="btn btn-primary"><i class="bi bi-save"></i> Save</button>
    <a class="btn btn-outline-secondary" href="<?= po_h(po_url('categories/')) ?>">Cancel</a>
  </div>
</form>

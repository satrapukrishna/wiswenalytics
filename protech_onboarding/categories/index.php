<?php
require __DIR__ . '/../core/bootstrap.php';
$rows = po_app('categories')->all();
po_layout_start('Categories', 'categories');
?>
<?= po_flash() ?>
<div class="card">
  <div class="card-header d-flex align-items-center"><strong>Device categories</strong>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= po_h(po_url('categories/add.php')) ?>"><i class="bi bi-plus"></i> Add category</a></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>Order</th><th>Code</th><th>Name</th><th>Description</th><th class="text-end">Device types</th><th class="text-end">Devices</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-3">No categories. Import database/seed.sql or add one.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><?= (int) $r['DisplayOrder'] ?></td><td><code><?= po_h($r['CategoryCode']) ?></code></td><td><?= po_h($r['CategoryName']) ?></td>
          <td class="small text-muted"><?= po_h($r['Description']) ?></td>
          <td class="text-end"><a href="<?= po_h(po_url('device_types/?category=' . (int) $r['CategoryID'])) ?>"><?= (int) $r['TypeCount'] ?></a></td>
          <td class="text-end"><?= (int) $r['DeviceCount'] ?></td><td><?= po_active_badge($r['IsActive']) ?></td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-primary" href="<?= po_h(po_url('categories/edit.php?id=' . (int) $r['CategoryID'])) ?>"><i class="bi bi-pencil"></i></a>
            <form method="post" action="<?= po_h(po_url('categories/delete.php')) ?>" class="d-inline" data-confirm="Delete category <?= po_h($r['CategoryName']) ?>?">
              <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>"><input type="hidden" name="id" value="<?= (int) $r['CategoryID'] ?>">
              <button class="btn btn-sm btn-outline-danger" <?= $r['TypeCount'] ? 'disabled title="In use by device types - deactivate instead"' : '' ?>><i class="bi bi-trash"></i></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

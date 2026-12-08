<?php
require __DIR__ . '/../core/bootstrap.php';
// Pending schema migrations: the code expects a newer database structure than installed.
try {
    $poPending = count((new Migrator(po_app('db')))->pending());
} catch (Throwable $e) {
    $poPending = 0;
}
po_layout_start('Dashboard', 'dashboard', ['js' => ['dashboard.js']]);
?>
<?= po_flash() ?>
<?php if ($poPending): ?>
<div class="alert alert-warning d-flex align-items-center gap-2">
  <i class="bi bi-database-exclamation"></i>
  <div><strong><?= (int) $poPending ?> database migration(s) pending.</strong> Back up, then run
    <code>php database/migrate.php up</code> on the server. <a href="<?= po_h(po_url('system/')) ?>">Details</a></div>
</div>
<?php endif; ?>
<div class="row g-3 mb-3" id="kpis">
  <?php foreach ([['Stores', 'shop'], ['Devices', 'hdd-network'], ['Sensors', 'broadcast'], ['Online', 'wifi'], ['ReadingsToday', 'database'], ['Cron', 'clock-history']] as $k): ?>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card po-kpi h-100"><div class="card-body">
      <div class="kpi-label"><i class="bi bi-<?= $k[1] ?>"></i> <?= po_h($k[0] === 'ReadingsToday' ? 'Readings today' : ($k[0] === 'Online' ? 'Sensors online' : $k[0])) ?></div>
      <div class="kpi-value" id="kpi<?= $k[0] ?>">–</div>
      <div class="small text-muted" id="kpi<?= $k[0] ?>Sub"></div>
    </div></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="card mb-3">
  <div class="card-header d-flex align-items-center">
    <strong>Store codes</strong>
    <a class="btn btn-sm btn-primary ms-auto" href="<?= po_h(po_url('onboarding/')) ?>"><i class="bi bi-plus-circle"></i> Onboard a store</a>
  </div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0" id="storesTable">
      <thead><tr><th>Store</th><th>Name</th><th class="text-end">Devices</th><th class="text-end">Sensors</th><th>Last reading</th>
        <th>Last sync</th><th>Sync</th><th>Rollup</th><th class="text-end">Actions</th></tr></thead>
      <tbody><tr><td colspan="9" class="text-muted text-center py-3">Loading…</td></tr></tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header d-flex align-items-center">
    <strong>Recent runs</strong>
    <span class="small text-muted ms-2" id="todayTotals"></span>
    <a class="ms-auto small" href="<?= po_h(po_url('dashboard/sync_logs.php')) ?>">All logs →</a>
  </div>
  <div class="table-responsive">
    <table class="table table-sm mb-0" id="runsTable">
      <thead><tr><th>#</th><th>Type</th><th>Store</th><th>Date</th><th>Started</th><th>By</th><th>Status</th>
        <th class="text-end">Fetched</th><th class="text-end">Inserted</th><th class="text-end">Dup</th><th class="text-end">Unreg</th>
        <th class="text-end">Invalid</th><th>Message</th></tr></thead>
      <tbody></tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

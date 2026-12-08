<?php
/** Read-only database status: client prefix, schema version, migration history / pending, compatibility. */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$db = po_app('db');
$m = new Migrator($db);
$files = $m->files();
$hist = $m->history();
$pending = $m->pending();
$check = $m->check();
po_layout_start('Database', 'system');
?>
<?= po_flash() ?>
<div class="row g-3 mb-3">
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><strong>Installation</strong></div>
      <div class="card-body small">
        <dl class="row mb-0">
          <dt class="col-5 text-muted fw-normal">Client</dt><dd class="col-7"><?= po_h(po_config('client.client_name')) ?> <span class="text-muted">(<?= po_h(po_config('client.client_code')) ?>)</span></dd>
          <dt class="col-5 text-muted fw-normal">Table prefix</dt><dd class="col-7"><code><?= po_h($db->prefix()) ?></code></dd>
          <dt class="col-5 text-muted fw-normal">Database</dt><dd class="col-7"><?= po_h($db->dbName()) ?></dd>
          <dt class="col-5 text-muted fw-normal">Server</dt><dd class="col-7"><?= po_h($m->serverVersion()) ?></dd>
          <dt class="col-5 text-muted fw-normal">Schema version</dt>
          <dd class="col-7"><strong><?= (int) $m->schemaVersion() ?></strong> of <?= (int) $m->codeVersion() ?>
            <?= $pending ? '<span class="badge text-bg-warning">' . count($pending) . ' pending</span>' : '<span class="badge text-bg-success">up to date</span>' ?></dd>
        </dl>
      </div>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header"><strong>Compatibility check</strong></div>
      <div class="card-body small">
        <?php foreach ($check['errors'] as $l): ?><div class="text-danger"><i class="bi bi-x-circle"></i> <?= po_h($l) ?></div><?php endforeach; ?>
        <?php foreach ($check['warnings'] as $l): ?><div class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> <?= po_h($l) ?></div><?php endforeach; ?>
        <?php foreach ($check['info'] as $l): ?><div class="text-muted"><i class="bi bi-info-circle"></i> <?= po_h($l) ?></div><?php endforeach; ?>
        <?php if (!$check['errors'] && !$check['warnings']): ?><div class="text-success"><i class="bi bi-check-circle"></i> Compatible</div><?php endif; ?>
        <?php if ($pending): ?>
          <hr><p class="mb-1">Apply pending migrations on the server (command line, with a backup):</p>
          <pre class="bg-light border rounded p-2 mb-0">php database/migrate.php check
php database/migrate.php up --backup-dir=/path/to/backups<?= array_filter($pending, function ($f) { return $f['scope'] === 'shared'; }) ? ' --allow-shared' : '' ?></pre>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header"><strong>Migrations</strong> <span class="small text-muted">· database/migrations/ · scope "shared" = additive change to NIFT newbms_* tables</span></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>Version</th><th>Name</th><th>Scope</th><th>Status</th><th>Applied</th><th>By</th><th class="text-end">ms</th><th>Message</th></tr></thead>
      <tbody>
      <?php foreach ($files as $v => $f): $h = isset($hist[$v]) ? $hist[$v] : null; $st = $h ? $h['Status'] : 'PENDING'; ?>
        <tr>
          <td><?= (int) $v ?></td><td><?= po_h($f['name']) ?><div class="small text-muted"><?= po_h($f['description']) ?></div></td>
          <td><span class="badge text-bg-light border"><?= po_h($f['scope'] ?: '?') ?></span></td>
          <td><span class="badge text-bg-<?= ['SUCCESS' => 'success', 'FAILED' => 'danger', 'SKIPPED' => 'secondary', 'PENDING' => 'warning'][$st] ?>"><?= po_h($st) ?></span>
            <?= $h && $h['Checksum'] !== $f['checksum'] && $st === 'SUCCESS' ? '<span class="badge text-bg-warning" title="File changed after it was applied">edited</span>' : '' ?></td>
          <td class="small text-nowrap"><?= po_h($h ? $h['AppliedAt'] : '') ?></td><td class="small"><?= po_h($h ? $h['AppliedBy'] : '') ?></td>
          <td class="text-end small"><?= $h ? (int) $h['DurationMs'] : '' ?></td>
          <td class="msg small" title="<?= po_h($h ? $h['ErrorMessage'] : $f['error']) ?>"><?= po_h($h ? $h['ErrorMessage'] : $f['error']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($hist as $v => $h): if (isset($files[$v])) continue; ?>
        <tr class="table-danger"><td><?= (int) $v ?></td><td><?= po_h($h['Name']) ?></td><td><?= po_h($h['Scope']) ?></td><td><?= po_h($h['Status']) ?></td>
          <td class="small"><?= po_h($h['AppliedAt']) ?></td><td></td><td></td><td class="small">File missing - database is ahead of the code</td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="card-header"><strong>Configuration export</strong></div>
  <div class="card-body small">
    <p>Downloads categories, device types, sensor types and sensor mapping as JSON (matched by codes, not IDs). Import it on another
      server with <code>php database/config_transfer.php import FILE</code> - a dry run first; <code>--apply</code> adds new items,
      <code>--update-existing</code> also overwrites differing ones. Nothing is ever deleted, and readings are not included.</p>
    <form class="row g-2 align-items-end" method="get" action="<?= po_h(po_url('system/export_config.php')) ?>">
      <?php foreach (Config_transfer::SECTIONS as $s): ?>
        <div class="col-auto form-check ms-2"><input class="form-check-input" type="checkbox" name="sections[]" value="<?= po_h($s) ?>" id="s_<?= po_h($s) ?>" checked>
          <label class="form-check-label" for="s_<?= po_h($s) ?>"><?= po_h(str_replace('_', ' ', $s)) ?></label></div>
      <?php endforeach; ?>
      <div class="col-auto"><input class="form-control form-control-sm" name="store" placeholder="store code (optional)" maxlength="20"></div>
      <div class="col-auto"><button class="btn btn-sm btn-primary"><i class="bi bi-download"></i> Export configuration</button></div>
    </form>
  </div>
</div>
<?php po_layout_end();

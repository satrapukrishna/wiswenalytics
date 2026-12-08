<?php
/** Synchronisation logs: sync/rollup/purge runs (filterable), cron executions, Protech API calls and cron errors. */
require __DIR__ . '/../core/bootstrap.php';

$logs = po_app('logs');
$f = [
    'store'  => po_get('store'),
    'type'   => in_array(po_get('type'), ['SYNC', 'ROLLUP', 'PURGE'], true) ? po_get('type') : null,
    'status' => in_array(po_get('status'), ['RUNNING', 'SUCCESS', 'PARTIAL', 'FAILED', 'SKIPPED'], true) ? po_get('status') : null,
    'cron'   => po_get('cron'),
];
foreach (['from', 'to'] as $k) {
    try {
        $f[$k] = po_date(po_get($k), false) ? po_get($k) : null;
    } catch (InvalidArgumentException $e) {
        $f[$k] = null;
    }
}
$perPage = 50;
$page = max(1, (int) po_get('page', 1));
$total = $logs->count($f);
$runs = $logs->search($f, $perPage, ($page - 1) * $perPage);
$crons = $logs->recentCron(20);
$batches = $logs->recentBatches(25);
$cronlogs = $logs->recentCronlogs(25);
$pages = max(1, (int) ceil($total / $perPage));
$link = function ($p) use ($f) {
    return po_h(po_url('dashboard/sync_logs.php') . '?' . http_build_query(array_filter($f + ['page' => $p])));
};

po_layout_start('Sync Logs', 'logs');
?>
<form class="card card-body mb-3 py-2" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Store</label>
      <input class="form-control form-control-sm" name="store" value="<?= po_h($f['store']) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Type</label>
      <select class="form-select form-select-sm" name="type"><option value="">All</option>
        <?php foreach (['SYNC', 'ROLLUP', 'PURGE'] as $t): ?><option <?= $f['type'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">Status</label>
      <select class="form-select form-select-sm" name="status"><option value="">All</option>
        <?php foreach (['SUCCESS', 'PARTIAL', 'FAILED', 'SKIPPED', 'RUNNING'] as $t): ?><option <?= $f['status'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">From</label>
      <input type="date" class="form-control form-control-sm" name="from" value="<?= po_h($f['from']) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label small mb-0">To</label>
      <input type="date" class="form-control form-control-sm" name="to" value="<?= po_h($f['to']) ?>"></div>
    <div class="col-6 col-md-2 d-flex gap-1">
      <button class="btn btn-sm btn-primary flex-fill"><i class="bi bi-funnel"></i> Filter</button>
      <a class="btn btn-sm btn-outline-secondary" href="<?= po_h(po_url('dashboard/sync_logs.php')) ?>">Reset</a></div>
  </div>
</form>

<div class="card mb-3">
  <div class="card-header"><strong>Runs</strong> <span class="text-muted small"><?= (int) $total ?> found<?= $f['cron'] ? ' · cron run #' . (int) $f['cron'] : '' ?></span></div>
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>#</th><th>Cron</th><th>Type</th><th>Store</th><th>Date</th><th>Started</th><th>Duration</th><th>By</th><th>Status</th>
        <th class="text-end">Fetched</th><th class="text-end">Matched</th><th class="text-end">Inserted</th><th class="text-end">Dup</th>
        <th class="text-end">Unreg</th><th class="text-end">Invalid</th><th class="text-end">Failed</th><th>Message</th></tr></thead>
      <tbody>
      <?php if (!$runs): ?><tr><td colspan="17" class="text-center text-muted py-3">No runs match.</td></tr><?php endif; ?>
      <?php foreach ($runs as $r): ?>
        <tr>
          <td><?= (int) $r['RunID'] ?></td>
          <td><?= $r['CronRunID'] ? '<a href="' . $link(1) . '&amp;cron=' . (int) $r['CronRunID'] . '">' . (int) $r['CronRunID'] . '</a>' : '' ?></td>
          <td><?= po_h($r['RunType']) ?></td><td><?= po_h($r['StoreCode']) ?></td><td><?= po_h($r['QueryDate']) ?></td>
          <td class="small text-nowrap"><?= po_h($r['StartedAt']) ?></td>
          <td class="small"><?= $r['FinishedAt'] ? (strtotime($r['FinishedAt']) - strtotime($r['StartedAt'])) . ' s' : '' ?></td>
          <td class="small"><?= po_h($r['TriggeredBy']) ?></td><td><?= po_badge_status($r['Status']) ?></td>
          <?php foreach (Sync_log_model::COUNT_COLS as $c): ?><td class="text-end"><?= (int) $r[$c] ?></td><?php endforeach; ?>
          <td class="msg small" title="<?= po_h($r['ErrorMessage']) ?>"><?= po_h($r['ErrorMessage']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="card-footer d-flex justify-content-between small">
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <span>
      <?php if ($page > 1): ?><a href="<?= $link($page - 1) ?>">← Newer</a><?php endif; ?>
      <?php if ($page < $pages): ?> · <a href="<?= $link($page + 1) ?>">Older →</a><?php endif; ?>
    </span>
  </div>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-header"><strong>Cron executions</strong>
    <span class="small text-muted">· interval <?= (int) po_config('cron.interval_minutes', 5) ?> min · nightly rollup after <?= po_h(po_config('cron.rollup_time', '01:15')) ?></span></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>#</th><th>Job</th><th>Host / PID</th><th>Started</th><th>Duration</th><th>Status</th><th class="text-end">Stores</th><th class="text-end">Inserted</th><th>Message</th></tr></thead>
      <tbody>
      <?php if (!$crons): ?><tr><td colspan="9" class="text-center text-muted py-3">The cron has not run yet. See README for the crontab / Task Scheduler entry.</td></tr><?php endif; ?>
      <?php foreach ($crons as $c): ?>
        <tr>
          <td><a href="<?= po_h(po_url('dashboard/sync_logs.php?cron=' . (int) $c['CronRunID'])) ?>"><?= (int) $c['CronRunID'] ?></a></td>
          <td><?= po_h($c['JobName']) ?></td><td class="small"><?= po_h($c['Host']) ?> / <?= po_h($c['PID']) ?></td>
          <td class="small text-nowrap"><?= po_h($c['StartedAt']) ?></td>
          <td class="small"><?= $c['FinishedAt'] ? (strtotime($c['FinishedAt']) - strtotime($c['StartedAt'])) . ' s' : '' ?></td>
          <td><?= po_badge_status($c['Status']) ?></td><td class="text-end"><?= (int) $c['StoresProcessed'] ?></td>
          <td class="text-end"><?= (int) $c['Inserted'] ?></td><td class="msg small" title="<?= po_h($c['Message']) ?>"><?= po_h($c['Message']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card mt-3" id="batches">
  <div class="card-header"><strong>Protech API calls</strong>
    <span class="small text-muted">· newbms_api_pull_batches · the BatchID is stored on every reading the call inserted</span></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>Batch</th><th>Store</th><th>Query date</th><th>Started</th><th>Duration</th><th>Status</th><th>HTTP</th><th class="text-end">Records</th><th>Error</th></tr></thead>
      <tbody>
      <?php if (!$batches): ?><tr><td colspan="9" class="text-center text-muted py-3">No Protech calls logged yet.</td></tr><?php endif; ?>
      <?php foreach ($batches as $b): ?>
        <tr>
          <td><?= (int) $b['BatchID'] ?></td><td><?= po_h($b['StoreCode']) ?></td><td><?= po_h($b['QueryDate']) ?></td>
          <td class="small text-nowrap"><?= po_h($b['StartedDate']) ?></td>
          <td class="small"><?= $b['Seconds'] === null ? '' : (int) $b['Seconds'] . ' s' ?></td>
          <td><?= po_badge_status($b['ResponseStatus']) ?></td><td class="small"><?= po_h($b['HTTPStatusCode']) ?></td>
          <td class="text-end"><?= (int) $b['RecordsReceived'] ?></td>
          <td class="msg small" title="<?= po_h($b['ErrorMessage']) ?>"><?= po_h($b['ErrorMessage']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card mt-3" id="cronlogs">
  <div class="card-header"><strong>Error log</strong>
    <span class="small text-muted">· this module's entries in newbms_cronlogs (TaskName <?= po_h(Sync_log_model::CRONLOG_TASK) ?>:*)</span></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>#</th><th>Logged</th><th>Task</th><th>Message</th></tr></thead>
      <tbody>
      <?php if (!$cronlogs): ?><tr><td colspan="4" class="text-center text-muted py-3">No errors logged.</td></tr><?php endif; ?>
      <?php foreach ($cronlogs as $l): ?>
        <tr><td><?= (int) $l['CronLogID'] ?></td><td class="small text-nowrap"><?= po_h($l['LoggedTime']) ?></td>
          <td class="small"><?= po_h($l['TaskName']) ?></td><td class="msg small" title="<?= po_h($l['ErrorMessage']) ?>"><?= po_h($l['ErrorMessage']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php po_layout_end();

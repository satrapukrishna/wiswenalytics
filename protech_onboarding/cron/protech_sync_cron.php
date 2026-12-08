<?php
/**
 * Protech sync cron. Schedule it EVERY MINUTE; app_config cron.interval_minutes (2 or 5)
 * decides when a run is due, so the interval can change without editing the crontab.
 *
 *   php cron/protech_sync_cron.php                 normal run (interval guard)
 *   php cron/protech_sync_cron.php --force         ignore the interval guard
 *   php cron/protech_sync_cron.php --store=0003 --date=2026-12-07     sync one store/date
 *   php cron/protech_sync_cron.php --rollup=2026-12-07 [--store=0003] daily rollup for a date
 *   URL: cron/protech_sync_cron.php?key=<cron.cron_key>[&force=1]     (only when cron_key is set)
 *
 * Each run: lock -> sync every SyncEnabled store (today; yesterday too just after midnight)
 *           -> once per night after cron.rollup_time: roll up yesterday + purge old raw rows.
 */
require __DIR__ . '/../core/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if ($cli) {
    $opt = getopt('', ['force', 'store:', 'date:', 'rollup:', 'quiet']);
} else {
    $key = (string) po_config('cron.cron_key', '');
    if ($key === '' || !hash_equals($key, (string) po_get('key', ''))) {
        po_json_error('Forbidden', 403);
    }
    $opt = po_get('force') ? ['force' => true] : [];
}
$out = function ($msg) use ($cli, $opt) {
    if ($cli && !isset($opt['quiet'])) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    }
    po_log($msg, 'cron');
};
$finish = function ($code, array $payload) use ($cli) {
    if ($cli) {
        exit($code);
    }
    po_json(['ok' => $code === 0] + $payload, $code === 0 ? 200 : 500);
};

@set_time_limit(0);
$db = po_app('db');
$logs = po_app('logs');
$interval = max(1, (int) po_config('cron.interval_minutes', 5));

// Manual one-off modes (CLI only)
if (isset($opt['rollup']) || isset($opt['store']) || isset($opt['date'])) {
    if (!$cli) {
        $finish(1, ['error' => 'Not allowed via URL']);
    }
    try {
        $store = isset($opt['store']) ? Protech_model::validStoreCode($opt['store']) : null;
        if (isset($opt['rollup'])) {
            $results = po_app('rollup')->rollup(po_date($opt['rollup']), $store, 'CLI');
        } else {
            $results = po_app('sync')->sync($store, isset($opt['date']) ? po_date($opt['date']) : null, 'CLI');
        }
        foreach ($results as $r) {
            $out(sprintf('%s %s %s: %s %s%s', isset($r['type']) ? $r['type'] : 'SYNC', $r['store'], $r['date'], $r['status'],
                json_encode($r['counts']), $r['error'] ? ' - ' . $r['error'] : ''));
        }
        $finish(0, ['results' => $results]);
    } catch (Throwable $e) {
        $out('ERROR ' . $e->getMessage());
        $finish(1, ['error' => $e->getMessage()]);
    }
}

// Interval guard
$last = $logs->lastCron();
if (!isset($opt['force']) && $last && strtotime($last['StartedAt']) > time() - $interval * 60 + 20) {
    $finish(0, ['skipped' => 'interval', 'next' => date('Y-m-d H:i:s', strtotime($last['StartedAt']) + $interval * 60)]);
}
// Overlap guard
if (!$db->lock('protech_cron', 0)) {
    $out('SKIP previous cron run is still running');
    $finish(0, ['skipped' => 'locked']);
}

$cronId = $logs->cronStart();
$stores = [];
$inserted = 0;
$problems = [];
$results = [];
try {
    foreach (po_app('sync')->sync(null, null, 'CRON') as $r) {
        $results[] = $r;
        $stores[$r['store']] = true;
        $inserted += (int) $r['counts']['Inserted'];
        if ($r['status'] !== 'SUCCESS') {
            $problems[] = $r['store'] . ' ' . $r['date'] . ' ' . $r['status'] . ($r['error'] ? ': ' . $r['error'] : '');
        }
        $out(sprintf('SYNC %s %s: %s fetched=%d inserted=%d dup=%d unreg=%d invalid=%d failed=%d', $r['store'], $r['date'], $r['status'],
            $r['counts']['Fetched'], $r['counts']['Inserted'], $r['counts']['Duplicate'], $r['counts']['Unregistered'], $r['counts']['Invalid'], $r['counts']['Failed']));
    }

    // Nightly rollup of yesterday (+ purge), once per day after rollup_time.
    $rollupAt = (string) po_config('cron.rollup_time', '01:15');
    if (date('H:i') >= $rollupAt) {
        $y = new DateTime('yesterday');
        $done = (int) $db->value(
            "SELECT COUNT(*) FROM {sync_runs} WHERE RunType = 'ROLLUP' AND QueryDate = ? AND TriggeredBy = 'CRON' AND StartedAt >= CURDATE()",
            [$y->format('Y-m-d')]
        );
        if (!$done) {
            foreach (po_app('rollup')->rollup($y, null, 'CRON', true) as $r) {
                $results[] = $r;
                if ($r['status'] !== 'SUCCESS' && $r['status'] !== 'SKIPPED') {
                    $problems[] = $r['type'] . ' ' . $r['store'] . ' ' . $r['date'] . ' ' . $r['status'] . ($r['error'] ? ': ' . $r['error'] : '');
                }
                $out(sprintf('%s %s %s: %s %s', $r['type'], $r['store'], $r['date'], $r['status'], json_encode($r['counts'])));
            }
        }
    }
    $status = $problems ? (count($problems) >= max(1, count($results)) ? 'FAILED' : 'PARTIAL') : 'SUCCESS';
    $logs->cronFinish($status, count($stores), $inserted, $problems ? implode("\n", $problems) : null);
    $out("CRON #$cronId $status stores=" . count($stores) . " inserted=$inserted");
    $db->unlock('protech_cron');
    $finish(0, ['cronRunId' => $cronId, 'status' => $status, 'results' => $results]);
} catch (Throwable $e) {
    $logs->cronFinish('FAILED', count($stores), $inserted, get_class($e) . ': ' . $e->getMessage());
    $logs->error('cron', $e->getMessage());
    $out('ERROR ' . $e->getMessage());
    $db->unlock('protech_cron');
    $finish(1, ['error' => $e->getMessage()]);
}

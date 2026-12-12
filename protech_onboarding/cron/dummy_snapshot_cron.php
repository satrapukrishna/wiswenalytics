<?php
/**
 * Dummy / virtual sensor snapshot cron - separate from the Protech sync cron (which it never touches).
 * Schedule it EVERY MINUTE; app_config dummy.snapshot_minutes decides when a snapshot is due.
 *
 *   php cron/dummy_snapshot_cron.php           record the current value of every active dummy sensor (interval guard)
 *   php cron/dummy_snapshot_cron.php --force   ignore the interval guard
 *   php cron/dummy_snapshot_cron.php --quiet   no console output
 *
 * Each run: lock -> snapshot into {dummy_readings} -> delete dummy history older than dummy.retention_days.
 * Only the dummy tables are written.
 */
require __DIR__ . '/../core/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$opt = getopt('', ['force', 'quiet']);
$out = function ($msg) use ($opt) {
    if (!isset($opt['quiet'])) {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    }
    po_log($msg, 'dummy');
};

$db = po_app('db');
$rs = po_app('dummy_readings');
$interval = max(1, (int) po_config('dummy.snapshot_minutes', 5));

try {
    $last = $db->value("SELECT MAX(ReadingAt) FROM {dummy_readings} WHERE CreatedBy = 'snapshot:cron'");
    if (!isset($opt['force']) && $last && strtotime($last) > time() - $interval * 60 + 20) {
        exit(0);
    }
    if (!$db->lock('dummy_snapshot', 0)) {
        $out('SKIP previous dummy snapshot is still running');
        exit(0);
    }
    $r = $rs->snapshot('cron');
    $purged = $rs->purge();
    $db->unlock('dummy_snapshot');
    $out(sprintf('DUMMY SNAPSHOT %s sensors=%d recorded=%d purged=%d', $r['at'], $r['sensors'], $r['inserted'], $purged));
    exit(0);
} catch (Throwable $e) {
    $out('ERROR ' . get_class($e) . ': ' . $e->getMessage());
    exit(1);
}

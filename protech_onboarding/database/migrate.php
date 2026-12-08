<?php
/**
 * Schema migrations for the configured client prefix (structure only - never syncs or copies data).
 *
 *   php database/migrate.php [status]          schema version, code version, applied / pending list
 *   php database/migrate.php check             compatibility check only (exit 1 on errors)
 *   php database/migrate.php up [options]      apply pending migrations
 *        --to=N              stop after version N
 *        --allow-shared      also apply 'shared' migrations (additive changes to NIFT newbms_* tables)
 *        --backup-dir=DIR    dump this prefix's tables with mysqldump first (recommended)
 *        --no-backup         skip the backup (only when you made one yourself)
 *        --dry-run           show what would run
 *   php database/migrate.php sql [--to=N]      print pending .sql migrations rendered for this prefix (for a DBA)
 *
 *   Common: --prefix=abc_  --database=name   (override config/client.php / config/database.php)
 */
require __DIR__ . '/cli_common.php';

list($pos, $opt) = po_cli_args($argv, ['prefix', 'database', 'to', 'allow-shared', 'backup-dir', 'no-backup', 'dry-run']);
$cmd = $pos ? $pos[0] : 'status';
$db = po_cli_db($opt);
$m = new Migrator($db);
$m->setOutput(function ($l) {
    echo $l, "\n";
});
$to = isset($opt['to']) ? (int) $opt['to'] : null;

echo "Database '{$db->dbName()}', table prefix '{$db->prefix()}'\n";

switch ($cmd) {
    case 'status':
        $hist = $m->history();
        $files = $m->files();
        printf("Schema version %d, code version %d%s\n\n", $m->schemaVersion(), $m->codeVersion(), $m->historyExists() ? '' : ' (no history table yet)');
        foreach ($files as $v => $f) {
            $h = isset($hist[$v]) ? $hist[$v] : null;
            printf("  %-8s %-40s %-7s %s\n", $h ? $h['Status'] : 'PENDING', $f['name'], $f['scope'] ?: '?',
                $h ? $h['AppliedAt'] . ' ' . $h['AppliedBy'] . ($h['ErrorMessage'] ? ' - ' . $h['ErrorMessage'] : '') : $f['description']);
        }
        foreach ($hist as $v => $h) {
            if (!isset($files[$v])) {
                printf("  %-8s %-40s %-7s file missing!\n", $h['Status'], $h['Name'], $h['Scope']);
            }
        }
        $p = count($m->pending());
        echo $p ? "\n$p pending. Run: php database/migrate.php check, then up (see README: backup first).\n" : "\nUp to date.\n";
        exit($p ? 1 : 0);

    case 'check':
        exit(po_cli_print_check($m->check()) ? 0 : 1);

    case 'sql':
        echo "-- Pending .sql migrations for prefix '{$db->prefix()}' (PHP migrations must be run with migrate.php up)\n";
        foreach ($m->pending($to) as $v => $f) {
            echo "\n-- {$f['name']} [{$f['scope']}] {$f['description']}\n";
            if ($f['type'] !== 'sql') {
                echo "--   (PHP migration: run php database/migrate.php up)\n";
                continue;
            }
            foreach ($m->sqlStatements($f['file']) as $s) {
                echo $db->sql($s), ";\n";
            }
            echo "INSERT INTO " . $db->table('migrations') . " (Version, Name, Scope, Checksum, Status, AppliedAt, AppliedBy) VALUES ($v, '{$f['name']}', '{$f['scope']}', '{$f['checksum']}', 'SUCCESS', NOW(), 'manual sql');\n";
        }
        exit(0);

    case 'up':
        $c = $m->check();
        if (!po_cli_print_check($c)) {
            echo "\nNothing was applied: fix the errors above first.\n";
            exit(1);
        }
        $pending = $m->pending($to);
        if (!$pending) {
            echo "\nUp to date (schema version {$m->schemaVersion()}).\n";
            exit(0);
        }
        echo "\nPending:\n";
        foreach ($pending as $f) {
            printf("  %-40s %-7s %s\n", $f['name'], $f['scope'], $f['description']);
        }
        echo "\n";
        $dry = isset($opt['dry-run']);
        // The baseline (version 1) only creates missing tables, so it needs no backup; anything else does.
        $needsBackup = !$dry && $m->prefixTables() && array_diff(array_keys($pending), [1]);
        if ($needsBackup && isset($opt['backup-dir'])) {
            try {
                $file = $m->backup(po_cli_dbconfig($opt), $opt['backup-dir']);
                echo "Backup: $file (" . number_format(filesize($file) / 1048576, 1) . " MB)\n\n";
            } catch (Throwable $e) {
                echo "Backup failed: {$e->getMessage()}\nNothing was applied.\n";
                exit(1);
            }
        } elseif ($needsBackup && !isset($opt['no-backup'])) {
            echo "Back up this prefix's tables before applying (restore: mysql -u USER -p {$db->dbName()} < backup.sql):\n\n  "
                . $m->backupCommand(po_cli_dbconfig($opt), 'backup_' . rtrim($db->prefix(), '_') . '_' . date('Ymd_His') . '.sql') . "\n\n"
                . "Then run again with --no-backup, or let this tool do it: --backup-dir=PATH\n";
            exit(1);
        }
        try {
            $r = $m->up(['to' => $to, 'allowShared' => isset($opt['allow-shared']), 'dryRun' => $dry]);
        } catch (Throwable $e) {
            echo "Error: {$e->getMessage()}\n";
            exit(1);
        }
        if ($r['failed']) {
            echo "\nFAILED at {$r['failed']['name']}: {$r['failed']['error']}\n"
                . "Earlier migrations of this run stay applied. Fix the cause and run 'up' again (migrations are re-runnable).\n";
            exit(1);
        }
        printf("\n%s: %d applied, %d skipped. Schema version %d of %d.\n", $dry ? 'Dry run' : 'Done', count($r['applied']), count($r['skipped']),
            $m->schemaVersion(), $m->codeVersion());
        if ($r['skipped']) {
            echo "Skipped migrations change shared NIFT tables (additive only). Apply them with --allow-shared when agreed.\n";
        }
        exit($r['skipped'] ? 1 : 0);

    default:
        fwrite(STDERR, "Unknown command '$cmd'. Use status, check, up or sql.\n");
        exit(2);
}

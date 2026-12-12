<?php
/**
 * First-time install / verification for the configured client prefix.
 *
 *   php database/install.php                 schema (migrations) + seed empty reference tables
 *   php database/install.php --check         only verify (changes nothing; exit 1 when something is missing)
 *   php database/install.php --sql           print the rendered baseline SQL + seed (for phpMyAdmin / a DBA)
 *   php database/install.php --prefix=abc_   use another prefix than config/client.php
 *   php database/install.php --database=x    use another database (same host/user) than config/database.php
 *
 * Step 1 (structure) runs the migrations in database/migrations/:
 *   - fresh prefix (no tables yet): every migration is applied;
 *   - existing tables (e.g. an existing NIFT tenant): only the baseline, which creates missing tables and
 *     verifies the others without altering them. Later migrations are left to database/migrate.php, which
 *     checks compatibility and makes a backup first.
 * Step 2 (data) inserts default reference data only into EMPTY tables - existing client data is never touched.
 */
require __DIR__ . '/cli_common.php';

list(, $opt) = po_cli_args($argv, ['sql', 'check', 'prefix', 'database']);
$prefix = po_cli_prefix($opt);

$seedSql = str_replace('{PREFIX}', $prefix, (string) file_get_contents(__DIR__ . '/seed.sql'));
if (isset($opt['sql'])) {
    echo "-- Protech Device Onboarding - install SQL for table prefix '$prefix'\n";
    echo "-- Generated " . date('Y-m-d H:i:s') . ". Import into an EMPTY schema/prefix; to add to an existing\n";
    echo "-- client use 'php database/install.php' instead (it never seeds non-empty tables).\n";
    echo "-- This is schema version 1 (baseline); apply later migrations with: php database/migrate.php sql\n\n";
    echo str_replace('{PREFIX}', $prefix, (string) file_get_contents(__DIR__ . '/tables.sql')), "\n";
    echo "INSERT INTO `{$prefix}newbms_protech_migrations` (Version, Name, Scope, Checksum, Status, AppliedAt, AppliedBy) VALUES (1, '0001_baseline', 'module', '"
        . sha1(str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/migrations/0001_baseline.php'))) . "', 'SUCCESS', NOW(), 'install sql');\n\n";
    echo $seedSql;
    exit(0);
}

$db = po_cli_db($opt);
$m = new Migrator($db);
$m->setOutput(function ($l) {
    echo $l, "\n";
});
echo "Database '{$db->dbName()}', table prefix '$prefix'\n";

$check = $m->check();
if (!po_cli_print_check($check)) {
    echo "\nNothing was changed.\n";
    exit(1);
}

$existing = $m->prefixTables();
$missing = $m->missingTables();
if (isset($opt['check'])) {
    $missingAll = $m->missingTables(true);
    foreach (Schema::TABLES as $logical => $base) {
        printf("  %-7s %s\n", isset($missingAll[$logical]) ? 'MISSING' : 'ok', $prefix . $base);
    }
    $pending = $m->pending();
    printf("\nSchema version %d of %d.%s\n", $m->schemaVersion(), $m->codeVersion(), $pending ? ' ' . count($pending) . ' migration(s) pending.' : '');
    echo $missing || $pending ? "Run without --check (new install) or php database/migrate.php up (existing).\n" : "All tables present and up to date.\n";
    exit($missing || $pending ? 1 : 0);
}

// ------------------------------------------------------------ 1. structure
$fresh = !$existing;
try {
    $r = $m->up($fresh ? ['allowShared' => true] : ['to' => 1]);
} catch (Throwable $e) {
    echo "Error: {$e->getMessage()}\n";
    exit(1);
}
if ($r['failed']) {
    echo "\nFAILED at {$r['failed']['name']}: {$r['failed']['error']}\n";
    exit(1);
}
$later = $m->pending();
if ($later) {
    echo "\nNote: " . count($later) . " later migration(s) pending for this existing installation - apply them with\n"
        . "      php database/migrate.php check  and  php database/migrate.php up --backup-dir=...\n";
}

// ------------------------------------------------------------ 2. reference data (empty tables only)
$pdo = $db->pdo();
foreach (preg_split('/^-- @seed /m', $seedSql) as $i => $block) {
    if ($i === 0) {
        continue;
    }
    list($logical, $sql) = explode("\n", $block, 2);
    $logical = trim($logical);
    if ((int) $db->value('SELECT COUNT(*) FROM {' . $logical . '}') > 0) {
        printf("  keep    %s (has data)\n", Schema::name($logical, $prefix));
        continue;
    }
    $n = $pdo->exec(trim(rtrim(trim($sql), ';')));
    printf("  seed    %s (%d rows)\n", Schema::name($logical, $prefix), $n);
}
// The module needs a PROTECH vendor row even when the vendors table already had others.
if (!$db->value("SELECT 1 FROM {vendors} WHERE VendorCode = 'PROTECH'")) {
    $db->insert('vendors', ['VendorCode' => 'PROTECH', 'VendorName' => 'Protech', 'APIBaseURL' => 'https://protechservice.in/ClientDataService/', 'AuthType' => 'OAUTH_PASSWORD']);
    echo "  add     PROTECH vendor\n";
}

printf("\nDone: %d baseline table(s) created, %d already present. Schema version %d of %d.\n",
    count($missing), count(Schema::BASELINE_TABLES) - count($missing), $m->schemaVersion(), $m->codeVersion());

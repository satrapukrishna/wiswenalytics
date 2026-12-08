<?php
/** Shared setup for the database/*.php command-line tools. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../core/bootstrap.php';

/**
 * Parse "--name", "--name=value" and positional arguments in any order (PHP's getopt stops at the
 * first positional argument). Unknown options stop the tool.
 * @return array [positional[], options[name => value|true]]
 */
function po_cli_args(array $argv, array $known)
{
    $pos = [];
    $opt = [];
    foreach (array_slice($argv, 1) as $a) {
        if (strncmp($a, '--', 2) === 0) {
            $kv = explode('=', substr($a, 2), 2);
            if (!in_array($kv[0], $known, true)) {
                fwrite(STDERR, "Unknown option --{$kv[0]}
");
                exit(2);
            }
            $opt[$kv[0]] = isset($kv[1]) ? $kv[1] : true;
        } else {
            $pos[] = $a;
        }
    }
    return [$pos, $opt];
}

/** Options --prefix= / --database= override config/client.php and config/database.php for one run. */
function po_cli_prefix(array $opt)
{
    $prefix = isset($opt['prefix']) ? (string) $opt['prefix'] : (string) po_config('client.table_prefix');
    if (!Schema::validPrefix($prefix)) {
        fwrite(STDERR, "Invalid table prefix '$prefix': use letters/digits ending with \"_\", starting with a letter, max 33 characters (e.g. nift_).\n");
        exit(2);
    }
    return $prefix;
}

function po_cli_dbconfig(array $opt)
{
    $cfg = po_config('database');
    if (isset($opt['database'])) {
        $cfg['name'] = (string) $opt['database'];
    }
    return $cfg;
}

function po_cli_db(array $opt)
{
    try {
        return new Database(po_cli_dbconfig($opt), po_cli_prefix($opt));
    } catch (PDOException $e) {
        fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/** Print a check() result; returns true when there are no errors. */
function po_cli_print_check(array $c)
{
    foreach ($c['info'] as $l) {
        echo "  info    $l\n";
    }
    foreach ($c['warnings'] as $l) {
        echo "  WARN    $l\n";
    }
    foreach ($c['errors'] as $l) {
        echo "  ERROR   $l\n";
    }
    if (!$c['errors'] && !$c['warnings']) {
        echo "  ok      compatible\n";
    }
    return !$c['errors'];
}

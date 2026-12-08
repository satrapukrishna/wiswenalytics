<?php
/**
 * Export / import CONFIGURATION between servers or clients (separate from schema migrations;
 * never touches readings, logs or sync data, never deletes anything).
 *
 *   php database/config_transfer.php export [--sections=a,b] [--store=0003] [--out=FILE]   (default: stdout)
 *   php database/config_transfer.php import FILE [--sections=a,b] [--apply] [--update-existing] [--verbose]
 *
 *   Sections: categories, device_types, sensor_types, sensors (default: all)
 *   import without --apply      dry run: reports new / same / different / not found / invalid
 *   --apply                     insert NEW items only (one transaction)
 *   --apply --update-existing   also overwrite DIFFERENT items (the differences are listed)
 *   Common: --prefix=abc_  --database=name
 */
require __DIR__ . '/cli_common.php';

list($pos, $opt) = po_cli_args($argv, ['prefix', 'database', 'sections', 'store', 'out', 'apply', 'update-existing', 'verbose']);
$cmd = isset($pos[0]) ? $pos[0] : '';
$db = po_cli_db($opt);
$ct = new Config_transfer($db);
$sections = isset($opt['sections']) ? array_filter(array_map('trim', explode(',', (string) $opt['sections']))) : Config_transfer::SECTIONS;
if ($bad = array_diff($sections, Config_transfer::SECTIONS)) {
    fwrite(STDERR, 'Unknown section(s): ' . implode(', ', $bad) . '. Use ' . implode(', ', Config_transfer::SECTIONS) . "\n");
    exit(2);
}

if ($cmd === 'export') {
    $json = json_encode($ct->export($sections, isset($opt['store']) ? (string) $opt['store'] : null), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (isset($opt['out'])) {
        file_put_contents((string) $opt['out'], $json . "\n");
        fwrite(STDERR, "Exported to {$opt['out']}\n");
    } else {
        echo $json, "\n";
    }
    exit(0);
}

if ($cmd === 'import') {
    if (empty($pos[1]) || !is_file($pos[1])) {
        fwrite(STDERR, "Usage: php database/config_transfer.php import FILE [--apply] [--update-existing]\n");
        exit(2);
    }
    $apply = isset($opt['apply']);
    $update = isset($opt['update-existing']);
    if ($update && !$apply) {
        fwrite(STDERR, "--update-existing needs --apply\n");
        exit(2);
    }
    try {
        $doc = $ct->parse(file_get_contents($pos[1]));
        $m = $doc['meta'];
        echo "Database '{$db->dbName()}', table prefix '{$db->prefix()}'\n";
        echo "File: {$m['client_code']} ({$m['table_prefix']}), schema v{$m['schema_version']}, exported {$m['exported_at']}\n";
        echo $apply ? ($update ? "Mode: insert new + UPDATE different items\n" : "Mode: insert new items (different ones are kept)\n") : "Mode: DRY RUN (nothing is written; add --apply)\n";
        $report = $ct->import($doc, $sections, $apply, $update);
    } catch (Throwable $e) {
        echo "Error: {$e->getMessage()}\nNothing was written.\n";
        exit(1);
    }
    foreach ($report as $sec => $r) {
        printf("\n%-13s new %d, same %d, different %d, not found %d, invalid %d%s\n", $sec, $r['new'], $r['same'], $r['different'], $r['not_found'], $r['invalid'],
            $apply ? ", written {$r['written']}" : '');
        foreach ($r['items'] as $it) {
            if ($it[0] === 'same' || ($it[0] === 'new' && !isset($opt['verbose']) && $r['new'] > 20)) {
                continue;
            }
            printf("  %-9s %s%s\n", $it[0], $it[1], $it[2] !== '' ? '  - ' . $it[2] : '');
        }
    }
    echo $apply ? "\nDone. Nothing was deleted.\n" : "\nDry run only. Re-run with --apply (and --update-existing to overwrite different items).\n";
    exit(0);
}

fwrite(STDERR, "Usage: php database/config_transfer.php export|import ... (see the header of this file)\n");
exit(2);

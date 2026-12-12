<?php
/**
 * Versioned schema migrations for the client's table prefix.
 *
 * Files: database/migrations/NNNN_description.php (returns ['description','scope','up' => fn(Migrator)])
 *        database/migrations/NNNN_description.sql (header "-- @scope: module|shared", "-- @description: ...")
 * History: {migrations} (= {prefix}newbms_protech_migrations). Schema version = highest SUCCESS version.
 *
 * Safety rules (enforced here, not just documented):
 *  - Shared NIFT tables (everything outside Schema::MODULE_TABLES) only get ADD COLUMN / ADD INDEX, and only
 *    from 'shared' migrations run with allowShared. Module tables may change freely, but never lose data.
 *  - No DROP / TRUNCATE / RENAME, no narrowing column changes, no NOT NULL without DEFAULT on filled tables,
 *    no UNIQUE index over duplicate rows.
 *  - Helpers are idempotent (they check information_schema first), because MySQL commits DDL immediately:
 *    a migration that stopped halfway can simply be run again.
 */
class Migrator
{
    const MIN_MYSQL = '5.7.8';
    const MIN_MARIADB = '10.3.0';

    /** Columns the module reads or writes, per logical table (checked on existing tables by the baseline). */
    const REQUIRED = [
        'vendors'        => ['VendorID', 'VendorCode', 'VendorName', 'IsActive'],
        'stores'         => ['VendorStoreCodeID', 'VendorID', 'StoreCode', 'IsActive', 'CreatedBy'],
        'categories'     => ['CategoryID', 'CategoryCode', 'CategoryName', 'Description', 'DisplayOrder', 'IsActive', 'CreatedBy'],
        'device_types'   => ['DeviceTypeID', 'CategoryID', 'DeviceTypeCode', 'DeviceType', 'DisplayOrder', 'IsActive', 'CreatedBy'],
        'devices'        => ['DeviceID', 'VendorStoreCodeID', 'DeviceTypeID', 'DeviceCode', 'DeviceName', 'IsActive', 'CreatedBy', 'CreatedDate', 'UpdatedBy'],
        'meters'         => ['DeviceMeterDetailID', 'DeviceID', 'VendorStoreCodeID', 'StationId', 'StationName', 'UtilityName', 'UtilityID', 'UtilityGroup',
                             'LocationName', 'LocationGroup', 'MeterName', 'MeterSerial', 'MeterType', 'OnboardingLineName', 'IsActive', 'CreatedBy'],
        'sensor_types'   => ['DeviceSensorTypeID', 'SensorTypeCode', 'SensorType', 'IsCumulative', 'AggregationMode', 'IsActive', 'CreatedBy'],
        'sensors'        => ['DeviceProtechSensorID', 'DeviceID', 'DeviceMeterDetailID', 'DeviceSensorTypeID', 'SensorName', 'LineName', 'LastTxnDate',
                             'ExcludeFromDaily', 'MinThresholdValue', 'MaxThresholdValue', 'UomName', 'UomScale', 'UomGraph', 'Multiplier', 'IsActive',
                             'CreatedBy', 'CreatedDate', 'UpdatedBy'],
        'logs_today'     => ['DeviceProtechSensorLogID', 'BatchID', 'RawPayloadID', 'DeviceProtechSensorID', 'TxnDate', 'TxnFrom', 'TxnTo', 'PrvReading', 'CurReading', 'Consumption'],
        'logs_daily'     => ['DeviceSensorDailyLogID', 'DeviceProtechSensorID', 'SummaryDate', 'TxnFrom', 'TxnTo', 'Consumption', 'RawData', 'AggregationMode',
                             'MinValue', 'MaxValue', 'LatestValue', 'State1Seconds', 'State0Seconds', 'EventCount', 'UnknownSeconds'],
        'api_batches'    => ['BatchID', 'VendorStoreCodeID', 'QueryDate', 'RequestPayload', 'ResponseStatus', 'HTTPStatusCode', 'RecordsReceived',
                             'StartedDate', 'CompletedDate', 'ErrorMessage'],
        'api_payloads'   => ['RawPayloadID', 'BatchID', 'VendorStoreCodeID', 'StoreCode', 'PayloadJSON'],
        'cronlogs'       => ['CronLogID', 'ErrorMessage', 'TaskName', 'LoggedTime'],
        'protech_stores' => ['ProtechStoreID', 'VendorStoreCodeID', 'StoreName', 'SyncEnabled', 'RollupEnabled', 'LastSyncAt', 'LastSyncStatus'],
        'sync_runs'      => ['RunID', 'CronRunID', 'BatchID', 'RunType', 'StoreCode', 'QueryDate', 'TriggeredBy', 'StartedAt', 'FinishedAt',
                             'Fetched', 'Matched', 'Inserted', 'Duplicate', 'Unregistered', 'Invalid', 'Failed', 'Status', 'ErrorMessage'],
        'cron_runs'      => ['CronRunID', 'JobName', 'Host', 'PID', 'StartedAt', 'FinishedAt', 'Status', 'StoresProcessed', 'Inserted', 'Message'],
        'migrations'     => ['MigrationID', 'Version', 'Name', 'Scope', 'Checksum', 'Status', 'AppliedAt', 'AppliedBy', 'DurationMs', 'ErrorMessage'],
    ];

    /** Unique keys the duplicate protection relies on. */
    const UNIQUE_KEYS = [
        'logs_today' => ['DeviceProtechSensorID', 'TxnDate', 'TxnFrom', 'TxnTo'],
        'sensors'    => ['DeviceMeterDetailID', 'SensorName', 'LineName'],
        'meters'     => ['VendorStoreCodeID', 'StationId', 'UtilityID', 'LocationName', 'MeterSerial', 'MeterType', 'OnboardingLineName'],
        'migrations' => ['Version'],
    ];

    private $db;
    private $pdo;
    private $dir;
    private $lower;
    /** Scope of the migration currently running ('module'|'shared'), null outside up(). */
    private $scope = null;
    private $out;

    public function __construct(Database $db, $dir = null)
    {
        $this->db = $db;
        $this->pdo = $db->pdo();
        $this->dir = $dir ?: PO_ROOT . '/database/migrations';
        $this->lower = (int) $this->pdo->query('SELECT @@lower_case_table_names')->fetchColumn() > 0;
        $this->out = function () {
        };
    }

    /** Progress output callback: fn(string $line). */
    public function setOutput(callable $fn)
    {
        $this->out = $fn;
    }

    public function db()
    {
        return $this->db;
    }

    private function say($line)
    {
        call_user_func($this->out, $line);
    }

    // ------------------------------------------------------------ introspection

    public function physical($logical)
    {
        return Schema::name($logical, $this->db->prefix());
    }

    private function tableCond()
    {
        return $this->lower ? 'LOWER(TABLE_NAME) = LOWER(?)' : 'TABLE_NAME = ?';
    }

    public function hasTable($logical)
    {
        $st = $this->pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND ' . $this->tableCond());
        $st->execute([$this->db->dbName(), $this->physical($logical)]);
        return $st->fetchColumn() !== false;
    }

    /** @return array lower-case column name => ['type' => COLUMN_TYPE, 'null' => bool, 'default' => ?string] */
    public function columns($logical)
    {
        $st = $this->pdo->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
                                    WHERE TABLE_SCHEMA = ? AND ' . $this->tableCond() . ' ORDER BY ORDINAL_POSITION');
        $st->execute([$this->db->dbName(), $this->physical($logical)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[strtolower($r['COLUMN_NAME'])] = ['type' => strtolower($r['COLUMN_TYPE']), 'null' => $r['IS_NULLABLE'] === 'YES', 'default' => $r['COLUMN_DEFAULT']];
        }
        return $out;
    }

    public function hasColumn($logical, $column)
    {
        return isset($this->columns($logical)[strtolower($column)]);
    }

    /** @return array index name => ['unique' => bool, 'columns' => [lower-case names]] */
    public function indexes($logical)
    {
        $st = $this->pdo->prepare('SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS
                                    WHERE TABLE_SCHEMA = ? AND ' . $this->tableCond() . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX');
        $st->execute([$this->db->dbName(), $this->physical($logical)]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['INDEX_NAME']]['unique'] = (int) $r['NON_UNIQUE'] === 0;
            $out[$r['INDEX_NAME']]['columns'][] = strtolower($r['COLUMN_NAME']);
        }
        return $out;
    }

    public function hasIndex($logical, $name)
    {
        foreach (array_keys($this->indexes($logical)) as $n) {
            if (strcasecmp($n, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    private function rowCount($logical)
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM (SELECT 1 FROM {' . $logical . '} LIMIT 1) x');
    }

    public function serverVersion()
    {
        return (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
    }

    // ---------------------------------------------------------------- files

    /**
     * Migration files in version order.
     * @return array version => ['version','name','file','type','scope','description','checksum','error']
     */
    public function files()
    {
        $out = [];
        $dupes = [];
        foreach (glob($this->dir . '/*.{php,sql}', GLOB_BRACE) ?: [] as $file) {
            $base = basename($file);
            if (!preg_match('/^(\d{4})_([a-z0-9_]+)\.(php|sql)$/', $base, $m)) {
                continue; // README etc.
            }
            $v = (int) $m[1];
            if (isset($out[$v])) {
                $dupes[$v] = true;
            }
            $raw = str_replace("\r\n", "\n", (string) file_get_contents($file));
            $info = ['version' => $v, 'name' => $m[1] . '_' . $m[2], 'file' => $file, 'type' => $m[3], 'scope' => null,
                'description' => str_replace('_', ' ', $m[2]), 'checksum' => sha1($raw), 'error' => null];
            if ($m[3] === 'sql') {
                if (preg_match('/^--\s*@scope:\s*(module|shared)\s*$/mi', $raw, $s)) {
                    $info['scope'] = strtolower($s[1]);
                }
                if (preg_match('/^--\s*@description:\s*(.+)$/mi', $raw, $d)) {
                    $info['description'] = trim($d[1]);
                }
            } else {
                $def = $this->load($file);
                if (!is_array($def) || !isset($def['up']) || !is_callable($def['up'])) {
                    $info['error'] = 'must return [\'description\', \'scope\', \'up\' => function (Migrator $m) {...}]';
                } else {
                    $info['scope'] = isset($def['scope']) ? strtolower((string) $def['scope']) : null;
                    if (!empty($def['description'])) {
                        $info['description'] = (string) $def['description'];
                    }
                }
            }
            if (!$info['error'] && !in_array($info['scope'], ['module', 'shared'], true)) {
                $info['error'] = "scope must be 'module' or 'shared'";
            }
            $out[$v] = $info;
        }
        foreach (array_keys($dupes) as $v) {
            $out[$v]['error'] = "two files use version $v";
        }
        ksort($out);
        return $out;
    }

    private function load($file)
    {
        return (static function ($__file) {
            return require $__file;
        })($file);
    }

    public function codeVersion()
    {
        $f = $this->files();
        return $f ? max(array_keys($f)) : 0;
    }

    // -------------------------------------------------------------- history

    public function historyExists()
    {
        return $this->hasTable('migrations');
    }

    /** @return array version => history row */
    public function history()
    {
        if (!$this->historyExists()) {
            return [];
        }
        $out = [];
        foreach ($this->db->all('SELECT * FROM {migrations} ORDER BY Version') as $r) {
            $out[(int) $r['Version']] = $r;
        }
        return $out;
    }

    public function schemaVersion()
    {
        if (!$this->historyExists()) {
            return 0;
        }
        return (int) $this->db->value("SELECT COALESCE(MAX(Version), 0) FROM {migrations} WHERE Status = 'SUCCESS'");
    }

    /** Files not yet applied successfully (FAILED and SKIPPED ones come back), up to $to. */
    public function pending($to = null)
    {
        $hist = $this->history();
        $out = [];
        foreach ($this->files() as $v => $f) {
            if ($to !== null && $v > $to) {
                break;
            }
            if (!isset($hist[$v]) || $hist[$v]['Status'] !== 'SUCCESS') {
                $out[$v] = $f;
            }
        }
        return $out;
    }

    /** Create the history table (part of the frozen baseline DDL) when missing. */
    public function ensureHistory()
    {
        if (!$this->historyExists()) {
            $this->createTable('migrations');
            $this->say('  create  ' . $this->physical('migrations'));
        }
    }

    // ---------------------------------------------------------- compatibility

    /**
     * Checks before applying anything.
     * @return array ['errors' => [], 'warnings' => [], 'info' => []]
     */
    public function check()
    {
        $errors = [];
        $warnings = [];
        $info = [];

        $ver = $this->serverVersion();
        $isMaria = stripos($ver, 'mariadb') !== false;
        $num = preg_match('/^(\d+\.\d+\.\d+)/', $ver, $m) ? $m[1] : '0.0.0';
        $min = $isMaria ? self::MIN_MARIADB : self::MIN_MYSQL;
        $info[] = 'Server ' . ($isMaria ? 'MariaDB ' : 'MySQL ') . $num . ', lower_case_table_names=' . ($this->lower ? '1/2 (case-insensitive names)' : '0 (case-sensitive names)');
        if (version_compare($num, $min, '<')) {
            $errors[] = "Server version $num is too old: need " . ($isMaria ? 'MariaDB' : 'MySQL') . " $min or newer (JSON functions)";
        }

        $priv = $this->privileges();
        if ($priv === null) {
            $warnings[] = 'Could not read SHOW GRANTS; make sure the DB user may CREATE, ALTER and INDEX';
        } elseif ($priv) {
            $errors[] = 'DB user lacks privilege(s): ' . implode(', ', $priv);
        }

        foreach ($this->baselineProblems() as $p) {
            $errors[] = $p;
        }

        $files = $this->files();
        foreach ($files as $v => $f) {
            if ($f['error']) {
                $errors[] = basename($f['file']) . ': ' . $f['error'];
            }
        }
        foreach ($this->history() as $v => $h) {
            if ($h['Status'] === 'SUCCESS' && !isset($files[$v])) {
                $errors[] = "Database is ahead of the code: version $v ({$h['Name']}) is applied but its file is missing. Deploy the matching code first.";
            } elseif ($h['Status'] === 'SUCCESS' && $files[$v]['checksum'] !== $h['Checksum']) {
                $warnings[] = "Migration {$h['Name']} was edited after it was applied (checksum differs). Applied migrations must not change: add a new one instead.";
            } elseif ($h['Status'] === 'FAILED') {
                $warnings[] = "Migration {$h['Name']} failed earlier ({$h['ErrorMessage']}); it is retried by the next 'up'.";
            }
        }
        $prev = 0;
        foreach (array_keys($files) as $v) {
            if ($prev && $v !== $prev + 1) {
                $warnings[] = 'Version numbers are not consecutive (' . $prev . ' -> ' . $v . ')';
            }
            $prev = $v;
        }
        return ['errors' => $errors, 'warnings' => $warnings, 'info' => $info];
    }

    /** @return array|null missing privileges ([] = all present), null when unknown */
    private function privileges()
    {
        try {
            $grants = $this->pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return null;
        }
        $db = $this->db->dbName();
        $have = [];
        foreach ($grants as $g) {
            if (!preg_match('/^GRANT (.+?) ON (\S+) TO /i', $g, $m)) {
                continue;
            }
            // "ON *.*" or "ON `db`.*" (db may be escaped like wenalytics\_protech or contain % wildcards)
            $dbPart = str_replace(['`', '"'], '', explode('.', $m[2])[0]);
            if ($dbPart !== '*') {
                $rx = '/^' . str_replace('%', '.*', preg_quote(str_replace('\\_', '_', $dbPart), '/')) . '$/i';
                if (!preg_match($rx, $db)) {
                    continue;
                }
            }
            foreach (array_map('trim', explode(',', strtoupper($m[1]))) as $p) {
                $have[$p] = true;
            }
        }
        if (isset($have['ALL PRIVILEGES']) || isset($have['ALL'])) {
            return [];
        }
        return array_values(array_diff(['CREATE', 'ALTER', 'INDEX', 'SELECT', 'INSERT', 'UPDATE'], array_keys($have)));
    }

    /** Existing tables that lack baseline columns / unique keys (nothing is changed). */
    public function baselineProblems()
    {
        $problems = [];
        foreach (Schema::TABLES as $logical => $base) {
            if (!$this->hasTable($logical)) {
                continue;
            }
            $table = $this->physical($logical);
            if (isset(self::REQUIRED[$logical])) {
                $lack = array_diff(array_map('strtolower', self::REQUIRED[$logical]), array_keys($this->columns($logical)));
                if ($lack) {
                    $problems[] = "$table exists but lacks column(s): " . implode(', ', $lack);
                }
            }
            if (isset(self::UNIQUE_KEYS[$logical])) {
                $want = array_map('strtolower', self::UNIQUE_KEYS[$logical]);
                $found = false;
                foreach ($this->indexes($logical) as $ix) {
                    if ($ix['unique'] && $ix['columns'] === $want) {
                        $found = true;
                    }
                }
                if (!$found) {
                    $problems[] = "$table exists but has no UNIQUE key on (" . implode(', ', self::UNIQUE_KEYS[$logical]) . ') - needed against duplicates';
                }
            }
        }
        return $problems;
    }

    /**
     * @param bool $all false: baseline tables only (what 0001 creates); true: every table known to Schema
     * @return array logical => physical, for tables that do not exist
     */
    public function missingTables($all = false)
    {
        $out = [];
        foreach ($all ? array_keys(Schema::TABLES) : Schema::BASELINE_TABLES as $logical) {
            if (!$this->hasTable($logical)) {
                $out[$logical] = $this->physical($logical);
            }
        }
        return $out;
    }

    /** Baseline (migration 0001): create missing tables from tables.sql; never alter existing ones. */
    public function baseline()
    {
        $problems = $this->baselineProblems();
        if ($problems) {
            throw new RuntimeException("Existing tables cannot be used (nothing was changed):\n  - " . implode("\n  - ", $problems));
        }
        foreach ($this->missingTables() as $logical => $table) {
            $this->createTable($logical);
            $this->say("  create  $table");
        }
    }

    /** CREATE statements of the frozen baseline, keyed by logical name. */
    public function baselineDdl()
    {
        static $cache = [];
        $prefix = $this->db->prefix();
        if (!isset($cache[$prefix])) {
            $sql = str_replace('{PREFIX}', $prefix, (string) file_get_contents(PO_ROOT . '/database/tables.sql'));
            $byPhysical = [];
            foreach (preg_split('/;\s*$/m', $sql) as $stmt) {
                if (preg_match('/CREATE TABLE IF NOT EXISTS `([A-Za-z0-9_]+)`/', $stmt, $m)) {
                    $byPhysical[strtolower($m[1])] = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
                }
            }
            $cache[$prefix] = [];
            foreach (array_keys(Schema::TABLES) as $logical) {
                $k = strtolower(Schema::name($logical, $prefix));
                if (isset($byPhysical[$k])) {
                    $cache[$prefix][$logical] = $byPhysical[$k];
                }
            }
        }
        return $cache[$prefix];
    }

    // ---------------------------------------------------------------- runner

    /**
     * Apply pending migrations in order; stops at the first failure.
     * @param array $opt to (int), allowShared (bool), dryRun (bool), appliedBy (string)
     * @return array ['applied' => [], 'skipped' => [], 'failed' => null|['version','error']]
     */
    public function up(array $opt = [])
    {
        $opt += ['to' => null, 'allowShared' => false, 'dryRun' => false, 'appliedBy' => $this->whoAmI()];
        $res = ['applied' => [], 'skipped' => [], 'failed' => null];
        if (!$this->db->lock('migrate', 0)) {
            throw new RuntimeException('Another migration run is in progress for this prefix.');
        }
        try {
            if (!$opt['dryRun']) {
                $this->ensureHistory();
            }
            foreach ($this->pending($opt['to']) as $v => $f) {
                if ($f['error']) {
                    throw new RuntimeException(basename($f['file']) . ': ' . $f['error']);
                }
                if ($f['scope'] === 'shared' && !$opt['allowShared']) {
                    $this->say(sprintf('  skip    %s (shared NIFT tables: run with --allow-shared)', $f['name']));
                    if (!$opt['dryRun']) {
                        $this->record($f, 'SKIPPED', 0, 'Needs --allow-shared', $opt['appliedBy']);
                    }
                    $res['skipped'][] = $v;
                    continue;
                }
                if ($opt['dryRun']) {
                    $this->say(sprintf('  would   %s [%s] %s', $f['name'], $f['scope'], $f['description']));
                    $res['applied'][] = $v;
                    continue;
                }
                $this->say(sprintf('  apply   %s [%s] %s', $f['name'], $f['scope'], $f['description']));
                $t = microtime(true);
                $this->scope = $f['scope'];
                try {
                    if ($f['type'] === 'php') {
                        $def = $this->load($f['file']);
                        call_user_func($def['up'], $this);
                    } else {
                        foreach ($this->sqlStatements($f['file']) as $stmt) {
                            $this->exec($stmt);
                        }
                    }
                } catch (Throwable $e) {
                    $this->scope = null;
                    $ms = (int) round((microtime(true) - $t) * 1000);
                    $this->record($f, 'FAILED', $ms, $e->getMessage(), $opt['appliedBy']);
                    $res['failed'] = ['version' => $v, 'name' => $f['name'], 'error' => $e->getMessage()];
                    return $res;
                }
                $this->scope = null;
                $this->record($f, 'SUCCESS', (int) round((microtime(true) - $t) * 1000), null, $opt['appliedBy']);
                $res['applied'][] = $v;
            }
            return $res;
        } finally {
            $this->scope = null;
            $this->db->unlock('migrate');
        }
    }

    private function record(array $f, $status, $ms, $error, $by)
    {
        $this->db->run(
            'INSERT INTO {migrations} (Version, Name, Scope, Checksum, Status, AppliedAt, AppliedBy, DurationMs, ErrorMessage)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?)
             ON DUPLICATE KEY UPDATE Name = VALUES(Name), Scope = VALUES(Scope), Checksum = VALUES(Checksum), Status = VALUES(Status),
               AppliedAt = VALUES(AppliedAt), AppliedBy = VALUES(AppliedBy), DurationMs = VALUES(DurationMs), ErrorMessage = VALUES(ErrorMessage)',
            [$f['version'], $f['name'], $f['scope'], $f['checksum'], $status, substr((string) $by, 0, 150), (int) $ms,
                $error === null ? null : substr($error, 0, 4000)]
        );
    }

    private function whoAmI()
    {
        $user = getenv('USERNAME') ?: (getenv('USER') ?: (function_exists('get_current_user') ? get_current_user() : '?'));
        return $user . '@' . gethostname() . (PHP_SAPI === 'cli' ? ' (cli)' : '');
    }

    /** Statements of a .sql migration (comments removed, split on ';' at line end). */
    public function sqlStatements($file)
    {
        $sql = str_replace("\r\n", "\n", (string) file_get_contents($file));
        $out = [];
        foreach (preg_split('/;\s*$/m', $sql) as $stmt) {
            $stmt = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
            if ($stmt !== '') {
                $out[] = $stmt;
            }
        }
        return $out;
    }

    // ------------------------------------------------- helpers for migrations

    /** Logical names referenced as {name} in SQL. */
    private function referencedTables($sql)
    {
        preg_match_all('/\{([a-z_]+)\}/', $sql, $m);
        return array_values(array_unique($m[1]));
    }

    /** Guard: may the running migration change $logical with operation $op ('add'|'alter')? */
    private function guard($logical, $op)
    {
        Schema::name($logical, $this->db->prefix()); // unknown table -> exception
        if (Schema::isModuleTable($logical)) {
            return;
        }
        if ($this->scope !== 'shared') {
            throw new DomainException("'$logical' is a shared NIFT table: only a migration with scope 'shared' may change it");
        }
        if ($op !== 'add') {
            throw new DomainException("'$logical' is a shared NIFT table: only ADD COLUMN / ADD INDEX are allowed");
        }
    }

    /**
     * Create a table. With no DDL the frozen baseline definition is used. New tables must first get a logical
     * name in core/Schema.php; pass their CREATE TABLE with {logical} placeholders. Existing tables are left as they are.
     */
    public function createTable($logical, $ddl = null)
    {
        if ($this->hasTable($logical)) {
            return false;
        }
        if ($ddl === null) {
            $all = $this->baselineDdl();
            if (!isset($all[$logical])) {
                throw new RuntimeException("No CREATE statement for '$logical' in database/tables.sql");
            }
            $this->pdo->exec($all[$logical]);
        } else {
            if (!preg_match('/^\s*CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?\{' . preg_quote($logical, '/') . '\}/i', $ddl)) {
                throw new InvalidArgumentException("createTable('$logical') needs 'CREATE TABLE {" . $logical . "} (...)'");
            }
            $this->pdo->exec($this->db->sql($ddl));
        }
        return true;
    }

    /**
     * Add a column (no-op when it exists).
     * @param string $definition e.g. "VARCHAR(255) NULL DEFAULT NULL AFTER DeviceName"
     */
    public function addColumn($logical, $column, $definition)
    {
        $this->guard($logical, 'add');
        $this->ident($column);
        if ($this->hasColumn($logical, $column)) {
            $this->say("          $column already on " . $this->physical($logical));
            return false;
        }
        if (preg_match('/\bNOT\s+NULL\b/i', $definition) && !preg_match('/\bDEFAULT\b|\bAUTO_INCREMENT\b/i', $definition) && $this->rowCount($logical)) {
            throw new DomainException("addColumn $column: NOT NULL without DEFAULT on a table with rows - give it a DEFAULT so existing records stay valid");
        }
        $this->pdo->exec('ALTER TABLE ' . $this->db->table($logical) . " ADD COLUMN `$column` " . $definition);
        $this->say("          + column $column on " . $this->physical($logical));
        return true;
    }

    /**
     * Add an index (no-op when an index with this name exists). A UNIQUE index is refused when existing rows
     * contain duplicates (they are listed) - existing data is never removed to make it fit.
     */
    public function addIndex($logical, $name, array $columns, $unique = false)
    {
        $this->guard($logical, 'add');
        $this->ident($name);
        array_map([$this, 'ident'], $columns);
        if ($this->hasIndex($logical, $name)) {
            $this->say("          index $name already on " . $this->physical($logical));
            return false;
        }
        $cols = '`' . implode('`, `', $columns) . '`';
        if ($unique) {
            $dups = $this->db->all("SELECT $cols, COUNT(*) AS n FROM {" . $logical . "} GROUP BY $cols HAVING COUNT(*) > 1 LIMIT 5");
            if ($dups) {
                throw new DomainException("UNIQUE $name: existing rows have duplicates, e.g. " . json_encode($dups) . ' - clean them up manually first');
            }
        }
        $this->pdo->exec('ALTER TABLE ' . $this->db->table($logical) . ' ADD ' . ($unique ? 'UNIQUE ' : '') . "INDEX `$name` ($cols)");
        $this->say("          + " . ($unique ? 'unique ' : '') . "index $name on " . $this->physical($logical));
        return true;
    }

    /**
     * Change a column of a MODULE table. Only widening changes are allowed (bigger int, longer varchar,
     * varchar -> text, wider decimal, NOT NULL -> NULL); NULL -> NOT NULL is refused while NULLs exist.
     */
    public function modifyColumn($logical, $column, $definition)
    {
        $this->guard($logical, 'alter');
        $this->ident($column);
        $cols = $this->columns($logical);
        $key = strtolower($column);
        if (!isset($cols[$key])) {
            throw new DomainException("modifyColumn: $column does not exist on " . $this->physical($logical));
        }
        $old = $cols[$key]['type'];
        $new = strtolower(trim(preg_replace('/\s+(NOT\s+NULL|NULL|DEFAULT|COMMENT|AFTER|FIRST|AUTO_INCREMENT|ON\s+UPDATE)\b.*$/i', '', $definition)));
        if (!$this->widens($old, $new)) {
            throw new DomainException("modifyColumn $column: '$old' -> '$new' could lose data; only widening changes are allowed");
        }
        if (preg_match('/\bNOT\s+NULL\b/i', $definition) && $cols[$key]['null']) {
            $nulls = (int) $this->db->value("SELECT COUNT(*) FROM {" . $logical . "} WHERE `$column` IS NULL");
            if ($nulls) {
                throw new DomainException("modifyColumn $column: $nulls row(s) are NULL; NOT NULL would change them");
            }
        }
        $this->pdo->exec('ALTER TABLE ' . $this->db->table($logical) . " MODIFY COLUMN `$column` " . $definition);
        $this->say("          ~ column $column on " . $this->physical($logical) . " ($old -> $new)");
        return true;
    }

    /** true when type $new can hold every value of $old */
    private function widens($old, $new)
    {
        $parse = function ($t) {
            preg_match('/^([a-z]+)(?:\(([^)]*)\))?(\s+unsigned)?/', $t, $m);
            return ['base' => isset($m[1]) ? $m[1] : $t, 'args' => isset($m[2]) && $m[2] !== '' ? array_map('trim', explode(',', $m[2])) : [], 'unsigned' => !empty($m[3])];
        };
        $o = $parse($old);
        $n = $parse($new);
        if ($old === $new) {
            return true;
        }
        $ints = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'integer' => 4, 'bigint' => 5];
        if (isset($ints[$o['base']], $ints[$n['base']])) {
            if ($o['unsigned'] && !$n['unsigned']) {
                return $ints[$n['base']] > $ints[$o['base']];
            }
            if (!$o['unsigned'] && $n['unsigned']) {
                return false;
            }
            return $ints[$n['base']] >= $ints[$o['base']];
        }
        $texts = ['char' => 0, 'varchar' => 0, 'tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];
        if (isset($texts[$o['base']], $texts[$n['base']])) {
            $len = function ($p) use ($texts) {
                return $texts[$p['base']] ?: (int) (isset($p['args'][0]) ? $p['args'][0] : 1);
            };
            return $len($n) >= $len($o);
        }
        if (in_array($o['base'], ['decimal', 'numeric'], true) && in_array($n['base'], ['decimal', 'numeric'], true)) {
            $op = (int) (isset($o['args'][0]) ? $o['args'][0] : 10);
            $os = (int) (isset($o['args'][1]) ? $o['args'][1] : 0);
            $np = (int) (isset($n['args'][0]) ? $n['args'][0] : 10);
            $ns = (int) (isset($n['args'][1]) ? $n['args'][1] : 0);
            return $ns >= $os && ($np - $ns) >= ($op - $os);
        }
        return false;
    }

    /**
     * Run one SQL statement with {logical} placeholders. Never allowed: DROP, TRUNCATE, RENAME.
     * Statements touching shared NIFT tables must be "ALTER TABLE {t} ADD ..." inside a 'shared' migration.
     */
    public function exec($sql)
    {
        if (preg_match('/\b(DROP|TRUNCATE|RENAME)\b/i', preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "''", $sql))) {
            throw new DomainException('DROP / TRUNCATE / RENAME are not allowed in migrations (existing data must be kept): ' . substr($sql, 0, 120));
        }
        foreach ($this->referencedTables($sql) as $logical) {
            if (Schema::isModuleTable($logical)) {
                Schema::name($logical, $this->db->prefix());
                continue;
            }
            $additive = preg_match('/^\s*ALTER\s+TABLE\s+\{' . preg_quote($logical, '/') . '\}\s+ADD\s/i', $sql)
                && !preg_match('/\b(MODIFY|CHANGE|ALTER\s+COLUMN)\b/i', preg_replace('/^\s*ALTER\s+TABLE/i', '', $sql));
            $reads = preg_match('/^\s*(SELECT|CREATE\s+TABLE)\b/i', $sql);
            if (!$reads) {
                $this->guard($logical, $additive ? 'add' : 'alter');
            }
        }
        return $this->db->run($sql);
    }

    private function ident($name)
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', (string) $name)) {
            throw new InvalidArgumentException('Invalid identifier: ' . $name);
        }
        return $name;
    }

    // ---------------------------------------------------------------- backup

    /** Physical names of every table of this prefix that exists (exact case). */
    public function prefixTables()
    {
        $out = [];
        foreach (array_keys(Schema::TABLES) as $logical) {
            $st = $this->pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND ' . $this->tableCond());
            $st->execute([$this->db->dbName(), $this->physical($logical)]);
            $t = $st->fetchColumn();
            if ($t !== false) {
                $out[] = $t;
            }
        }
        return $out;
    }

    public static function findMysqldump()
    {
        $exe = DIRECTORY_SEPARATOR === '\\' ? 'mysqldump.exe' : 'mysqldump';
        $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        $dirs[] = 'C:/xampp/mysql/bin';
        $dirs[] = '/usr/bin';
        $dirs[] = '/usr/local/bin';
        $dirs[] = '/usr/local/mysql/bin';
        foreach ($dirs as $d) {
            $p = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, rtrim($d, '/\\') . '/' . $exe);
            if (is_file($p)) {
                return $p;
            }
        }
        return null;
    }

    /** The mysqldump command a person should run (password prompted with -p). */
    public function backupCommand(array $cfg, $file = 'backup.sql')
    {
        $dump = self::findMysqldump() ?: 'mysqldump';
        $q = function ($s) {
            return preg_match('/^[A-Za-z0-9_.:\/\\\\-]+$/', $s) ? $s : '"' . str_replace('"', '\"', $s) . '"';
        };
        return $q($dump) . ' --single-transaction --routines=false -h ' . $q($cfg['host']) . ' -P ' . (int) (isset($cfg['port']) ? $cfg['port'] : 3306) .
            ' -u ' . $q($cfg['user']) . ' -p ' . $q($this->db->dbName()) . ' ' . implode(' ', array_map($q, $this->prefixTables())) . ' > ' . $q($file);
    }

    /**
     * Dump this prefix's tables with mysqldump into $dir. Password via MYSQL_PWD (not on the command line).
     * @return string file path
     */
    public function backup(array $cfg, $dir)
    {
        $dump = self::findMysqldump();
        if (!$dump) {
            throw new RuntimeException('mysqldump not found (PATH, C:/xampp/mysql/bin, /usr/bin). Make the backup manually.');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new RuntimeException("Backup folder '$dir' cannot be created");
        }
        $tables = $this->prefixTables();
        if (!$tables) {
            return null;
        }
        $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . sprintf('%s_%s_v%d_%s.sql', $this->db->dbName(), rtrim($this->db->prefix(), '_'),
            $this->schemaVersion(), date('Ymd_His'));
        $args = [$dump, '--single-transaction', '--skip-lock-tables', '--default-character-set=utf8mb4', '-h', $cfg['host'],
            '-P', (string) (isset($cfg['port']) ? (int) $cfg['port'] : 3306), '-u', $cfg['user'], $this->db->dbName()];
        $args = array_merge($args, $tables);
        $cmd = implode(' ', array_map('escapeshellarg', $args));
        $env = array_merge(getenv() ?: [], ['MYSQL_PWD' => (string) $cfg['pass']]);
        $proc = proc_open($cmd, [1 => ['file', $file, 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start mysqldump');
        }
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !filesize($file)) {
            throw new RuntimeException('mysqldump failed (exit ' . $code . '): ' . trim($err));
        }
        return $file;
    }
}

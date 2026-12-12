<?php
/**
 * Thin PDO wrapper. Table names are written as {logical} placeholders (see Schema)
 * and expanded with the client table prefix, so no SQL hard-codes a table name.
 */
class Database
{
    /** @var PDO */
    private $pdo;
    private $dbName;
    private $prefix;

    public function __construct(array $cfg, $prefix)
    {
        if (!Schema::validPrefix($prefix)) {
            throw new InvalidArgumentException('Invalid table prefix');
        }
        $this->prefix = $prefix;
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            isset($cfg['port']) ? (int) $cfg['port'] : 3306,
            $cfg['name'],
            isset($cfg['charset']) ? $cfg['charset'] : 'utf8mb4'
        );
        $this->dbName = (string) $cfg['name'];
        $this->pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_FOUND_ROWS   => false, // no-op upserts must report 0 affected rows
        ]);
        // DB session in the app timezone so CURRENT_TIMESTAMP / NOW() match PHP.
        $this->pdo->exec("SET time_zone = '" . date('P') . "'");
    }

    public function pdo()
    {
        return $this->pdo;
    }

    public function prefix()
    {
        return $this->prefix;
    }

    public function dbName()
    {
        return $this->dbName;
    }

    /** Backticked physical name of a logical table, e.g. table('sensors') -> `nift_newbms_device_sensors` */
    public function table($logical)
    {
        return '`' . Schema::name($logical, $this->prefix) . '`';
    }

    /** Expand {logical} table placeholders. Unknown names throw (no silent typos). */
    public function sql($sql)
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', function ($m) {
            return $this->table($m[1]);
        }, $sql);
    }

    /** @return PDOStatement */
    public function run($sql, array $params = [])
    {
        $stmt = $this->pdo->prepare($this->sql($sql));
        $stmt->execute($params);
        return $stmt;
    }

    public function all($sql, array $params = [])
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function row($sql, array $params = [])
    {
        $r = $this->run($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public function value($sql, array $params = [])
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function column($sql, array $params = [])
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** INSERT a row into a logical table; returns the new auto-increment id. */
    public function insert($table, array $data)
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $this->table($table) . ' (`' . implode('`,`', array_map([$this, 'ident'], $cols)) . '`) VALUES (' .
            implode(',', array_fill(0, count($cols), '?')) . ')';
        $this->run($sql, array_values($data));
        return (int) $this->pdo->lastInsertId();
    }

    /** UPDATE a logical table by primary key column; returns affected rows. */
    public function update($table, array $data, $pkColumn, $pkValue)
    {
        if (!$data) {
            return 0;
        }
        $set = [];
        foreach (array_keys($data) as $c) {
            $set[] = '`' . $this->ident($c) . '` = ?';
        }
        $params = array_values($data);
        $params[] = $pkValue;
        return $this->run('UPDATE ' . $this->table($table) . ' SET ' . implode(', ', $set) .
            ' WHERE `' . $this->ident($pkColumn) . '` = ?', $params)->rowCount();
    }

    /** Run $fn in a transaction; when one is already open, $fn joins it (the outer call commits / rolls back). */
    public function transaction(callable $fn)
    {
        if ($this->pdo->inTransaction()) {
            return $fn($this);
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** MySQL named lock (scoped to this database + table prefix); true when acquired. */
    public function lock($name, $timeout = 0)
    {
        return (int) $this->value('SELECT GET_LOCK(?, ?)', [$this->lockName($name), (int) $timeout]) === 1;
    }

    public function unlock($name)
    {
        $this->value('SELECT RELEASE_LOCK(?)', [$this->lockName($name)]);
    }

    /** Integer list -> "1,2,3" for IN() clauses (values are cast, safe to inline). */
    public static function intList(array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return $ids ? implode(',', $ids) : '0';
    }

    private function lockName($name)
    {
        return substr($this->dbName . ':' . $this->prefix . ':' . $name, 0, 64);
    }

    private function ident($name)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('Invalid identifier: ' . $name);
        }
        return $name;
    }
}

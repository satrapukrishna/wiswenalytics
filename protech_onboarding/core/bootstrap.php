<?php
/**
 * Protech Device Onboarding - bootstrap.
 * Every entry point (page, JSON endpoint, cron) starts with:
 *     require __DIR__ . '/../core/bootstrap.php';
 * No dependency on CodeIgniter or any other project file.
 */

define('PO_ROOT', dirname(__DIR__));
define('PO_VERSION', '2.0.0');

/* ------------------------------------------------------------------ config */

function po_load_config()
{
    $cfg = require PO_ROOT . '/config/app_config.php';
    $local = PO_ROOT . '/config/app_config.local.php';
    if (is_file($local)) {
        $cfg = array_replace_recursive($cfg, require $local);
    }
    foreach (['database' => 'database.php', 'protech' => 'api_config.php', 'client' => 'client.php'] as $key => $file) {
        $path = PO_ROOT . '/config/' . $file;
        if (!is_file($path)) {
            po_fatal("Missing config/$file - copy config/" . str_replace('.php', '.example.php', $file) . ' and edit it.');
        }
        $cfg[$key] = require $path;
    }
    $prefix = isset($cfg['client']['table_prefix']) ? $cfg['client']['table_prefix'] : null;
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]{0,31}_$/', (string) $prefix)) {
        po_fatal('config/client.php: invalid table_prefix ' . var_export($prefix, true)
            . ' - use letters/digits ending with "_", e.g. nift_ (max 33 characters).');
    }
    if (!empty($cfg['client']['client_name'])) {
        $cfg['app_name'] = $cfg['app_name'] . ' - ' . $cfg['client']['client_name'];
    }
    return $cfg;
}

/** Read a config value with dot notation, e.g. po_config('cron.interval_minutes'). */
function po_config($key, $default = null)
{
    $value = $GLOBALS['PO_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function po_fatal($message)
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

/* --------------------------------------------------------------- autoload */

spl_autoload_register(function ($class) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $class)) {
        return;
    }
    foreach (['core', 'libraries', 'models'] as $dir) {
        $file = PO_ROOT . '/' . $dir . '/' . $class . '.php';
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});

require PO_ROOT . '/core/layout.php';

$GLOBALS['PO_CONFIG'] = po_load_config();
date_default_timezone_set(po_config('timezone', 'Asia/Kolkata'));

/* ------------------------------------------------------------- services */

/** Shared service container: po_app('db'), po_app('sync'), ... */
function po_app($name)
{
    static $s = [];
    if (isset($s[$name])) {
        return $s[$name];
    }
    switch ($name) {
        case 'db':          $s[$name] = new Database(po_config('database'), po_config('client.table_prefix')); break;
        case 'protech':     $s[$name] = new Protech_api(po_config('protech')); break;
        case 'logs':        $s[$name] = new Sync_log_model(po_app('db')); break;
        case 'categories':  $s[$name] = new Category_model(po_app('db')); break;
        case 'device_types':$s[$name] = new Device_type_model(po_app('db')); break;
        case 'devices':     $s[$name] = new Device_model(po_app('db')); break;
        case 'sensors':     $s[$name] = new Sensor_model(po_app('db')); break;
        case 'onboarding':  $s[$name] = new Protech_model(po_app('db'), po_app('protech'), po_config('sensor_type_rules', [])); break;
        case 'monitor':     $s[$name] = new Sensor_monitor_model(po_app('db'), po_config('monitor', [])); break;
        case 'reports':     $s[$name] = new Report_model(po_app('db'), po_app('monitor')); break;
        case 'sync':        $s[$name] = new Sync_service(po_app('db'), po_app('protech'), po_app('logs'), po_app('onboarding'), po_config('cron', [])); break;
        case 'dummy':       $s[$name] = new Dummy_device_model(po_app('db')); break;
        case 'mappings':    $s[$name] = new Virtual_mapping_model(po_app('db'), po_config('dummy', [])); break;
        case 'dummy_readings': $s[$name] = new Dummy_reading_service(po_app('db'), po_config('dummy', []), po_app('monitor')); break;
        case 'rollup':      $s[$name] = new Rollup_service(po_app('db'), po_app('logs'), po_config('cron', [])); break;
        default: throw new InvalidArgumentException("Unknown service $name");
    }
    return $s[$name];
}

/* ----------------------------------------------------------- utilities */

function po_log($message, $file = 'app')
{
    $dir = PO_ROOT . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . '/' . $file . '-' . date('Y-m-d') . '.log', '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function po_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Base URL path of the module, e.g. "/wiswenalytics/protech_onboarding/".
 * Derived from the running script, so nothing is hard-coded.
 */
function po_base_path()
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;
    $root = realpath(PO_ROOT);
    $urlDir = str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/'));
    $depth = 0;
    if ($script && $root && strpos($script, $root) === 0) {
        $rel = trim(str_replace('\\', '/', substr(dirname($script), strlen($root))), '/');
        $depth = $rel === '' ? 0 : count(explode('/', $rel));
    }
    for ($i = 0; $i < $depth; $i++) {
        $urlDir = dirname($urlDir);
    }
    $base = rtrim(str_replace('\\', '/', $urlDir), '/') . '/';
    return $base;
}

/** Module URL for a relative path, e.g. po_url('sensors/') */
function po_url($path = '')
{
    return po_base_path() . ltrim($path, '/');
}

/** Wenalytics base URL (parent folder of the module unless configured). */
function po_wenalytics_url($path = '')
{
    $base = po_config('auth.wenalytics.base_url');
    if (!$base) {
        $base = rtrim(dirname(rtrim(po_base_path(), '/')), '/\\') . '/';
    }
    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

/* -------------------------------------------------------------- JSON IO */

function po_json($data, $status = 200)
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function po_json_error($message, $status = 422)
{
    po_json(['ok' => false, 'error' => $message], $status);
}

/** Decoded JSON request body (POST endpoints). */
function po_input()
{
    static $in = null;
    if ($in === null) {
        $in = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($in)) {
            $in = $_POST ?: [];
        }
    }
    return $in;
}

function po_in($key, $default = null)
{
    $in = po_input();
    return array_key_exists($key, $in) ? $in[$key] : $default;
}

function po_get($key, $default = null)
{
    return isset($_GET[$key]) && $_GET[$key] !== '' ? $_GET[$key] : $default;
}

/** Parse Y-m-d; returns DateTime or null. Rejects future dates when $notFuture. */
function po_date($value, $notFuture = true)
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Invalid date, expected YYYY-MM-DD');
    }
    if ($notFuture && $d > new DateTime('today')) {
        throw new InvalidArgumentException('Date cannot be in the future');
    }
    return $d;
}

/**
 * Standard wrapper for JSON endpoints: auth + optional POST/CSRF + error mapping.
 * @param callable $fn returns array payload (merged with ok=true)
 */
function po_api(callable $fn, $postOnly = false)
{
    Auth::requireUser(true);
    if ($postOnly) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            po_json_error('POST required', 405);
        }
        Auth::requireCsrf();
    }
    @set_time_limit(600);
    try {
        $result = $fn();
        po_json(['ok' => true] + (is_array($result) ? $result : ['data' => $result]));
    } catch (InvalidArgumentException $e) {
        po_json_error($e->getMessage(), 422);
    } catch (DomainException $e) {
        po_json_error($e->getMessage(), 409);
    } catch (Throwable $e) {
        po_log(basename($_SERVER['SCRIPT_NAME']) . ': ' . get_class($e) . ': ' . $e->getMessage());
        po_json_error($e->getMessage(), 500);
    }
}

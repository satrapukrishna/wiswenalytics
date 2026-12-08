<?php
/**
 * Authentication for the module.
 *
 * mode 'wenalytics': reuses the Wenalytics (CodeIgniter 3, files driver) login.
 *   The CI session file is only READ - never written, locked or regenerated - so
 *   the Wenalytics session is unaffected. CI's file is "<save_path>/<cookie_name><id>"
 *   in PHP's 'php' serialize format.
 * mode 'local': standalone login with users from app_config 'auth.local_users'.
 *
 * The module keeps its own small session (cookie PROTECHONBOARD, path limited to
 * the module) for CSRF tokens, local logins and the onboarding discovery cache.
 */
class Auth
{
    private static $user = false;

    /** Current user ['id','name','role','source'] or null. */
    public static function user()
    {
        if (self::$user !== false) {
            return self::$user;
        }
        self::$user = null;
        if (po_config('auth.mode', 'wenalytics') === 'local') {
            self::startSession();
            if (!empty($_SESSION['po_local_user'])) {
                self::$user = ['id' => $_SESSION['po_local_user'], 'name' => $_SESSION['po_local_user'], 'role' => 'local', 'source' => 'local'];
            }
            return self::$user;
        }

        $data = self::readWenalyticsSession();
        // Start our own session only after the CI file was decoded with a temporary handler.
        self::startSession();
        if (!$data || empty($data['is_logged_in']) || !isset($data['user_id']) || $data['user_id'] === '') {
            return null;
        }
        $role = isset($data['role']) ? (string) $data['role'] : '';
        $uid = (string) $data['user_id'];
        $roles = (array) po_config('auth.allowed_roles', ['superadmin']);
        $ids = array_map('strval', (array) po_config('auth.allowed_user_ids', []));
        if (!in_array($role, $roles, true) && !in_array($uid, $ids, true)) {
            self::$user = ['id' => $uid, 'name' => self::displayName($data), 'role' => $role, 'source' => 'wenalytics', 'denied' => true];
            return self::$user;
        }
        self::$user = ['id' => $uid, 'name' => self::displayName($data), 'role' => $role, 'source' => 'wenalytics'];
        return self::$user;
    }

    /** Short label for logs, e.g. "superadmin#1". */
    public static function label()
    {
        $u = self::user();
        return $u ? substr($u['role'] . '#' . $u['id'], 0, 100) : 'anonymous';
    }

    /** Numeric Wenalytics user_id for CreatedBy/UpdatedBy columns (0 for local logins / no user). */
    public static function userId()
    {
        $u = self::user();
        return $u && $u['source'] === 'wenalytics' && ctype_digit((string) $u['id']) ? (int) $u['id'] : 0;
    }

    /** Stop the request unless an allowed user is logged in. */
    public static function requireUser($json = false)
    {
        $u = self::user();
        if ($u && empty($u['denied'])) {
            return $u;
        }
        if ($json) {
            po_json_error($u ? 'You do not have access to the Protech module' : 'Not logged in', $u ? 403 : 401);
        }
        if ($u) {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><meta charset="utf-8"><title>Access denied</title><div style="font-family:sans-serif;margin:3rem">'
                . '<h3>Access denied</h3><p>Your Wenalytics login (' . po_h($u['role']) . ') is not allowed to use the Protech module.</p>'
                . '<p><a href="' . po_h(po_wenalytics_url()) . '">Back to Wenalytics</a></p></div>';
            exit;
        }
        if (po_config('auth.mode', 'wenalytics') === 'local') {
            header('Location: ' . po_url('login.php'));
        } else {
            header('Location: ' . po_wenalytics_url(po_config('auth.wenalytics.login_path', 'Admin')));
        }
        exit;
    }

    // ------------------------------------------------------------- CSRF

    public static function csrfToken()
    {
        self::startSession();
        if (empty($_SESSION['po_csrf'])) {
            $_SESSION['po_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['po_csrf'];
    }

    public static function checkCsrf($token)
    {
        self::startSession();
        return is_string($token) && !empty($_SESSION['po_csrf']) && hash_equals($_SESSION['po_csrf'], $token);
    }

    /** For POST endpoints: token from X-CSRF-Token header or 'csrf' field. */
    public static function requireCsrf()
    {
        $token = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : (isset($_POST['csrf']) ? $_POST['csrf'] : '');
        if (!self::checkCsrf($token)) {
            if (self::wantsJson()) {
                po_json_error('Invalid CSRF token - reload the page', 403);
            }
            http_response_code(403);
            exit('Invalid CSRF token - go back and reload the page.');
        }
    }

    // ------------------------------------------------- module session

    public static function startSession()
    {
        if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('PROTECHONBOARD');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => po_base_path(),
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        // After decodeSession() PHP no longer picks the id up from the cookie by itself,
        // so the id is set explicitly (and remembered for restarts within the request).
        static $id = null;
        $fromCookie = false;
        if ($id === null) {
            $cookie = isset($_COOKIE['PROTECHONBOARD']) ? (string) $_COOKIE['PROTECHONBOARD'] : '';
            $fromCookie = (bool) preg_match('/^[A-Za-z0-9,\-]{22,128}$/', $cookie);
            $id = $fromCookie ? $cookie : session_create_id();
        }
        session_id($id);
        session_start();
        // Unknown/expired id from the cookie (or one chosen by someone else): never adopt it.
        if ($fromCookie && !$_SESSION) {
            session_regenerate_id(true);
        }
        $id = session_id();
    }

    /** Release the session lock before slow work (Protech calls, exports). */
    public static function closeSession()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function localLogin($username, $password)
    {
        $users = (array) po_config('auth.local_users', []);
        if (isset($users[$username]) && password_verify($password, $users[$username])) {
            self::startSession();
            session_regenerate_id(true);
            $_SESSION['po_local_user'] = $username;
            unset($_SESSION['po_csrf']);
            return true;
        }
        return false;
    }

    public static function logout()
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    public static function logoutUrl()
    {
        return po_config('auth.mode', 'wenalytics') === 'local'
            ? po_url('logout.php')
            : po_wenalytics_url('Admin/logout');
    }

    private static function wantsJson()
    {
        return (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
            || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);
    }

    private static function displayName(array $d)
    {
        foreach (['employee_name', 'user_name', 'client_name', 'email_id'] as $k) {
            if (!empty($d[$k])) {
                return (string) $d[$k];
            }
        }
        return 'User ' . $d['user_id'];
    }

    // ------------------------------------------- Wenalytics session bridge

    /** @return array|null decoded CI session data */
    private static function readWenalyticsSession()
    {
        $cfg = (array) po_config('auth.wenalytics', []);
        $cookie = isset($cfg['cookie_name']) ? $cfg['cookie_name'] : 'ci_session';
        $id = isset($_COOKIE[$cookie]) ? (string) $_COOKIE[$cookie] : '';
        if (!preg_match('/^[0-9a-f]{32,40}$/', $id)) {
            return null;
        }
        $path = !empty($cfg['save_path']) ? $cfg['save_path'] : ini_get('session.save_path');
        // "N;/path" and "N;MODE;/path" formats: the path is the last segment.
        if (strpos($path, ';') !== false) {
            $parts = explode(';', $path);
            $path = end($parts);
        }
        if ($path === '' || $path === false) {
            $path = sys_get_temp_dir();
        }
        $file = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . $cookie . $id;
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $expiration = isset($cfg['expiration']) ? (int) $cfg['expiration'] : 7200;
        clearstatcache(true, $file);
        if ($expiration > 0 && filemtime($file) + $expiration < time()) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }
        return self::decodeSession($raw);
    }

    /**
     * Decode 'php' serialize-handler session data without touching any real
     * session: a throw-away in-memory handler is installed, used and discarded,
     * then PHP's default handler is restored.
     */
    private static function decodeSession($raw)
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $prevName = session_name();
        // session_start() options persist as ini values for the request - restore them afterwards.
        $ini = [];
        foreach (['use_cookies', 'use_only_cookies', 'use_trans_sid', 'cache_limiter'] as $k) {
            $ini[$k] = ini_get('session.' . $k);
        }
        $handler = new Po_null_session_handler();
        session_set_save_handler($handler, false);
        session_name('PO_DECODE');
        session_id('podecode' . bin2hex(random_bytes(8)));
        $ok = @session_start(['use_cookies' => 0, 'use_only_cookies' => 0, 'use_trans_sid' => 0, 'cache_limiter' => '']);
        $data = null;
        if ($ok) {
            $_SESSION = [];
            if (@session_decode($raw)) {
                $data = $_SESSION;
            }
            $_SESSION = [];
            session_abort();
        }
        // Back to PHP's native files handler (new SessionHandler() would wrap the user handler).
        ini_set('session.save_handler', 'files');
        session_name($prevName);
        session_id('');
        foreach ($ini as $k => $v) {
            if ($v !== false) {
                ini_set('session.' . $k, $v);
            }
        }
        return is_array($data) ? $data : null;
    }
}

/** In-memory session handler used only for decoding; stores nothing. */
class Po_null_session_handler implements SessionHandlerInterface
{
    #[\ReturnTypeWillChange]
    public function open($path, $name) { return true; }
    #[\ReturnTypeWillChange]
    public function close() { return true; }
    #[\ReturnTypeWillChange]
    public function read($id) { return ''; }
    #[\ReturnTypeWillChange]
    public function write($id, $data) { return true; }
    #[\ReturnTypeWillChange]
    public function destroy($id) { return true; }
    #[\ReturnTypeWillChange]
    public function gc($max) { return 0; }
}

<?php
/** Local-mode logout (Wenalytics mode logs out through Wenalytics). */
require __DIR__ . '/core/bootstrap.php';
Auth::logout();
if (po_config('auth.mode', 'wenalytics') === 'local') {
    po_redirect('login.php');
}
header('Location: ' . po_wenalytics_url('Admin/logout'));
exit;

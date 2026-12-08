<?php
/** Standalone login - only used when app_config auth.mode = 'local'. */
require __DIR__ . '/core/bootstrap.php';
if (po_config('auth.mode', 'wenalytics') !== 'local') {
    header('Location: ' . po_wenalytics_url(po_config('auth.wenalytics.login_path', 'Admin')));
    exit;
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    usleep(300000);
    if (Auth::localLogin((string) (isset($_POST['username']) ? $_POST['username'] : ''), (string) (isset($_POST['password']) ? $_POST['password'] : ''))) {
        po_redirect('dashboard/');
    }
    $error = 'Invalid username or password';
}
$user = Auth::user();
if ($user) {
    po_redirect('dashboard/');
}
header('X-Frame-Options: DENY');
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login · <?= po_h(po_config('app_name', 'Protech Devices')) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"></head>
<body class="bg-light d-flex align-items-center" style="min-height:100vh">
<form class="card shadow-sm mx-auto" method="post" style="width:340px">
  <div class="card-body">
    <h1 class="h5 mb-3"><?= po_h(po_config('app_name', 'Protech Devices')) ?></h1>
    <?php if ($error): ?><div class="alert alert-danger py-2 small"><?= po_h($error) ?></div><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= po_h(Auth::csrfToken()) ?>">
    <input class="form-control mb-2" name="username" placeholder="Username" required autofocus>
    <input class="form-control mb-3" type="password" name="password" placeholder="Password" required>
    <button class="btn btn-primary w-100">Login</button>
  </div>
</form>
</body></html>

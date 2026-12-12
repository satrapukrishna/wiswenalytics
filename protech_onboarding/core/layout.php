<?php
/**
 * Shared page layout. Usage in a page:
 *     po_layout_start('Sensor Monitor', 'monitor', ['js' => ['monitor.js'], 'chart' => true]);
 *     ... page HTML ...
 *     po_layout_end();
 */

function po_nav_items()
{
    return [
        'dashboard'    => ['Dashboard',      'dashboard/',         'speedometer2'],
        'onboarding'   => ['Onboarding',     'onboarding/',        'plus-circle'],
        'devices'      => ['Devices',        'onboarding/device_list.php', 'hdd-network'],
        'sensors'      => ['Sensors',        'sensors/',           'broadcast'],
        'monitor'      => ['Sensor Monitor', 'sensor_monitor/',    'activity'],
        'reports'      => ['Reports',        'reports/',           'file-earmark-spreadsheet'],
        'categories'   => ['Categories',     'categories/',        'tags'],
        'device_types' => ['Device Types',   'device_types/',      'diagram-3'],
        'dummy'        => ['Dummy Devices',  'dummy/',             'box'],
        'logs'         => ['Sync Logs',      'dashboard/sync_logs.php', 'journal-text'],
        'system'       => ['Database',       'system/',            'database-gear'],
    ];
}

function po_layout_start($title, $active = '', array $opt = [])
{
    $user = Auth::requireUser();
    $csrf = Auth::csrfToken();
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    $app = po_config('app_name', 'Protech Devices');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= po_h($csrf) ?>">
<meta name="po-base" content="<?= po_h(po_base_path()) ?>">
<title><?= po_h($title) ?> · <?= po_h($app) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<link rel="stylesheet" href="<?= po_h(po_url('assets/css/app.css')) ?>?v=<?= PO_VERSION ?>">
</head>
<body class="bg-light">
<div class="po-shell">
  <aside class="po-sidebar bg-dark text-white">
    <div class="po-brand px-3 py-3 border-bottom border-secondary">
      <i class="bi bi-cpu"></i> <?= po_h($app) ?>
    </div>
    <nav class="nav flex-column py-2">
      <?php foreach (po_nav_items() as $key => $item): ?>
        <a class="nav-link px-3 <?= $key === $active ? 'active' : '' ?>" href="<?= po_h(po_url($item[1])) ?>">
          <i class="bi bi-<?= po_h($item[2]) ?> me-2"></i><?= po_h($item[0]) ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="mt-auto px-3 py-3 border-top border-secondary small">
      <?php if ($user['source'] === 'wenalytics'): ?>
        <a class="link-light text-decoration-none" href="<?= po_h(po_wenalytics_url($user['role'] === 'superadmin' ? 'Admin/super_admin' : 'Admin/Home')) ?>"><i class="bi bi-arrow-left"></i> Wenalytics</a>
      <?php endif; ?>
    </div>
  </aside>
  <main class="po-main">
    <header class="po-topbar bg-white border-bottom d-flex align-items-center px-3">
      <button class="btn btn-sm btn-outline-secondary d-lg-none me-2" type="button" id="poNavToggle"><i class="bi bi-list"></i></button>
      <h1 class="h5 mb-0"><?= po_h($title) ?></h1>
      <div class="ms-auto small text-muted">
        <i class="bi bi-person-circle"></i> <?= po_h($user['name']) ?>
        <span class="badge text-bg-light border"><?= po_h($user['role']) ?></span>
        · <a href="<?= po_h(Auth::logoutUrl()) ?>">Logout</a>
      </div>
    </header>
    <div class="container-fluid py-3">
      <div id="alerts"></div>
<?php
    $GLOBALS['PO_LAYOUT_OPT'] = $opt;
}

function po_layout_end()
{
    $opt = isset($GLOBALS['PO_LAYOUT_OPT']) ? $GLOBALS['PO_LAYOUT_OPT'] : [];
    ?>
    </div>
  </main>
</div>
<div class="po-busy d-none" id="busy"><div class="spinner-border text-primary" role="status"></div><div class="mt-2" id="busyText">Working…</div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (!empty($opt['chart'])): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<?php endif; ?>
<script src="<?= po_h(po_url('assets/js/app.js')) ?>?v=<?= PO_VERSION ?>"></script>
<?php foreach (isset($opt['js']) ? (array) $opt['js'] : [] as $js): ?>
<script src="<?= po_h(po_url('assets/js/' . $js)) ?>?v=<?= PO_VERSION ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/** Small helpers for server-rendered pages */
function po_badge_status($status)
{
    $map = ['SUCCESS' => 'success', 'PARTIAL' => 'warning', 'FAILED' => 'danger', 'SKIPPED' => 'secondary', 'RUNNING' => 'info',
        'ONLINE' => 'success', 'OFFLINE' => 'warning', 'DISCONNECTED' => 'danger'];
    $c = isset($map[$status]) ? $map[$status] : 'secondary';
    return '<span class="badge text-bg-' . $c . '">' . po_h($status) . '</span>';
}

function po_active_badge($active)
{
    return (int) $active ? '<span class="badge text-bg-success">Active</span>' : '<span class="badge text-bg-secondary">Inactive</span>';
}

/** Flash message stored in the module session, shown once. */
function po_flash($type = null, $message = null)
{
    Auth::startSession();
    if ($type !== null) {
        $_SESSION['po_flash'][] = [$type, $message];
        return '';
    }
    $out = '';
    foreach (isset($_SESSION['po_flash']) ? $_SESSION['po_flash'] : [] as $f) {
        $out .= '<div class="alert alert-' . po_h($f[0]) . ' alert-dismissible fade show py-2 small">' . po_h($f[1]) .
            '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }
    unset($_SESSION['po_flash']);
    return $out;
}

function po_redirect($path)
{
    header('Location: ' . po_url($path));
    exit;
}

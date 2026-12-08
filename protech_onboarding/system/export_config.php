<?php
/** GET: download the configuration export (same JSON as php database/config_transfer.php export). */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$sections = isset($_GET['sections']) ? array_values(array_intersect(Config_transfer::SECTIONS, (array) $_GET['sections'])) : Config_transfer::SECTIONS;
if (!$sections) {
    po_flash('warning', 'Choose at least one section to export.');
    po_redirect('system/');
}
$store = trim((string) po_get('store', ''));
$data = (new Config_transfer(po_app('db')))->export($sections, $store === '' ? null : $store);
$name = sprintf('protech_config_%s_%s.json', preg_replace('/[^A-Za-z0-9_-]/', '', (string) po_config('client.client_code', 'client')) ?: 'client', date('Ymd_His'));
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";

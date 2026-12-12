<?php
/** POST only: delete a dummy device with its sensors, mappings and reading history (real data is never touched). */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    po_redirect('dummy/');
}
Auth::requireCsrf();
try {
    $d = po_app('dummy')->deleteDevice((int) po_in('id'));
    po_flash('success', "Dummy device {$d['DeviceName']} ({$d['DeviceCode']}) deleted.");
} catch (InvalidArgumentException $e) {
    po_flash('danger', $e->getMessage());
} catch (DomainException $e) {
    po_flash('warning', $e->getMessage());
}
po_redirect('dummy/');

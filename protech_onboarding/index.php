<?php
/** Module entry: go to the dashboard. */
require __DIR__ . '/core/bootstrap.php';
Auth::requireUser();
po_redirect('dashboard/');

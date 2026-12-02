<?php
/**
 * We used to put buyers in front of the banks' desks at the warehouse. We finance our own
 * stock now, so this address — which is on old adverts, printed catalogues and other
 * people's links — sends everybody to the in-house finance page, permanently, carrying
 * the lot they were looking at with them.
 */
require_once __DIR__ . '/config.php';

$slug = input('vehicle');
header('Location: ' . url('in-house-finance.php', $slug !== '' ? ['vehicle' => $slug] : []), true, 301);
exit;

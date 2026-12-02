<?php
/**
 * Admin → Sold vehicles. Sold lots on their own, most recently sold first, kept out of
 * Vehicles & lots. The same list and bulk actions (undo sold, change how it sold).
 */
$_GET['status'] = 'sold';
$soldPage = true;
require __DIR__ . '/vehicles.php';

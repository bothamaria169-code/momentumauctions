<?php
/**
 * Selling to or through Momentum is no longer offered: every vehicle comes from a liquidation,
 * repossession or insolvency. Old links land on the home page section that explains it.
 */
require_once __DIR__ . '/config.php';
header('Location: ' . url('index.php') . '#our-vehicles', true, 301);
exit;

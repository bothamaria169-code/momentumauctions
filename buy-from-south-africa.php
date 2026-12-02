<?php
// Retired (it was BidCo's cross-border page). Old links go to About us.
require_once __DIR__ . '/config.php';
header('Location: ' . url('about.php'), true, 301);
exit;

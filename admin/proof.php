<?php
/**
 * Serves one proof-of-payment file. Staff can open any of them; a bidder can only open
 * their own. The folder itself is blocked by the web server, so this is the only way in.
 */
require_once dirname(__DIR__) . '/config.php';

$user = require_login();
$id = (int) input('id');

$stmt = db()->prepare('SELECT user_id, file_path, file_type FROM payments WHERE id = ?');
$stmt->execute([$id]);
$payment = $stmt->fetch();

if (!$payment || ((int) $payment['user_id'] !== (int) $user['id'] && ($user['role'] ?? '') !== 'admin')) {
    http_response_code(404);
    exit('Not found.');
}

$path = APP_ROOT . '/' . ltrim((string) $payment['file_path'], '/');
$real = realpath($path);
$base = realpath(APP_ROOT . '/uploads/payments');
if ($real === false || $base === false || !str_starts_with($real, $base) || !is_file($real)) {
    http_response_code(404);
    exit('The file is missing.');
}

$type = (string) ($payment['file_type'] ?: 'application/octet-stream');
header('Content-Type: ' . (in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true) ? $type : 'application/octet-stream'));
header('Content-Length: ' . filesize($real));
header('Content-Disposition: inline; filename="proof-of-payment-' . $id . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($real);

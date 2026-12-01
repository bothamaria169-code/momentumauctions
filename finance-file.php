<?php
/**
 * Serves one document a finance client uploaded (ID, statements, proof of payment…).
 * The uploads/finance folder is blocked by the web server, so this is the only way in, and it
 * needs the application's private quotation link (?t=) — the client's own, or the office's.
 */
require_once __DIR__ . '/config.php';

$application = finance_inhouse_find((string) input('t')) ?? (function_exists('buynow_find') ? buynow_find((string) input('t')) : null);   // finance or Pre-Auction
$file = $application['details']['docs'][input('d')]['files'][(int) input('i')] ?? null;
$real = $file ? realpath(APP_ROOT . '/' . ltrim((string) $file['path'], '/')) : false;
$base = realpath(APP_ROOT . '/uploads/finance');
if (!$file || $real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
    http_response_code(404);
    exit('Not found.');
}
$type = in_array($file['type'] ?? '', ['image/jpeg', 'application/pdf'], true) ? $file['type'] : 'application/octet-stream';
header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($real));
header('Content-Disposition: inline; filename="' . preg_replace('~[^a-z0-9-]~', '', (string) input('d')) . '-' . ((int) input('i') + 1) . ($type === 'application/pdf' ? '.pdf' : '.jpg') . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
readfile($real);

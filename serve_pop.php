<?php
// ============================================================
// serve_pop.php — securely stream a proof-of-payment file
//
// POP documents contain bank details, so they are never served
// directly from /uploads. Only an admin, or the owner of the
// document, may view one.
//
//   serve_pop.php?user_id=12      (admin viewing a submission)
//   serve_pop.php                 (a user viewing their own)
// ============================================================
session_start();
require 'config.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Not authorised.');
}

$meId    = (int)$_SESSION['user_id'];
$isAdmin = (($_SESSION['user_role'] ?? '') === 'admin');
$target  = isset($_GET['user_id']) ? (int)$_GET['user_id'] : $meId;

// Non-admins may only ever see their own document
if (!$isAdmin && $target !== $meId) {
    http_response_code(403);
    exit('Not authorised.');
}

try {
    $stmt = $pdo->prepare("SELECT pop_file_path, pop_file_type, pop_original_name FROM users WHERE id = ?");
    $stmt->execute([$target]);
    $row = $stmt->fetch();
} catch (Throwable $e) {
    error_log('serve_pop: ' . $e->getMessage());
    http_response_code(500);
    exit('Could not load the document.');
}

if (!$row || empty($row['pop_file_path'])) {
    http_response_code(404);
    exit('No proof of payment on file.');
}

// Resolve inside the uploads directory and refuse anything that escapes it
$base = realpath(__DIR__ . '/uploads');
$path = realpath(__DIR__ . '/' . $row['pop_file_path']);

if ($base === false || $path === false || strncmp($path, $base, strlen($base)) !== 0 || !is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}

$mime = $row['pop_file_type'] ?: 'application/octet-stream';
$name = $row['pop_original_name'] ?: basename($path);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' . rawurlencode($name) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);

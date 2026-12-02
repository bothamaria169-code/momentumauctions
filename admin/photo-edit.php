<?php
/**
 * The photo editor behind Admin → Approve new stock and the vehicle edit page
 * (assets/js/photo-editor.js): crop, rotate, brightness/contrast, blur a number plate, cover a
 * dealer's logo. No AI — the vehicle stays exactly as it is.
 *
 *   GET  ?image=ID           the photo's bytes, fetched here so the browser may edit it
 *                            (photos on other sites cannot be read back from a canvas)
 *   POST image=ID, photo     the edited JPEG: saved (on ImageKit when set up), replacing the
 *                            photo; the original's address is kept for duplicate checks
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$find = $pdo->prepare('SELECT i.*, v.slug FROM vehicle_images i JOIN vehicles v ON v.id = i.vehicle_id WHERE i.id = ?');

if (!is_post()) {
    $find->execute([(int) input('image')]);
    $image = $find->fetch();
    if (!$image) {
        http_response_code(404);
        exit;
    }
    $path = (string) $image['path'];
    if (preg_match('~^https?://~i', $path)) {
        // The full-size photo: an ImageKit variant at its largest, else the address as it is.
        $source = function_exists('imagekit_is_imagekit') && imagekit_is_imagekit($path) ? imagekit_variant($path, 'w-2000') : $path;
        $bytes = dealer_http_get($source, 40);
    } else {
        $file = realpath(APP_ROOT . '/' . ltrim($path, '/'));
        $bytes = $file && str_starts_with($file, realpath(APP_ROOT . '/uploads')) ? (string) file_get_contents($file) : null;
    }
    if (!$bytes || !@getimagesizefromstring($bytes)) {
        http_response_code(502);
        exit;
    }
    header('Content-Type: ' . (getimagesizefromstring($bytes)['mime'] ?? 'image/jpeg'));
    header('Cache-Control: private, max-age=300');
    echo $bytes;
    exit;
}

header('Content-Type: application/json');
if (!csrf_valid()) {
    echo json_encode(['ok' => false, 'error' => 'The page expired — reload it and try again.']);
    exit;
}
$find->execute([(int) input('image')]);
$image = $find->fetch();
$upload = $_FILES['photo'] ?? null;
if (!$image || !$upload || $upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 12 * 1024 * 1024
    || (getimagesize($upload['tmp_name'])['mime'] ?? '') !== 'image/jpeg') {
    echo json_encode(['ok' => false, 'error' => 'The edited photo did not arrive — try again.']);
    exit;
}

$vehicleId = (int) $image['vehicle_id'];
$dir = APP_ROOT . '/uploads/vehicles/' . $vehicleId;
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
$file = 'edit-' . (int) $image['id'] . '-' . date('YmdHis') . '.jpg';
move_uploaded_file($upload['tmp_name'], $dir . '/' . $file);
$local = 'uploads/vehicles/' . $vehicleId . '/' . $file;
[$full, $thumb] = [$local, $local];
if (function_exists('imagekit_ready') && imagekit_ready() && ($uploaded = imagekit_upload($dir . '/' . $file, ($image['slug'] ?: 'lot-' . $vehicleId) . '.jpg', 'vehicles/' . $vehicleId))) {
    [$full, $thumb] = [imagekit_variant($uploaded['url'], IMAGEKIT_FULL), imagekit_variant($uploaded['url'], IMAGEKIT_THUMB)];
    @unlink($dir . '/' . $file);
}
// Keep where the photo first came from, so duplicate checks still recognise the vehicle.
$pdo->prepare('UPDATE vehicle_images SET path = ?, thumb_path = ?, source_url = COALESCE(NULLIF(source_url, \'\'), ?) WHERE id = ?')
    ->execute([$full, $thumb, (string) $image['path'], (int) $image['id']]);
if (function_exists('imagekit_forget_local')) {
    imagekit_forget_local((string) $image['path'], (string) $image['thumb_path']);
}
echo json_encode(['ok' => true, 'src' => media($thumb), 'full' => media($full)]);

<?php
/**
 * PLEZZY Product Image Upload API (Admin Auth Required)
 * Endpoint:
 *   POST /api/upload
 * Supports:
 *   - multipart/form-data (`image` or `file` field)
 *   - application/json (`{ filename, dataUrl }`)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/admin_auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    PlezzyDB::json(['success' => false, 'error' => 'Method not allowed'], 405);
}

requireAdminAuth();

$uploadDir = __DIR__ . '/../assets/products';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0755, true);
}

$allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
$maxBytes = 8 * 1024 * 1024; // 8 MB

// Path 1: Multipart file upload
if (!empty($_FILES['image']) || !empty($_FILES['file'])) {
    $file = $_FILES['image'] ?? $_FILES['file'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        PlezzyDB::json(['success' => false, 'error' => 'Upload failed (code ' . $file['error'] . ')'], 400);
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        PlezzyDB::json(['success' => false, 'error' => 'Image is too large. Max allowed size is 8 MB.'], 400);
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        PlezzyDB::json(['success' => false, 'error' => 'Unsupported image type. Use JPG, PNG, WebP, or GIF.'], 400);
    }

    $bytes = @file_get_contents($file['tmp_name']);
    if ($bytes === false || @getimagesizefromstring($bytes) === false) {
        PlezzyDB::json(['success' => false, 'error' => 'Uploaded file is not a valid image.'], 400);
    }

    $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($file['name'], PATHINFO_FILENAME));
    if (empty($baseName)) $baseName = 'product';
    $filename = 'prod_' . substr($baseName, 0, 40) . '_' . substr(md5(uniqid('', true)), 0, 8) . '.' . $ext;
    $targetPath = $uploadDir . '/' . $filename;

    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
        PlezzyDB::json([
            'success' => true,
            'url' => '/assets/products/' . $filename,
            'filename' => $filename
        ], 201);
    }

    PlezzyDB::json(['success' => false, 'error' => 'Failed to save uploaded image.'], 500);
}

// Path 2: JSON base64 dataUrl upload (used by admin drag-and-drop optimizer)
$input = PlezzyDB::getJsonInput();
if (!empty($input['dataUrl']) && is_string($input['dataUrl'])) {
    if (!preg_match('/^data:image\/(jpeg|jpg|png|webp|gif);base64,(.+)$/i', $input['dataUrl'], $m)) {
        PlezzyDB::json(['success' => false, 'error' => 'Invalid image data format. Use JPG, PNG, WebP, or GIF.'], 400);
    }
    $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) === 0) {
        PlezzyDB::json(['success' => false, 'error' => 'Could not decode image data.'], 400);
    }
    if (strlen($bytes) > $maxBytes) {
        PlezzyDB::json(['success' => false, 'error' => 'Image is too large. Max allowed size is 8 MB.'], 400);
    }
    if (@getimagesizefromstring($bytes) === false) {
        PlezzyDB::json(['success' => false, 'error' => 'Uploaded data is not a valid image.'], 400);
    }

    $origName = (string)($input['filename'] ?? 'product');
    $baseName = preg_replace('/[^a-zA-Z0-9_-]/', '', pathinfo($origName, PATHINFO_FILENAME));
    if (empty($baseName)) $baseName = 'product';
    $filename = 'prod_' . substr($baseName, 0, 40) . '_' . substr(md5(uniqid('', true)), 0, 8) . '.' . $ext;
    $targetPath = $uploadDir . '/' . $filename;

    if (@file_put_contents($targetPath, $bytes, LOCK_EX) !== false) {
        PlezzyDB::json([
            'success' => true,
            'url' => '/assets/products/' . $filename,
            'filename' => $filename
        ], 201);
    }

    PlezzyDB::json(['success' => false, 'error' => 'Failed to save image on server.'], 500);
}

PlezzyDB::json(['success' => false, 'error' => 'No image provided.'], 400);

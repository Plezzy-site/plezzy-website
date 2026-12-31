<?php
/**
 * PLEZZY Product Catalog API (read-only)
 * The catalog lives in assets/products.json. To change a product, edit that file and deploy.
 *   GET /api/products
 *   GET /api/products/{id}
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/privacy_tools.php';

// Shop visits keep old sign-in records cleared
PlezzyPrivacy::scheduleCleanup();

function normalizeAvailability($status) {
    $s = strtolower(trim((string)$status));
    if ($s === 'available' || $s === 'in_stock' || $s === 'instock' || $s === 'active') return 'in_stock';
    if ($s === 'out_of_stock' || $s === 'outofstock' || $s === 'sold_out' || $s === 'soldout') return 'out_of_stock';
    if ($s === 'unavailable' || $s === 'hidden' || $s === 'inactive' || $s === 'disabled') return 'unavailable';
    if ($s === 'coming_soon' || $s === 'comingsoon' || $s === 'pre_order' || $s === 'preorder') return 'coming_soon';
    if ($s === 'limited' || $s === 'low_stock') return 'limited';
    return 'in_stock';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    PlezzyDB::json(['success' => false, 'error' => 'Method not allowed'], 405);
}

$products = array_map(function ($p) {
    $p['availability'] = normalizeAvailability($p['availability'] ?? 'in_stock');
    return $p;
}, PlezzyDB::readJson(__DIR__ . '/../assets/products.json', []));

$reqId = isset($_GET['id']) ? trim($_GET['id']) : '';
if ($reqId !== '') {
    foreach ($products as $p) {
        if (($p['id'] ?? '') === $reqId || ($p['slug'] ?? '') === $reqId) {
            PlezzyDB::json(['success' => true, 'product' => $p]);
        }
    }
    PlezzyDB::json(['success' => false, 'error' => 'Product not found'], 404);
}

PlezzyDB::json([
    'success' => true,
    'count' => count($products),
    'source' => 'code',
    'products' => $products
]);

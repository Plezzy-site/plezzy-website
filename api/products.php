<?php
/**
 * PLEZZY Product Catalog API (Hostinger MySQL & JSON Fallback)
 * Endpoints:
 *   GET    /api/products             (public)
 *   GET    /api/products/{id}        (public)
 *   POST   /api/products             (admin auth required - create or upsert)
 *   PUT    /api/products/{id}        (admin auth required - full update)
 *   PATCH  /api/products/{id}        (admin auth required - partial update, e.g. availability)
 *   DELETE /api/products/{id}        (admin auth required - delete)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/admin_auth.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = PlezzyDB::getConnection();
$productsFile = __DIR__ . '/../assets/products.json';

function normalizeAvailability($status) {
    $s = strtolower(trim((string)$status));
    if ($s === 'available' || $s === 'in_stock' || $s === 'instock' || $s === 'active') return 'in_stock';
    if ($s === 'out_of_stock' || $s === 'outofstock' || $s === 'sold_out' || $s === 'soldout') return 'out_of_stock';
    if ($s === 'unavailable' || $s === 'hidden' || $s === 'inactive' || $s === 'disabled') return 'unavailable';
    if ($s === 'coming_soon' || $s === 'comingsoon' || $s === 'pre_order' || $s === 'preorder') return 'coming_soon';
    if ($s === 'limited' || $s === 'low_stock') return 'limited';
    return 'in_stock';
}

function ensureAvailabilityColumn($pdo) {
    if (!$pdo) return;
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `products` LIKE 'availability'");
        $col = $stmt->fetch();
        if ($col && stripos((string)($col['Type'] ?? ''), 'enum(') !== false) {
            $pdo->exec("ALTER TABLE `products` MODIFY COLUMN `availability` VARCHAR(32) NOT NULL DEFAULT 'in_stock'");
        }
    } catch (Exception $e) {
        error_log('[API Products] Could not migrate availability column: ' . $e->getMessage());
    }
}

// ── GET /api/products (Public) ───────────────────────────────────────────────
if ($method === 'GET') {
    $reqId = isset($_GET['id']) ? trim($_GET['id']) : '';

    if ($pdo) {
        try {
            if (!empty($reqId)) {
                $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ? OR slug = ? LIMIT 1");
                $stmt->execute([$reqId, $reqId]);
                $row = $stmt->fetch();
                if (!$row) {
                    PlezzyDB::json(['success' => false, 'error' => 'Product not found'], 404);
                }
                PlezzyDB::json(['success' => true, 'product' => formatProductRow($row)]);
            }

            $stmt = $pdo->query("SELECT * FROM products ORDER BY created_at ASC");
            $rows = $stmt->fetchAll();
            $products = array_map('formatProductRow', $rows);

            if (empty($products) && file_exists($productsFile)) {
                $products = PlezzyDB::readJson($productsFile);
            }

            PlezzyDB::json([
                'success' => true,
                'count' => count($products),
                'source' => 'mysql',
                'products' => $products
            ]);
        } catch (Exception $e) {
            error_log('[API Products] MySQL read error: ' . $e->getMessage());
        }
    }

    $products = PlezzyDB::readJson($productsFile);
    if (!empty($reqId)) {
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
        'source' => 'json_fallback',
        'products' => $products
    ]);
}

// All write endpoints below require authenticated admin session
requireAdminAuth();
ensureAvailabilityColumn($pdo);

// ── PATCH /api/products/{id} (Partial Update: e.g. Availability Status) ──────
if ($method === 'PATCH') {
    $reqId = isset($_GET['id']) ? trim($_GET['id']) : '';
    $input = PlezzyDB::getJsonInput();
    if (empty($reqId)) $reqId = trim((string)($input['id'] ?? ''));

    if (empty($reqId)) {
        PlezzyDB::json(['success' => false, 'error' => 'Product ID is required'], 400);
    }

    $allowedMap = [
        'availability' => 'availability',
        'priceINR' => 'price_inr',
        'originalINR' => 'original_inr',
        'priceUSD' => 'price_usd',
        'name' => 'name',
        'subtitle' => 'subtitle',
        'category' => 'category',
        'badge' => 'badge',
        'tagline' => 'tagline',
        'role' => 'role',
        'image' => 'image'
    ];

    $setClauses = [];
    $params = [];
    $jsonUpdates = [];

    foreach ($allowedMap as $jsonKey => $colName) {
        if (array_key_exists($jsonKey, $input)) {
            $val = $input[$jsonKey];
            if ($jsonKey === 'availability') {
                $val = normalizeAvailability($val);
            } elseif ($jsonKey === 'priceINR' || $jsonKey === 'originalINR') {
                $val = intval($val);
            } else {
                $val = trim((string)$val);
            }
            $setClauses[] = "`$colName` = ?";
            $params[] = $val;
            $jsonUpdates[$jsonKey] = $val;
            if ($jsonKey === 'priceINR') {
                $jsonUpdates['price'] = $val;
                $jsonUpdates['priceNumeric'] = $val;
            }
        }
    }

    if (empty($jsonUpdates)) {
        PlezzyDB::json(['success' => false, 'error' => 'No valid fields provided to update'], 400);
    }

    $dbError = null;
    $updatedRow = null;
    $source = 'json_fallback';

    if ($pdo) {
        try {
            $params[] = $reqId;
            $params[] = $reqId;
            $sql = "UPDATE `products` SET " . implode(', ', $setClauses) . " WHERE `id` = ? OR `slug` = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $fetch = $pdo->prepare("SELECT * FROM `products` WHERE `id` = ? OR `slug` = ? LIMIT 1");
            $fetch->execute([$reqId, $reqId]);
            $row = $fetch->fetch();
            if ($row) {
                $updatedRow = formatProductRow($row);
                $source = 'mysql';
            }
        } catch (Exception $e) {
            $dbError = $e->getMessage();
            error_log('[API Products] MySQL PATCH error: ' . $dbError);
        }
    }

    // Also sync products.json
    $prods = PlezzyDB::readJson($productsFile);
    $foundIdx = -1;
    foreach ($prods as $k => $item) {
        if (($item['id'] ?? '') === $reqId || ($item['slug'] ?? '') === $reqId) {
            $prods[$k] = array_merge($item, $jsonUpdates);
            $foundIdx = $k;
            break;
        }
    }
    if ($foundIdx >= 0) {
        PlezzyDB::writeJson($productsFile, $prods);
    }

    if ($updatedRow === null && $foundIdx < 0) {
        PlezzyDB::json(['success' => false, 'error' => 'Product not found'], 404);
    }

    $resp = [
        'success' => true,
        'source' => $source,
        'product' => $updatedRow ?? $prods[$foundIdx]
    ];
    if ($dbError) $resp['warning'] = 'Saved to JSON fallback; MySQL update failed.';
    PlezzyDB::json($resp, 200);
}

// ── POST / PUT /api/products (Create or Full Update) ─────────────────────────
if ($method === 'POST' || $method === 'PUT') {
    $input = PlezzyDB::getJsonInput();
    if (empty($input['name'])) {
        PlezzyDB::json(['success' => false, 'error' => 'Product name is required'], 400);
    }

    $name = trim((string)$input['name']);
    $rawSlug = !empty($input['slug']) ? trim((string)$input['slug']) : $name;
    $slug = trim(strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $rawSlug)), '-');
    if (empty($slug)) $slug = 'product-' . substr((string)time(), -5);

    $reqId = isset($_GET['id']) ? trim($_GET['id']) : '';
    $id = !empty($reqId) ? $reqId : (!empty($input['id']) ? trim((string)$input['id']) : 'plz-' . $slug . '-' . substr((string)time(), -4));

    $priceINR = intval($input['priceINR'] ?? ($input['price'] ?? 0));
    if ($priceINR <= 0) {
        PlezzyDB::json(['success' => false, 'error' => 'Please enter a valid price in INR'], 400);
    }
    $originalINR = intval($input['originalINR'] ?? 0);
    if ($originalINR < 0) $originalINR = 0;

    $priceUSD = !empty($input['priceUSD']) ? trim((string)$input['priceUSD']) : ('$' . round($priceINR / 83) . '.00');
    $rating = floatval($input['rating'] ?? 4.9);
    if ($rating < 0 || $rating > 5) $rating = 4.9;
    $reviewsCount = max(0, intval($input['reviewsCount'] ?? 0));
    $image = !empty($input['image']) ? trim((string)$input['image']) : '/assets/products/cloud-nine-main.jpg';
    $subtitle = trim((string)($input['subtitle'] ?? ''));
    $category = strtoupper(trim((string)($input['category'] ?? 'STANDARD')));
    if (empty($category)) $category = 'STANDARD';
    $badge = trim((string)($input['badge'] ?? ''));
    $role = trim((string)($input['role'] ?? $subtitle));
    $tagline = trim((string)($input['tagline'] ?? $subtitle));
    $desc1 = trim((string)($input['desc1'] ?? ''));
    $desc2 = trim((string)($input['desc2'] ?? ''));
    $availability = normalizeAvailability($input['availability'] ?? 'in_stock');

    $imagesArr = (isset($input['images']) && is_array($input['images']) && count($input['images']) > 0)
        ? $input['images']
        : [['src' => $image, 'label' => $name]];
    $shadesArr = (isset($input['shades']) && is_array($input['shades']) && count($input['shades']) > 0)
        ? $input['shades']
        : [['name' => 'Signature', 'color' => '#ad3a68', 'desc' => 'Core finish', 'badge' => 'Signature']];
    $categoriesArr = (isset($input['categories']) && is_array($input['categories']) && count($input['categories']) > 0)
        ? array_values(array_unique(array_filter(array_map(fn($c) => strtoupper(trim((string)$c)), $input['categories']), fn($c) => $c !== 'HIM' && $c !== 'FOR HIM' && $c !== '')))
        : [$category, 'HER'];
    if (empty($categoriesArr)) $categoriesArr = [$category];
    $accordionsArr = (isset($input['accordions']) && is_array($input['accordions']) && count($input['accordions']) > 0)
        ? $input['accordions']
        : [
            ['title' => 'Benefits & Sensory Ritual', 'content' => 'Thoughtfully sculpted for smooth, comfortable solo or shared rituals.'],
            ['title' => 'Application & Care', 'content' => 'Clean with warm water and mild toy cleanser before and after use. Pat completely dry before charging.'],
            ['title' => 'Stealth Delivery & 1-Year Guarantee', 'content' => 'Shipped in plain, unbranded discreet packaging with neutral billing and a 1-year replacement guarantee.']
        ];

    $imagesJson = json_encode($imagesArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $shadesJson = json_encode($shadesArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $categoriesJson = json_encode($categoriesArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $accordionsJson = json_encode($accordionsArr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $source = 'json_fallback';
    $dbError = null;

    if ($pdo) {
        try {
            $sql = "INSERT INTO products (
                id, slug, name, subtitle, category, badge, role, tagline,
                price_inr, original_inr, price_usd, rating, reviews_count, image,
                images_json, shades_json, categories_json, desc1, desc2, accordions_json, availability
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?
            ) ON DUPLICATE KEY UPDATE
                slug = VALUES(slug),
                name = VALUES(name),
                subtitle = VALUES(subtitle),
                category = VALUES(category),
                badge = VALUES(badge),
                role = VALUES(role),
                tagline = VALUES(tagline),
                price_inr = VALUES(price_inr),
                original_inr = VALUES(original_inr),
                price_usd = VALUES(price_usd),
                rating = VALUES(rating),
                reviews_count = VALUES(reviews_count),
                image = VALUES(image),
                images_json = VALUES(images_json),
                shades_json = VALUES(shades_json),
                categories_json = VALUES(categories_json),
                desc1 = VALUES(desc1),
                desc2 = VALUES(desc2),
                accordions_json = VALUES(accordions_json),
                availability = VALUES(availability)";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $id, $slug, $name, $subtitle, $category, $badge, $role, $tagline,
                $priceINR, $originalINR, $priceUSD, $rating, $reviewsCount, $image,
                $imagesJson, $shadesJson, $categoriesJson, $desc1, $desc2, $accordionsJson, $availability
            ]);
            $source = 'mysql';
        } catch (Exception $e) {
            $dbError = $e->getMessage();
            error_log('[API Products] MySQL write error: ' . $dbError);
        }
    }

    $prods = PlezzyDB::readJson($productsFile);
    $idx = -1;
    foreach ($prods as $k => $item) {
        if (($item['id'] ?? '') === $id) { $idx = $k; break; }
    }

    $prodObj = [
        'id' => $id,
        'slug' => $slug,
        'name' => $name,
        'subtitle' => $subtitle,
        'category' => $category,
        'badge' => $badge,
        'role' => $role,
        'tagline' => $tagline,
        'priceINR' => $priceINR,
        'originalINR' => $originalINR,
        'priceUSD' => $priceUSD,
        'rating' => $rating,
        'reviewsCount' => $reviewsCount,
        'image' => $image,
        'images' => $imagesArr,
        'shades' => $shadesArr,
        'categories' => $categoriesArr,
        'desc1' => $desc1,
        'desc2' => $desc2,
        'accordions' => $accordionsArr,
        'availability' => $availability,
        'price' => $priceINR,
        'priceNumeric' => $priceINR
    ];

    if ($idx >= 0) {
        $prods[$idx] = array_merge($prods[$idx], $prodObj);
    } else {
        $prods[] = $prodObj;
    }
    PlezzyDB::writeJson($productsFile, $prods);

    $resp = ['success' => true, 'source' => $source, 'product' => $prodObj];
    if ($dbError) $resp['warning'] = 'Saved to JSON fallback; MySQL write failed.';
    PlezzyDB::json($resp, $method === 'PUT' ? 200 : 201);
}

// ── DELETE /api/products/{id} ────────────────────────────────────────────────
if ($method === 'DELETE') {
    $delId = isset($_GET['id']) ? trim($_GET['id']) : '';
    if (empty($delId)) {
        $input = PlezzyDB::getJsonInput();
        $delId = trim((string)($input['id'] ?? ''));
    }

    if (empty($delId)) {
        PlezzyDB::json(['success' => false, 'error' => 'Product ID is required'], 400);
    }

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("DELETE FROM products WHERE id = ?");
            $stmt->execute([$delId]);
        } catch (Exception $e) {
            error_log('[API Products] MySQL DELETE error: ' . $e->getMessage());
        }
    }

    $prods = PlezzyDB::readJson($productsFile);
    $filtered = array_values(array_filter($prods, fn($p) => ($p['id'] ?? '') !== $delId));
    PlezzyDB::writeJson($productsFile, $filtered);

    PlezzyDB::json(['success' => true, 'deletedId' => $delId]);
}

PlezzyDB::json(['success' => false, 'error' => 'Method not allowed'], 405);

/**
 * Format MySQL row into standard Plezzy Product Object
 */
function formatProductRow($row) {
    return [
        'id' => $row['id'],
        'slug' => $row['slug'],
        'name' => $row['name'],
        'subtitle' => $row['subtitle'],
        'category' => $row['category'],
        'badge' => $row['badge'],
        'role' => $row['role'],
        'tagline' => $row['tagline'],
        'priceINR' => intval($row['price_inr']),
        'originalINR' => intval($row['original_inr']),
        'priceUSD' => $row['price_usd'],
        'rating' => floatval($row['rating']),
        'reviewsCount' => intval($row['reviews_count']),
        'image' => $row['image'],
        'images' => !empty($row['images_json']) ? json_decode($row['images_json'], true) : [],
        'shades' => !empty($row['shades_json']) ? json_decode($row['shades_json'], true) : [],
        'categories' => array_values(array_filter((!empty($row['categories_json']) ? (json_decode($row['categories_json'], true) ?: []) : [$row['category']]), fn($c) => !in_array(strtoupper(trim((string)$c)), ['HIM', 'FOR HIM'], true))),
        'desc1' => $row['desc1'],
        'desc2' => $row['desc2'],
        'accordions' => !empty($row['accordions_json']) ? json_decode($row['accordions_json'], true) : [],
        'availability' => normalizeAvailability($row['availability'] ?? 'in_stock'),
        'price' => intval($row['price_inr']),
        'priceNumeric' => intval($row['price_inr']),
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at']
    ];
}

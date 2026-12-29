<?php
/**
 * PLEZZY Orders & Checkout API (Hostinger MySQL & JSON Fallback)
 *   POST /api/orders (create an order). View orders in the Hostinger database.
 */

require_once __DIR__ . '/db.php';

$method = $_SERVER['REQUEST_METHOD'];

// Shoppers can place orders. Nothing can be read, changed or deleted through the website.
if ($method !== 'POST') {
    PlezzyDB::json(['success' => false, 'error' => 'Method not allowed'], 405);
}

$pdo = PlezzyDB::getConnection();
$ordersFile = __DIR__ . '/../data/orders.json';
$customersFile = __DIR__ . '/../data/customers.json';

// ── POST /api/orders (Create Order) ───────────────────────────────────────────
if ($method === 'POST') {
    $payload = PlezzyDB::getJsonInput();

    // Create New Order Flow
    $orders = PlezzyDB::readJson($ordersFile, []);
    $orderId = 'PLZ-' . mt_rand(10000, 99999);
    $orderNumber = count($orders) + 1001;
    $now = date('c');
    $formattedDate = date('d M Y, h:i A');

    $cust = $payload['shipping'] ?? ($payload['customer'] ?? []);
    $fullName = trim($cust['fullName'] ?? ($cust['name'] ?? ''));
    $phone = trim($cust['phone'] ?? '');
    $email = strtolower(trim($cust['email'] ?? ''));
    $address = trim($cust['address'] ?? ($cust['street'] ?? ''));
    $apartment = trim($cust['apartment'] ?? ($cust['suite'] ?? ''));
    $city = trim($cust['city'] ?? '');
    $state = trim($cust['state'] ?? '');
    $pincode = trim($cust['pincode'] ?? ($cust['zip'] ?? ''));
    $country = trim($cust['country'] ?? 'India');
    $stealthInstructions = trim($cust['stealthInstructions'] ?? ($payload['stealthInstructions'] ?? '100% Plain packaging. Zero product names.'));

    // Never save an order that can't be delivered
    $rawItems = $payload['items'] ?? ($payload['cart'] ?? []);
    if (!is_array($rawItems) || count($rawItems) === 0) {
        PlezzyDB::json(['success' => false, 'error' => 'Your bag is empty.'], 422);
    }
    if ($fullName === '' || $phone === '' || $address === '' || $city === '' || $state === '' || $pincode === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        PlezzyDB::json(['success' => false, 'error' => 'Please go back and complete your contact and delivery details.'], 422);
    }

    // Normalize Items
    $items = [];
    foreach ($rawItems as $it) {
        $price = intval($it['priceINR'] ?? ($it['price'] ?? 1350));
        $qty = intval($it['quantity'] ?? 1);
        $items[] = [
            'id' => $it['id'] ?? 'item',
            'name' => $it['name'] ?? 'Plezzy Sensory Essential',
            'shade' => $it['shade'] ?? ($it['color'] ?? 'Signature'),
            'price' => $price,
            'quantity' => $qty,
            'image' => $it['image'] ?? '/assets/products/pocket-pebble-main.jpg'
        ];
    }

    $subtotal = array_reduce($items, fn($sum, $it) => $sum + ($it['price'] * $it['quantity']), 0);
    $discount = intval($payload['discountAmountINR'] ?? ($payload['discount'] ?? 0));
    $shipping = isset($payload['shippingCostINR']) ? intval($payload['shippingCostINR']) : ($subtotal >= 1000 ? 0 : 150);
    $total = max(0, $subtotal - $discount + $shipping);

    $paymentMethod = $payload['paymentMethod'] ?? 'card';
    $paymentMethodLabel = $paymentMethod === 'card' ? 'Card' : ($paymentMethod === 'cod' ? 'Cash on Delivery' : 'UPI');
    $paymentStatus = $paymentMethod === 'cod' ? 'Pending upon Delivery' : 'Paid';

    $trackingNumber = 'BD-' . mt_rand(10000000, 99999999);
    $carrier = 'BlueDart Discreet Express';
    $estimatedDelivery = '2-3 Business Days';
    $packagingType = '100% Plain Unmarked Eco-Kraft Box';
    $billingDescriptor = 'PLZ-WLNS CO';

    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';

    // Insert into MySQL
    $saved = false;
    if ($pdo) {
        try {
            $sql = "INSERT INTO orders (
                id, customer_name, customer_email, customer_phone,
                address, apartment, city, state, pincode, country,
                stealth_instructions, items_json, subtotal, discount, discount_code,
                shipping_cost, total_amount, currency, payment_method, payment_status,
                order_status, carrier, tracking_number, estimated_delivery,
                packaging_type, billing_descriptor, origin_ip, origin_city, origin_country, user_agent
            ) VALUES (
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, 'INR', ?, ?,
                'processing', ?, ?, ?,
                ?, ?, ?, ?, ?, ?
            )";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $orderId, $fullName, $email, $phone,
                $address, $apartment, $city, $state, $pincode, $country,
                $stealthInstructions, json_encode($items), $subtotal, $discount, $payload['appliedPromo'] ?? '',
                $shipping, $total, $paymentMethodLabel, $paymentStatus,
                $carrier, $trackingNumber, $estimatedDelivery,
                $packagingType, $billingDescriptor, $ip, $city, $country, $userAgent
            ]);

            $saved = true;

            // Update or Insert Customer
            updateCustomerInMySql($pdo, $email, $fullName, $phone, $city, $state, $country, $total, $orderId, $address);
        } catch (Exception $e) {
            error_log('[API Orders] MySQL insert error: ' . $e->getMessage());
        }
    }

    // Only confirm orders that are really in the database
    if (!$saved) {
        PlezzyDB::json(['success' => false, 'error' => 'Your order was not placed because of a problem on our side. Your bag is still saved, so please try again in a few minutes.'], 503);
    }

    // Build Standard Order Object
    $newOrder = [
        'id' => $orderId,
        'orderNumber' => $orderNumber,
        'createdAt' => $now,
        'formattedDate' => $formattedDate,
        'status' => 'processing',
        'customer' => [
            'fullName' => $fullName,
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
            'apartment' => $apartment,
            'city' => $city,
            'state' => $state,
            'pincode' => $pincode,
            'country' => $country,
            'stealthInstructions' => $stealthInstructions
        ],
        'origin' => [
            'ip' => $ip,
            'city' => $city,
            'country' => $country,
            'device' => 'Mobile / Desktop',
            'userAgent' => $userAgent
        ],
        'items' => $items,
        'pricing' => [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'discountCode' => $payload['appliedPromo'] ?? '',
            'shipping' => $shipping,
            'isFreeShipping' => $shipping === 0,
            'total' => $total,
            'currency' => 'INR',
            'formattedTotal' => '₹' . number_format($total)
        ],
        'payment' => [
            'method' => $paymentMethodLabel,
            'status' => $paymentStatus,
            'stealthBillingDescriptor' => $billingDescriptor
        ],
        'shipping' => [
            'carrier' => $carrier,
            'trackingNumber' => $trackingNumber,
            'estimatedDelivery' => $estimatedDelivery,
            'packagingType' => $packagingType
        ]
    ];

    // Dual-write to data/orders.json for JSON resilience
    array_unshift($orders, $newOrder);
    PlezzyDB::writeJson($ordersFile, $orders);

    PlezzyDB::json([
        'success' => true,
        'orderId' => $orderId,
        'order' => $newOrder
    ], 201);
}

/**
 * Update or Insert Customer Profile in MySQL
 */
function updateCustomerInMySql($pdo, $email, $fullName, $phone, $city, $state, $country, $amount, $orderId, $address) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM customers WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $existing = $stmt->fetch();

        if ($existing) {
            $addresses = !empty($existing['addresses_json']) ? json_decode($existing['addresses_json'], true) : [];
            if (!in_array($address, $addresses)) $addresses[] = $address;

            $sql = "UPDATE customers SET
                total_orders = total_orders + 1,
                total_spent = total_spent + ?,
                last_order_id = ?,
                last_order_date = NOW(),
                addresses_json = ?
                WHERE email = ?";
            $upStmt = $pdo->prepare($sql);
            $upStmt->execute([$amount, $orderId, json_encode($addresses), $email]);
        } else {
            $custId = 'CUST-' . substr(abs(crc32($email)), 0, 6);
            $sql = "INSERT INTO customers (
                id, full_name, email, phone, city, state, country,
                total_orders, total_spent, currency, last_order_id, last_order_date, addresses_json
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, 'INR', ?, NOW(), ?)";
            $inStmt = $pdo->prepare($sql);
            $inStmt->execute([
                $custId, $fullName, $email, $phone, $city, $state, $country,
                $amount, $orderId, json_encode([$address])
            ]);
        }
    } catch (Exception $e) {
        error_log('[API Customer] MySQL sync error: ' . $e->getMessage());
    }
}

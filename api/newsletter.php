<?php
/**
 * PLEZZY Newsletter & VIP Subscription API (Hostinger MySQL & Fallback)
 * Endpoints:
 *   POST /api/newsletter (Subscribe email, store in DB, send VIP welcome email)
 *   POST /api/newsletter?action=unsubscribe {token} (token comes from the link in the email)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';

$method = $_SERVER['REQUEST_METHOD'];
$pdo = PlezzyDB::getConnection();
$subscribersFile = __DIR__ . '/../data/subscribers.json';

// Auto-create table if not exists in MySQL
if ($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
            `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            `email` VARCHAR(191) NOT NULL,
            `status` ENUM('active', 'unsubscribed') NOT NULL DEFAULT 'active',
            `discount_code` VARCHAR(64) DEFAULT 'PLEZZY10',
            `ip_address` VARCHAR(64) DEFAULT NULL,
            `user_agent` TEXT DEFAULT NULL,
            `unsub_token` CHAR(48) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `idx_subscriber_email` (`email`),
            KEY `idx_subscriber_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        if (!$pdo->query("SHOW COLUMNS FROM `newsletter_subscribers` LIKE 'unsub_token'")->fetch()) {
            $pdo->exec("ALTER TABLE `newsletter_subscribers` ADD COLUMN `unsub_token` CHAR(48) DEFAULT NULL");
        }
    } catch (Exception $e) {
        error_log('[Newsletter] Auto-table error: ' . $e->getMessage());
    }
}

// ── POST /api/newsletter?action=unsubscribe ───────────────────────────────────
if ($method === 'POST' && ($_GET['action'] ?? '') === 'unsubscribe') {
    $token = PlezzyDB::getJsonInput()['token'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        PlezzyDB::json(['success' => false, 'error' => 'This link is not complete.'], 404);
    }
    if (!$pdo) {
        PlezzyDB::json(['success' => false, 'error' => 'Something went wrong on our side. Please try again in a few minutes.'], 503);
    }

    $found = false;
    try {
        $stmt = $pdo->prepare("SELECT id FROM newsletter_subscribers WHERE unsub_token = ? LIMIT 1");
        $stmt->execute([$token]);
        if ($row = $stmt->fetch()) {
            $found = true;
            $pdo->prepare("UPDATE newsletter_subscribers SET status = 'unsubscribed', ip_address = NULL, user_agent = NULL WHERE id = ?")->execute([$row['id']]);
        }
    } catch (Exception $e) {
        error_log('[Newsletter] Unsubscribe error: ' . $e->getMessage());
        PlezzyDB::json(['success' => false, 'error' => 'Something went wrong on our side. Please try again in a few minutes.'], 503);
    }

    $subscribers = PlezzyDB::readJson($subscribersFile, []);
    foreach ($subscribers as $i => $sub) {
        if (hash_equals((string)($sub['unsubToken'] ?? ''), $token)) {
            $found = true;
            $subscribers[$i]['status'] = 'unsubscribed';
            unset($subscribers[$i]['ip']);
            PlezzyDB::writeJson($subscribersFile, $subscribers);
        }
    }

    if (!$found) PlezzyDB::json(['success' => false, 'error' => 'This link is no longer in use.'], 404);
    PlezzyDB::json(['success' => true]);
}

// ── 1. POST /api/newsletter (Subscribe) ───────────────────────────────────────
if ($method === 'POST') {
    $input = PlezzyDB::getJsonInput();
    $email = strtolower(trim($input['email'] ?? ''));

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        PlezzyDB::json(['success' => false, 'error' => 'Please provide a valid email address.'], 400);
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $discountCode = 'PLEZZY10';
    $isNew = true;
    $unsubToken = bin2hex(random_bytes(24));

    // 1. Insert into MySQL
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT id, unsub_token FROM newsletter_subscribers WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $exists = $stmt->fetch();

            if ($exists) {
                $isNew = false;
                $unsubToken = $exists['unsub_token'] ?: $unsubToken; // links in earlier emails keep working
                $pdo->prepare("UPDATE newsletter_subscribers SET status = 'active', unsub_token = ?, updated_at = NOW() WHERE email = ?")->execute([$unsubToken, $email]);
            } else {
                $ins = $pdo->prepare("INSERT INTO newsletter_subscribers (email, status, discount_code, ip_address, user_agent, unsub_token) VALUES (?, 'active', ?, ?, ?, ?)");
                $ins->execute([$email, $discountCode, $ip, $userAgent, $unsubToken]);
            }
        } catch (Exception $e) {
            error_log('[Newsletter] MySQL error: ' . $e->getMessage());
        }
    }

    // 2. Dual-save to data/subscribers.json fallback
    $subscribers = PlezzyDB::readJson($subscribersFile, []);
    $found = false;
    foreach ($subscribers as &$sub) {
        if (($sub['email'] ?? '') === $email) {
            $sub['status'] = 'active';
            $sub['unsubToken'] = $unsubToken;
            $sub['updatedAt'] = date('c');
            $found = true;
            break;
        }
    }
    if (!$found) {
        $subscribers[] = [
            'email' => $email,
            'status' => 'active',
            'discountCode' => $discountCode,
            'ip' => $ip,
            'unsubToken' => $unsubToken,
            'createdAt' => date('c')
        ];
    }
    PlezzyDB::writeJson($subscribersFile, $subscribers);

    // 3. Send Luxury Branded VIP Welcome Email via PlezzyMailer
    $siteUrl = 'https://plezzy.in';
    $unsubUrl = $siteUrl . '/unsubscribe?t=' . $unsubToken;
    $subject = "Welcome to PLEZZY • Here is your 10% VIP gift";

    $htmlBody = '<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Welcome to PLEZZY</title>
<style>
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background-color: #08070b; color: #ffffff; padding: 36px 12px; margin: 0; }
  .card { max-width: 520px; margin: 0 auto; background: #14111a; border: 1px solid rgba(255,255,255,0.14); border-radius: 28px; padding: 40px 32px; text-align: center; box-shadow: 0 20px 60px rgba(0,0,0,0.6); }
  .brand-link { text-decoration: none; display: inline-block; }
  .brand { display: block; width: 190px; height: auto; border: 0; margin: 0 auto 14px auto; font-size: 30px; font-weight: 800; color: #efd0dd; }
  .tagline { font-size: 11px; text-transform: uppercase; letter-spacing: 0.25em; color: rgba(255,255,255,0.5); margin-bottom: 26px; }
  .title { font-size: 23px; font-weight: 700; color: #ffffff; margin-bottom: 12px; }
  .desc { font-size: 14px; color: rgba(255,255,255,0.75); line-height: 1.6; margin-bottom: 26px; }
  
  .code-container { background: rgba(173,20,87,0.12); border: 1.5px dashed #ca6692; border-radius: 20px; padding: 22px 16px; margin: 0 auto 24px auto; max-width: 340px; }
  .code-label { font-size: 11px; text-transform: uppercase; letter-spacing: 0.15em; color: rgba(255,255,255,0.7); margin-bottom: 6px; }
  .code-value { font-size: 30px; font-weight: 900; color: #e6b9cd; letter-spacing: 4px; font-family: monospace; }
  .code-hint { font-size: 11.5px; color: rgba(255,255,255,0.55); margin-top: 6px; }

  .btn-shop { display: inline-block; padding: 16px 42px; border-radius: 9999px; background: #ad1457; color: #ffffff !important; text-decoration: none; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.12em; margin-bottom: 18px; box-shadow: 0 10px 25px rgba(173,20,87,0.4); }
  
  .site-link-box { background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); border-radius: 14px; padding: 12px 16px; margin: 0 auto 28px auto; max-width: 380px; font-size: 12.5px; color: rgba(255,255,255,0.7); }
  .site-url { color: #e6b9cd !important; font-weight: 700; text-decoration: underline; word-break: break-all; }

  .guarantees { border-top: 1px solid rgba(255,255,255,0.08); padding-top: 20px; text-align: left; margin-bottom: 24px; }
  .guarantee-item { font-size: 12px; color: rgba(255,255,255,0.65); margin-bottom: 9px; display: flex; align-items: center; gap: 8px; }
  
  .footer { border-top: 1px solid rgba(255,255,255,0.06); padding-top: 18px; font-size: 11px; color: rgba(255,255,255,0.4); line-height: 1.6; }
  .footer-links { margin-top: 8px; }
  .footer-links a { color: rgba(255,255,255,0.6); text-decoration: none; margin: 0 8px; }
  .footer-links a:hover { color: #e6b9cd; }
</style>
</head>
<body>
<div class="card">
  <a href="' . $siteUrl . '" class="brand-link" target="_blank">
    <img class="brand" src="https://plezzy.in/assets/plezzy-logo-blush.png?v=1" alt="PLEZZY" width="190" height="38" border="0">
  </a>
  <div class="tagline">Everyday Essentials, Done Well</div>
  <div class="title">You\'re on the VIP list.</div>
  <div class="desc">
    Welcome to the PLEZZY insider circle. You\'ll receive discreet early access to our sensory drops, limited color editions, and member rituals.
  </div>

  <div class="code-container">
    <div class="code-label">Your VIP Welcome Gift</div>
    <div class="code-value">' . htmlspecialchars($discountCode) . '</div>
    <div class="code-hint">Use code at checkout for 10% off your entire order</div>
  </div>

  <div>
    <a href="' . $siteUrl . '?discount=' . htmlspecialchars($discountCode) . '" class="btn-shop" target="_blank">
      Shop The Editions &rarr;
    </a>
  </div>

  <div class="site-link-box">
    <span>Direct Site Link: </span>
    <a href="' . $siteUrl . '" class="site-url" target="_blank">' . $siteUrl . '</a>
  </div>

  <div class="guarantees">
    <div class="guarantee-item"><span>📦</span> 100% Plain unmarked protective packaging</div>
    <div class="guarantee-item"><span>🔒</span> Discreet neutral billing descriptor on bank statements</div>
    <div class="guarantee-item"><span>⚡</span> Express 2-3 day priority delivery across India</div>
  </div>

  <div class="footer">
    100% Confidential &bull; Plezzy Modern Intimate Essentials
    <div class="footer-links">
      <a href="' . $siteUrl . '" target="_blank">Visit Website (' . str_replace('https://', '', $siteUrl) . ')</a> &bull;
      <a href="' . $siteUrl . '/collections.html" target="_blank">Collections</a> &bull;
      <a href="' . $siteUrl . '/account.html" target="_blank">Account</a>
    </div>
    <div class="footer-links">
      You get this because you signed up at plezzy.in. <a href="' . $unsubUrl . '" target="_blank" style="color:#e6b9cd;text-decoration:underline;margin:0;">Unsubscribe</a>
    </div>
  </div>
</div>
</body>
</html>';

    $plainBody = "You're on the Plezzy list.\n\n"
        . "Your code for 10% off: {$discountCode}\n"
        . "Shop: {$siteUrl}\n\n"
        . "You get this because you signed up at plezzy.in.\nUnsubscribe: {$unsubUrl}";

    // Send VIP Welcome Email
    $mailResult = PlezzyMailer::send($email, $subject, $htmlBody, $plainBody);

    PlezzyDB::json([
        'success' => true,
        'message' => "You're in the loop! Check your inbox for your 10% VIP gift code.",
        'discountCode' => $discountCode,
        'email' => $email,
        'emailSent' => $mailResult['success'],
        'deliveryMethod' => $mailResult['method'] ?? 'unknown'
    ], 200);
}

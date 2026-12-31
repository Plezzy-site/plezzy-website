<?php
/**
 * PLEZZY Production OTP, Magic Link & Passkey (WebAuthn) Authentication API
 *
 * Actions:
 *   POST ?action=send                  -> Send 6-digit OTP + 1-click Magic Link via HA PlezzyMailer
 *   POST ?action=verify                -> Verify 6-digit OTP or Magic Link token
 *   GET/POST ?action=passkey_status    -> Check if device passkey (zero-email login) is supported/enrolled
 *   POST ?action=passkey_reg_options   -> Issue WebAuthn registration challenge (after email verification)
 *   POST ?action=passkey_reg_verify    -> Store verified SPKI public key credential
 *   POST ?action=passkey_auth_options  -> Issue WebAuthn login challenge
 *   POST ?action=passkey_auth_verify   -> Cryptographically verify Passkey signature via OpenSSL (no email needed)
 *   POST ?action=delete_account        -> Erase the signed-in shopper's account (needs a sign-in from the last 15 minutes)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/privacy_tools.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

@session_start();

$rawBody = file_get_contents('php://input');
$input = $rawBody ? json_decode($rawBody, true) : null;
if (!is_array($input)) {
    $input = $_POST;
}

$action = $_GET['action'] ?? ($input['action'] ?? '');

$storageDir = __DIR__ . '/../data';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0755, true);
}

$otpStoreFile      = $storageDir . '/otp_store.json';
$rateLimitFile     = $storageDir . '/otp_ratelimit.json';
$customersFile     = $storageDir . '/customers.json';
$passkeysFile      = $storageDir . '/passkeys.json';
$challengesFile    = $storageDir . '/webauthn_challenges.json';

function otpReadJson($file, $default = []) {
    if (!file_exists($file)) return $default;
    $raw = @file_get_contents($file);
    $data = $raw ? json_decode($raw, true) : null;
    return is_array($data) ? $data : $default;
}

function otpWriteJson($file, $data) {
    @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
}

function b64urlEncode($bin) {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64urlDecode($str) {
    $str = strtr((string)$str, '-_', '+/');
    $pad = strlen($str) % 4;
    if ($pad) {
        $str .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($str, true);
}

function getEffectiveHost() {
    $host = $_SERVER['HTTP_HOST'] ?? 'plezzy.in';
    $hostNoPort = explode(':', $host)[0];
    return strtolower(trim($hostNoPort)) ?: 'plezzy.in';
}

function getEffectiveOrigin() {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (intval($_SERVER['SERVER_PORT'] ?? 80) === 443);
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'plezzy.in';
    return $scheme . '://' . $host;
}

function ensureOtpTable($pdo) {
    if (!$pdo) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `otp_verifications` (
            `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            `email` VARCHAR(191) NOT NULL,
            `name` VARCHAR(191) DEFAULT NULL,
            `otp_code` VARCHAR(10) NOT NULL,
            `magic_token_hash` VARCHAR(128) DEFAULT NULL,
            `expires_at` DATETIME NOT NULL,
            `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
            `ip_address` VARCHAR(64) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_otp_lookup` (`email`, `otp_code`),
            KEY `idx_otp_expiry` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
        try {
            $pdo->exec("ALTER TABLE `otp_verifications` ADD COLUMN `magic_token_hash` VARCHAR(128) DEFAULT NULL AFTER `otp_code`");
        } catch (Exception $ignore) {}
    } catch (Exception $e) {
        error_log('[OTP] Auto-table error: ' . $e->getMessage());
    }
}

function finalizeVerifiedLogin($email, $userName, $customersFile) {
    $token = bin2hex(random_bytes(24));
    $customers = otpReadJson($customersFile, []);
    $customers[$email] = [
        'name' => $userName ?: explode('@', $email)[0],
        'email' => $email,
        'verified' => true,
        'last_login' => date('Y-m-d H:i:s')
    ];
    otpWriteJson($customersFile, $customers);

    $_SESSION['plezzy_verified_user'] = [
        'email' => $email,
        'name' => $customers[$email]['name'],
        'token' => $token,
        'at' => time()
    ];

    return [
        'name' => $customers[$email]['name'],
        'email' => $email,
        'token' => $token
    ];
}

// ==============================================================================
// 1. ACTION: SEND OTP + MAGIC LINK
// ==============================================================================
if ($action === 'send') {
    $name  = trim((string)($input['name'] ?? ''));
    $email = strtolower(trim((string)($input['email'] ?? '')));

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please provide a valid email address.']);
        exit();
    }

    if (empty($name)) {
        $name = explode('@', $email)[0];
    }

    // Rate limiting: 15s cooldown per email + max 10 requests per 15 min per email
    $now = time();
    $rl = otpReadJson($rateLimitFile, []);
    $entryRl = $rl[$email] ?? ['last_sent' => 0, 'window_start' => $now, 'count' => 0];
    if ($now - intval($entryRl['window_start']) > 900) {
        $entryRl = ['last_sent' => 0, 'window_start' => $now, 'count' => 0];
    }
    if ($now - intval($entryRl['last_sent']) < 15) {
        $wait = 15 - ($now - intval($entryRl['last_sent']));
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => "Please wait {$wait} seconds before requesting another code."]);
        exit();
    }
    if (intval($entryRl['count']) >= 10) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Too many verification attempts. Please wait 15 minutes and try again.']);
        exit();
    }

    // Generate cryptographic 6-digit OTP + 1-click Magic Link token
    $otp = strval(random_int(100000, 999999));
    $magicToken = bin2hex(random_bytes(24));
    $magicHash = hash('sha256', $magicToken);
    $expiresAt = $now + 600; // 10 minutes

    // Persist in JSON + Session
    $store = otpReadJson($otpStoreFile, []);
    $store[$email] = [
        'name' => $name,
        'email' => $email,
        'otp_hash' => hash('sha256', $otp),
        'magic_hash' => $magicHash,
        'attempts' => 0,
        'expires_at' => $expiresAt,
        'created_at' => $now
    ];
    otpWriteJson($otpStoreFile, $store);

    $_SESSION['plezzy_otp_' . $email] = [
        'otp_hash' => hash('sha256', $otp),
        'magic_hash' => $magicHash,
        'expires_at' => $expiresAt,
        'name' => $name
    ];

    // Record in MySQL if available
    $pdo = PlezzyDB::getConnection();
    if ($pdo) {
        ensureOtpTable($pdo);
        try {
            $stmt = $pdo->prepare("INSERT INTO otp_verifications (email, name, otp_code, magic_token_hash, expires_at, ip_address) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$email, $name, $otp, $magicHash, date('Y-m-d H:i:s', $expiresAt), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
        } catch (Exception $e) {
            error_log('[OTP] MySQL insert warning: ' . $e->getMessage());
        }
    }

    $origin = getEffectiveOrigin();
    $siteUrl = (strpos($origin, 'localhost') !== false || strpos($origin, '127.0.0.1') !== false)
        ? $origin
        : 'https://plezzy.in';
    $magicUrl = $siteUrl . '/login?magic=' . urlencode($magicToken) . '&email=' . urlencode($email);

    $subject = "Your Plezzy Verification Code: {$otp}";
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
    $safeMagicUrl = htmlspecialchars($magicUrl, ENT_QUOTES, 'UTF-8');

    $htmlMessage = '<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Your Plezzy Verification Code</title>
</head>
<body style="margin:0;padding:32px 14px;background-color:#f6f5f8;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;color:#1a030d;">
  <div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e2ea;border-radius:20px;padding:36px 28px;text-align:center;">
    <a href="' . $siteUrl . '" style="text-decoration:none;display:inline-block;margin-bottom:12px;"><img src="https://plezzy.in/assets/plezzy-header-logo.png?v=20261230_plum" alt="PLEZZY" width="180" height="36" border="0" style="display:block;width:180px;height:auto;border:0;font-size:28px;font-weight:800;color:#ad1457;"></a>
    <div style="font-size:11px;letter-spacing:0.16em;text-transform:uppercase;color:#6e6a76;margin-bottom:22px;">Discreet Account Access</div>

    <h1 style="font-size:21px;font-weight:700;color:#1a030d;margin:0 0 10px 0;">Verify Your Email</h1>
    <p style="font-size:14px;color:#4a4654;line-height:1.55;margin:0 0 24px 0;">
      Hello ' . $safeName . ',<br>
      Enter this 6-digit verification code to sign in to your Plezzy account:
    </p>

    <div style="display:inline-block;padding:16px 32px;border-radius:14px;background:#fbf3f7;border:1.5px solid #ad1457;font-size:32px;font-weight:800;letter-spacing:7px;color:#8a1046;font-family:\'Courier New\',Courier,monospace;margin-bottom:22px;">
      ' . $safeOtp . '
    </div>

    <div style="margin-bottom:24px;">
      <a href="' . $safeMagicUrl . '" style="display:inline-block;padding:13px 28px;border-radius:9999px;background:#ad1457;color:#ffffff;text-decoration:none;font-size:13px;font-weight:700;letter-spacing:0.03em;">
        Or Sign In With 1 Click &rarr;
      </a>
    </div>

    <p style="font-size:12px;color:#6e6a76;line-height:1.5;margin:0 0 20px 0;">
      This code and link expire in <strong>10 minutes</strong>.<br>
      If you did not request this login, you can safely ignore this email.
    </p>

    <div style="border-top:1px solid #ece9f1;padding-top:16px;font-size:11px;color:#8a8594;line-height:1.5;">
      100% Discreet &amp; Confidential &bull; <a href="' . $siteUrl . '" style="color:#ad1457;text-decoration:none;font-weight:600;">plezzy.in</a>
    </div>
  </div>
</body>
</html>';

    $plainMessage = "Hello {$name},\n\n"
        . "Your 6-digit Plezzy verification code is: {$otp}\n\n"
        . "Or verify instantly using this 1-click link:\n{$magicUrl}\n\n"
        . "This code expires in 10 minutes.\n"
        . "plezzy.in — Everyday essentials, done well.";

    // Dispatch through High-Availability Multi-Provider PlezzyMailer
    $mailResult = PlezzyMailer::send($email, $subject, $htmlMessage, $plainMessage);

    if (empty($mailResult['success'])) {
        // Roll back unused OTP so we never leave user trapped expecting an unsent email
        if ($pdo) {
            try {
                $pdo->prepare("DELETE FROM otp_verifications WHERE email = ? AND magic_token_hash = ?")->execute([$email, $magicHash]);
            } catch (Exception $e) {
                error_log('[OTP] MySQL rollback warning: ' . $e->getMessage());
            }
        }
        unset($store[$email]);
        otpWriteJson($otpStoreFile, $store);
        unset($_SESSION['plezzy_otp_' . $email]);

        http_response_code(503);
        echo json_encode([
            'success' => false,
            'emailSent' => false,
            'error' => 'Email delivery is temporarily unavailable. Please retry in a few seconds or use Passkey sign-in if enabled.',
            'deliveryMethod' => $mailResult['method'] ?? 'failed',
            'diagnostics' => $mailResult['error'] ?? 'All configured mail providers failed'
        ]);
        exit();
    }

    // Record rate-limit count only when mail dispatch succeeded
    $entryRl['last_sent'] = $now;
    $entryRl['count'] = intval($entryRl['count']) + 1;
    $rl[$email] = $entryRl;
    otpWriteJson($rateLimitFile, $rl);

    echo json_encode([
        'success' => true,
        'emailSent' => true,
        'message' => 'Verification code sent to ' . $email,
        'email' => $email,
        'name' => $name,
        'deliveryMethod' => $mailResult['method'] ?? 'SMTP',
        'provider' => $mailResult['provider'] ?? 'unknown',
        'expiresInSeconds' => 600
    ]);
    exit();
}

// ==============================================================================
// 2. ACTION: VERIFY OTP OR 1-CLICK MAGIC TOKEN
// ==============================================================================
if ($action === 'verify' || $action === 'verify_magic') {
    $email = strtolower(trim((string)($input['email'] ?? ($_GET['email'] ?? ''))));
    $otp   = trim((string)($input['otp'] ?? ''));
    $magic = trim((string)($input['magic'] ?? ($_GET['magic'] ?? '')));

    if (empty($email) || (empty($otp) && empty($magic))) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Email and verification code (or magic token) are required.']);
        exit();
    }

    $store = otpReadJson($otpStoreFile, []);
    $validEntry = $store[$email] ?? null;
    $isMatch = false;
    $isExpired = false;
    $userName = '';

    // Eight wrong codes locks this email until a new code is sent, wherever the code is checked
    if ($validEntry && intval($validEntry['attempts'] ?? 0) >= 8) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Too many incorrect attempts. Please request a new code.']);
        exit();
    }

    // 2a. Check MySQL first
    $pdo = PlezzyDB::getConnection();
    if ($pdo) {
        ensureOtpTable($pdo);
        try {
            if (!empty($magic)) {
                $mHash = hash('sha256', $magic);
                $stmt = $pdo->prepare("SELECT * FROM otp_verifications WHERE email = ? AND magic_token_hash = ? AND is_verified = 0 ORDER BY id DESC LIMIT 1");
                $stmt->execute([$email, $mHash]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM otp_verifications WHERE email = ? AND otp_code = ? AND is_verified = 0 ORDER BY id DESC LIMIT 1");
                $stmt->execute([$email, $otp]);
            }
            $row = $stmt->fetch();
            if ($row) {
                if (strtotime($row['expires_at']) < time()) {
                    $isExpired = true;
                } else {
                    $isMatch = true;
                    $userName = $row['name'] ?: $userName;
                    $pdo->prepare("UPDATE otp_verifications SET is_verified = 1 WHERE email = ?")->execute([$email]);
                }
            }
        } catch (Exception $e) {
            error_log('[OTP] Verify MySQL warning: ' . $e->getMessage());
        }
    }

    // 2b. Check JSON store
    if (!$isMatch && $validEntry) {
        if (time() > intval($validEntry['expires_at'])) {
            $isExpired = true;
        } else {
            $attempts = intval($validEntry['attempts'] ?? 0);

            if (!empty($magic) && !empty($validEntry['magic_hash'])) {
                if (hash_equals($validEntry['magic_hash'], hash('sha256', $magic))) {
                    $isMatch = true;
                    $userName = $validEntry['name'] ?? '';
                }
            } elseif (!empty($otp) && !empty($validEntry['otp_hash'])) {
                if (hash_equals($validEntry['otp_hash'], hash('sha256', $otp))) {
                    $isMatch = true;
                    $userName = $validEntry['name'] ?? '';
                } else {
                    $store[$email]['attempts'] = $attempts + 1;
                    otpWriteJson($otpStoreFile, $store);
                }
            }
        }
    }

    // 2c. Session fallback
    $sessOtp = $_SESSION['plezzy_otp_' . $email] ?? null;
    if (!$isMatch && is_array($sessOtp)) {
        if (time() <= intval($sessOtp['expires_at'] ?? 0)) {
            if (!empty($magic) && !empty($sessOtp['magic_hash']) && hash_equals($sessOtp['magic_hash'], hash('sha256', $magic))) {
                $isMatch = true;
                $userName = $sessOtp['name'] ?? $userName;
            } elseif (!empty($otp) && !empty($sessOtp['otp_hash']) && hash_equals($sessOtp['otp_hash'], hash('sha256', $otp))) {
                $isMatch = true;
                $userName = $sessOtp['name'] ?? $userName;
            }
        }
    }

    if ($isMatch) {
        unset($store[$email]);
        otpWriteJson($otpStoreFile, $store);
        unset($_SESSION['plezzy_otp_' . $email]);

        $user = finalizeVerifiedLogin($email, $userName, $customersFile);
        echo json_encode([
            'success' => true,
            'message' => 'Email verified successfully!',
            'user' => $user
        ]);
        exit();
    }

    if ($isExpired) {
        unset($store[$email]);
        otpWriteJson($otpStoreFile, $store);
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Verification code has expired. Please request a new one.']);
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid verification code. Please check and try again.']);
    exit();
}

// ==============================================================================
// 3. PASSKEY / BIOMETRIC PASSWORDLESS AUTH (WebAuthn Level 2, 100% Free, Zero Email)
// ==============================================================================
if ($action === 'passkey_status') {
    $email = strtolower(trim((string)($input['email'] ?? ($_GET['email'] ?? ''))));
    $passkeys = otpReadJson($passkeysFile, []);
    $hasForEmail = false;
    if ($email) {
        foreach ($passkeys as $pk) {
            if (($pk['email'] ?? '') === $email) {
                $hasForEmail = true;
                break;
            }
        }
    }
    echo json_encode([
        'success' => true,
        'supported' => function_exists('openssl_verify') && function_exists('openssl_pkey_get_public'),
        'hasPasskey' => $hasForEmail,
        'totalPasskeys' => count($passkeys)
    ]);
    exit();
}

if ($action === 'passkey_reg_options') {
    if (!function_exists('openssl_verify')) {
        http_response_code(501);
        echo json_encode(['success' => false, 'error' => 'OpenSSL extension not available for passkeys.']);
        exit();
    }

    $email = strtolower(trim((string)($input['email'] ?? '')));
    $authToken = trim((string)($input['authToken'] ?? ''));
    $sessUser = $_SESSION['plezzy_verified_user'] ?? null;

    if (!$sessUser || ($sessUser['email'] ?? '') !== $email || (!empty($authToken) && !hash_equals($sessUser['token'], $authToken))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Verify your email first before linking a Passkey.']);
        exit();
    }

    $rpId = getEffectiveHost();
    $challenge = b64urlEncode(random_bytes(32));
    $userName = $sessUser['name'] ?? explode('@', $email)[0];

    $challenges = otpReadJson($challengesFile, []);
    // Prune expired challenges
    $challenges = array_filter($challenges, fn($c) => ($c['expires_at'] ?? 0) > time());
    $challenges[$challenge] = [
        'type' => 'create',
        'email' => $email,
        'name' => $userName,
        'rpId' => $rpId,
        'expires_at' => time() + 180
    ];
    otpWriteJson($challengesFile, $challenges);

    echo json_encode([
        'success' => true,
        'options' => [
            'challenge' => $challenge,
            'rp' => ['name' => 'plezzy', 'id' => $rpId],
            'user' => [
                'id' => b64urlEncode(hash('sha256', $email, true)),
                'name' => $email,
                'displayName' => $userName
            ],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],   // ES256 (ECDSA P-256)
                ['type' => 'public-key', 'alg' => -257]  // RS256 (RSA)
            ],
            'authenticatorSelection' => [
                'residentKey' => 'preferred',
                'userVerification' => 'preferred'
            ],
            'timeout' => 60000,
            'attestation' => 'none'
        ]
    ]);
    exit();
}

if ($action === 'passkey_reg_verify') {
    $credId     = trim((string)($input['credentialId'] ?? ''));
    $clientData = trim((string)($input['clientDataJSON'] ?? ''));
    $spkiB64    = trim((string)($input['publicKeySpki'] ?? ''));
    $alg        = intval($input['alg'] ?? -7);
    $email      = strtolower(trim((string)($input['email'] ?? '')));
    $authToken  = trim((string)($input['authToken'] ?? ''));

    $sessUser = $_SESSION['plezzy_verified_user'] ?? null;
    if (!$sessUser || ($sessUser['email'] ?? '') !== $email || (!empty($authToken) && !hash_equals($sessUser['token'], $authToken))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Session expired. Verify email first.']);
        exit();
    }

    $cdRaw = b64urlDecode($clientData);
    $cdJson = $cdRaw ? json_decode($cdRaw, true) : null;
    if (!is_array($cdJson) || ($cdJson['type'] ?? '') !== 'webauthn.create') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid passkey registration payload.']);
        exit();
    }

    $challenge = $cdJson['challenge'] ?? '';
    $challenges = otpReadJson($challengesFile, []);
    $chalEntry = $challenges[$challenge] ?? null;
    if (!$chalEntry || ($chalEntry['type'] ?? '') !== 'create' || time() > intval($chalEntry['expires_at']) || ($chalEntry['email'] ?? '') !== $email) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Passkey challenge expired or invalid.']);
        exit();
    }

    $spkiDer = b64urlDecode($spkiB64);
    if (!$spkiDer || !$credId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Browser did not provide an exportable public key.']);
        exit();
    }

    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spkiDer), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $pubKey = @openssl_pkey_get_public($pem);
    if (!$pubKey) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported passkey algorithm.']);
        exit();
    }

    // Consume challenge and save passkey
    unset($challenges[$challenge]);
    otpWriteJson($challengesFile, $challenges);

    $passkeys = otpReadJson($passkeysFile, []);
    $passkeys[$credId] = [
        'credentialId' => $credId,
        'email' => $email,
        'name' => $sessUser['name'] ?? explode('@', $email)[0],
        'publicKeyPem' => $pem,
        'alg' => $alg,
        'createdAt' => date('c')
    ];
    otpWriteJson($passkeysFile, $passkeys);

    echo json_encode([
        'success' => true,
        'message' => 'Passkey enabled for instant passwordless sign-in!'
    ]);
    exit();
}

if ($action === 'passkey_auth_options') {
    $email = strtolower(trim((string)($input['email'] ?? '')));
    $rpId = getEffectiveHost();
    $challenge = b64urlEncode(random_bytes(32));

    $challenges = otpReadJson($challengesFile, []);
    $challenges = array_filter($challenges, fn($c) => ($c['expires_at'] ?? 0) > time());
    $challenges[$challenge] = [
        'type' => 'get',
        'rpId' => $rpId,
        'expires_at' => time() + 180
    ];
    otpWriteJson($challengesFile, $challenges);

    $passkeys = otpReadJson($passkeysFile, []);
    $allowCredentials = [];
    if ($email) {
        foreach ($passkeys as $cid => $pk) {
            if (($pk['email'] ?? '') === $email) {
                $allowCredentials[] = ['type' => 'public-key', 'id' => $cid];
            }
        }
    }

    echo json_encode([
        'success' => true,
        'options' => [
            'challenge' => $challenge,
            'rpId' => $rpId,
            'allowCredentials' => $allowCredentials,
            'userVerification' => 'preferred',
            'timeout' => 60000
        ]
    ]);
    exit();
}

if ($action === 'passkey_auth_verify') {
    $credId     = trim((string)($input['credentialId'] ?? ''));
    $clientData = trim((string)($input['clientDataJSON'] ?? ''));
    $authData   = trim((string)($input['authenticatorData'] ?? ''));
    $sig        = trim((string)($input['signature'] ?? ''));

    $passkeys = otpReadJson($passkeysFile, []);
    $pk = $passkeys[$credId] ?? null;
    if (!$pk) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Passkey not recognized on this site. Please sign in once with Email Code.']);
        exit();
    }

    $cdRaw = b64urlDecode($clientData);
    $adRaw = b64urlDecode($authData);
    $sigRaw = b64urlDecode($sig);
    $cdJson = $cdRaw ? json_decode($cdRaw, true) : null;

    if (!$cdJson || !$adRaw || strlen($adRaw) < 37 || !$sigRaw || ($cdJson['type'] ?? '') !== 'webauthn.get') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Malformed passkey assertion.']);
        exit();
    }

    $challenge = $cdJson['challenge'] ?? '';
    $challenges = otpReadJson($challengesFile, []);
    $chalEntry = $challenges[$challenge] ?? null;
    if (!$chalEntry || ($chalEntry['type'] ?? '') !== 'get' || time() > intval($chalEntry['expires_at'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Passkey login challenge expired. Please try again.']);
        exit();
    }

    // Consume challenge immediately (single use)
    unset($challenges[$challenge]);
    otpWriteJson($challengesFile, $challenges);

    // Check RP ID hash & User Present (UP) flag
    $expectedRpHash = hash('sha256', $chalEntry['rpId'], true);
    $actualRpHash = substr($adRaw, 0, 32);
    $flags = ord($adRaw[32]);
    if (!hash_equals($expectedRpHash, $actualRpHash) || ($flags & 0x01) !== 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Origin or user presence verification failed.']);
        exit();
    }

    // Verify cryptographic signature against stored PEM public key
    $signedBytes = $adRaw . hash('sha256', $cdRaw, true);
    $verified = @openssl_verify($signedBytes, $sigRaw, $pk['publicKeyPem'], OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Passkey cryptographic signature failed.']);
        exit();
    }

    $user = finalizeVerifiedLogin($pk['email'], $pk['name'], $customersFile);
    echo json_encode([
        'success' => true,
        'message' => 'Signed in instantly with Passkey!',
        'user' => $user
    ]);
    exit();
}

// ==============================================================================
// 4. ACTION: DELETE ACCOUNT
// ==============================================================================
if ($action === 'delete_account') {
    // JSON only: other websites cannot send that here with the shopper's session
    $isJson = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$isJson) {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit();
    }

    $email = strtolower(trim((string)($input['email'] ?? '')));
    $sessUser = $_SESSION['plezzy_verified_user'] ?? null;
    if ($email === '' || !$sessUser || ($sessUser['email'] ?? '') !== $email || time() - intval($sessUser['at'] ?? 0) > 900) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Please confirm it is you with a new code first.']);
        exit();
    }

    try {
        PlezzyPrivacy::eraseAccount($email);
    } catch (Throwable $e) {
        error_log('[Privacy] Account deletion failed: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['success' => false, 'error' => 'Your account was not fully deleted because of a problem on our side. Please try again, or email ' . SUPPORT_EMAIL . '.']);
        exit();
    }

    $_SESSION = [];
    session_destroy();
    echo json_encode(['success' => true]);
    exit();
}

http_response_code(404);
echo json_encode(['success' => false, 'error' => 'Unknown action. Use ?action=send or ?action=verify']);

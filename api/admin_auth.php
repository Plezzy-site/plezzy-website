<?php
/**
 * PLEZZY Admin Authentication & Session Manager
 * Endpoints:
 *   GET  /api/admin/auth?action=status  -> { configured, authenticated }
 *   POST /api/admin/auth?action=setup   -> One-time password creation (only when unconfigured)
 *   POST /api/admin/auth?action=login   -> Verify password and issue Bearer session token
 *   POST /api/admin/auth?action=logout  -> Revoke current session token
 *   POST /api/admin/auth?action=change  -> Change admin password (requires auth + current password)
 *
 * Security notes:
 *   - Credentials are NEVER stored in code or committed to git.
 *   - Password hash lives in gitignored, .htaccess-protected `data/admin.auth.json`.
 *   - Active session tokens live in gitignored, .htaccess-protected `data/admin.sessions.json`.
 */

require_once __DIR__ . '/db.php';

function adminAuthFile() {
    return PlezzyDB::getDataDir() . '/admin.auth.json';
}

function adminSessionsFile() {
    return PlezzyDB::getDataDir() . '/admin.sessions.json';
}

function isAdminConfigured() {
    $cfg = PlezzyDB::readJson(adminAuthFile(), []);
    return !empty($cfg['passwordHash']);
}

function extractAdminToken() {
    $headers = [];
    if (function_exists('getallheaders')) {
        $raw = getallheaders();
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                $headers[strtolower($k)] = $v;
            }
        }
    }
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers['authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['HTTP_X_ADMIN_TOKEN'])) {
        $headers['x-admin-token'] = $_SERVER['HTTP_X_ADMIN_TOKEN'];
    }

    if (!empty($headers['x-admin-token'])) {
        return trim($headers['x-admin-token']);
    }
    if (!empty($headers['authorization']) && preg_match('/^Bearer\s+(.+)$/i', $headers['authorization'], $m)) {
        return trim($m[1]);
    }
    if (!empty($_COOKIE['plezzy_admin_token'])) {
        return trim($_COOKIE['plezzy_admin_token']);
    }
    return '';
}

function cleanExpiredSessions($sessions) {
    $now = time();
    $clean = [];
    foreach ($sessions as $s) {
        if (!empty($s['tokenHash']) && !empty($s['expiresAt']) && intval($s['expiresAt']) > $now) {
            $clean[] = $s;
        }
    }
    return $clean;
}

function issueAdminSession() {
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiresAt = time() + (30 * 24 * 60 * 60); // 30 days

    $sessions = cleanExpiredSessions(PlezzyDB::readJson(adminSessionsFile(), []));
    $sessions[] = [
        'tokenHash' => $tokenHash,
        'createdAt' => time(),
        'expiresAt' => $expiresAt,
        'userAgent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 120)
    ];
    // Keep at most 20 active sessions
    if (count($sessions) > 20) {
        $sessions = array_slice($sessions, -20);
    }
    PlezzyDB::writeJson(adminSessionsFile(), $sessions);

    // Also set HttpOnly cookie for convenience
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == '443');
    @setcookie('plezzy_admin_token', $token, [
        'expires' => $expiresAt,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    return $token;
}

function verifyAdminSession($token = null) {
    if ($token === null) $token = extractAdminToken();
    if (empty($token) || !isAdminConfigured()) return false;

    $tokenHash = hash('sha256', $token);
    $sessions = cleanExpiredSessions(PlezzyDB::readJson(adminSessionsFile(), []));
    foreach ($sessions as $s) {
        if (hash_equals($s['tokenHash'], $tokenHash)) {
            return true;
        }
    }
    return false;
}

function requireAdminAuth() {
    if (!isAdminConfigured()) {
        PlezzyDB::json([
            'success' => false,
            'error' => 'Admin password is not configured yet. Open /admin to complete setup.',
            'setupRequired' => true
        ], 403);
    }
    if (!verifyAdminSession()) {
        PlezzyDB::json([
            'success' => false,
            'error' => 'Admin authentication required. Please sign in again.',
            'authRequired' => true
        ], 401);
    }
}

// ── Direct HTTP Endpoint Dispatch ────────────────────────────────────────────
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = isset($_GET['action']) ? trim($_GET['action']) : '';

    if ($method === 'GET' && ($action === '' || $action === 'status')) {
        PlezzyDB::json([
            'success' => true,
            'configured' => isAdminConfigured(),
            'authenticated' => verifyAdminSession()
        ]);
    }

    if ($method === 'POST' && $action === 'setup') {
        if (isAdminConfigured()) {
            PlezzyDB::json([
                'success' => false,
                'error' => 'Admin password is already set. Please sign in.'
            ], 409);
        }
        $input = PlezzyDB::getJsonInput();
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 6) {
            PlezzyDB::json([
                'success' => false,
                'error' => 'Please choose a password of at least 6 characters.'
            ], 400);
        }

        $saved = PlezzyDB::writeJson(adminAuthFile(), [
            'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
            'createdAt' => date('c'),
            'updatedAt' => date('c')
        ]);
        if (!$saved) {
            PlezzyDB::json([
                'success' => false,
                'error' => 'Could not save admin credentials on the server.'
            ], 500);
        }

        $token = issueAdminSession();
        PlezzyDB::json([
            'success' => true,
            'configured' => true,
            'authenticated' => true,
            'token' => $token,
            'message' => 'Admin password set successfully.'
        ], 201);
    }

    if ($method === 'POST' && $action === 'login') {
        if (!isAdminConfigured()) {
            PlezzyDB::json([
                'success' => false,
                'error' => 'No admin password set yet. Complete setup first.',
                'setupRequired' => true
            ], 409);
        }
        $input = PlezzyDB::getJsonInput();
        $password = (string)($input['password'] ?? '');
        $cfg = PlezzyDB::readJson(adminAuthFile(), []);
        if (empty($password) || !password_verify($password, $cfg['passwordHash'] ?? '')) {
            PlezzyDB::json([
                'success' => false,
                'error' => 'Incorrect password. Please try again.'
            ], 401);
        }
        $token = issueAdminSession();
        PlezzyDB::json([
            'success' => true,
            'configured' => true,
            'authenticated' => true,
            'token' => $token
        ]);
    }

    if ($method === 'POST' && $action === 'logout') {
        $token = extractAdminToken();
        if (!empty($token)) {
            $tokenHash = hash('sha256', $token);
            $sessions = cleanExpiredSessions(PlezzyDB::readJson(adminSessionsFile(), []));
            $filtered = array_values(array_filter($sessions, fn($s) => !hash_equals($s['tokenHash'], $tokenHash)));
            PlezzyDB::writeJson(adminSessionsFile(), $filtered);
        }
        @setcookie('plezzy_admin_token', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        PlezzyDB::json(['success' => true, 'authenticated' => false]);
    }

    if ($method === 'POST' && $action === 'change') {
        requireAdminAuth();
        $input = PlezzyDB::getJsonInput();
        $currentPassword = (string)($input['currentPassword'] ?? '');
        $newPassword = (string)($input['newPassword'] ?? '');
        if (strlen($newPassword) < 6) {
            PlezzyDB::json(['success' => false, 'error' => 'New password must be at least 6 characters.'], 400);
        }
        $cfg = PlezzyDB::readJson(adminAuthFile(), []);
        if (!password_verify($currentPassword, $cfg['passwordHash'] ?? '')) {
            PlezzyDB::json(['success' => false, 'error' => 'Current password is incorrect.'], 401);
        }
        PlezzyDB::writeJson(adminAuthFile(), [
            'passwordHash' => password_hash($newPassword, PASSWORD_DEFAULT),
            'createdAt' => $cfg['createdAt'] ?? date('c'),
            'updatedAt' => date('c')
        ]);
        // Rotate sessions and issue fresh token for current browser
        PlezzyDB::writeJson(adminSessionsFile(), []);
        $token = issueAdminSession();
        PlezzyDB::json([
            'success' => true,
            'token' => $token,
            'message' => 'Admin password updated successfully.'
        ]);
    }

    PlezzyDB::json(['success' => false, 'error' => 'Unsupported auth request'], 400);
}

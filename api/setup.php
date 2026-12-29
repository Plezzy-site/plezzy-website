<?php
/**
 * PLEZZY Hostinger Database & High-Availability Email Diagnostics Manager
 * Access in browser: https://plezzy.in/api/setup.php
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/admin_auth.php';

// This page can change database and email credentials: signed-in admin only
if (!verifyAdminSession()) {
    http_response_code(401);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in required</title></head>'
        . '<body style="font-family:sans-serif;max-width:420px;margin:18vh auto;padding:0 24px;text-align:center;color:#2c2128">'
        . '<h1 style="font-size:22px">Sign in required</h1><p>Sign in to the admin panel, then open this page again.</p>'
        . '<p><a href="/admin" style="color:#ad3a68">Go to admin sign-in</a></p></body></html>';
    exit();
}
header('Cache-Control: no-store');

$msg = '';
$msgType = '';

/**
 * Save mail & DB overrides to git-ignored `api/mail.local.php`
 * so `git pull` / Hostinger deployments never wipe live secrets.
 */
function saveLocalConfigSettings($settings) {
    $guard = "if (basename(__FILE__) === basename(\$_SERVER['SCRIPT_FILENAME'] ?? '')) { http_response_code(403); exit; }\n\n";
    $lines = [
        "<?php",
        "// PLEZZY Deployment-Safe Local Configuration (gitignored)",
        "// Saved via /api/setup.php on " . date('Y-m-d H:i:s'),
        "",
        $guard
    ];

    $scalarKeys = [
        'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT',
        'SMTP_HOST', 'SMTP_PORT', 'SMTP_SECURE', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM_EMAIL', 'SMTP_FROM_NAME',
        'SMTP2_HOST', 'SMTP2_PORT', 'SMTP2_SECURE', 'SMTP2_USER', 'SMTP2_PASS', 'SMTP2_FROM_EMAIL',
        'BREVO_API_KEY', 'BREVO_FROM_EMAIL',
        'RESEND_API_KEY', 'RESEND_FROM_EMAIL',
        'MAILJET_API_KEY', 'MAILJET_SECRET_KEY', 'MAILJET_FROM_EMAIL',
        'GAS_WEBHOOK_URL', 'GAS_WEBHOOK_TOKEN'
    ];

    foreach ($scalarKeys as $key) {
        if (array_key_exists($key, $settings)) {
            $val = $settings[$key];
            $lines[] = "if (!defined('{$key}')) define('{$key}', " . var_export($val, true) . ");";
        }
    }

    $file = __DIR__ . '/mail.local.php';
    $written = @file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX);
    if ($written !== false && function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true); // use the new settings on the very next request
    }
    return $written;
}

function getCurrentSettingsSnapshot() {
    return [
        'DB_HOST' => DB_HOST,
        'DB_NAME' => DB_NAME,
        'DB_USER' => DB_USER,
        'DB_PASS' => DB_PASS,
        'DB_PORT' => intval(DB_PORT),
        'SMTP_HOST' => SMTP_HOST,
        'SMTP_PORT' => intval(SMTP_PORT),
        'SMTP_SECURE' => SMTP_SECURE,
        'SMTP_USER' => SMTP_USER,
        'SMTP_PASS' => SMTP_PASS,
        'SMTP_FROM_EMAIL' => SMTP_FROM_EMAIL,
        'SMTP_FROM_NAME' => SMTP_FROM_NAME,
        'SMTP2_HOST' => SMTP2_HOST,
        'SMTP2_PORT' => intval(SMTP2_PORT),
        'SMTP2_SECURE' => SMTP2_SECURE,
        'SMTP2_USER' => SMTP2_USER,
        'SMTP2_PASS' => SMTP2_PASS,
        'SMTP2_FROM_EMAIL' => SMTP2_FROM_EMAIL,
        'BREVO_API_KEY' => BREVO_API_KEY,
        'BREVO_FROM_EMAIL' => BREVO_FROM_EMAIL,
        'RESEND_API_KEY' => RESEND_API_KEY,
        'RESEND_FROM_EMAIL' => RESEND_FROM_EMAIL,
        'MAILJET_API_KEY' => MAILJET_API_KEY,
        'MAILJET_SECRET_KEY' => MAILJET_SECRET_KEY,
        'MAILJET_FROM_EMAIL' => MAILJET_FROM_EMAIL,
        'GAS_WEBHOOK_URL' => GAS_WEBHOOK_URL,
        'GAS_WEBHOOK_TOKEN' => GAS_WEBHOOK_TOKEN,
    ];
}

// 1. Handle DB Config Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_db_config') {
    $newHost = trim($_POST['db_host'] ?? 'localhost');
    $newName = trim($_POST['db_name'] ?? '');
    $newUser = trim($_POST['db_user'] ?? '');
    $newPass = trim($_POST['db_pass'] ?? '');
    if ($newPass === '') $newPass = DB_PASS;
    $newPort = intval($_POST['db_port'] ?? 3306);

    try {
        $testDsn = "mysql:host={$newHost};port={$newPort};dbname={$newName};charset=utf8mb4";
        $testPdo = new PDO($testDsn, $newUser, $newPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 4,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]);

        // Create the tables only in an empty database. database.sql also resets every
        // product to its original price, stock and text, so never run it on a live store.
        $hasTables = (bool) $testPdo->query("SHOW TABLES")->fetchColumn();
        $sqlFile = __DIR__ . '/../database.sql';
        if (!$hasTables && file_exists($sqlFile)) {
            $testPdo->exec(file_get_contents($sqlFile));
        }

        $snap = getCurrentSettingsSnapshot();
        $snap['DB_HOST'] = $newHost;
        $snap['DB_NAME'] = $newName;
        $snap['DB_USER'] = $newUser;
        $snap['DB_PASS'] = $newPass;
        $snap['DB_PORT'] = $newPort;

        if (saveLocalConfigSettings($snap) !== false) {
            // Reload so the status below is checked with the settings just saved
            header('Location: ?saved=db', true, 303);
            exit();
        }
        $msg = "The database accepted these details, but the server could not save them. Check that the api folder is writable.";
        $msgType = "error";
    } catch (Exception $e) {
        $msg = "Nothing was saved. The database refused these details: " . htmlspecialchars($e->getMessage());
        $msgType = "error";
    }
}

// 2. Handle Primary / Secondary SMTP Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_smtp_config') {
    $snap = getCurrentSettingsSnapshot();
    $snap['SMTP_HOST'] = trim($_POST['smtp_host'] ?? 'smtp.hostinger.com');
    $snap['SMTP_PORT'] = intval($_POST['smtp_port'] ?? 465);
    $snap['SMTP_SECURE'] = trim($_POST['smtp_secure'] ?? 'ssl');
    $snap['SMTP_USER'] = trim($_POST['smtp_user'] ?? '');
    if (!empty($_POST['smtp_pass'])) {
        $snap['SMTP_PASS'] = trim($_POST['smtp_pass']);
    }
    $snap['SMTP_FROM_EMAIL'] = trim($_POST['smtp_from_email'] ?? 'support@plezzy.in');
    $snap['SMTP_FROM_NAME'] = trim($_POST['smtp_from_name'] ?? 'PLEZZY VIP');

    $snap['SMTP2_HOST'] = trim($_POST['smtp2_host'] ?? 'smtp.gmail.com');
    $snap['SMTP2_PORT'] = intval($_POST['smtp2_port'] ?? 465);
    $snap['SMTP2_SECURE'] = trim($_POST['smtp2_secure'] ?? 'ssl');
    $snap['SMTP2_USER'] = trim($_POST['smtp2_user'] ?? '');
    if (!empty($_POST['smtp2_pass'])) {
        $snap['SMTP2_PASS'] = trim($_POST['smtp2_pass']);
    }

    if (saveLocalConfigSettings($snap)) {
        $msg = "SMTP settings saved to mail.local.php! Run a Live Email Test below.";
        $msgType = "success";
    } else {
        $msg = "Failed to write api/mail.local.php. Check folder permissions.";
        $msgType = "error";
    }
}

// 3. Handle Free High-Availability HTTP APIs & Apps Script Relay
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_ha_providers') {
    $snap = getCurrentSettingsSnapshot();
    if (!empty($_POST['brevo_api_key'])) $snap['BREVO_API_KEY'] = trim($_POST['brevo_api_key']);
    if (isset($_POST['clear_brevo'])) $snap['BREVO_API_KEY'] = '';
    $snap['BREVO_FROM_EMAIL'] = trim($_POST['brevo_from_email'] ?? '');

    if (!empty($_POST['resend_api_key'])) $snap['RESEND_API_KEY'] = trim($_POST['resend_api_key']);
    if (isset($_POST['clear_resend'])) $snap['RESEND_API_KEY'] = '';
    $snap['RESEND_FROM_EMAIL'] = trim($_POST['resend_from_email'] ?? '');

    if (!empty($_POST['mailjet_api_key'])) $snap['MAILJET_API_KEY'] = trim($_POST['mailjet_api_key']);
    if (!empty($_POST['mailjet_secret_key'])) $snap['MAILJET_SECRET_KEY'] = trim($_POST['mailjet_secret_key']);
    $snap['MAILJET_FROM_EMAIL'] = trim($_POST['mailjet_from_email'] ?? '');

    $snap['GAS_WEBHOOK_URL'] = trim($_POST['gas_webhook_url'] ?? '');
    if (!empty($_POST['gas_webhook_token'])) $snap['GAS_WEBHOOK_TOKEN'] = trim($_POST['gas_webhook_token']);

    if (saveLocalConfigSettings($snap)) {
        @unlink(__DIR__ . '/../data/mailer_health.json');
        $msg = "Free HA provider pipeline updated and saved to mail.local.php!";
        $msgType = "success";
    } else {
        $msg = "Failed to write api/mail.local.php.";
        $msgType = "error";
    }
}

// 4. Send Test Email (OTP + Diagnostics)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_test_email') {
    $testTo = trim($_POST['test_email'] ?? '');
    if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
        $msg = "Invalid recipient email address.";
        $msgType = "error";
    } else {
        $testCode = strval(random_int(100000, 999999));
        $testSubject = "PLEZZY Verification Test Code: {$testCode}";
        $siteUrl = 'https://plezzy.in';
        $testBody = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;background:#ffffff;border:1px solid #e5e2ea;color:#0e0c12;padding:32px 24px;border-radius:20px;max-width:480px;margin:0 auto;text-align:center;">
          <a href="' . $siteUrl . '" style="text-decoration:none;"><h1 style="color:#f82793;font-size:28px;margin:0 0 6px 0;">plezzy.</h1></a>
          <p style="font-size:13px;color:#666;margin:0 0 18px 0;">HA Email Pipeline Test</p>
          <div style="background:#fff0f7;border:1.5px solid #f82793;border-radius:14px;padding:16px;margin-bottom:18px;">
            <p style="font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#444;margin:0 0 6px 0;">Test OTP Code</p>
            <h2 style="color:#e0157e;font-size:28px;margin:0;letter-spacing:4px;">' . $testCode . '</h2>
          </div>
          <p style="font-size:12px;color:#666;">If you received this email, your PLEZZY OTP &amp; VIP email delivery pipeline is healthy.</p>
        </div>';

        $result = PlezzyMailer::send($testTo, $testSubject, $testBody);
        $attemptsTxt = '';
        if (!empty($result['attempts'])) {
            $parts = [];
            foreach ($result['attempts'] as $a) {
                $parts[] = $a['provider'] . ': ' . ($a['success'] ? 'OK' : ($a['error'] ?? 'FAIL'));
            }
            $attemptsTxt = '<br><small>Pipeline log: ' . htmlspecialchars(implode(' | ', $parts)) . '</small>';
        }
        if ($result['success']) {
            $msg = "Test email delivered to " . htmlspecialchars($testTo) . " via <strong>" . htmlspecialchars($result['method']) . "</strong>!" . $attemptsTxt;
            $msgType = "success";
        } else {
            $msg = "Email send failed: " . htmlspecialchars($result['error'] ?? 'Unknown error') . $attemptsTxt;
            $msgType = "error";
        }
    }
}

// Check database status
$isConnected = false;
$tablesInfo = [];
$errorNotice = '';
try {
    $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4";
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
    $isConnected = true;
    foreach (['products', 'orders', 'customers', 'newsletter_subscribers', 'otp_verifications', 'admin_settings'] as $tbl) {
        try {
            $tablesInfo[$tbl] = $pdo->query("SELECT COUNT(*) AS c FROM `{$tbl}`")->fetch()['c'];
        } catch (Exception $ex) {
            $tablesInfo[$tbl] = 'Missing';
        }
    }
} catch (Exception $e) {
    $errorNotice = $e->getMessage();
}

if (($_GET['saved'] ?? '') === 'db' && $msg === '') {
    $msg = $isConnected
        ? "Database details saved. The store is connected."
        : "Database details were saved, but the store could not connect. Enter the details again below.";
    $msgType = $isConnected ? "success" : "error";
}

$mailSummary = PlezzyMailer::getStatusSummary();
$configuredList = $mailSummary['configured'];
$hasDedicatedProvider = $mailSummary['hasDedicatedProvider'];
$hasSmtpConfigured = !empty(SMTP_USER) && !empty(SMTP_PASS);
$spfRecords = @dns_get_record('plezzy.in', DNS_TXT) ?: [];
$spfTxt = '';
foreach ($spfRecords as $rec) {
    if (isset($rec['txt']) && stripos($rec['txt'], 'v=spf1') !== false) {
        $spfTxt = $rec['txt'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Plezzy &bull; High-Availability Email &amp; Database Setup</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      background: #ffffff;
      color: #0e0c12;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      padding: 32px 16px;
      display: flex;
      justify-content: center;
    }
    .container { width: 100%; max-width: 740px; }
    .brand { font-size: 28px; font-weight: 800; color: #f82793; letter-spacing: -0.04em; margin-bottom: 4px; }
    .subtitle { font-size: 13px; color: #666; margin-bottom: 24px; }
    .card-section {
      background: #faf9fb; border: 1px solid #e5e2ea; border-radius: 18px;
      padding: 22px; margin-bottom: 20px;
    }
    .card-title { font-size: 15px; font-weight: 700; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .status-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 9999px; font-size: 11.5px; font-weight: 700; }
    .status-connected { background: #ecfdf5; border: 1px solid #a7f3d0; color: #047857; }
    .status-warning { background: #fffbeb; border: 1px solid #fde68a; color: #b45309; }
    .status-disconnected { background: #fff1f2; border: 1px solid #fecdd3; color: #be123c; }
    .table-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #ece9f1; font-size: 13px; }
    .table-row:last-child { border-bottom: none; }
    .form-group { margin-bottom: 13px; }
    label { display: block; font-size: 11px; font-weight: 700; color: #4a4654; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 0.04em; }
    input, select {
      width: 100%; background: #ffffff; border: 1px solid #d4cfd9; border-radius: 10px;
      padding: 10px 12px; color: #0e0c12; font-size: 13px; outline: none;
    }
    input:focus, select:focus { border-color: #f82793; }
    button {
      width: 100%; background: #f82793; color: #ffffff; border: none; border-radius: 10px;
      padding: 12px; font-size: 13px; font-weight: 700; cursor: pointer; margin-top: 4px;
    }
    button:hover { background: #d41c7b; }
    .btn-secondary { background: #0e0c12; }
    .btn-secondary:hover { background: #26222f; }
    .alert { padding: 12px 16px; border-radius: 12px; font-size: 12.5px; margin-bottom: 18px; line-height: 1.5; }
    .alert-success { background: #ecfdf5; border: 1px solid #10b981; color: #065f46; }
    .alert-error { background: #fff1f2; border: 1px solid #f43f5e; color: #9f1239; }
    .guide-box {
      background: #fff5fa; border: 1px solid #fbcfe8; border-radius: 12px;
      padding: 14px; font-size: 12px; line-height: 1.6; margin-bottom: 16px; color: #3f3b47;
    }
    .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    pre {
      background: #14111a; color: #f4f2f7; padding: 12px; border-radius: 10px;
      font-size: 11px; overflow-x: auto; margin-top: 8px; line-height: 1.45;
    }
    @media (max-width: 600px) { .grid-2 { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
<div class="container">
  <div class="brand">plezzy.</div>
  <div class="subtitle">Hostinger MySQL &amp; Free High-Availability Email Failover Console</div>

  <?php if (!empty($msg)): ?>
    <div class="alert alert-<?php echo $msgType; ?>"><?php echo $msg; ?></div>
  <?php endif; ?>

  <?php if (!$hasDedicatedProvider): ?>
    <div class="guide-box">
      <strong>Action Recommended for 99.9% Inbox Delivery:</strong>
      Your domain DNS currently has SPF <code><?php echo htmlspecialchars($spfTxt ?: 'outlook-only -all'); ?></code> and only PHP <code>mail()</code> is active.
      Configure <strong>at least 1 free provider below</strong> (Microsoft 365 SMTP, Brevo 300/day free API, Resend 3,000/mo free API, or Google Apps Script Gmail Relay — 0 cost, takes 2 minutes) so Gmail never drops or spam-filters verification codes.
    </div>
  <?php endif; ?>

  <!-- 1. HA Pipeline Status -->
  <div class="card-section">
    <div class="card-title">
      Active Failover Chain
      <?php if ($hasDedicatedProvider): ?>
        <span class="status-badge status-connected" style="margin-left:auto;">HA Failover Active</span>
      <?php else: ?>
        <span class="status-badge status-warning" style="margin-left:auto;">Native PHP mail() fallback</span>
      <?php endif; ?>
    </div>
    <p style="font-size:12.5px;color:#555;margin-bottom:10px;">
      Emails try providers in order until the first succeeds:
      <strong><?php echo htmlspecialchars(implode(' → ', $configuredList)); ?></strong>
    </p>
    <?php if (!empty($spfTxt)): ?>
      <div style="font-size:11.5px;color:#666;">Live DNS SPF: <code><?php echo htmlspecialchars($spfTxt); ?></code></div>
    <?php endif; ?>
  </div>

  <!-- 2. Live Email Test -->
  <div class="card-section">
    <div class="card-title">Live OTP Inbox Test</div>
    <form method="POST" action="">
      <input type="hidden" name="action" value="send_test_email">
      <div class="form-group">
        <label>Test Recipient Email</label>
        <input type="email" name="test_email" placeholder="you@gmail.com" value="<?php echo htmlspecialchars($_POST['test_email'] ?? ''); ?>" required>
      </div>
      <button type="submit">Send Test Verification Email Now &rarr;</button>
    </form>
  </div>

  <!-- 3. Free High-Availability HTTP APIs & Zero-Cost Google Apps Script Relay -->
  <div class="card-section">
    <div class="card-title">Free HTTP Email APIs &amp; Apps Script Relay (Port 443 Failover)</div>
    <div class="guide-box">
      <strong>Fastest Free Backup (0 DNS changes): Google Apps Script Web App Relay</strong>
      <ol style="margin-left:18px;margin-top:6px;">
        <li>Open <a href="https://script.new" target="_blank" style="color:#f82793;font-weight:700;">script.new</a> signed into your Gmail/Workspace account.</li>
        <li>Paste this 11-line script, click <strong>Deploy &rarr; New deployment &rarr; Web app</strong> (Execute as: <em>Me</em>, Who has access: <em>Anyone</em>):</li>
      </ol>
<pre>function doPost(e) {
  var d = JSON.parse(e.postData.contents);
  var SECRET = "CHANGE_ME_SECRET";
  if (SECRET &amp;&amp; d.token !== SECRET) return ContentService.createTextOutput(JSON.stringify({success:false,error:"Unauthorized"}));
  MailApp.sendEmail({ to: d.to, subject: d.subject, htmlBody: d.html, body: d.text || "", name: d.fromName || "PLEZZY", replyTo: d.replyTo || "" });
  return ContentService.createTextOutput(JSON.stringify({success:true})).setMimeType(ContentService.MimeType.JSON);
}</pre>
    </div>

    <form method="POST" action="">
      <input type="hidden" name="action" value="save_ha_providers">
      <div class="grid-2">
        <div class="form-group">
          <label>Google Apps Script Web App URL (100/day Gmail, 1500/day Workspace FREE)</label>
          <input type="url" name="gas_webhook_url" value="<?php echo htmlspecialchars(GAS_WEBHOOK_URL); ?>" placeholder="https://script.google.com/macros/s/.../exec">
        </div>
        <div class="form-group">
          <label>Apps Script Secret Token</label>
          <input type="password" name="gas_webhook_token" value="" placeholder="<?php echo !empty(GAS_WEBHOOK_TOKEN) ? 'Configured (leave blank to keep)' : 'Optional shared secret'; ?>">
        </div>
      </div>

      <div class="grid-2">
        <div class="form-group">
          <label>Brevo API Key (300 free/day forever)</label>
          <input type="password" name="brevo_api_key" value="" placeholder="<?php echo !empty(BREVO_API_KEY) ? 'Configured (leave blank to keep)' : 'xkeysib-...'; ?>">
        </div>
        <div class="form-group">
          <label>Brevo Sender Email</label>
          <input type="email" name="brevo_from_email" value="<?php echo htmlspecialchars(BREVO_FROM_EMAIL); ?>" placeholder="support@plezzy.in">
        </div>
      </div>

      <div class="grid-2">
        <div class="form-group">
          <label>Resend API Key (3,000 free/month)</label>
          <input type="password" name="resend_api_key" value="" placeholder="<?php echo !empty(RESEND_API_KEY) ? 'Configured (leave blank to keep)' : 're_...'; ?>">
        </div>
        <div class="form-group">
          <label>Resend Sender Email</label>
          <input type="email" name="resend_from_email" value="<?php echo htmlspecialchars(RESEND_FROM_EMAIL); ?>" placeholder="support@plezzy.in">
        </div>
      </div>

      <div class="grid-2">
        <div class="form-group">
          <label>Mailjet API Key (200 free/day)</label>
          <input type="password" name="mailjet_api_key" value="" placeholder="<?php echo !empty(MAILJET_API_KEY) ? 'Configured (leave blank to keep)' : 'Mailjet API Key'; ?>">
        </div>
        <div class="form-group">
          <label>Mailjet Secret Key</label>
          <input type="password" name="mailjet_secret_key" value="" placeholder="<?php echo !empty(MAILJET_SECRET_KEY) ? 'Configured (leave blank to keep)' : 'Mailjet Secret'; ?>">
        </div>
      </div>
      <button type="submit" class="btn-secondary">Save Free HA APIs</button>
    </form>
  </div>

  <!-- 4. Primary & Secondary Authenticated SMTP -->
  <div class="card-section">
    <div class="card-title">
      Primary &amp; Backup SMTP
      <?php if ($hasSmtpConfigured): ?>
        <span class="status-badge status-connected" style="margin-left:auto;">SMTP Active</span>
      <?php else: ?>
        <span class="status-badge status-warning" style="margin-left:auto;">Not Configured</span>
      <?php endif; ?>
    </div>
    <form method="POST" action="">
      <input type="hidden" name="action" value="save_smtp_config">
      <div class="grid-2">
        <div class="form-group">
          <label>Primary SMTP Host (M365: smtp.office365.com | Hostinger: smtp.hostinger.com)</label>
          <input type="text" name="smtp_host" value="<?php echo htmlspecialchars(SMTP_HOST); ?>" required>
        </div>
        <div class="form-group">
          <label>Port &amp; Encryption</label>
          <div class="grid-2">
            <input type="number" name="smtp_port" value="<?php echo htmlspecialchars(SMTP_PORT); ?>" required>
            <select name="smtp_secure">
              <option value="ssl" <?php echo SMTP_SECURE === 'ssl' ? 'selected' : ''; ?>>SSL (465)</option>
              <option value="tls" <?php echo SMTP_SECURE === 'tls' ? 'selected' : ''; ?>>STARTTLS (587)</option>
            </select>
          </div>
        </div>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label>SMTP Username</label>
          <input type="text" name="smtp_user" value="<?php echo htmlspecialchars(SMTP_USER); ?>" placeholder="support@plezzy.in">
        </div>
        <div class="form-group">
          <label>SMTP Password / App Password</label>
          <input type="password" name="smtp_pass" value="" placeholder="<?php echo !empty(SMTP_PASS) ? 'Configured (leave blank to keep)' : 'Enter password'; ?>">
        </div>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label>From Email</label>
          <input type="email" name="smtp_from_email" value="<?php echo htmlspecialchars(SMTP_FROM_EMAIL); ?>" required>
        </div>
        <div class="form-group">
          <label>From Name</label>
          <input type="text" name="smtp_from_name" value="<?php echo htmlspecialchars(SMTP_FROM_NAME); ?>" required>
        </div>
      </div>

      <hr style="border:none;border-top:1px solid #e5e2ea;margin:14px 0;">
      <div class="grid-2">
        <div class="form-group">
          <label>Backup SMTP Host (e.g. smtp.gmail.com)</label>
          <input type="text" name="smtp2_host" value="<?php echo htmlspecialchars(SMTP2_HOST); ?>">
        </div>
        <div class="form-group">
          <label>Backup Port / TLS</label>
          <div class="grid-2">
            <input type="number" name="smtp2_port" value="<?php echo htmlspecialchars(SMTP2_PORT); ?>">
            <select name="smtp2_secure">
              <option value="ssl" <?php echo SMTP2_SECURE === 'ssl' ? 'selected' : ''; ?>>SSL (465)</option>
              <option value="tls" <?php echo SMTP2_SECURE === 'tls' ? 'selected' : ''; ?>>STARTTLS (587)</option>
            </select>
          </div>
        </div>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label>Backup SMTP Username (Gmail)</label>
          <input type="text" name="smtp2_user" value="<?php echo htmlspecialchars(SMTP2_USER); ?>" placeholder="yourgmail@gmail.com">
        </div>
        <div class="form-group">
          <label>Backup Gmail App Password</label>
          <input type="password" name="smtp2_pass" value="" placeholder="<?php echo !empty(SMTP2_PASS) ? 'Configured (leave blank to keep)' : '16-char Google App Password'; ?>">
        </div>
      </div>
      <button type="submit" class="btn-secondary">Save SMTP Settings</button>
    </form>
  </div>

  <!-- 5. Database Status -->
  <div class="card-section">
    <div class="card-title">
      Hostinger MySQL Database
      <?php if ($isConnected): ?>
        <span class="status-badge status-connected" style="margin-left:auto;">Connected: <?php echo htmlspecialchars(DB_NAME); ?></span>
      <?php else: ?>
        <span class="status-badge status-disconnected" style="margin-left:auto;">Disconnected</span>
      <?php endif; ?>
    </div>
    <?php if ($isConnected): ?>
      <?php foreach ($tablesInfo as $tbl => $count): ?>
        <div class="table-row">
          <span><code><?php echo htmlspecialchars($tbl); ?></code></span>
          <strong style="color:#f82793;"><?php echo htmlspecialchars($count); ?> records</strong>
        </div>
      <?php endforeach; ?>
    <?php else: ?>
      <div style="font-size:12px;color:#be123c;"><?php echo htmlspecialchars($errorNotice); ?></div>
    <?php endif; ?>

    <hr style="border:none;border-top:1px solid #e5e2ea;margin:14px 0;">
    <p style="font-size:12.5px;color:#555;line-height:1.5;margin-bottom:13px;">
      After changing the database password in Hostinger, enter the new one here. It is tested first and saved only if it works.
      Your products, orders and customers are not changed.
    </p>
    <form method="POST" action="">
      <input type="hidden" name="action" value="save_db_config">
      <div class="form-group">
        <label for="db_pass">New Database Password</label>
        <input type="password" id="db_pass" name="db_pass" value="" autocomplete="new-password" required>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label for="db_name">Database Name</label>
          <input type="text" id="db_name" name="db_name" value="<?php echo htmlspecialchars(DB_NAME); ?>" autocomplete="off" required>
        </div>
        <div class="form-group">
          <label for="db_user">Database User</label>
          <input type="text" id="db_user" name="db_user" value="<?php echo htmlspecialchars(DB_USER); ?>" autocomplete="off" required>
        </div>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label for="db_host">Host</label>
          <input type="text" id="db_host" name="db_host" value="<?php echo htmlspecialchars(DB_HOST); ?>" autocomplete="off" required>
        </div>
        <div class="form-group">
          <label for="db_port">Port</label>
          <input type="number" id="db_port" name="db_port" value="<?php echo htmlspecialchars((string) DB_PORT); ?>" required>
        </div>
      </div>
      <button type="submit" class="btn-secondary">Test and Save Database Password</button>
    </form>
  </div>
</div>
</body>
</html>

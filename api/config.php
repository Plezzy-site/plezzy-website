<?php
/**
 * PLEZZY Database & Hostinger Environment Configuration
 *
 * Deployment-safe secret persistence:
 * Database and mail settings are kept on the server in
 * `api/mail.local.php` (gitignored), so git deployments never wipe live credentials.
 */

if (file_exists(__DIR__ . '/mail.local.php')) {
    @include_once __DIR__ . '/mail.local.php';
}

// Hostinger MySQL Server
if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'u364814416_Plezzy');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'u364814416_Plezzydata');
// Never commit the real password: it lives on the server in api/mail.local.php
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');
if (!defined('DB_PORT')) define('DB_PORT', intval(getenv('DB_PORT') ?: 3306));

// ==============================================================================
// Primary Authenticated SMTP (Hostinger / Microsoft 365 / Gmail)
// ==============================================================================
if (!defined('SMTP_HOST')) define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.hostinger.com');
if (!defined('SMTP_PORT')) define('SMTP_PORT', intval(getenv('SMTP_PORT') ?: 465));
if (!defined('SMTP_SECURE')) define('SMTP_SECURE', getenv('SMTP_SECURE') ?: 'ssl');
if (!defined('SMTP_USER')) define('SMTP_USER', getenv('SMTP_USER') ?: '');
if (!defined('SMTP_PASS')) define('SMTP_PASS', getenv('SMTP_PASS') ?: '');
// Customer support inbox: shown to shoppers, and the address our emails come from and are answered at
if (!defined('SUPPORT_EMAIL')) define('SUPPORT_EMAIL', 'info@plezzy.in');
// A mailbox we log in to may refuse to send as another address, so its own address wins when one is set
if (!defined('SMTP_FROM_EMAIL')) define('SMTP_FROM_EMAIL', getenv('SMTP_FROM_EMAIL') ?: (filter_var(SMTP_USER, FILTER_VALIDATE_EMAIL) ?: SUPPORT_EMAIL));
if (!defined('SMTP_FROM_NAME')) define('SMTP_FROM_NAME', getenv('SMTP_FROM_NAME') ?: 'PLEZZY VIP');

// ==============================================================================
// Secondary Backup SMTP (e.g. Gmail App Password smtp.gmail.com:465 SSL)
// ==============================================================================
if (!defined('SMTP2_HOST')) define('SMTP2_HOST', getenv('SMTP2_HOST') ?: 'smtp.gmail.com');
if (!defined('SMTP2_PORT')) define('SMTP2_PORT', intval(getenv('SMTP2_PORT') ?: 465));
if (!defined('SMTP2_SECURE')) define('SMTP2_SECURE', getenv('SMTP2_SECURE') ?: 'ssl');
if (!defined('SMTP2_USER')) define('SMTP2_USER', getenv('SMTP2_USER') ?: '');
if (!defined('SMTP2_PASS')) define('SMTP2_PASS', getenv('SMTP2_PASS') ?: '');
if (!defined('SMTP2_FROM_EMAIL')) define('SMTP2_FROM_EMAIL', getenv('SMTP2_FROM_EMAIL') ?: '');

// ==============================================================================
// Free High-Availability HTTP Email APIs & Zero-Cost Webhooks (Port 443 HTTPS)
// ==============================================================================
// 1. Brevo (300 free emails/day forever): https://app.brevo.com
if (!defined('BREVO_API_KEY')) define('BREVO_API_KEY', getenv('BREVO_API_KEY') ?: '');
if (!defined('BREVO_FROM_EMAIL')) define('BREVO_FROM_EMAIL', getenv('BREVO_FROM_EMAIL') ?: '');

// 2. Resend (3,000 free emails/mo, 100/day): https://resend.com
if (!defined('RESEND_API_KEY')) define('RESEND_API_KEY', getenv('RESEND_API_KEY') ?: '');
if (!defined('RESEND_FROM_EMAIL')) define('RESEND_FROM_EMAIL', getenv('RESEND_FROM_EMAIL') ?: '');

// 3. Mailjet (200 free emails/day): https://www.mailjet.com
if (!defined('MAILJET_API_KEY')) define('MAILJET_API_KEY', getenv('MAILJET_API_KEY') ?: '');
if (!defined('MAILJET_SECRET_KEY')) define('MAILJET_SECRET_KEY', getenv('MAILJET_SECRET_KEY') ?: '');
if (!defined('MAILJET_FROM_EMAIL')) define('MAILJET_FROM_EMAIL', getenv('MAILJET_FROM_EMAIL') ?: '');

// 4. Google Apps Script Web App Relay (100% free Gmail/Workspace HTTPS relay)
if (!defined('GAS_WEBHOOK_URL')) define('GAS_WEBHOOK_URL', getenv('GAS_WEBHOOK_URL') ?: '');
if (!defined('GAS_WEBHOOK_TOKEN')) define('GAS_WEBHOOK_TOKEN', getenv('GAS_WEBHOOK_TOKEN') ?: '');

// Control whether unauthenticated local PHP mail() is allowed as final fallback
if (!defined('ALLOW_NATIVE_MAIL_FALLBACK')) define('ALLOW_NATIVE_MAIL_FALLBACK', true);

// Timezone
date_default_timezone_set('Asia/Kolkata');

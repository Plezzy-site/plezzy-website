<?php
/**
 * PLEZZY High-Availability Multi-Provider Mail Engine (Zero Dependencies)
 *
 * Automatic Failover Chain (Fast & Free Tiers):
 *   1. Primary Authenticated SMTP (Hostinger / Microsoft 365 / Gmail + auto 465<->587 fallback)
 *   2. Brevo Transactional HTTP API (300 free/day)
 *   3. Resend Transactional HTTP API (3,000 free/mo)
 *   4. Mailjet Transactional HTTP API (200 free/day)
 *   5. Google Apps Script HTTPS Gmail Relay (100% free forever, zero DNS needed)
 *   6. Secondary Backup SMTP (e.g. Gmail App Password)
 *   7. Native PHP mail() with RFC envelope sender (-f)
 *
 * Includes a 90-second circuit breaker per failing provider when healthy backups exist.
 */

require_once __DIR__ . '/config.php';

class PlezzyMailer {

    private static $healthFile = __DIR__ . '/../data/mailer_health.json';

    /**
     * Send transactional email across configured providers with HA failover
     */
    public static function send($to, $subject, $htmlBody, $plainAlt = '') {
        $to = trim((string)$to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'method' => 'none',
                'provider' => 'none',
                'error' => 'Invalid recipient email address.'
            ];
        }

        $fromEmail = defined('SMTP_FROM_EMAIL') && !empty(SMTP_FROM_EMAIL) ? SMTP_FROM_EMAIL : 'support@plezzy.in';
        $fromName  = defined('SMTP_FROM_NAME') && !empty(SMTP_FROM_NAME)   ? SMTP_FROM_NAME  : 'PLEZZY VIP';

        if (empty($plainAlt)) {
            $plainAlt = self::htmlToPlain($htmlBody);
        }

        $providers = self::getConfiguredProviders();
        $health = self::readHealth();
        $now = time();

        // Separate healthy candidates from temporarily cooled-down providers
        $healthyQueue = [];
        $cooledQueue = [];
        foreach ($providers as $p) {
            $until = isset($health[$p]['unhealthy_until']) ? intval($health[$p]['unhealthy_until']) : 0;
            if ($until > $now) {
                $cooledQueue[] = $p;
            } else {
                $healthyQueue[] = $p;
            }
        }
        $orderedQueue = array_merge($healthyQueue, $cooledQueue);

        $attempts = [];
        $lastError = 'No working email provider available.';

        foreach ($orderedQueue as $provider) {
            $res = self::dispatchVia($provider, $to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);
            $attempts[] = [
                'provider' => $provider,
                'success' => !empty($res['success']),
                'method' => $res['method'] ?? $provider,
                'error' => $res['error'] ?? null
            ];

            if (!empty($res['success'])) {
                self::recordHealth($provider, true, null);
                $res['provider'] = $provider;
                $res['attempts'] = $attempts;
                return $res;
            }

            $errMsg = $res['error'] ?? 'Unknown error';
            $lastError = $errMsg;
            error_log("[PlezzyMailer] Provider {$provider} failed for {$to}: {$errMsg}");
            self::recordHealth($provider, false, $errMsg);
        }

        return [
            'success' => false,
            'method' => 'all_failed',
            'provider' => 'none',
            'error' => $lastError,
            'attempts' => $attempts
        ];
    }

    /**
     * Return ordered list of configured delivery providers
     */
    public static function getConfiguredProviders() {
        $list = [];

        if (defined('SMTP_HOST') && !empty(SMTP_HOST) && defined('SMTP_USER') && !empty(SMTP_USER) && defined('SMTP_PASS') && !empty(SMTP_PASS)) {
            $list[] = 'smtp_primary';
        }
        if (defined('BREVO_API_KEY') && !empty(BREVO_API_KEY)) {
            $list[] = 'brevo_api';
        }
        if (defined('RESEND_API_KEY') && !empty(RESEND_API_KEY)) {
            $list[] = 'resend_api';
        }
        if (defined('MAILJET_API_KEY') && !empty(MAILJET_API_KEY) && defined('MAILJET_SECRET_KEY') && !empty(MAILJET_SECRET_KEY)) {
            $list[] = 'mailjet_api';
        }
        if (defined('GAS_WEBHOOK_URL') && !empty(GAS_WEBHOOK_URL)) {
            $list[] = 'apps_script_webhook';
        }
        if (defined('SMTP2_HOST') && !empty(SMTP2_HOST) && defined('SMTP2_USER') && !empty(SMTP2_USER) && defined('SMTP2_PASS') && !empty(SMTP2_PASS)) {
            $list[] = 'smtp_secondary';
        }
        if (!defined('ALLOW_NATIVE_MAIL_FALLBACK') || ALLOW_NATIVE_MAIL_FALLBACK) {
            $list[] = 'native_mail';
        }

        return $list;
    }

    /**
     * Diagnostics summary (safe: contains no secrets)
     */
    public static function getStatusSummary() {
        $health = self::readHealth();
        $configured = self::getConfiguredProviders();
        return [
            'configured' => $configured,
            'hasDedicatedProvider' => count(array_diff($configured, ['native_mail'])) > 0,
            'health' => $health
        ];
    }

    private static function dispatchVia($provider, $to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName) {
        switch ($provider) {
            case 'smtp_primary':
                $res = self::sendSmtp($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName, [
                    'host' => SMTP_HOST,
                    'port' => defined('SMTP_PORT') ? intval(SMTP_PORT) : 465,
                    'secure' => defined('SMTP_SECURE') ? strtolower(SMTP_SECURE) : 'ssl',
                    'user' => SMTP_USER,
                    'pass' => SMTP_PASS
                ]);
                // If SSL 465 connection failed, auto-retry STARTTLS 587 on same host
                if (!$res['success'] && isset($res['connectFailed']) && intval(SMTP_PORT) === 465) {
                    $retry = self::sendSmtp($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName, [
                        'host' => SMTP_HOST,
                        'port' => 587,
                        'secure' => 'tls',
                        'user' => SMTP_USER,
                        'pass' => SMTP_PASS
                    ]);
                    if ($retry['success']) return $retry;
                }
                return $res;

            case 'smtp_secondary':
                $secFrom = (defined('SMTP2_FROM_EMAIL') && !empty(SMTP2_FROM_EMAIL))
                    ? SMTP2_FROM_EMAIL
                    : (filter_var(SMTP2_USER, FILTER_VALIDATE_EMAIL) ? SMTP2_USER : $fromEmail);
                return self::sendSmtp($to, $subject, $htmlBody, $plainAlt, $secFrom, $fromName, [
                    'host' => SMTP2_HOST,
                    'port' => defined('SMTP2_PORT') ? intval(SMTP2_PORT) : 465,
                    'secure' => defined('SMTP2_SECURE') ? strtolower(SMTP2_SECURE) : 'ssl',
                    'user' => SMTP2_USER,
                    'pass' => SMTP2_PASS
                ]);

            case 'brevo_api':
                return self::sendViaBrevo($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);

            case 'resend_api':
                return self::sendViaResend($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);

            case 'mailjet_api':
                return self::sendViaMailjet($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);

            case 'apps_script_webhook':
                return self::sendViaAppsScript($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);

            case 'native_mail':
            default:
                return self::sendNativeMail($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName);
        }
    }

    /**
     * Brevo v3 Transactional Email API (Free: 300/day)
     */
    private static function sendViaBrevo($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName) {
        $sender = (defined('BREVO_FROM_EMAIL') && !empty(BREVO_FROM_EMAIL)) ? BREVO_FROM_EMAIL : $fromEmail;
        $payload = [
            'sender' => ['name' => $fromName, 'email' => $sender],
            'replyTo' => ['name' => $fromName, 'email' => SUPPORT_EMAIL],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
            'textContent' => $plainAlt
        ];
        $headers = [
            'api-key: ' . BREVO_API_KEY,
            'Accept: application/json'
        ];
        $resp = self::httpPostJson('https://api.brevo.com/v3/smtp/email', $payload, $headers);
        if ($resp['ok']) {
            return [
                'success' => true,
                'method' => 'Brevo API',
                'messageId' => $resp['json']['messageId'] ?? null
            ];
        }
        return ['success' => false, 'method' => 'Brevo API', 'error' => $resp['error']];
    }

    /**
     * Resend Transactional Email API (Free: 3,000/mo)
     */
    private static function sendViaResend($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName) {
        $sender = (defined('RESEND_FROM_EMAIL') && !empty(RESEND_FROM_EMAIL)) ? RESEND_FROM_EMAIL : $fromEmail;
        $payload = [
            'from' => "{$fromName} <{$sender}>",
            'reply_to' => SUPPORT_EMAIL,
            'to' => [$to],
            'subject' => $subject,
            'html' => $htmlBody,
            'text' => $plainAlt
        ];
        $headers = [
            'Authorization: Bearer ' . RESEND_API_KEY,
            'Accept: application/json'
        ];
        $resp = self::httpPostJson('https://api.resend.com/emails', $payload, $headers);
        if ($resp['ok']) {
            return [
                'success' => true,
                'method' => 'Resend API',
                'messageId' => $resp['json']['id'] ?? null
            ];
        }
        return ['success' => false, 'method' => 'Resend API', 'error' => $resp['error']];
    }

    /**
     * Mailjet v3.1 Send API (Free: 200/day)
     */
    private static function sendViaMailjet($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName) {
        $sender = (defined('MAILJET_FROM_EMAIL') && !empty(MAILJET_FROM_EMAIL)) ? MAILJET_FROM_EMAIL : $fromEmail;
        $payload = [
            'Messages' => [[
                'From' => ['Email' => $sender, 'Name' => $fromName],
                'ReplyTo' => ['Email' => SUPPORT_EMAIL, 'Name' => $fromName],
                'To' => [['Email' => $to]],
                'Subject' => $subject,
                'TextPart' => $plainAlt,
                'HTMLPart' => $htmlBody
            ]]
        ];
        $auth = base64_encode(MAILJET_API_KEY . ':' . MAILJET_SECRET_KEY);
        $headers = [
            'Authorization: Basic ' . $auth,
            'Accept: application/json'
        ];
        $resp = self::httpPostJson('https://api.mailjet.com/v3.1/send', $payload, $headers);
        if ($resp['ok']) {
            return [
                'success' => true,
                'method' => 'Mailjet API',
                'messageId' => $resp['json']['Messages'][0]['To'][0]['MessageID'] ?? null
            ];
        }
        return ['success' => false, 'method' => 'Mailjet API', 'error' => $resp['error']];
    }

    /**
     * Google Apps Script Free Web App Gmail Relay (100% free, no DNS setup needed)
     */
    private static function sendViaAppsScript($to, $subject, $htmlBody, $plainAlt, $fromEmail, $fromName) {
        $payload = [
            'token' => defined('GAS_WEBHOOK_TOKEN') ? GAS_WEBHOOK_TOKEN : '',
            'to' => $to,
            'subject' => $subject,
            'html' => $htmlBody,
            'text' => $plainAlt,
            'fromName' => $fromName,
            'replyTo' => SUPPORT_EMAIL
        ];
        $resp = self::httpPostJson(GAS_WEBHOOK_URL, $payload, ['Accept: application/json']);
        if ($resp['ok'] && (isset($resp['json']['success']) ? !empty($resp['json']['success']) : true)) {
            return ['success' => true, 'method' => 'Google Apps Script Gmail Relay'];
        }
        $err = $resp['json']['error'] ?? $resp['error'];
        return ['success' => false, 'method' => 'Google Apps Script Gmail Relay', 'error' => $err];
    }

    /**
     * Native PHP mail() with multipart/alternative HTML+Text and envelope sender (-f)
     */
    public static function sendNativeMail($to, $subject, $htmlBody, $plainAlt = '', $fromEmail = 'support@plezzy.in', $fromName = 'PLEZZY VIP') {
        $domain = substr(strrchr($fromEmail, "@"), 1) ?: 'plezzy.in';
        $msgId = '<' . time() . '.' . bin2hex(random_bytes(8)) . '@' . $domain . '>';
        $boundary = '==Multipart_Boundary_' . bin2hex(random_bytes(10));

        if (empty($plainAlt)) {
            $plainAlt = self::htmlToPlain($htmlBody);
        }

        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $headers[] = 'From: ' . self::encodeHeader($fromName) . ' <' . $fromEmail . '>';
        $headers[] = 'Reply-To: ' . SUPPORT_EMAIL;
        $headers[] = 'Return-Path: <' . $fromEmail . '>';
        $headers[] = 'Message-ID: ' . $msgId;
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'X-Mailer: PLEZZY Mailer PHP/' . phpversion();

        $mimeBody = "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($plainAlt)) . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . "--{$boundary}--\r\n";

        $headerStr = implode("\r\n", $headers);
        $encodedSubject = self::encodeHeader($subject);
        $extraParams = '-f' . escapeshellarg($fromEmail);

        $sent = @mail($to, $encodedSubject, $mimeBody, $headerStr, $extraParams);
        if (!$sent) {
            $sent = @mail($to, $encodedSubject, $mimeBody, $headerStr);
        }

        return [
            'success' => (bool)$sent,
            'method'  => 'PHP mail()',
            'error'   => $sent ? null : 'Native mail() was rejected by the local mail transfer agent.'
        ];
    }

    /**
     * Pure PHP Socket SMTP Client (Hostinger, Microsoft 365, Gmail, Brevo SMTP, etc.)
     * Supports SSL (465) and STARTTLS (587) with RFC 5321 dot-stuffing & multipart MIME
     */
    public static function sendSmtp($to, $subject, $htmlBody, $plainAlt = '', $fromEmail = 'support@plezzy.in', $fromName = 'PLEZZY VIP', $cfg = null) {
        $host   = $cfg['host'] ?? SMTP_HOST;
        $port   = isset($cfg['port']) ? intval($cfg['port']) : (defined('SMTP_PORT') ? intval(SMTP_PORT) : 465);
        $user   = $cfg['user'] ?? SMTP_USER;
        $pass   = $cfg['pass'] ?? SMTP_PASS;
        $secure = isset($cfg['secure']) ? strtolower($cfg['secure']) : (defined('SMTP_SECURE') ? strtolower(SMTP_SECURE) : 'ssl');
        $timeout = 8;

        if (empty($host) || empty($user) || empty($pass)) {
            return ['success' => false, 'error' => 'SMTP credentials are incomplete.'];
        }

        $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]);

        $socket = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return [
                'success' => false,
                'connectFailed' => true,
                'error' => "Cannot connect to SMTP {$host}:{$port} - {$errstr} ({$errno})"
            ];
        }

        stream_set_timeout($socket, $timeout);

        $readResponse = function() use ($socket) {
            $resp = '';
            while (!feof($socket)) {
                $line = fgets($socket, 1024);
                if ($line === false) break;
                $resp .= $line;
                if (strlen($line) < 4 || substr($line, 3, 1) === ' ') break;
            }
            return $resp;
        };

        $command = function($cmd, $expectedCodes) use ($socket, $readResponse) {
            fwrite($socket, $cmd . "\r\n");
            $resp = $readResponse();
            $code = substr($resp, 0, 3);
            $allowed = is_array($expectedCodes) ? $expectedCodes : [(string)$expectedCodes];
            if (!in_array($code, $allowed, true)) {
                return ['success' => false, 'error' => "SMTP error on [{$cmd}]: " . trim($resp)];
            }
            return ['success' => true, 'response' => $resp];
        };

        $banner = $readResponse();
        if (substr($banner, 0, 3) !== '220') {
            fclose($socket);
            return ['success' => false, 'error' => 'Invalid SMTP greeting: ' . trim($banner)];
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', $_SERVER['SERVER_NAME'] ?? 'plezzy.in') ?: 'plezzy.in';
        $helloRes = $command("EHLO {$ehloHost}", ['250']);
        if (!$helloRes['success']) {
            fclose($socket);
            return $helloRes;
        }

        if ($secure === 'tls') {
            $tlsRes = $command('STARTTLS', ['220']);
            if (!$tlsRes['success']) {
                fclose($socket);
                return $tlsRes;
            }
            $cryptoMethod = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
                ? (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
                : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (!@stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                fclose($socket);
                return ['success' => false, 'error' => "Failed to negotiate STARTTLS with {$host}:{$port}"];
            }
            $command("EHLO {$ehloHost}", ['250']);
        }

        // AUTH LOGIN
        $authRes = $command('AUTH LOGIN', ['334']);
        if (!$authRes['success']) {
            fclose($socket);
            return $authRes;
        }
        $userRes = $command(base64_encode($user), ['334']);
        if (!$userRes['success']) {
            fclose($socket);
            return $userRes;
        }
        $passRes = $command(base64_encode($pass), ['235']);
        if (!$passRes['success']) {
            fclose($socket);
            return ['success' => false, 'error' => "SMTP authentication failed for {$user}"];
        }

        // Envelope FROM should match authenticated user when SMTP relays enforce sender ownership (Gmail/M365)
        $envelopeFrom = filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : $fromEmail;
        $mailFromRes = $command("MAIL FROM: <{$envelopeFrom}>", ['250']);
        if (!$mailFromRes['success']) {
            fclose($socket);
            return $mailFromRes;
        }

        $rcptRes = $command("RCPT TO: <{$to}>", ['250', '251']);
        if (!$rcptRes['success']) {
            fclose($socket);
            return $rcptRes;
        }

        $dataRes = $command('DATA', ['354']);
        if (!$dataRes['success']) {
            fclose($socket);
            return $dataRes;
        }

        if (empty($plainAlt)) {
            $plainAlt = self::htmlToPlain($htmlBody);
        }

        $domain = substr(strrchr($envelopeFrom, '@'), 1) ?: 'plezzy.in';
        $msgId = '<' . time() . '.' . bin2hex(random_bytes(8)) . '@' . $domain . '>';
        $boundary = '==Plezzy_SMTP_' . bin2hex(random_bytes(10));

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'From: ' . self::encodeHeader($fromName) . ' <' . $envelopeFrom . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'Reply-To: ' . SUPPORT_EMAIL,
            'Message-ID: ' . $msgId,
            'Date: ' . date('r'),
            'X-Mailer: PLEZZY HA SMTP'
        ];

        $rawMessage = implode("\r\n", $headers) . "\r\n\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($plainAlt)) . "\r\n"
            . "--{$boundary}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($htmlBody)) . "\r\n"
            . "--{$boundary}--\r\n";

        // Normalize CRLF and apply RFC 5321 dot-stuffing
        $rawMessage = str_replace(["\r\n", "\r"], "\n", $rawMessage);
        $rawMessage = str_replace("\n", "\r\n", $rawMessage);
        $rawMessage = preg_replace('/^\./m', '..', $rawMessage);

        $sendRes = $command($rawMessage . "\r\n.", ['250']);
        $command('QUIT', ['221', '250']);
        fclose($socket);

        if ($sendRes['success']) {
            return [
                'success' => true,
                'method' => "SMTP ({$host}:{$port})",
                'messageId' => $msgId
            ];
        }
        return $sendRes;
    }

    /**
     * Lightweight HTTP JSON POST helper (cURL primary with stream context fallback)
     */
    private static function httpPostJson($url, $payload, $extraHeaders = []) {
        $jsonBody = json_encode($payload);
        $headers = array_merge(['Content-Type: application/json'], $extraHeaders);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonBody,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 4,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 9
            ]);
            $body = curl_exec($ch);
            $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($body === false || $curlErr) {
                return ['ok' => false, 'status' => 0, 'json' => null, 'error' => "HTTP error: {$curlErr}"];
            }
            $decoded = json_decode($body, true);
            $ok = ($status >= 200 && $status < 300);
            return [
                'ok' => $ok,
                'status' => $status,
                'json' => $decoded,
                'error' => $ok ? null : ("HTTP {$status}: " . substr(strip_tags((string)$body), 0, 220))
            ];
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $jsonBody,
                'timeout' => 9,
                'ignore_errors' => true
            ]
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0], $m)) {
            $status = intval($m[1]);
        }
        $decoded = $body ? json_decode($body, true) : null;
        $ok = ($status >= 200 && $status < 300);
        return [
            'ok' => $ok,
            'status' => $status,
            'json' => $decoded,
            'error' => $ok ? null : ("HTTP {$status}: " . substr((string)$body, 0, 220))
        ];
    }

    private static function readHealth() {
        if (!file_exists(self::$healthFile)) return [];
        $raw = @file_get_contents(self::$healthFile);
        return $raw ? (json_decode($raw, true) ?: []) : [];
    }

    private static function recordHealth($provider, $ok, $err) {
        $dir = dirname(self::$healthFile);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $health = self::readHealth();
        if ($ok) {
            $health[$provider] = [
                'status' => 'healthy',
                'last_ok' => time(),
                'unhealthy_until' => 0,
                'last_error' => null
            ];
        } else {
            $health[$provider] = [
                'status' => 'degraded',
                'last_fail' => time(),
                'unhealthy_until' => time() + 90,
                'last_error' => $err
            ];
        }
        @file_put_contents(self::$healthFile, json_encode($health, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private static function htmlToPlain($html) {
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', (string)$html);
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/(p|div|h1|h2|h3|li|tr)>/i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    private static function encodeHeader($str) {
        return '=?UTF-8?B?' . base64_encode((string)$str) . '?=';
    }
}

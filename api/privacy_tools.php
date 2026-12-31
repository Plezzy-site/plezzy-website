<?php
/**
 * PLEZZY privacy helpers (no endpoint of its own)
 *   PlezzyPrivacy::scheduleCleanup()  clears old sign-in records, at most once an hour
 *   PlezzyPrivacy::eraseAccount()     removes everything held under one email
 */

require_once __DIR__ . '/db.php';

class PlezzyPrivacy {
    const KEEP_SIGNIN_SECONDS = 86400; // sign-in records go a day after the code expires

    /** Run a statement; a table that was never created simply holds nothing. */
    private static function run($pdo, $sql, $params) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
        }
    }

    private static function path($name) {
        return PlezzyDB::getDataDir() . '/' . $name . '.json';
    }

    /** Keep only the entries $keep accepts. Returns false if the file could not be saved. */
    private static function filterJson($name, $keep) {
        $file = self::path($name);
        $all = PlezzyDB::readJson($file, []);
        $left = array_filter($all, $keep, ARRAY_FILTER_USE_BOTH);
        if (count($left) === count($all)) return true;
        // A list stays a list; records keyed by email or ID keep their keys
        return PlezzyDB::writeJson($file, isset($all[0]) ? array_values($left) : $left);
    }

    /** Called on ordinary page visits: does the work after the response has gone out. */
    public static function scheduleCleanup() {
        $stamp = self::path('last_cleanup');
        if (time() - intval(@filemtime($stamp)) < 3600) return;
        if (@file_put_contents($stamp, '{}') === false) return;

        register_shutdown_function(function () {
            if (function_exists('litespeed_finish_request')) litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                self::cleanup();
            } catch (Throwable $e) {
                error_log('[Privacy] Cleanup failed: ' . $e->getMessage());
            }
        });
    }

    public static function cleanup() {
        $now = time();
        self::filterJson('otp_store', fn($e) => intval($e['expires_at'] ?? 0) > $now);
        self::filterJson('webauthn_challenges', fn($e) => intval($e['expires_at'] ?? 0) > $now);
        self::filterJson('otp_ratelimit', fn($e) => $now - intval($e['window_start'] ?? 0) <= 900);

        $pdo = PlezzyDB::getConnection();
        if ($pdo) {
            // expires_at is written by PHP, so compare it with PHP's clock, not the database's
            self::run($pdo, 'DELETE FROM otp_verifications WHERE expires_at < ?', [date('Y-m-d H:i:s', $now - self::KEEP_SIGNIN_SECONDS)]);
        }
    }

    /**
     * Remove an account. Orders stay, as tax law requires, without their IP address and browser details.
     * Throws if anything could not be removed, so nobody is told it worked when it did not.
     */
    public static function eraseAccount($email) {
        $pdo = PlezzyDB::getConnection();
        if (!$pdo) throw new RuntimeException('Database unavailable');

        $pdo->beginTransaction();
        try {
            self::run($pdo, 'DELETE FROM otp_verifications WHERE email = ?', [$email]);
            self::run($pdo, 'DELETE FROM newsletter_subscribers WHERE email = ?', [$email]);
            self::run($pdo, 'DELETE FROM customers WHERE email = ?', [$email]);
            self::run($pdo, 'UPDATE orders SET origin_ip = NULL, user_agent = NULL, device = NULL WHERE customer_email = ?', [$email]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $notTheirs = fn($e) => strtolower((string)($e['email'] ?? '')) !== $email;
        $byKey = fn($e, $key) => strtolower((string)$key) !== $email;
        $ok = self::filterJson('passkeys', $notTheirs);
        $ok = self::filterJson('subscribers', $notTheirs) && $ok;
        $ok = self::filterJson('webauthn_challenges', $notTheirs) && $ok;
        $ok = self::filterJson('customers', $byKey) && $ok;
        $ok = self::filterJson('otp_store', $byKey) && $ok;
        $ok = self::filterJson('otp_ratelimit', $byKey) && $ok;

        $file = self::path('orders');
        $orders = PlezzyDB::readJson($file, []);
        $changed = false;
        foreach ($orders as $i => $order) {
            if (strtolower((string)($order['customer']['email'] ?? '')) === $email && isset($order['origin'])) {
                unset($orders[$i]['origin']);
                $changed = true;
            }
        }
        if ($changed) $ok = PlezzyDB::writeJson($file, $orders) && $ok;

        if (!$ok) throw new RuntimeException('A data file could not be updated');
    }
}

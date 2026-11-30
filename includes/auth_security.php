<?php
declare(strict_types=1);

/**
 * Authentication Security & Zero-Trust Infrastructure for SCMS.
 * Covers: Security Headers, Multi-tier Rate Limiting, Brute-Force Throttling,
 * Progressive Lockout (3 attempts → 3 min / 5 min escalation),
 * RFC 6238 TOTP Multi-Factor Authentication, and OAuth/OIDC Federation helpers.
 */

require_once __DIR__ . '/../config/database.php';

// ─── Lockout configuration ───────────────────────────────────────────────────
const SCMS_MAX_ATTEMPTS      = 3;    // Failures before lockout triggers
const SCMS_LOCKOUT_1_SECS    = 180;  // First lockout: 3 minutes
const SCMS_LOCKOUT_2_SECS    = 300;  // Second+ lockout: 5 minutes
const SCMS_IP_MAX_ATTEMPTS   = 30;   // Per-IP hard limit (existing behaviour)
const SCMS_IP_LOCKOUT_SECS   = 900;  // 15-minute IP lockout (existing behaviour)

/**
 * Emits robust enterprise security response headers.
 */
function scms_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');

    $csp = "default-src 'self' 'unsafe-inline' https:; "
         . "img-src 'self' data: https:; "
         . "font-src 'self' https: data:; "
         . "script-src 'self' 'unsafe-inline'; "
         . "style-src 'self' 'unsafe-inline' https:; "
         . "frame-ancestors 'none'; "
         . "base-uri 'self'; "
         . "form-action 'self';";
    header("Content-Security-Policy: {$csp}");

    if ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }
}

// ─── Identifier helpers ───────────────────────────────────────────────────────

function scms_id_key(string $identifier): string
{
    return hash('sha256', 'id:' . strtolower(trim($identifier)));
}

function scms_ip_key(string $ip): string
{
    return hash('sha256', 'ip:' . $ip);
}

// ─── Progressive Lockout Engine ───────────────────────────────────────────────

/**
 * Returns the current lockout record for the identifier (from login_security table).
 * Returns null if no record or table does not exist yet.
 *
 * @return array{id:int,failed_attempts:int,lockout_count:int,locked_until:string|null,last_failed_at:string|null}|null
 */
function scms_get_lockout_record(string $identifier): ?array
{
    try {
        $db   = scms_database();
        $key  = scms_id_key($identifier);
        $stmt = $db->prepare(
            'SELECT id, failed_attempts, lockout_count, locked_until, last_failed_at
             FROM login_security WHERE identifier_key = :key LIMIT 1'
        );
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Checks whether the identifier is currently locked out.
 *
 * Returns array with:
 *   locked        bool   – true if currently locked
 *   seconds_left  int    – seconds remaining in lockout (0 if not locked)
 *   locked_until  string – ISO datetime of expiry (empty if not locked)
 *   lockout_count int    – how many lockouts have occurred
 *   failed_attempts int  – consecutive failures so far
 *   attempts_left int    – attempts remaining before next lockout
 */
function scms_lockout_status(string $identifier): array
{
    $empty = [
        'locked'          => false,
        'seconds_left'    => 0,
        'locked_until'    => '',
        'lockout_count'   => 0,
        'failed_attempts' => 0,
        'attempts_left'   => SCMS_MAX_ATTEMPTS,
    ];

    $rec = scms_get_lockout_record($identifier);
    if ($rec === null) {
        return $empty;
    }

    $now         = time();
    $failedAttempts = (int) $rec['failed_attempts'];
    $lockoutCount   = (int) $rec['lockout_count'];

    if (!empty($rec['locked_until'])) {
        $expiry = strtotime((string) $rec['locked_until']);
        if ($expiry !== false && $expiry > $now) {
            return [
                'locked'          => true,
                'seconds_left'    => $expiry - $now,
                'locked_until'    => (string) $rec['locked_until'],
                'lockout_count'   => $lockoutCount,
                'failed_attempts' => $failedAttempts,
                'attempts_left'   => 0,
            ];
        }
    }

    // Not locked — calculate attempts_left before NEXT lockout
    $attemptsLeft = max(0, SCMS_MAX_ATTEMPTS - $failedAttempts);

    return [
        'locked'          => false,
        'seconds_left'    => 0,
        'locked_until'    => '',
        'lockout_count'   => $lockoutCount,
        'failed_attempts' => $failedAttempts,
        'attempts_left'   => $attemptsLeft,
    ];
}

/**
 * Records a failed login attempt and applies progressive lockout if threshold reached.
 * Uses a database transaction to prevent race conditions.
 */
function scms_record_failed_attempt(string $identifier, string $ip): void
{
    $now    = date('Y-m-d H:i:s');
    $nowTs  = time();
    $idKey  = scms_id_key($identifier);
    $ipKey  = scms_ip_key($ip);

    // ── Progressive lockout in login_security table ──────────────────────────
    try {
        $db = scms_database();
        $db->beginTransaction();

        $stmt = $db->prepare(
            'SELECT id, failed_attempts, lockout_count, locked_until
             FROM login_security WHERE identifier_key = :key LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['key' => $idKey]);
        $rec = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rec === false) {
            // Brand-new record
            $ins = $db->prepare(
                'INSERT INTO login_security
                   (identifier_key, ip_key, failed_attempts, lockout_count, locked_until, last_failed_at)
                 VALUES (:key, :ip, 1, 0, NULL, :now)'
            );
            $ins->execute(['key' => $idKey, 'ip' => $ipKey, 'now' => $now]);
        } else {
            $newAttempts  = (int) $rec['failed_attempts'] + 1;
            $lockoutCount = (int) $rec['lockout_count'];
            $lockedUntil  = null;

            // If lockout had expired, reset attempts
            if (!empty($rec['locked_until'])) {
                $expiry = strtotime((string) $rec['locked_until']);
                if ($expiry !== false && $expiry <= $nowTs) {
                    // Previous lockout has expired — restart counter
                    $newAttempts = 1;
                }
            }

            if ($newAttempts >= SCMS_MAX_ATTEMPTS) {
                // Apply lockout — escalate duration based on how many lockouts already happened
                $duration    = $lockoutCount === 0 ? SCMS_LOCKOUT_1_SECS : SCMS_LOCKOUT_2_SECS;
                $lockedUntil = date('Y-m-d H:i:s', $nowTs + $duration);
                $lockoutCount++;
                $newAttempts = SCMS_MAX_ATTEMPTS; // cap so it doesn't keep growing
            }

            $upd = $db->prepare(
                'UPDATE login_security
                 SET failed_attempts = :attempts,
                     lockout_count   = :lockouts,
                     locked_until    = :locked,
                     last_failed_at  = :now,
                     ip_key          = :ip
                 WHERE id = :id'
            );
            $upd->execute([
                'attempts' => $newAttempts,
                'lockouts' => $lockoutCount,
                'locked'   => $lockedUntil,
                'now'      => $now,
                'ip'       => $ipKey,
                'id'       => (int) $rec['id'],
            ]);
        }

        $db->commit();
    } catch (Throwable $e) {
        try { scms_database()->rollBack(); } catch (Throwable) {}
        error_log('scms_record_failed_attempt error: ' . $e->getMessage());
        // Session-based fallback
        scms_session_record_failed($idKey, $nowTs);
    }

    // ── Legacy login_rate_limits tracking (IP-level, unchanged) ──────────────
    try {
        $db = scms_database();

        // Identifier row
        $s = $db->prepare('SELECT id, attempt_count FROM login_rate_limits WHERE identifier_key = :key AND attempt_type = \'identifier\' LIMIT 1');
        $s->execute(['key' => $idKey]);
        $row = $s->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $cnt        = (int) $row['attempt_count'] + 1;
            $lu         = $cnt >= SCMS_IP_MAX_ATTEMPTS ? date('Y-m-d H:i:s', $nowTs + SCMS_IP_LOCKOUT_SECS) : null;
            $u = $db->prepare('UPDATE login_rate_limits SET attempt_count=:c, last_attempt_at=:la, locked_until=:lu WHERE id=:id');
            $u->execute(['c' => $cnt, 'la' => $now, 'lu' => $lu, 'id' => $row['id']]);
        } else {
            $i = $db->prepare('INSERT INTO login_rate_limits (identifier_key,attempt_type,attempt_count,first_attempt_at,last_attempt_at) VALUES (:k,\'identifier\',1,:f,:la)');
            $i->execute(['k' => $idKey, 'f' => $now, 'la' => $now]);
        }

        // IP row
        $si = $db->prepare('SELECT id, attempt_count FROM login_rate_limits WHERE identifier_key = :key AND attempt_type = \'ip\' LIMIT 1');
        $si->execute(['key' => $ipKey]);
        $rowI = $si->fetch(PDO::FETCH_ASSOC);

        if ($rowI) {
            $cntI = (int) $rowI['attempt_count'] + 1;
            $luI  = $cntI >= SCMS_IP_MAX_ATTEMPTS ? date('Y-m-d H:i:s', $nowTs + SCMS_IP_LOCKOUT_SECS) : null;
            $uI   = $db->prepare('UPDATE login_rate_limits SET attempt_count=:c, last_attempt_at=:la, locked_until=:lu WHERE id=:id');
            $uI->execute(['c' => $cntI, 'la' => $now, 'lu' => $luI, 'id' => $rowI['id']]);
        } else {
            $iI = $db->prepare('INSERT INTO login_rate_limits (identifier_key,attempt_type,attempt_count,first_attempt_at,last_attempt_at) VALUES (:k,\'ip\',1,:f,:la)');
            $iI->execute(['k' => $ipKey, 'f' => $now, 'la' => $now]);
        }
    } catch (Throwable $e) {
        error_log('login_rate_limits record error: ' . $e->getMessage());
    }
}

/**
 * Session-based fallback for recording failures when DB is unavailable.
 */
function scms_session_record_failed(string $idKey, int $nowTs): void
{
    if (!isset($_SESSION['scms_rate_limits'])) {
        $_SESSION['scms_rate_limits'] = [];
    }
    $cur = $_SESSION['scms_rate_limits'][$idKey] ?? ['count' => 0, 'lockout_count' => 0];
    $cur['count']++;
    if ($cur['count'] >= SCMS_MAX_ATTEMPTS) {
        $dur = ($cur['lockout_count'] === 0) ? SCMS_LOCKOUT_1_SECS : SCMS_LOCKOUT_2_SECS;
        $cur['locked_until']  = $nowTs + $dur;
        $cur['lockout_count'] = ($cur['lockout_count'] ?? 0) + 1;
        $cur['count']         = SCMS_MAX_ATTEMPTS;
    }
    $_SESSION['scms_rate_limits'][$idKey] = $cur;
}

/**
 * Checks whether the current IP or identifier has exceeded failed attempt limits.
 * Checks both the progressive login_security table and the legacy login_rate_limits table.
 *
 * @return array{allowed: bool, retry_after: int, message: string, lockout_status: array}
 */
function scms_check_rate_limit(string $identifier, string $ip): array
{
    $now   = time();
    $ipKey = scms_ip_key($ip);

    // ── 1. Progressive per-identifier lockout (login_security) ───────────────
    $status = scms_lockout_status($identifier);
    if ($status['locked']) {
        $retryAfter = $status['seconds_left'];
        $mins       = (int) ceil($retryAfter / 60);
        $secs       = $retryAfter % 60;
        $timeStr    = $mins > 0 ? "{$mins} minute" . ($mins !== 1 ? 's' : '') : "{$secs} second" . ($secs !== 1 ? 's' : '');
        $tier       = $status['lockout_count'] >= 2 ? 'second' : 'first';
        $msg        = $tier === 'second'
            ? "Your account is temporarily restricted for 5 minutes due to repeated failed attempts. Please try again in {$timeStr}."
            : "Too many failed attempts. Login is temporarily disabled for 3 minutes. Please try again in {$timeStr}.";

        return [
            'allowed'        => false,
            'retry_after'    => $retryAfter,
            'message'        => $msg,
            'lockout_status' => $status,
        ];
    }

    // ── 2. Legacy IP-level lockout (login_rate_limits) ────────────────────────
    try {
        $db   = scms_database();
        $stmt = $db->prepare(
            'SELECT locked_until FROM login_rate_limits
             WHERE identifier_key = :ip_key AND attempt_type = \'ip\' LIMIT 1'
        );
        $stmt->execute(['ip_key' => $ipKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['locked_until'])) {
            $expiry = strtotime((string) $row['locked_until']);
            if ($expiry !== false && $expiry > $now) {
                $retryAfter = $expiry - $now;
                $minutes    = (int) ceil($retryAfter / 60);
                return [
                    'allowed'        => false,
                    'retry_after'    => $retryAfter,
                    'message'        => "Too many sign-in attempts from your network. Please try again in {$minutes} minute(s).",
                    'lockout_status' => $status,
                ];
            }
        }
    } catch (Throwable $e) {
        // Session fallback
        $idKey = scms_id_key($identifier);
        $check = scms_check_rate_limit_session($idKey, SCMS_MAX_ATTEMPTS, SCMS_LOCKOUT_1_SECS, $now);
        if (!$check['allowed']) {
            return array_merge($check, ['lockout_status' => $status]);
        }
    }

    return [
        'allowed'        => true,
        'retry_after'    => 0,
        'message'        => '',
        'lockout_status' => $status,
    ];
}

/**
 * Session-based fallback for rate-limiting.
 */
function scms_check_rate_limit_session(string $idKey, int $maxAttempts, int $lockoutSeconds, int $now): array
{
    if (!isset($_SESSION['scms_rate_limits'][$idKey])) {
        return ['allowed' => true, 'retry_after' => 0, 'message' => ''];
    }

    $record = $_SESSION['scms_rate_limits'][$idKey];
    if (isset($record['locked_until']) && $record['locked_until'] > $now) {
        $retryAfter = $record['locked_until'] - $now;
        $minutes    = (int) ceil($retryAfter / 60);
        return [
            'allowed'     => false,
            'retry_after' => $retryAfter,
            'message'     => "Too many sign-in attempts. Please try again in {$minutes} minute(s).",
        ];
    }

    return ['allowed' => true, 'retry_after' => 0, 'message' => ''];
}

/**
 * Clears all failed attempt counters upon successful authentication.
 */
function scms_clear_failed_attempts(string $identifier, string $ip): void
{
    $ipKey = scms_ip_key($ip);
    $idKey = scms_id_key($identifier);

    // Clear progressive lockout
    try {
        $db   = scms_database();
        $stmt = $db->prepare('DELETE FROM login_security WHERE identifier_key = :key');
        $stmt->execute(['key' => $idKey]);
    } catch (Throwable) {}

    // Clear legacy rate limits
    try {
        $db   = scms_database();
        $stmt = $db->prepare('DELETE FROM login_rate_limits WHERE identifier_key IN (:id_key, :ip_key)');
        $stmt->execute(['id_key' => $idKey, 'ip_key' => $ipKey]);
    } catch (Throwable) {}

    unset($_SESSION['scms_rate_limits'][$idKey]);
}

// ─── Standard RFC 6238 TOTP Verification ─────────────────────────────────────

function scms_verify_totp(string $secret, string $code, int $discrepancy = 1): bool
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (strlen($code) !== 6 || !ctype_digit($code)) {
        return false;
    }

    $binarySecret = scms_base32_decode($secret);
    if ($binarySecret === false || strlen($binarySecret) === 0) {
        return false;
    }

    $currentTimeSlice = (int) floor(time() / 30);

    for ($i = -$discrepancy; $i <= $discrepancy; $i++) {
        $slice      = $currentTimeSlice + $i;
        $packedSlice = pack('N*', 0) . pack('N*', $slice);
        $hash       = hash_hmac('sha1', $packedSlice, $binarySecret, true);
        $offset     = ord(substr($hash, -1)) & 0x0F;
        $unpacked   = unpack('N', substr($hash, $offset, 4));
        if ($unpacked === false) {
            continue;
        }
        $value         = $unpacked[1] & 0x7FFFFFFF;
        $generatedCode = str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
        if (hash_equals($generatedCode, $code)) {
            return true;
        }
    }

    return false;
}

function scms_base32_decode(string $input): string|false
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean    = strtoupper(rtrim($input, '='));
    $len      = strlen($clean);
    $binary   = '';

    for ($i = 0; $i < $len; $i++) {
        $char = $clean[$i];
        $pos  = strpos($alphabet, $char);
        if ($pos === false) {
            return false;
        }
        $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }

    $output = '';
    $chunks = str_split($binary, 8);
    foreach ($chunks as $chunk) {
        if (strlen($chunk) === 8) {
            $output .= chr(bindec($chunk));
        }
    }

    return $output;
}

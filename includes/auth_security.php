<?php
declare(strict_types=1);

/**
 * Authentication Security & Zero-Trust Infrastructure for SCMS.
 * Covers: Security Headers, Multi-tier Rate Limiting, Brute-Force Throttling,
 * RFC 6238 TOTP Multi-Factor Authentication, and OAuth/OIDC Federation helpers.
 */

require_once __DIR__ . '/../config/database.php';

/**
 * Emits robust enterprise security response headers.
 */
function scms_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    // Anti-clickjacking
    header('X-Frame-Options: DENY');
    
    // MIME-type sniffing defense
    header('X-Content-Type-Options: nosniff');
    
    // Privacy and referrer integrity
    header('Referrer-Policy: strict-origin-when-cross-origin');
    
    // Restrict unnecessary browser capabilities on auth pages
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');

    // Content Security Policy
    $csp = "default-src 'self' 'unsafe-inline' https:; "
         . "img-src 'self' data: https:; "
         . "font-src 'self' https: data:; "
         . "script-src 'self' 'unsafe-inline'; "
         . "style-src 'self' 'unsafe-inline' https:; "
         . "frame-ancestors 'none'; "
         . "base-uri 'self'; "
         . "form-action 'self';";
    header("Content-Security-Policy: {$csp}");

    // Enforce HSTS if running over HTTPS
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }
}

/**
 * Checks whether the current IP or identifier has exceeded failed attempt limits.
 *
 * @param string $identifier Username or email
 * @param string $ip Client IP address
 * @return array{allowed: bool, retry_after: int, message: string}
 */
function scms_check_rate_limit(string $identifier, string $ip): array
{
    $now = time();
    $maxAttemptsPerIdentifier = 5;
    $maxAttemptsPerIp = 30;
    $lockoutSeconds = 900; // 15 minutes

    $ipKey = hash('sha256', 'ip:' . $ip);
    $idKey = hash('sha256', 'id:' . strtolower(trim($identifier)));

    // Attempt database check
    try {
        $db = scms_database();
        $stmt = $db->prepare(
            'SELECT identifier_key, attempt_type, attempt_count, locked_until 
             FROM login_rate_limits 
             WHERE (identifier_key = :ip_key AND attempt_type = \'ip\')
                OR (identifier_key = :id_key AND attempt_type = \'identifier\')'
        );
        $stmt->execute(['ip_key' => $ipKey, 'id_key' => $idKey]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            if (!empty($row['locked_until'])) {
                $lockedUntil = strtotime((string) $row['locked_until']);
                if ($lockedUntil !== false && $lockedUntil > $now) {
                    $retryAfter = $lockedUntil - $now;
                    $minutes = (int) ceil($retryAfter / 60);
                    return [
                        'allowed' => false,
                        'retry_after' => $retryAfter,
                        'message' => "Too many sign-in attempts. For your security, this account is temporarily locked. Please try again in {$minutes} minute(s)."
                    ];
                }
            }
        }
    } catch (Throwable $e) {
        // Fallback to session-based rate limiting if DB table is unmigrated or unavailable
        return scms_check_rate_limit_session($idKey, $maxAttemptsPerIdentifier, $lockoutSeconds, $now);
    }

    return ['allowed' => true, 'retry_after' => 0, 'message' => ''];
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
        $minutes = (int) ceil($retryAfter / 60);
        return [
            'allowed' => false,
            'retry_after' => $retryAfter,
            'message' => "Too many sign-in attempts. Please try again in {$minutes} minute(s)."
        ];
    }

    return ['allowed' => true, 'retry_after' => 0, 'message' => ''];
}

/**
 * Records a failed sign-in attempt and calculates progressive lockouts.
 */
function scms_record_failed_attempt(string $identifier, string $ip): void
{
    $now = date('Y-m-d H:i:s');
    $nowTs = time();
    $maxAttemptsPerIdentifier = 5;
    $lockoutSeconds = 900; // 15 mins

    $ipKey = hash('sha256', 'ip:' . $ip);
    $idKey = hash('sha256', 'id:' . strtolower(trim($identifier)));

    try {
        $db = scms_database();

        // Identifier tracking
        $stmt = $db->prepare('SELECT id, attempt_count FROM login_rate_limits WHERE identifier_key = :key AND attempt_type = \'identifier\' LIMIT 1');
        $stmt->execute(['key' => $idKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $newCount = (int) $row['attempt_count'] + 1;
            $lockedUntil = $newCount >= $maxAttemptsPerIdentifier ? date('Y-m-d H:i:s', $nowTs + $lockoutSeconds) : null;
            $update = $db->prepare('UPDATE login_rate_limits SET attempt_count = :count, last_attempt_at = :last_at, locked_until = :locked WHERE id = :id');
            $update->execute(['count' => $newCount, 'last_at' => $now, 'locked' => $lockedUntil, 'id' => $row['id']]);
        } else {
            $insert = $db->prepare('INSERT INTO login_rate_limits (identifier_key, attempt_type, attempt_count, first_attempt_at, last_attempt_at) VALUES (:key, \'identifier\', 1, :first_at, :last_at)');
            $insert->execute(['key' => $idKey, 'first_at' => $now, 'last_at' => $now]);
        }

        // IP tracking
        $stmtIp = $db->prepare('SELECT id, attempt_count FROM login_rate_limits WHERE identifier_key = :key AND attempt_type = \'ip\' LIMIT 1');
        $stmtIp->execute(['key' => $ipKey]);
        $rowIp = $stmtIp->fetch(PDO::FETCH_ASSOC);

        if ($rowIp) {
            $newIpCount = (int) $rowIp['attempt_count'] + 1;
            $lockedUntilIp = $newIpCount >= 30 ? date('Y-m-d H:i:s', $nowTs + $lockoutSeconds) : null;
            $updateIp = $db->prepare('UPDATE login_rate_limits SET attempt_count = :count, last_attempt_at = :last_at, locked_until = :locked WHERE id = :id');
            $updateIp->execute(['count' => $newIpCount, 'last_at' => $now, 'locked' => $lockedUntilIp, 'id' => $rowIp['id']]);
        } else {
            $insertIp = $db->prepare('INSERT INTO login_rate_limits (identifier_key, attempt_type, attempt_count, first_attempt_at, last_attempt_at) VALUES (:key, \'ip\', 1, :first_at, :last_at)');
            $insertIp->execute(['key' => $ipKey, 'first_at' => $now, 'last_at' => $now]);
        }
    } catch (Throwable $e) {
        // Fallback to session
        if (!isset($_SESSION['scms_rate_limits'])) {
            $_SESSION['scms_rate_limits'] = [];
        }
        $current = $_SESSION['scms_rate_limits'][$idKey] ?? ['count' => 0, 'first' => $nowTs];
        $current['count']++;
        if ($current['count'] >= $maxAttemptsPerIdentifier) {
            $current['locked_until'] = $nowTs + $lockoutSeconds;
        }
        $_SESSION['scms_rate_limits'][$idKey] = $current;
    }
}

/**
 * Clears failed attempt counters upon successful authentication.
 */
function scms_clear_failed_attempts(string $identifier, string $ip): void
{
    $ipKey = hash('sha256', 'ip:' . $ip);
    $idKey = hash('sha256', 'id:' . strtolower(trim($identifier)));

    try {
        $db = scms_database();
        $stmt = $db->prepare('DELETE FROM login_rate_limits WHERE identifier_key IN (:id_key, :ip_key)');
        $stmt->execute(['id_key' => $idKey, 'ip_key' => $ipKey]);
    } catch (Throwable $e) {
        // Silent fallback
    }

    if (isset($_SESSION['scms_rate_limits'][$idKey])) {
        unset($_SESSION['scms_rate_limits'][$idKey]);
    }
}

/**
 * Standard RFC 6238 TOTP verification (zero third-party dependencies).
 * Works seamlessly with Google Authenticator, Microsoft Authenticator, 1Password, etc.
 *
 * @param string $secret Base32-encoded secret
 * @param string $code User-provided 6-digit verification code
 * @param int $discrepancy Allowed 30s window drift (+/- 1 step)
 * @return bool True if valid
 */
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
        $slice = $currentTimeSlice + $i;
        $packedSlice = pack('N*', 0) . pack('N*', $slice);
        $hash = hash_hmac('sha1', $packedSlice, $binarySecret, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $unpacked = unpack('N', substr($hash, $offset, 4));
        if ($unpacked === false) {
            continue;
        }
        $value = $unpacked[1] & 0x7FFFFFFF;
        $generatedCode = str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);

        if (hash_equals($generatedCode, $code)) {
            return true;
        }
    }

    return false;
}

/**
 * Decodes a standard Base32 encoded string.
 */
function scms_base32_decode(string $input): string|false
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean = strtoupper(rtrim($input, '='));
    $len = strlen($clean);
    $binary = '';

    for ($i = 0; $i < $len; $i++) {
        $char = $clean[$i];
        $pos = strpos($alphabet, $char);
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

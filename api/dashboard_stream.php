<?php
declare(strict_types=1);

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo "event: error\ndata: " . json_encode(['error' => 'Method not allowed']) . "\n\n";
    exit;
}

require_once __DIR__ . '/../auth.php';

$user = scms_current_user();
if ($user === null) {
    http_response_code(401);
    echo "event: error\ndata: " . json_encode(['error' => 'Unauthorized']) . "\n\n";
    exit;
}

$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
$schoolId = scms_current_tenant();

if ($isSuperAdmin) {
    if (isset($_GET['school_id']) && $_GET['school_id'] !== 'all' && is_numeric($_GET['school_id'])) {
        $schoolId = (int) $_GET['school_id'];
    } else {
        $schoolId = null;
    }
} elseif ($schoolId === null) {
    http_response_code(403);
    echo "event: error\ndata: " . json_encode(['error' => 'Forbidden: No tenant assigned']) . "\n\n";
    exit;
}

// Crucial: Release session file lock immediately so this stream doesn't block other tabs or navigation
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Disable execution time limit for long-lived streaming
set_time_limit(0);
ignore_user_abort(false);

// Disable PHP output buffering
while (ob_get_level() > 0) {
    ob_end_flush();
}
ob_implicit_flush(true);

$database = scms_database();

function scms_fetch_fingerprint(PDO $db, bool $isSuperAdmin, ?int $schoolId): array
{
    if ($schoolId === null) {
        $sql = "SELECT
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM students) AS student_ts,
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM staff_members) AS staff_ts,
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM id_cards) AS card_ts,
            (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM staff_registrations) AS reg_ts,
            (SELECT COALESCE(MAX(id), 0) FROM audit_logs) AS audit_id,
            (SELECT COALESCE(MAX(created_at), '1970-01-01') FROM users) AS user_ts,
            (SELECT COALESCE(MAX(id), 0) FROM schools) AS school_id_max";
        $stmt = $db->query($sql);
        return $stmt ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];
    }

    $sql = "SELECT
        (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM students WHERE school_id = :school_id) AS student_ts,
        (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM staff_members WHERE school_id = :school_id) AS staff_ts,
        (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM id_cards WHERE school_id = :school_id) AS card_ts,
        (SELECT COALESCE(MAX(updated_at), '1970-01-01') FROM staff_registrations WHERE school_id = :school_id) AS reg_ts,
        (SELECT COALESCE(MAX(id), 0) FROM audit_logs WHERE school_id = :school_id) AS audit_id,
        (SELECT COALESCE(MAX(created_at), '1970-01-01') FROM users WHERE school_id = :school_id) AS user_ts";
    $stmt = $db->prepare($sql);
    $stmt->execute(['school_id' => $schoolId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

try {
    $lastRow = scms_fetch_fingerprint($database, $isSuperAdmin, $schoolId);
    $lastFingerprint = md5(implode('|', $lastRow));

    // Send connection established event
    echo "event: connected\n";
    echo "data: " . json_encode([
        'status' => 'connected',
        'is_super_admin' => $isSuperAdmin,
        'tenant_id' => $schoolId,
        'timestamp' => time(),
    ]) . "\n\n";
    flush();

    $startTime = time();
    $maxDuration = 300; // 5 minutes max life to cycle PHP workers gracefully
    $pingCounter = 0;

    while (time() - $startTime < $maxDuration) {
        if (connection_aborted()) {
            break;
        }

        // Check for updates
        $currentRow = scms_fetch_fingerprint($database, $isSuperAdmin, $schoolId);
        $currentFingerprint = md5(implode('|', $currentRow));

        if ($currentFingerprint !== $lastFingerprint) {
            $changedEntities = [];
            if (($currentRow['student_ts'] ?? '') !== ($lastRow['student_ts'] ?? '')) $changedEntities[] = 'students';
            if (($currentRow['staff_ts'] ?? '') !== ($lastRow['staff_ts'] ?? '')) $changedEntities[] = 'staff';
            if (($currentRow['card_ts'] ?? '') !== ($lastRow['card_ts'] ?? '')) $changedEntities[] = 'cards';
            if (($currentRow['reg_ts'] ?? '') !== ($lastRow['reg_ts'] ?? '')) $changedEntities[] = 'pipeline';
            if (($currentRow['user_ts'] ?? '') !== ($lastRow['user_ts'] ?? '')) $changedEntities[] = 'users';
            if (($currentRow['audit_id'] ?? '') !== ($lastRow['audit_id'] ?? '')) $changedEntities[] = 'audit';
            if ($isSuperAdmin && (($currentRow['school_id_max'] ?? '') !== ($lastRow['school_id_max'] ?? ''))) {
                $changedEntities[] = 'schools';
            }

            echo "id: " . round(microtime(true) * 1000) . "\n";
            echo "event: dashboard_update\n";
            echo "data: " . json_encode([
                'type' => 'invalidation',
                'entities' => $changedEntities,
                'timestamp' => time(),
            ]) . "\n\n";
            flush();

            $lastRow = $currentRow;
            $lastFingerprint = $currentFingerprint;
        }

        // Heartbeat comment ping every ~15 seconds (every 6th check with 2.5s sleep)
        $pingCounter++;
        if ($pingCounter >= 6) {
            echo ": ping " . time() . "\n\n";
            flush();
            $pingCounter = 0;
        }

        usleep(2500000); // 2.5 seconds
    }

    // Gracefully advise reconnect before recycling worker
    echo "event: reconnect\n";
    echo "data: " . json_encode(['status' => 'cycle', 'timestamp' => time()]) . "\n\n";
    flush();
} catch (Throwable $e) {
    error_log('SCMS SSE stream error: ' . $e->getMessage());
    echo "event: error\n";
    echo "data: " . json_encode(['error' => 'Stream temporarily interrupted']) . "\n\n";
    flush();
}


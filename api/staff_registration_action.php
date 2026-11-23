<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config/database.php';

// ── Bootstrap ────────────────────────────────────────────────────────────────
header('Content-Type: application/json; charset=utf-8');

// Auth
$user = scms_require_auth();

// POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'data' => null, 'message' => 'Method Not Allowed']);
    exit;
}

// Read body (JSON or form-encoded)
$body = json_decode(file_get_contents('php://input'), true) ?? [];
// Merge $_POST so form submissions also work
$body = array_merge($_POST, $body);

// Multi-tenant
$tenantId    = scms_current_tenant();
$isSuperAdmin = $user['role'] === 'super_admin';

// ── Helper ───────────────────────────────────────────────────────────────────
function json_respond(int $status, bool $success, mixed $data = null, string $message = ''): never
{
    http_response_code($status);
    echo json_encode(['success' => $success, 'data' => $data, 'message' => $message]);
    exit;
}

// ── Action dispatch ──────────────────────────────────────────────────────────
$action = trim((string) ($body['action'] ?? ''));

switch ($action) {

    // ── get_stats ─────────────────────────────────────────────────────────────
    case 'get_stats': {
        if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
            json_respond(403, false, null, 'Forbidden');
        }

        try {
            $db = scms_database();

            $where  = $isSuperAdmin ? '' : 'WHERE school_id = :school_id';
            $params = $isSuperAdmin ? [] : ['school_id' => $tenantId];

            $sql = "SELECT
                        COALESCE(SUM(CASE WHEN status = 'pending'          THEN 1 ELSE 0 END), 0) AS pending,
                        COALESCE(SUM(CASE WHEN status = 'action_required'  THEN 1 ELSE 0 END), 0) AS action_required,
                        COALESCE(SUM(CASE WHEN status = 'approved'         THEN 1 ELSE 0 END), 0) AS approved,
                        COALESCE(SUM(CASE WHEN status = 'rejected'         THEN 1 ELSE 0 END), 0) AS rejected,
                        COUNT(*) AS total,
                        COALESCE(TIMESTAMPDIFF(HOUR, MIN(CASE WHEN status = 'pending' THEN created_at END), NOW()), 0) AS oldest_pending_hours
                    FROM staff_registrations
                    {$where}";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            json_respond(200, true, [
                'pending'             => (int) $row['pending'],
                'action_required'     => (int) $row['action_required'],
                'approved'            => (int) $row['approved'],
                'rejected'            => (int) $row['rejected'],
                'total'               => (int) $row['total'],
                'oldest_pending_hours'=> (int) $row['oldest_pending_hours'],
            ]);
        } catch (PDOException $e) {
            error_log('staff_registration_action get_stats: ' . $e->getMessage());
            json_respond(500, false, null, 'Database error');
        }
    }

    // ── get_queue ─────────────────────────────────────────────────────────────
    case 'get_queue': {
        if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
            json_respond(403, false, null, 'Forbidden');
        }

        $allowedStatuses = ['pending', 'action_required', 'approved', 'rejected'];
        $status  = (string) ($body['status']   ?? 'pending');
        $page    = max(1, (int) ($body['page']    ?? 1));
        $perPage = min(100, max(1, (int) ($body['per_page'] ?? 20)));

        if (!in_array($status, $allowedStatuses, true)) {
            json_respond(400, false, null, 'Invalid status value');
        }

        $offset = ($page - 1) * $perPage;

        try {
            $db = scms_database();

            $where  = "WHERE status = :status";
            $params = ['status' => $status];

            if (!$isSuperAdmin) {
                $where  .= ' AND school_id = :school_id';
                $params['school_id'] = $tenantId;
            }

            // Count total
            $countStmt = $db->prepare("SELECT COUNT(*) FROM staff_registrations {$where}");
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();

            // Fetch page
            $params['limit']  = $perPage;
            $params['offset'] = $offset;

            $sql = "SELECT
                        id,
                        registration_token,
                        first_name,
                        last_name,
                        department,
                        role,
                        status,
                        created_at,
                        TIMESTAMPDIFF(HOUR, created_at, NOW()) AS hours_in_queue
                    FROM staff_registrations
                    {$where}
                    ORDER BY created_at ASC
                    LIMIT :limit OFFSET :offset";

            $stmt = $db->prepare($sql);

            // Bind typed so LIMIT/OFFSET work correctly
            $stmt->bindValue(':status', $params['status'], PDO::PARAM_STR);
            if (!$isSuperAdmin) {
                $stmt->bindValue(':school_id', $params['school_id'], PDO::PARAM_INT);
            }
            $stmt->bindValue(':limit',  $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset,  PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $items = array_map(static function (array $row): array {
                return [
                    'id'                 => (int)    $row['id'],
                    'registration_token' => (string) $row['registration_token'],
                    'first_name'         => (string) $row['first_name'],
                    'last_name'          => (string) $row['last_name'],
                    'department'         => (string) $row['department'],
                    'role'               => (string) $row['role'],
                    'status'             => (string) $row['status'],
                    'created_at'         => (string) $row['created_at'],
                    'hours_in_queue'     => (int)    $row['hours_in_queue'],
                ];
            }, $rows);

            $pages = $perPage > 0 ? (int) ceil($total / $perPage) : 0;

            json_respond(200, true, [
                'items'    => $items,
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'pages'    => $pages,
            ]);
        } catch (PDOException $e) {
            error_log('staff_registration_action get_queue: ' . $e->getMessage());
            json_respond(500, false, null, 'Database error');
        }
    }

    // ── flag_urgent ───────────────────────────────────────────────────────────
    case 'flag_urgent': {
        if (!$isSuperAdmin && !scms_has_permission('staff.edit')) {
            json_respond(403, false, null, 'Forbidden');
        }

        // CSRF check
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? '');
        if (!scms_csrf_is_valid((string) $csrfToken)) {
            json_respond(403, false, null, 'Invalid CSRF token');
        }

        $id = (int) ($body['id'] ?? 0);
        if ($id <= 0) {
            json_respond(400, false, null, 'Missing or invalid application id');
        }

        try {
            $db = scms_database();

            // Verify the registration exists (and belongs to tenant unless super_admin)
            $checkSql = $isSuperAdmin
                ? 'SELECT id FROM staff_registrations WHERE id = :id LIMIT 1'
                : 'SELECT id FROM staff_registrations WHERE id = :id AND school_id = :school_id LIMIT 1';

            $checkParams = $isSuperAdmin
                ? ['id' => $id]
                : ['id' => $id, 'school_id' => $tenantId];

            $checkStmt = $db->prepare($checkSql);
            $checkStmt->execute($checkParams);

            if (!$checkStmt->fetch()) {
                json_respond(404, false, null, 'Application not found');
            }

            // Insert log entry
            $logStmt = $db->prepare(
                'INSERT INTO staff_registration_logs
                    (registration_id, action, performed_by, notes, created_at)
                 VALUES
                    (:registration_id, :action, :performed_by, :notes, NOW())'
            );
            $logStmt->execute([
                'registration_id' => $id,
                'action'          => 'flagged_urgent',
                'performed_by'    => $user['id'],
                'notes'           => 'Marked for urgent attention',
            ]);

            json_respond(200, true, null, 'Application flagged as urgent');
        } catch (PDOException $e) {
            error_log('staff_registration_action flag_urgent: ' . $e->getMessage());
            json_respond(500, false, null, 'Database error');
        }
    }

    // ── get_aged_queue ────────────────────────────────────────────────────────
    case 'get_aged_queue': {
        if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
            json_respond(403, false, null, 'Forbidden');
        }

        try {
            $db = scms_database();

            $where  = "WHERE status = 'pending'";
            $params = [];

            if (!$isSuperAdmin) {
                $where  .= ' AND school_id = :school_id';
                $params['school_id'] = $tenantId;
            }

            $sql = "SELECT
                        id,
                        registration_token,
                        first_name,
                        last_name,
                        department,
                        role,
                        status,
                        created_at,
                        TIMESTAMPDIFF(HOUR, created_at, NOW()) AS hours_in_queue
                    FROM staff_registrations
                    {$where}
                    ORDER BY created_at ASC
                    LIMIT 5";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $items = array_map(static function (array $row): array {
                return [
                    'id'                 => (int)    $row['id'],
                    'registration_token' => (string) $row['registration_token'],
                    'first_name'         => (string) $row['first_name'],
                    'last_name'          => (string) $row['last_name'],
                    'department'         => (string) $row['department'],
                    'role'               => (string) $row['role'],
                    'status'             => (string) $row['status'],
                    'created_at'         => (string) $row['created_at'],
                    'hours_in_queue'     => (int)    $row['hours_in_queue'],
                ];
            }, $rows);

            json_respond(200, true, ['items' => $items]);
        } catch (PDOException $e) {
            error_log('staff_registration_action get_aged_queue: ' . $e->getMessage());
            json_respond(500, false, null, 'Database error');
        }
    }

    // ── Unknown action ────────────────────────────────────────────────────────
    default:
        json_respond(400, false, null, 'Unknown action');
}

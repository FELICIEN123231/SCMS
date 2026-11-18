<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';

$field = filter_input(INPUT_GET, 'field', FILTER_DEFAULT);
$value = trim((string) filter_input(INPUT_GET, 'value', FILTER_DEFAULT));

if ($field === null || $value === '') {
    echo json_encode(['available' => false, 'message' => 'Missing parameter.']);
    exit;
}

try {
    $database = scms_database();

    if ($field === 'email') {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL) || mb_strlen($value) > 255) {
            echo json_encode(['available' => false, 'message' => 'Please enter a valid email address.']);
            exit;
        }

        $normalizedEmail = strtolower($value);

        // Check against existing staff members
        $stmtStaff = $database->prepare('SELECT id FROM staff_members WHERE LOWER(email) = :e LIMIT 1');
        $stmtStaff->execute(['e' => $normalizedEmail]);
        if ($stmtStaff->fetch()) {
            echo json_encode(['available' => false, 'message' => 'A staff record with this email address already exists.']);
            exit;
        }

        // Check against pending onboarding registrations
        $stmtReg = $database->prepare('SELECT id FROM staff_registrations WHERE LOWER(email) = :e AND status = "pending" LIMIT 1');
        $stmtReg->execute(['e' => $normalizedEmail]);
        if ($stmtReg->fetch()) {
            echo json_encode(['available' => false, 'message' => 'An onboarding registration with this email is currently pending review.']);
            exit;
        }

        echo json_encode(['available' => true, 'message' => 'Email is available.']);
        exit;
    }

    if ($field === 'national_id_number') {
        if (mb_strlen($value) < 3 || mb_strlen($value) > 50) {
            echo json_encode(['available' => false, 'message' => 'Please enter a valid identification number.']);
            exit;
        }

        $stmtReg = $database->prepare('SELECT id FROM staff_registrations WHERE national_id_number = :id_num AND status = "pending" LIMIT 1');
        $stmtReg->execute(['id_num' => $value]);
        if ($stmtReg->fetch()) {
            echo json_encode(['available' => false, 'message' => 'An onboarding registration with this ID number is currently pending review.']);
            exit;
        }

        echo json_encode(['available' => true, 'message' => 'ID number is valid.']);
        exit;
    }

    echo json_encode(['available' => false, 'message' => 'Unsupported field check.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['available' => false, 'message' => 'Database check error.']);
}

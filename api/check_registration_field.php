<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';

// Retrieve query parameters
$field = filter_input(INPUT_GET, 'field', FILTER_DEFAULT);
$value = trim((string) filter_input(INPUT_GET, 'value', FILTER_DEFAULT));

if ($field === null || $value === '') {
    echo json_encode(['available' => false, 'message' => 'Missing parameter.']);
    exit;
}

$database = scms_database();
$errors = [];

switch ($field) {
    case 'email':
        // Email format & length validation
        if (!filter_var($value, FILTER_VALIDATE_EMAIL) || mb_strlen($value) > 255) {
            echo json_encode(['available' => false, 'message' => 'Please enter a valid email address.']);
            exit;
        }
        $normalizedEmail = strtolower($value);
        // Existing staff members
        $stmt = $database->prepare('SELECT id FROM staff_members WHERE LOWER(email) = :e LIMIT 1');
        $stmt->execute(['e' => $normalizedEmail]);
        if ($stmt->fetch()) {
            echo json_encode(['available' => false, 'message' => 'A staff record with this email address already exists.']);
            exit;
        }
        // Pending onboarding registrations
        $stmt = $database->prepare('SELECT id FROM staff_registrations WHERE LOWER(email) = :e AND status = "pending" LIMIT 1');
        $stmt->execute(['e' => $normalizedEmail]);
        if ($stmt->fetch()) {
            echo json_encode(['available' => false, 'message' => 'An onboarding registration with this email is currently pending review.']);
            exit;
        }
        echo json_encode(['available' => true, 'message' => 'Email is available.']);
        exit;

    case 'national_id_number':
        // Length validation
        if (mb_strlen($value) < 3 || mb_strlen($value) > 50) {
            echo json_encode(['available' => false, 'message' => 'Please enter a valid identification number.']);
            exit;
        }
        $stmt = $database->prepare('SELECT id FROM staff_registrations WHERE national_id_number = :id_num AND status = "pending" LIMIT 1');
        $stmt->execute(['id_num' => $value]);
        if ($stmt->fetch()) {
            echo json_encode(['available' => false, 'message' => 'An onboarding registration with this ID number is currently pending review.']);
            exit;
        }
        echo json_encode(['available' => true, 'message' => 'ID number is valid.']);
        exit;

    case 'username':
        // Username must be 3‑30 alphanumeric/underscore characters
        if (preg_match('/^\w{3,30}$/', $value) !== 1) {
            echo json_encode(['available' => false, 'message' => 'Please enter a valid username (3-30 alphanumeric characters).']);
            exit;
        }
        // Existing staff members
        $stmt = $database->prepare('SELECT id FROM staff_members WHERE username = :u LIMIT 1');
        $stmt->execute(['u' => $value]);
        if ($stmt->fetch()) {
            echo json_encode(['available' => false, 'message' => 'This username is already taken.']);
            exit;
        }
        // Pending registrations
        $stmt = $database->prepare('SELECT id FROM staff_registrations WHERE username = :u AND status = "pending" LIMIT 1');
        $stmt->execute(['u' => $value]);
        if ($stmt->fetch()) {
            echo json_encode(['available' => false, 'message' => 'A pending registration with this username already exists.']);
            exit;
        }
        echo json_encode(['available' => true, 'message' => 'Username is available.']);
        exit;

    default:
        echo json_encode(['available' => false, 'message' => 'Unsupported field check.']);
        exit;
}
?>
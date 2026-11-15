<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/card_generator_service.php';

try {
    $currentUser = scms_require_auth();
} catch (PDOException $exception) {
    error_log('SCMS card generator database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Card generation is temporarily unavailable.');
}

if (!scms_has_permission('cards.view')) {
    http_response_code(403);
    exit('You do not have permission to view ID cards.');
}

$database = scms_database();
$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$sessionSchoolId = scms_current_tenant();
if ($isSuperAdmin) {
    $schools = $database->query(
        'SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color
         FROM schools ORDER BY name'
    )->fetchAll();
} else {
    if ($sessionSchoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }
    $schoolStatement = $database->prepare(
        'SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color
         FROM schools WHERE id = :id LIMIT 1'
    );
    $schoolStatement->execute(['id' => $sessionSchoolId]);
    $schools = $schoolStatement->fetchAll();
}

$authorizedSchoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
$selectedSchoolId = $isSuperAdmin ? ($authorizedSchoolIds[0] ?? 0) : (int) ($sessionSchoolId ?? 0);
$requestedSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($requestedSchoolId !== false && $requestedSchoolId !== null
    && in_array((int) $requestedSchoolId, $authorizedSchoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}

$selectedSchool = null;
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $selectedSchool = $school;
        break;
    }
}
$canGenerate = scms_has_permission('cards.generate');
$canPrint = scms_has_permission('cards.print');
$canViewGenerator = $selectedSchoolId > 0 && $selectedSchool !== null;

function scms_card_generator_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    exit;
}

function scms_card_generator_payload(array $payload): array
{
    $cardType = $payload['card_type'] ?? '';
    if (!in_array($cardType, ['staff', 'student'], true)) {
        throw new InvalidArgumentException('Choose staff or student cards.');
    }
    $sourceType = $cardType === 'student' ? 'student' : ($payload['source_type'] ?? 'staff');
    if (!in_array($sourceType, ['staff', 'student', 'user'], true)
        || ($cardType === 'staff' && !in_array($sourceType, ['staff', 'user'], true))) {
        throw new InvalidArgumentException('Choose a valid people source for this card type.');
    }
    $templateId = filter_var($payload['template_id'] ?? null, FILTER_VALIDATE_INT);
    if ($templateId === false || $templateId === null || $templateId < 1) {
        throw new InvalidArgumentException('Choose an active template for this card type.');
    }
    $allMatching = ($payload['all_matching'] ?? false) === true;
    $ids = [];
    if (!$allMatching) {
        $providedIds = $payload['ids'] ?? [];
        if (!is_array($providedIds)) {
            throw new InvalidArgumentException('Select one or more people to generate cards for.');
        }
        foreach ($providedIds as $providedId) {
            $id = filter_var($providedId, FILTER_VALIDATE_INT);
            if ($id === false || $id === null || $id < 1) {
                throw new InvalidArgumentException('The selected person list is invalid. Refresh it and try again.');
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);
        if ($ids === []) {
            throw new InvalidArgumentException('Select one or more people to generate cards for.');
        }
        if (count($ids) > SCMS_CARD_GENERATOR_MAX_BATCH) {
            throw new InvalidArgumentException('A batch can contain at most 100 cards. Narrow your selection and try again.');
        }
    }

    $issueDate = $payload['issue_date'] ?? null;
    $expiryDate = $payload['expiry_date'] ?? null;
    $issueDate = is_string($issueDate) && $issueDate !== '' ? $issueDate : null;
    $expiryDate = is_string($expiryDate) && $expiryDate !== '' ? $expiryDate : null;
    if (($issueDate !== null && !scms_is_valid_date($issueDate))
        || ($expiryDate !== null && !scms_is_valid_date($expiryDate))) {
        throw new InvalidArgumentException('Enter valid issue and expiry dates.');
    }
    if ($issueDate !== null && $expiryDate !== null && $expiryDate < $issueDate) {
        throw new InvalidArgumentException('The expiry date cannot be before the issue date.');
    }
    $reviewToken = $payload['review_token'] ?? null;
    if ($reviewToken !== null
        && (!is_string($reviewToken) || preg_match('/^[a-f0-9]{64}$/i', $reviewToken) !== 1)) {
        throw new InvalidArgumentException('The review is invalid. Generate a fresh preview and try again.');
    }
    $reviewRecords = $payload['review_records'] ?? [];
    if (!is_array($reviewRecords) || count($reviewRecords) > SCMS_CARD_GENERATOR_MAX_BATCH) {
        throw new InvalidArgumentException('The review is invalid. Generate a fresh preview and try again.');
    }
    foreach ($reviewRecords as $key => $recordToken) {
        if (!is_string($key) || preg_match('/^(staff|student|user):[1-9][0-9]*$/', $key) !== 1
            || !is_string($recordToken) || preg_match('/^[a-f0-9]{64}$/i', $recordToken) !== 1) {
            throw new InvalidArgumentException('The review is invalid. Generate a fresh preview and try again.');
        }
        $reviewRecords[$key] = strtolower($recordToken);
    }
    ksort($reviewRecords, SORT_STRING);

    return [
        'card_type' => $cardType,
        'source_type' => $sourceType,
        'template_id' => (int) $templateId,
        'all_matching' => $allMatching,
        'ids' => $ids,
        'filters' => scms_card_generator_filters($payload['filters'] ?? []),
        'issue_date' => $issueDate,
        'expiry_date' => $expiryDate,
        'review_token' => $reviewToken !== null ? strtolower($reviewToken) : null,
        'review_records' => $reviewRecords,
    ];
}

function scms_card_generator_select_people(PDO $database, int $schoolId, array $request, bool $forUpdate = false): array
{
    if ($request['all_matching']) {
        $result = scms_card_generator_people_query(
            $database,
            $schoolId,
            $request['card_type'],
            $request['filters'],
            SCMS_CARD_GENERATOR_MAX_BATCH + 1,
            0,
            [],
            $request['source_type'],
            $forUpdate
        );
        if ($result['total'] > SCMS_CARD_GENERATOR_MAX_BATCH) {
            throw new InvalidArgumentException('More than 100 people match. Refine your filters to create a smaller batch.');
        }
        $people = $result['people'];
    } else {
        $result = scms_card_generator_people_query(
            $database,
            $schoolId,
            $request['card_type'],
            ['search' => '', 'department' => '', 'role' => '', 'section' => '', 'class_id' => null],
            SCMS_CARD_GENERATOR_MAX_BATCH,
            0,
            $request['ids'],
            $request['source_type'],
            $forUpdate
        );
        if ($result['total'] !== count($request['ids'])) {
            if ($forUpdate) {
                throw new InvalidArgumentException('Some selected people became inactive or unavailable after preview. Return to setup, refresh the selection, and generate a new preview.');
            }
            throw new InvalidArgumentException('Some selected people are no longer active or available. Refresh the selection and try again.');
        }
        $people = $result['people'];
    }
    if ($people === []) {
        throw new InvalidArgumentException('No active people match this selection.');
    }
    return $people;
}

function scms_card_generator_preview_data(
    PDO $database,
    int $schoolId,
    array $request,
    ?array $knownPeople = null
): array {
    $template = scms_card_generator_template($database, $schoolId, $request['template_id'], $request['card_type']);
    $school = scms_card_generator_school($database, $schoolId);
    $people = $knownPeople ?? scms_card_generator_select_people($database, $schoolId, $request);
    $existing = scms_card_generator_existing($database, $schoolId, $request['card_type'], $people);
    $reviewRecords = scms_card_generator_review_records($people, $existing);
    $reviewToken = scms_card_generator_review_token($request, $template, $school, $reviewRecords);
    $schoolCode = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($school['slug'] ?: $school['name'])), 0, 7));
    if ($schoolCode === '') {
        $schoolCode = 'SCM';
    }
    $cards = [];
    $skipped = [];
    foreach ($people as $person) {
        $sourceKey = $person['source_type'] . ':' . $person['id'];
        $name = trim((string) $person['first_name'] . ' ' . (string) $person['last_name']);
        if (isset($existing[$sourceKey])) {
            $skipped[] = ['name' => $name, 'reason' => 'An active card already exists'];
            continue;
        }
        $draftNumber = 'PREVIEW-' . str_pad((string) (count($cards) + 1), 4, '0', STR_PAD_LEFT);
        $qrPayload = json_encode([
            'preview' => true,
            'person' => $name,
            'type' => $request['card_type'],
            'school_id' => $schoolId,
        ], JSON_UNESCAPED_SLASHES);
        if ($qrPayload === false) {
            throw new RuntimeException('Could not render a preview QR value.');
        }
        $cards[] = [
            'source_id' => (int) $person['id'],
            'source_type' => $person['source_type'],
            'name' => $name,
            'person_code' => $person['person_code'],
            'person_email' => $person['person_email'],
            'department' => $person['department'],
            'role' => $person['person_role'],
            'warnings' => scms_card_generator_warning_list($person),
            'card_number' => $draftNumber,
            'rendered_html' => scms_card_generator_render(
                $person,
                $template,
                $school,
                $schoolCode,
                scms_card_academic_year(),
                $draftNumber,
                $qrPayload,
                $request['issue_date'],
                $request['expiry_date']
            ),
        ];
    }
    return [
        'cards' => $cards,
        'skipped' => $skipped,
        'template' => ['id' => (int) $template['id'], 'name' => $template['name'], 'orientation' => $template['orientation']],
        'school_name' => $school['name'],
        'selected_count' => count($people),
        'eligible_count' => count($cards),
        'skipped_count' => count($skipped),
        'review_token' => $reviewToken,
        'review_records' => $reviewRecords,
    ];
}

function scms_card_generator_batch_key(PDO $database, int $schoolId, string $key, string $requestHash): ?array
{
    $statement = $database->prepare(
        'SELECT id, request_hash, card_count, skipped_count
         FROM card_generation_batches
         WHERE school_id = :school_id AND idempotency_key = :idempotency_key LIMIT 1'
    );
    $statement->execute(['school_id' => $schoolId, 'idempotency_key' => $key]);
    $batch = $statement->fetch();
    if ($batch === false) {
        return null;
    }
    if (!hash_equals((string) $batch['request_hash'], $requestHash)) {
        throw new InvalidArgumentException('This save request key was already used for a different batch. Refresh the review and try again.');
    }
    return $batch;
}

function scms_card_generator_save(PDO $database, int $schoolId, int $userId, array $request, string $key): array
{
    $normalizedRequest = $request;
    $requestHash = hash('sha256', json_encode($normalizedRequest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $existingBatch = scms_card_generator_batch_key($database, $schoolId, $key, $requestHash);
    if ($existingBatch !== null) {
        return [
            'batch_id' => (int) $existingBatch['id'],
            'cards' => scms_card_generator_response_cards($database, (int) $existingBatch['id'], $schoolId),
            'card_count' => (int) $existingBatch['card_count'],
            'skipped_count' => (int) $existingBatch['skipped_count'],
            'already_saved' => true,
        ];
    }

    $database->beginTransaction();
    try {
        $sequenceInsert = $database->prepare(
            'INSERT INTO card_number_sequences (school_id, card_type, next_number)
             VALUES (:school_id, :card_type, 1)
             ON DUPLICATE KEY UPDATE next_number = next_number'
        );
        $sequenceInsert->execute(['school_id' => $schoolId, 'card_type' => $request['card_type']]);
        $sequenceQuery = $database->prepare(
            'SELECT next_number FROM card_number_sequences
             WHERE school_id = :school_id AND card_type = :card_type FOR UPDATE'
        );
        $sequenceQuery->execute(['school_id' => $schoolId, 'card_type' => $request['card_type']]);
        $nextNumber = (int) $sequenceQuery->fetchColumn();

        $template = scms_card_generator_template($database, $schoolId, $request['template_id'], $request['card_type'], true);
        $school = scms_card_generator_school($database, $schoolId, true);
        $people = scms_card_generator_select_people($database, $schoolId, $request, true);
        if (count($people) > SCMS_CARD_GENERATOR_MAX_BATCH) {
            throw new InvalidArgumentException('The people matching your filters changed. Return to setup and review a smaller batch.');
        }
        $existing = scms_card_generator_existing($database, $schoolId, $request['card_type'], $people, true);
        $currentReviewRecords = scms_card_generator_review_records($people, $existing);
        $currentReviewToken = scms_card_generator_review_token($request, $template, $school, $currentReviewRecords);
        if (!is_string($request['review_token']) || !hash_equals($request['review_token'], $currentReviewToken)) {
            $changedKeys = array_unique(array_merge(array_keys($request['review_records']), array_keys($currentReviewRecords)));
            $changedNames = [];
            $peopleByKey = [];
            foreach ($people as $person) {
                $peopleByKey[$person['source_type'] . ':' . $person['id']] = trim((string) $person['first_name'] . ' ' . (string) $person['last_name']);
            }
            foreach ($changedKeys as $changedKey) {
                if (($request['review_records'][$changedKey] ?? null) !== ($currentReviewRecords[$changedKey] ?? null)
                    && isset($peopleByKey[$changedKey])) {
                    $changedNames[] = $peopleByKey[$changedKey];
                }
            }
            $changedNames = array_slice(array_values(array_unique($changedNames)), 0, 5);
            $changedSummary = $changedNames !== [] ? ' Updated records: ' . implode(', ', $changedNames) . '.' : '';
            throw new InvalidArgumentException('Card data, school branding, or template changed after preview.' . $changedSummary . ' Return to setup, generate a fresh preview, and review it again.');
        }
        $eligible = array_values(array_filter(
            $people,
            static fn (array $person): bool => !isset($existing[$person['source_type'] . ':' . $person['id']])
        ));
        if ($eligible === []) {
            throw new InvalidArgumentException('Every selected person already has an active card. No cards were saved.');
        }

        $batchInsert = $database->prepare(
            'INSERT INTO card_generation_batches
             (school_id, generated_by, idempotency_key, request_hash, card_type, template_id, issue_date, expiry_date, card_count, skipped_count)
             VALUES (:school_id, :generated_by, :idempotency_key, :request_hash, :card_type, :template_id, :issue_date, :expiry_date, :card_count, :skipped_count)'
        );
        $batchInsert->execute([
            'school_id' => $schoolId,
            'generated_by' => $userId,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
            'card_type' => $request['card_type'],
            'template_id' => $request['template_id'],
            'issue_date' => $request['issue_date'],
            'expiry_date' => $request['expiry_date'],
            'card_count' => count($eligible),
            'skipped_count' => count($people) - count($eligible),
        ]);
        $batchId = (int) $database->lastInsertId();

        $slugCode = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($school['slug'] ?: $school['name'])), 0, 7));
        if ($slugCode === '') {
            $slugCode = 'SCM';
        }
        $typeCode = $request['card_type'] === 'staff' ? 'ST' : 'SD';
        $insertCard = $database->prepare(
            'INSERT INTO id_cards
             (school_id, card_number, card_type, source_type, source_id, person_name, person_email, person_code,
              person_photo, department, role, section, template_id, status, issue_date, expiry_date, qr_payload, generated_by, generation_batch_id)
             VALUES
             (:school_id, :card_number, :card_type, :source_type, :source_id, :person_name, :person_email, :person_code,
              :person_photo, :department, :role, :section, :template_id, :status, :issue_date, :expiry_date, :qr_payload, :generated_by, :generation_batch_id)'
        );
        foreach ($eligible as $person) {
            $cardNumber = $slugCode . '-' . $typeCode . '-' . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
            $personName = trim((string) $person['first_name'] . ' ' . (string) $person['last_name']);
            $qrPayload = json_encode([
                'card_number' => $cardNumber,
                'type' => $request['card_type'],
                'person' => $personName,
                'school_id' => $schoolId,
                'issued_at' => date(DATE_ATOM),
            ], JSON_UNESCAPED_SLASHES);
            if ($qrPayload === false) {
                throw new RuntimeException('Could not create the card verification payload.');
            }
            $insertCard->execute([
                'school_id' => $schoolId,
                'card_number' => $cardNumber,
                'card_type' => $request['card_type'],
                'source_type' => $person['source_type'],
                'source_id' => (int) $person['id'],
                'person_name' => $personName,
                'person_email' => $person['person_email'],
                'person_code' => $person['person_code'],
                'person_photo' => $person['person_photo'],
                'department' => $person['department'],
                'role' => $person['person_role'],
                'section' => $person['section'] ?? null,
                'template_id' => $request['template_id'],
                'status' => 'active',
                'issue_date' => $request['issue_date'],
                'expiry_date' => $request['expiry_date'],
                'qr_payload' => $qrPayload,
                'generated_by' => $userId,
                'generation_batch_id' => $batchId,
            ]);
            $nextNumber++;
        }
        $sequenceUpdate = $database->prepare(
            'UPDATE card_number_sequences SET next_number = :next_number
             WHERE school_id = :school_id AND card_type = :card_type'
        );
        $sequenceUpdate->execute([
            'next_number' => $nextNumber,
            'school_id' => $schoolId,
            'card_type' => $request['card_type'],
        ]);
        scms_audit_log(
            'card.batch.generate',
            'card_generation_batch',
            $batchId,
            ['card_count' => count($eligible), 'skipped_count' => count($people) - count($eligible)],
            $schoolId
        );
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
            $concurrentBatch = scms_card_generator_batch_key($database, $schoolId, $key, $requestHash);
            if ($concurrentBatch !== null) {
                return [
                    'batch_id' => (int) $concurrentBatch['id'],
                    'cards' => scms_card_generator_response_cards($database, (int) $concurrentBatch['id'], $schoolId),
                    'card_count' => (int) $concurrentBatch['card_count'],
                    'skipped_count' => (int) $concurrentBatch['skipped_count'],
                    'already_saved' => true,
                ];
            }
        }
        throw $exception;
    }

    return [
        'batch_id' => $batchId,
        'cards' => scms_card_generator_response_cards($database, $batchId, $schoolId),
        'card_count' => count($eligible),
        'skipped_count' => count($people) - count($eligible),
        'already_saved' => false,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canViewGenerator) {
        scms_card_generator_json_response(['error' => 'No school is available for card generation.'], 403);
    }
    $rawPayload = file_get_contents('php://input');
    try {
        $payload = json_decode($rawPayload !== false ? $rawPayload : '', true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        scms_card_generator_json_response(['error' => 'The request could not be read. Refresh the page and try again.'], 400);
    }
    if (!is_array($payload) || !scms_csrf_is_valid($payload['csrf_token'] ?? null)) {
        scms_card_generator_json_response(['error' => 'Your session expired. Refresh the page and try again.'], 403);
    }
    $action = $payload['action'] ?? '';
    if (!in_array($action, ['people', 'classes', 'preview', 'save'], true)) {
        scms_card_generator_json_response(['error' => 'Unsupported card generation action.'], 400);
    }
    if (in_array($action, ['preview', 'save'], true) && !$canGenerate) {
        scms_card_generator_json_response(['error' => 'You do not have permission to generate ID cards.'], 403);
    }

    try {
        if ($action === 'classes') {
            $classStatement = $database->prepare(
                'SELECT id, class_name, section FROM school_classes
                 WHERE school_id = :school_id ORDER BY class_name, section'
            );
            $classStatement->execute(['school_id' => $selectedSchoolId]);
            scms_card_generator_json_response(['classes' => $classStatement->fetchAll()]);
        }

        if ($action === 'people') {
            $cardType = $payload['card_type'] ?? '';
            if (!in_array($cardType, ['staff', 'student'], true)) {
                throw new InvalidArgumentException('Choose staff or student cards.');
            }
            $sourceType = $cardType === 'student' ? 'student' : ($payload['source_type'] ?? 'staff');
            if (!in_array($sourceType, ['staff', 'student', 'user'], true)
                || ($cardType === 'staff' && !in_array($sourceType, ['staff', 'user'], true))) {
                throw new InvalidArgumentException('Choose a valid people source for this card type.');
            }
            $page = filter_var($payload['page'] ?? 1, FILTER_VALIDATE_INT);
            $page = $page !== false && $page !== null ? max(1, $page) : 1;
            $filters = scms_card_generator_filters($payload['filters'] ?? []);
            $result = scms_card_generator_people_query(
                $database,
                $selectedSchoolId,
                $cardType,
                $filters,
                60,
                ($page - 1) * 60,
                [],
                $sourceType
            );
            scms_card_generator_json_response([
                'people' => $result['people'],
                'total' => $result['total'],
                'page' => $page,
                'pages' => max(1, (int) ceil($result['total'] / 60)),
            ]);
        }

        $request = scms_card_generator_payload($payload);
        if ($action === 'preview') {
            scms_card_generator_json_response(scms_card_generator_preview_data($database, $selectedSchoolId, $request));
        }

        $key = $payload['batch_key'] ?? '';
        if (!is_string($key) || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $key) !== 1) {
            throw new InvalidArgumentException('The save token is invalid. Return to review and try again.');
        }
        scms_card_generator_json_response(scms_card_generator_save($database, $selectedSchoolId, (int) $currentUser['id'], $request, strtolower($key)));
    } catch (InvalidArgumentException $exception) {
        scms_card_generator_json_response(['error' => $exception->getMessage()], 422);
    } catch (Throwable $exception) {
        error_log('SCMS card generator request failed: ' . $exception->getMessage());
        scms_card_generator_json_response(['error' => 'The card batch could not be processed. No incomplete batch was saved.'], 500);
    }
}

$csrfToken = scms_csrf_token();
$templates = [];
$departments = [];
if ($canViewGenerator) {
    scms_ensure_school_card_templates($database, $selectedSchoolId);
    $templateStatement = $database->prepare(
        'SELECT id, name, card_type, orientation, is_default
         FROM card_templates WHERE school_id = :school_id AND is_active = 1
         ORDER BY card_type, is_default DESC, name'
    );
    $templateStatement->execute(['school_id' => $selectedSchoolId]);
    $templates = $templateStatement->fetchAll();

    $departmentStatement = $database->prepare(
        "SELECT DISTINCT department FROM staff_members
         WHERE school_id = :school_id AND status = 'active'
           AND department IS NOT NULL AND TRIM(department) <> ''
         ORDER BY department"
    );
    $departmentStatement->execute(['school_id' => $selectedSchoolId]);
    $departments = $departmentStatement->fetchAll(PDO::FETCH_COLUMN);
}

$generatorConfig = [
    'csrfToken' => $csrfToken,
    'schoolId' => $selectedSchoolId,
    'schoolName' => $selectedSchool['name'] ?? '',
    'apiUrl' => 'card_generator.php?school_id=' . $selectedSchoolId,
    'canGenerate' => $canGenerate,
    'canPrint' => $canPrint,
    'templates' => $templates,
    'departments' => $departments,
];
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Generate ID Cards | SCMS</title>
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <link rel="stylesheet" href="assets/css/cards.css">
    <link rel="stylesheet" href="assets/css/student-id-card.css">
    <link rel="stylesheet" href="assets/css/student-id-card-id2.css">
    <link rel="stylesheet" href="assets/css/staff-id-card-id3.css">
    <link rel="stylesheet" href="assets/css/card-generator.css">
    <link rel="stylesheet" href="assets/css/card-workspace.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
</head>
<body class="staff-management-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="page-shell">
    <main class="content card-generator">
        <?php include __DIR__ . '/includes/topbar.php'; ?>
        <div class="generator-heading">
            <div>
                <div class="generator-breadcrumb"><a href="cards.php?school_id=<?= (int) $selectedSchoolId ?>">ID Cards</a><span>/</span><span>Generate Cards</span></div>
                <h1>Generate ID Cards</h1>
                <p>Prepare a single card or a batch, review each design, then save and export.</p>
            </div>
            <?php if ($isSuperAdmin && count($schools) > 1): ?>
            <form method="get" class="generator-school-picker">
                <label for="generator-school">School</label>
                <select id="generator-school" name="school_id" onchange="this.form.submit()">
                    <?php foreach ($schools as $school): ?>
                    <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= $escape($school['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php elseif ($canViewGenerator): ?>
            <span class="generator-school-chip"><i class="fa-solid fa-school" aria-hidden="true"></i><?= $escape($selectedSchool['name']) ?></span>
            <?php endif; ?>
        </div>

        <?php if (!$canViewGenerator): ?>
        <div class="generator-alert is-error" role="alert">No school is available for card generation.</div>
        <?php else: ?>
        <?php if (!$canGenerate): ?>
        <div class="generator-alert" role="status">You can preview card records, but your role does not have permission to generate and save cards.</div>
        <?php endif; ?>

        <ol class="generator-steps" aria-label="Card generation steps">
            <li class="is-current" data-step-indicator="setup"><span>1</span><div><strong>Setup</strong><small>Choose people and design</small></div></li>
            <li data-step-indicator="preview"><span>2</span><div><strong>Review</strong><small>Inspect the generated cards</small></div></li>
            <li data-step-indicator="export"><span>3</span><div><strong>Save &amp; export</strong><small>Commit and download</small></div></li>
        </ol>
        <div id="generator-message" class="generator-alert" role="status" aria-live="polite" hidden></div>

        <section class="generator-step-panel" data-step-panel="setup">
            <div class="generator-layout">
                <div class="generator-main-panel">
                    <section class="generator-card-section">
                        <div class="generator-section-heading">
                            <span class="generator-section-number">01</span>
                            <div><h2>Card design</h2><p>Select what kind of card to generate and its template.</p></div>
                        </div>
                        <div class="generator-form-grid">
                            <label class="generator-field">
                                <span>Card type</span>
                                <select id="generator-card-type">
                                    <option value="student">Student ID</option>
                                    <option value="staff">Staff ID</option>
                                </select>
                            </label>
                            <label class="generator-field">
                                <span>Template</span>
                                <select id="generator-template" required></select>
                            </label>
                            <label class="generator-field" id="generator-source-filter" hidden>
                                <span>People source</span>
                                <select id="generator-source-type">
                                    <option value="staff">Staff directory</option>
                                    <option value="user">User accounts</option>
                                </select>
                            </label>
                        </div>
                        <div id="generator-template-note" class="generator-inline-note"></div>
                    </section>

                    <section class="generator-card-section">
                        <div class="generator-section-heading">
                            <span class="generator-section-number">02</span>
                            <div><h2>Choose people</h2><p>Search and select individuals, or generate for all matching records (maximum 100).</p></div>
                        </div>
                        <div class="generator-filters">
                            <label class="generator-field generator-search-field">
                                <span>Search people</span>
                                <input id="generator-search" type="search" placeholder="Name, ID, or email">
                            </label>
                            <label class="generator-field" id="generator-class-filter">
                                <span>Class</span>
                                <select id="generator-class"><option value="">All classes</option></select>
                            </label>
                            <label class="generator-field" id="generator-department-filter" hidden>
                                <span>Department</span>
                                <select id="generator-department"><option value="">All departments</option></select>
                            </label>
                            <label class="generator-field" id="generator-section-filter">
                                <span>Section</span>
                                <input id="generator-section" type="search" placeholder="Any section">
                            </label>
                            <label class="generator-field" id="generator-role-filter" hidden>
                                <span>Role</span>
                                <input id="generator-role" type="search" placeholder="Any role">
                            </label>
                        </div>
                        <div class="generator-selection-bar">
                            <label class="generator-check"><input id="generator-select-page" type="checkbox"><span>Select this page</span></label>
                            <span id="generator-people-count">Loading people…</span>
                            <button id="generator-select-matching" class="generator-text-button" type="button">Select all matching</button>
                        </div>
                        <div class="generator-table-wrap">
                            <table class="generator-people-table">
                                <thead><tr><th scope="col" aria-label="Select"></th><th scope="col">Person</th><th scope="col" id="generator-code-heading">Student ID</th><th scope="col" id="generator-meta-heading">Class</th></tr></thead>
                                <tbody id="generator-people-list"><tr><td colspan="4" class="generator-empty-cell">Loading people…</td></tr></tbody>
                            </table>
                        </div>
                        <div class="generator-pagination">
                            <button id="generator-page-prev" type="button" class="generator-button generator-button-light" disabled>Previous</button>
                            <span id="generator-page-label">Page 1</span>
                            <button id="generator-page-next" type="button" class="generator-button generator-button-light" disabled>Next</button>
                        </div>
                        <div id="generator-selection-note" class="generator-inline-note" aria-live="polite"></div>
                    </section>

                    <section class="generator-card-section">
                        <div class="generator-section-heading">
                            <span class="generator-section-number">03</span>
                            <div><h2>Card validity</h2><p>Dates are stored with the saved card record.</p></div>
                        </div>
                        <div class="generator-form-grid generator-date-grid">
                            <label class="generator-field"><span>Issue date</span><input id="generator-issue-date" type="date"></label>
                            <label class="generator-field"><span>Expiry date</span><input id="generator-expiry-date" type="date"></label>
                        </div>
                    </section>
                </div>
                <aside class="generator-summary-panel" aria-label="Batch summary">
                    <div class="generator-summary-heading"><span class="generator-summary-icon"><i class="fa-solid fa-id-card" aria-hidden="true"></i></span><div><strong>Batch summary</strong><small>Draft settings</small></div></div>
                    <div class="generator-summary-row"><span>School</span><strong><?= $escape($selectedSchool['name']) ?></strong></div>
                    <div class="generator-summary-row"><span>Card type</span><strong id="generator-summary-type">Student</strong></div>
                    <div class="generator-summary-row"><span>People selected</span><strong id="generator-selected-count">0</strong></div>
                    <div class="generator-summary-row"><span>Max batch size</span><strong>100</strong></div>
                    <div class="generator-summary-template"><span>Selected template</span><strong id="generator-summary-template">Choose a template</strong></div>
                    <button id="generator-preview-button" class="generator-button generator-button-primary" type="button" <?= $canGenerate ? '' : 'disabled' ?>>
                        <i class="fa-solid fa-eye" aria-hidden="true"></i> Generate preview
                    </button>
                    <small class="generator-summary-help">Nothing is saved to your card records until you confirm the reviewed batch.</small>
                </aside>
            </div>
        </section>

        <section class="generator-step-panel" data-step-panel="preview" hidden>
            <div class="generator-review-header">
                <div><h2>Review generated cards</h2><p>Inspect each card and resolve any data warnings before saving.</p></div>
                <div class="generator-review-counts"><span><strong id="generator-review-valid">0</strong> ready</span><span><strong id="generator-review-skipped">0</strong> skipped</span></div>
            </div>
            <div class="generator-review-layout">
                <aside class="generator-review-list">
                    <label class="generator-field"><span>Find a card in this batch</span><input id="generator-review-search" type="search" placeholder="Search batch"></label>
                    <div id="generator-review-items" class="generator-review-items"></div>
                    <div id="generator-skipped-list" class="generator-skipped-list" hidden></div>
                </aside>
                <div class="generator-preview-stage">
                    <div class="generator-preview-toolbar">
                        <button id="generator-prev-card" class="generator-button generator-button-light" type="button" aria-label="Previous card"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
                        <span id="generator-preview-position">No cards</span>
                        <button id="generator-next-card" class="generator-button generator-button-light" type="button" aria-label="Next card"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
                        <span class="generator-toolbar-spacer"></span>
                        <label class="generator-field generator-orientation"><span>Orientation</span><select id="generator-orientation"><option value="landscape">CR80 landscape</option><option value="portrait">CR80 portrait</option></select></label>
                        <span class="generator-size-label" id="generator-card-size">85.60 × 53.98 mm</span>
                    </div>
                    <div class="generator-card-canvas"><div id="generator-current-card" class="scms-card-print-wrapper"></div></div>
                    <div id="generator-card-warnings" class="generator-card-warnings" hidden></div>
                    <div class="generator-review-footer">
                        <button id="generator-back-setup" class="generator-button generator-button-light" type="button"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to setup</button>
                        <button id="generator-save-button" class="generator-button generator-button-primary" type="button" <?= $canGenerate ? '' : 'disabled' ?>><i class="fa-solid fa-check" aria-hidden="true"></i> Save batch</button>
                    </div>
                </div>
            </div>
        </section>

        <section class="generator-step-panel" data-step-panel="export" hidden>
            <div class="generator-success-banner"><span><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span><div><h2 id="generator-result-title">Cards saved</h2><p id="generator-result-summary"></p></div></div>
            <div class="generator-export-layout">
                <div class="generator-export-preview">
                    <div class="generator-section-heading"><span class="generator-section-number">04</span><div><h2>Export cards</h2><p>Choose print sheets or card files. Draft previews are labeled until saved.</p></div></div>
                    <div class="generator-export-options">
                        <label class="generator-field"><span>File format</span><select id="generator-export-format"><option value="pdf">PDF</option><option value="png">PNG archive (ZIP)</option></select></label>
                        <label class="generator-field" id="generator-pdf-layout-field"><span>PDF layout</span><select id="generator-pdf-layout"><option value="card">One card per page</option><option value="sheet">Print sheet (A4)</option></select></label>
                        <label class="generator-field" id="generator-paper-size-field" hidden><span>Paper size</span><select id="generator-paper-size"><option value="a4">A4</option><option value="letter">US Letter</option></select></label>
                        <label class="generator-field"><span>Card orientation</span><select id="generator-export-orientation"><option value="landscape">CR80 landscape · 85.60 × 53.98 mm</option><option value="portrait">CR80 portrait · 53.98 × 85.60 mm</option></select></label>
                    </div>
                    <div class="generator-export-summary">
                        <div><span id="generator-export-count-label">Cards in this file</span><strong id="generator-export-count">0</strong></div>
                        <div><span>Output size</span><strong id="generator-export-dimensions">85.60 × 53.98 mm</strong></div>
                        <div><span>File name</span><strong id="generator-export-filename">school-id-cards.pdf</strong></div>
                    </div>
                    <div class="generator-export-actions">
                        <button id="generator-download-button" class="generator-button generator-button-primary" type="button"><i class="fa-solid fa-download" aria-hidden="true"></i> Download</button>
                        <?php if (!$canPrint): ?><span class="generator-permission-note">You do not have permission to print cards. Contact your administrator.</span><?php endif; ?>
                        <a class="generator-button generator-button-light" href="cards.php?school_id=<?= (int) $selectedSchoolId ?>">Return to ID cards</a>
                    </div>
                    <p class="generator-export-note">PDF and PNG files are produced from the reviewed card design. Raster exports target 300 DPI; print at actual size for CR80 dimensions.</p>
                </div>
                <aside class="generator-export-side"><strong><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Saved batch</strong><span id="generator-batch-reference">Batch reference pending</span><p>Only saved cards are official. Exported drafts are marked as previews and do not have issued card numbers.</p></aside>
            </div>
        </section>
        <?php endif; ?>
    </main>
</div>
<div id="generator-render-surface" aria-hidden="true"></div>
<script>
window.SCMS_CARD_GENERATOR = <?= json_encode($generatorConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jszip@3.10.1/dist/jszip.min.js"></script>
<script src="assets/js/card-generator.js"></script>
</body>
</html>

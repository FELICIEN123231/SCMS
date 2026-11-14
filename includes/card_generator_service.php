<?php
declare(strict_types=1);

require_once __DIR__ . '/card_service.php';

const SCMS_CARD_GENERATOR_MAX_BATCH = 100;

function scms_card_generator_filters(mixed $value): array
{
    $filters = is_array($value) ? $value : [];
    $search = $filters['search'] ?? '';
    $department = $filters['department'] ?? '';
    $role = $filters['role'] ?? '';
    $section = $filters['section'] ?? '';
    $rawClassId = $filters['class_id'] ?? null;
    $classId = $rawClassId === null || $rawClassId === ''
        ? null
        : filter_var($rawClassId, FILTER_VALIDATE_INT);
    if ($classId === false || ($classId !== null && $classId < 1)) {
        throw new InvalidArgumentException('Choose a valid class filter.');
    }

    return [
        'search' => is_string($search) ? mb_substr(trim($search), 0, 100) : '',
        'department' => is_string($department) ? mb_substr(trim($department), 0, 100) : '',
        'role' => is_string($role) ? mb_substr(trim($role), 0, 60) : '',
        'section' => is_string($section) ? mb_substr(trim($section), 0, 50) : '',
        'class_id' => $classId !== false && $classId !== null && $classId > 0 ? $classId : null,
    ];
}

function scms_card_generator_people_query(
    PDO $database,
    int $schoolId,
    string $cardType,
    array $filters,
    int $limit,
    int $offset = 0,
    array $ids = [],
    string $sourceType = '',
    bool $forUpdate = false
): array {
    $parameters = ['school_id' => $schoolId];
    if ($cardType === 'student') {
        $from = ' FROM students p INNER JOIN school_classes c ON c.id = p.class_id AND c.school_id = p.school_id';
        $select = "SELECT p.id, 'student' AS source_type, p.first_name, p.last_name,
                          p.admission_number AS person_code, p.email AS person_email,
                          p.profile_image_path AS person_photo, c.section AS department,
                          c.class_name AS person_role,
                          c.class_name, c.section, c.id AS class_id";
        $where = "p.school_id = :school_id AND p.status = 'active'";
        $name = "CONCAT(p.first_name, ' ', p.last_name)";
        $code = 'p.admission_number';
        $email = 'p.email';
    } elseif ($cardType === 'staff' && $sourceType === 'user') {
        $from = ' FROM users p LEFT JOIN roles r ON r.id = p.role_id';
        $select = "SELECT p.id, 'user' AS source_type, p.first_name, p.last_name,
                          p.username AS person_code, p.email AS person_email,
                          p.image_path AS person_photo, NULL AS department,
                          COALESCE(r.name, p.role) AS person_role,
                          NULL AS class_name, NULL AS section, NULL AS class_id";
        $where = "p.school_id = :school_id AND p.status = 'active'";
        $name = "CONCAT(p.first_name, ' ', p.last_name)";
        $code = 'p.username';
        $email = 'p.email';
    } elseif ($cardType === 'staff') {
        $from = ' FROM staff_members p';
        $select = "SELECT p.id, 'staff' AS source_type, p.first_name, p.last_name,
                          p.sdms_code AS person_code, p.email AS person_email,
                          p.profile_image_path AS person_photo, p.department,
                          p.role AS person_role, NULL AS class_name, NULL AS section,
                          NULL AS class_id";
        $where = "p.school_id = :school_id AND p.status = 'active'";
        $name = "CONCAT(p.first_name, ' ', p.last_name)";
        $code = 'p.sdms_code';
        $email = 'p.email';
    } else {
        throw new InvalidArgumentException('Choose a valid card type.');
    }

    if ($filters['search'] !== '') {
        $where .=         " AND ($name LIKE :search_name OR $code LIKE :search_code OR $email LIKE :search_email)";
        $search = '%' . $filters['search'] . '%';
        $parameters['search_name'] = $search;
        $parameters['search_code'] = $search;
        $parameters['search_email'] = $search;
    }
    if ($cardType === 'student') {
        if ($filters['class_id'] !== null) {
            $where .= ' AND c.id = :class_id';
            $parameters['class_id'] = $filters['class_id'];
        }
        if ($filters['section'] !== '') {
            $where .= ' AND c.section LIKE :section';
            $parameters['section'] = '%' . $filters['section'] . '%';
        }
    } elseif ($sourceType !== 'user') {
        if ($filters['department'] !== '') {
            $where .= ' AND p.department LIKE :department';
            $parameters['department'] = '%' . $filters['department'] . '%';
        }
    }
    if ($cardType === 'staff') {
        if ($filters['role'] !== '') {
            $where .= $sourceType === 'user' ? ' AND COALESCE(r.name, p.role) LIKE :role' : ' AND p.role LIKE :role';
            $parameters['role'] = '%' . $filters['role'] . '%';
        }
    }

    if ($ids !== []) {
        $placeholders = [];
        foreach (array_values($ids) as $index => $id) {
            $key = 'person_id_' . $index;
            $placeholders[] = ':' . $key;
            $parameters[$key] = $id;
        }
        $where .= ' AND p.id IN (' . implode(',', $placeholders) . ')';
    }

    $countStatement = $database->prepare('SELECT COUNT(*)' . $from . ' WHERE ' . $where);
    $countStatement->execute($parameters);
    $total = (int) $countStatement->fetchColumn();

    $querySql = $select . $from . ' WHERE ' . $where . ' ORDER BY p.last_name, p.first_name, p.id LIMIT :limit OFFSET :offset';
    if ($forUpdate) {
        $querySql .= ' FOR UPDATE';
    }
    $query = $database->prepare($querySql);
    foreach ($parameters as $key => $parameter) {
        $query->bindValue(':' . $key, $parameter, is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->bindValue(':limit', $limit, PDO::PARAM_INT);
    $query->bindValue(':offset', $offset, PDO::PARAM_INT);
    $query->execute();

    return ['people' => $query->fetchAll(), 'total' => $total];
}

function scms_card_generator_existing(PDO $database, int $schoolId, string $cardType, array $people, bool $forUpdate = false): array
{
    if ($people === []) {
        return [];
    }

    $parameters = ['school_id' => $schoolId, 'card_type' => $cardType];
    $pairs = [];
    foreach ($people as $index => $person) {
        $idKey = 'source_id_' . $index;
        $typeKey = 'source_type_' . $index;
        $pairs[] = '(source_type = :' . $typeKey . ' AND source_id = :' . $idKey . ')';
        $parameters[$typeKey] = $person['source_type'];
        $parameters[$idKey] = (int) $person['id'];
    }

    $query = "SELECT source_type, source_id FROM id_cards
         WHERE school_id = :school_id AND card_type = :card_type AND status = 'active'
           AND (expiry_date IS NULL OR expiry_date >= CURDATE())
           AND (" . implode(' OR ', $pairs) . ')';
    if ($forUpdate) {
        $query .= ' FOR UPDATE';
    }
    $statement = $database->prepare($query);
    $statement->execute($parameters);
    $existing = [];
    foreach ($statement->fetchAll() as $row) {
        $existing[$row['source_type'] . ':' . $row['source_id']] = true;
    }
    return $existing;
}

function scms_card_generator_allocate_number(PDO $database, int $schoolId, string $cardType, string $schoolCode): string
{
    if (!in_array($cardType, ['staff', 'student'], true)) {
        throw new InvalidArgumentException('Choose a valid card type.');
    }

    $ownsTransaction = !$database->inTransaction();
    if ($ownsTransaction) {
        $database->beginTransaction();
    }
    try {
        $insert = $database->prepare(
            'INSERT INTO card_number_sequences (school_id, card_type, next_number)
             VALUES (:school_id, :card_type, 1)
             ON DUPLICATE KEY UPDATE next_number = next_number'
        );
        $insert->execute(['school_id' => $schoolId, 'card_type' => $cardType]);
        $query = $database->prepare(
            'SELECT next_number FROM card_number_sequences
             WHERE school_id = :school_id AND card_type = :card_type FOR UPDATE'
        );
        $query->execute(['school_id' => $schoolId, 'card_type' => $cardType]);
        $nextNumber = (int) $query->fetchColumn();
        $update = $database->prepare(
            'UPDATE card_number_sequences SET next_number = :next_number
             WHERE school_id = :school_id AND card_type = :card_type'
        );
        $update->execute([
            'next_number' => $nextNumber + 1,
            'school_id' => $schoolId,
            'card_type' => $cardType,
        ]);
        if ($ownsTransaction) {
            $database->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    $typeCode = $cardType === 'staff' ? 'ST' : 'SD';
    $prefix = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $schoolCode), 0, 7));
    return ($prefix !== '' ? $prefix : 'SCM') . '-' . $typeCode . '-' . str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
}

function scms_card_generator_template(PDO $database, int $schoolId, int $templateId, string $cardType, bool $forUpdate = false): array
{
    $query = 'SELECT id, name, card_type, layout, orientation
         FROM card_templates
         WHERE id = :id AND school_id = :school_id AND card_type = :card_type AND is_active = 1
         LIMIT 1';
    if ($forUpdate) {
        $query .= ' FOR UPDATE';
    }
    $statement = $database->prepare($query);
    $statement->execute(['id' => $templateId, 'school_id' => $schoolId, 'card_type' => $cardType]);
    $template = $statement->fetch();
    if ($template === false) {
        throw new InvalidArgumentException('The selected template is no longer available for this card type.');
    }
    return $template;
}

function scms_card_generator_school(PDO $database, int $schoolId, bool $forUpdate = false): array
{
    $query = 'SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color
              FROM schools WHERE id = :id LIMIT 1';
    if ($forUpdate) {
        $query .= ' FOR UPDATE';
    }
    $statement = $database->prepare($query);
    $statement->execute(['id' => $schoolId]);
    $school = $statement->fetch();
    if ($school === false) {
        throw new InvalidArgumentException('The selected school is not available.');
    }
    return $school;
}

function scms_card_generator_review_records(array $people, array $existing): array
{
    $records = [];
    foreach ($people as $person) {
        $sourceKey = $person['source_type'] . ':' . $person['id'];
        $record = [
            'id' => (int) $person['id'],
            'source_type' => $person['source_type'],
            'first_name' => $person['first_name'],
            'last_name' => $person['last_name'],
            'person_code' => $person['person_code'],
            'person_email' => $person['person_email'],
            'person_photo' => $person['person_photo'],
            'department' => $person['department'],
            'person_role' => $person['person_role'],
            'class_id' => $person['class_id'],
            'class_name' => $person['class_name'],
            'section' => $person['section'],
            'has_active_card' => isset($existing[$sourceKey]),
        ];
        $records[$sourceKey] = hash('sha256', json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
    ksort($records, SORT_STRING);
    return $records;
}

function scms_card_generator_review_token(
    array $request,
    array $template,
    array $school,
    array $reviewRecords
): string {
    $snapshot = [
        'card_type' => $request['card_type'],
        'source_type' => $request['source_type'],
        'template' => [
            'id' => (int) $template['id'],
            'name' => $template['name'],
            'layout_hash' => hash('sha256', (string) ($template['layout'] ?? '')),
            'orientation' => $template['orientation'],
        ],
        'school' => [
            'id' => (int) $school['id'],
            'name' => $school['name'],
            'slug' => $school['slug'],
            'logo_url' => $school['logo_url'],
            'logo_version' => $school['logo_version'],
            'primary_color' => $school['primary_color'],
            'secondary_color' => $school['secondary_color'],
        ],
        'issue_date' => $request['issue_date'],
        'expiry_date' => $request['expiry_date'],
        'records' => $reviewRecords,
    ];
    return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function scms_card_generator_warning_list(array $person): array
{
    $warnings = [];
    if (!is_string($person['person_code']) || trim($person['person_code']) === '') {
        $warnings[] = 'Missing person identifier';
    }
    if (!is_string($person['person_email']) || trim($person['person_email']) === '') {
        $warnings[] = 'No email address';
    }
    if (!is_string($person['person_photo']) || trim($person['person_photo']) === ''
        || str_contains($person['person_photo'], 'placeholder.svg')) {
        $warnings[] = 'Using a placeholder photo';
    }
    if (mb_strlen(trim((string) $person['first_name'] . ' ' . (string) $person['last_name'])) > 38) {
        $warnings[] = 'Long name may be truncated by the template';
    }
    return $warnings;
}

function scms_card_generator_render(
    array $person,
    array $template,
    array $school,
    string $schoolCode,
    string $academicYear,
    string $cardNumber,
    string $qrPayload,
    ?string $issueDate,
    ?string $expiryDate
): string {
    $card = [
        'template_layout' => $template['layout'] ?? '',
        'person_name' => trim((string) $person['first_name'] . ' ' . (string) $person['last_name']),
        'person_email' => $person['person_email'],
        'person_code' => $person['person_code'],
        'person_photo' => $person['person_photo'],
        'department' => $person['department'],
        'role' => $person['person_role'],
        'section' => $person['section'] ?? '-',
        'card_number' => $cardNumber,
        'qr_payload' => $qrPayload,
        'issue_date' => $issueDate,
        'expiry_date' => $expiryDate,
    ];
    return scms_card_service_render_html($card, (string) $school['name'], $schoolCode, $academicYear, $school);
}

function scms_card_generator_response_cards(PDO $database, int $batchId, int $schoolId): array
{
    $statement = $database->prepare(
        'SELECT c.*, t.name AS template_name, t.layout AS template_layout, t.orientation,
                s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                s.primary_color, s.secondary_color
         FROM id_cards c
         LEFT JOIN card_templates t ON t.id = c.template_id
         JOIN schools s ON s.id = c.school_id
         WHERE c.generation_batch_id = :batch_id AND c.school_id = :school_id
         ORDER BY c.id'
    );
    $statement->execute(['batch_id' => $batchId, 'school_id' => $schoolId]);
    $cards = $statement->fetchAll();
    $school = scms_card_generator_school($database, $schoolId);
    $schoolCode = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($school['slug'] ?: $school['name'])), 0, 7));
    if ($schoolCode === '') {
        $schoolCode = 'SCM';
    }

    foreach ($cards as &$card) {
        $person = [
            'first_name' => $card['person_name'],
            'last_name' => '',
            'person_email' => $card['person_email'],
            'person_code' => $card['person_code'],
            'person_photo' => $card['person_photo'],
            'department' => $card['department'],
            'person_role' => $card['role'],
            'section' => $card['section'],
        ];
        $card['rendered_html'] = scms_card_generator_render(
            $person,
            ['layout' => $card['template_layout'] ?? ''],
            $school,
            $schoolCode,
            scms_card_academic_year(),
            $card['card_number'],
            (string) $card['qr_payload'],
            $card['issue_date'],
            $card['expiry_date']
        );
        $card['warnings'] = [];
    }
    unset($card);
    return $cards;
}

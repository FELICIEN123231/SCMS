<?php
declare(strict_types=1);

require_once __DIR__ . '/school_branding.php';

function scms_card_display_date(?string $date): string
{
    if ($date === null || $date === '' || $date === '-') {
        return '-';
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date
        ? $parsed->format('d/m/Y')
        : $date;
}

function scms_card_academic_year(): string
{
    $year = (int) date('Y');
    return (int) date('n') >= 8 ? $year . ' - ' . ($year + 1) : ($year - 1) . ' - ' . $year;
}

/**
 * Generates an absolute, direct verification URL for a given SDMS/person code or card number.
 */
function scms_generate_verification_url(string $code, ?string $baseUrl = null): string
{
    $cleanCode = trim($code);
    if ($cleanCode === '') {
        return '';
    }

    if ($baseUrl === null || $baseUrl === '') {
        $envBase = getenv('SCMS_APP_URL') ?: getenv('APP_URL');
        if (is_string($envBase) && $envBase !== '') {
            $baseUrl = rtrim($envBase, '/');
        } else {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
            $scheme = $isHttps ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';

            $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
            $scriptDir = str_replace('\\', '/', $scriptDir);
            $scriptDir = preg_replace('~/includes$~', '', $scriptDir);
            $scriptDir = ($scriptDir === '/' || $scriptDir === '.') ? '' : '/' . trim($scriptDir, '/');

            $baseUrl = $scheme . '://' . $host . $scriptDir;
        }
    }

    return rtrim($baseUrl, '/') . '/verify.php?code=' . rawurlencode($cleanCode);
}

function scms_ensure_school_card_templates(PDO $database, int $schoolId): void
{
    $layout = '<div class="scms-card-print scms-card-student">
  <div class="scms-card-band"></div>
  <img class="scms-card-logo scms-card-logo-left" src="{{SCHOOL_LOGO_URL}}" alt="School logo">
  <div class="scms-card-body">
    <div class="scms-card-school">{{SCHOOL_NAME}}</div>
    <div class="scms-card-type">Student Identification Card</div>
    <div class="scms-card-photo-wrap"><img class="scms-card-photo" src="{{PHOTO_URL}}" alt="Student photo"></div>
    <div class="scms-card-details">
      <div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Student ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Section</span><span class="scms-card-value">{{SECTION}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Email</span><span class="scms-card-value">{{EMAIL}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Card Number</span><span class="scms-card-value">{{CARD_NUMBER}}</span></div>
    </div>
  </div>
  <div class="scms-card-foot">
    <div class="scms-card-number">{{CARD_NUMBER}}</div>
    <div class="scms-card-qr">{{QR_PAYLOAD}}</div>
    <div class="scms-card-valid">Academic Year {{ACADEMIC_YEAR}}</div>
  </div>
</div>';

    $exists = $database->prepare(
        'SELECT id FROM card_templates WHERE school_id = :school_id AND card_type = :card_type LIMIT 1'
    );
    $insert = $database->prepare(
        'INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
         VALUES (:school_id, :name, :card_type, :layout, 1, 1)'
    );

    $exists->execute(['school_id' => $schoolId, 'card_type' => 'student']);
    if ($exists->fetchColumn() === false) {
        $insert->execute([
            'school_id' => $schoolId,
            'name' => 'Student ID Card',
            'card_type' => 'student',
            'layout' => $layout,
        ]);
    }

    $referenceTemplateName = 'Student ID Card - Blue and Gold';
    $exists->execute(['school_id' => $schoolId, 'card_type' => 'student']);
    $hasStudentTemplates = $exists->fetchColumn() !== false;
    if ($hasStudentTemplates) {
        $referenceExists = $database->prepare(
            'SELECT id FROM card_templates WHERE school_id = :school_id AND card_type = :card_type AND name = :name LIMIT 1'
        );
        $referenceExists->execute([
            'school_id' => $schoolId,
            'card_type' => 'student',
            'name' => $referenceTemplateName,
        ]);
        if ($referenceExists->fetchColumn() === false) {
            $layoutPath = dirname(__DIR__) . '/assets/templates/student-id-card.html';
            $layout = file_get_contents($layoutPath);
            if ($layout === false) {
                throw new RuntimeException('Unable to load the student ID card template.');
            }

            $insertReference = $database->prepare(
                'INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
                 VALUES (:school_id, :name, :card_type, :layout, 0, 1)'
            );
            $insertReference->execute([
                'school_id' => $schoolId,
                'name' => $referenceTemplateName,
                'card_type' => 'student',
                'layout' => $layout,
            ]);
        }
    }

    // ---- Student ID2 template (pill-label design) ----
    $id2TemplateName = 'Student ID Card - Pill Label Design';
    $id2Exists = $database->prepare(
        'SELECT id FROM card_templates WHERE school_id = :school_id AND card_type = :card_type AND name = :name LIMIT 1'
    );
    $id2Exists->execute([
        'school_id' => $schoolId,
        'card_type' => 'student',
        'name' => $id2TemplateName,
    ]);
    $existingId2Id = $id2Exists->fetchColumn();
    $id2LayoutPath = dirname(__DIR__) . '/assets/templates/student-id-card-id2.html';
    $id2Layout = file_get_contents($id2LayoutPath);
    if ($id2Layout !== false) {
        if ($existingId2Id === false) {
            $insertId2 = $database->prepare(
                'INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
                 VALUES (:school_id, :name, :card_type, :layout, 0, 1)'
            );
            $insertId2->execute([
                'school_id' => $schoolId,
                'name' => $id2TemplateName,
                'card_type' => 'student',
                'layout' => $id2Layout,
            ]);
        } else {
            $updateId2 = $database->prepare(
                'UPDATE card_templates SET layout = :layout WHERE id = :id'
            );
            $updateId2->execute([
                'layout' => $id2Layout,
                'id' => (int) $existingId2Id,
            ]);
        }
    }

    // ---- Staff default inline template ----
    $staffLayout = '<div class="scms-card-print scms-card-staff">
  <div class="scms-card-band"></div>
  <img class="scms-card-logo scms-card-logo-left" src="{{SCHOOL_LOGO_URL}}" alt="School logo">
  <div class="scms-card-body">
    <div class="scms-card-school">{{SCHOOL_NAME}}</div>
    <div class="scms-card-type">Staff Identification Card</div>
    <div class="scms-card-photo-wrap"><img class="scms-card-photo" src="{{PHOTO_URL}}" alt="Staff photo"></div>
    <div class="scms-card-details">
      <div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Employee ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Department</span><span class="scms-card-value">{{DEPARTMENT}}</span></div>
      <div class="scms-card-field"><span class="scms-card-label">Role</span><span class="scms-card-value">{{ROLE}}</span></div>
    </div>
  </div>
  <div class="scms-card-foot">
    <div class="scms-card-number">{{CARD_NUMBER}}</div>
    <div class="scms-card-qr">{{QR_PAYLOAD}}</div>
    <div class="scms-card-valid">Valid until {{EXPIRY_DATE_DISPLAY}}</div>
  </div>
</div>';

    $exists->execute(['school_id' => $schoolId, 'card_type' => 'staff']);
    if ($exists->fetchColumn() === false) {
        $insert->execute([
            'school_id' => $schoolId,
            'name' => 'Staff ID Card',
            'card_type' => 'staff',
            'layout' => $staffLayout,
        ]);
    }

    // ---- Staff ID3 template (green icon-label design) ----
    $staffId3TemplateName = 'Staff ID Card - Green Icon Design';
    $staffId3Exists = $database->prepare(
        'SELECT id FROM card_templates WHERE school_id = :school_id AND card_type = :card_type AND name = :name LIMIT 1'
    );
    $staffId3Exists->execute([
        'school_id' => $schoolId,
        'card_type' => 'staff',
        'name' => $staffId3TemplateName,
    ]);
    $existingStaffId3Id = $staffId3Exists->fetchColumn();
    $staffId3LayoutPath = dirname(__DIR__) . '/assets/templates/staff-id-card-id3.html';
    $staffId3Layout = file_get_contents($staffId3LayoutPath);
    if ($staffId3Layout !== false) {
        if ($existingStaffId3Id === false) {
            $insertStaffId3 = $database->prepare(
                'INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
                 VALUES (:school_id, :name, :card_type, :layout, 0, 1)'
            );
            $insertStaffId3->execute([
                'school_id' => $schoolId,
                'name' => $staffId3TemplateName,
                'card_type' => 'staff',
                'layout' => $staffId3Layout,
            ]);
        } else {
            $updateStaffId3 = $database->prepare(
                'UPDATE card_templates SET layout = :layout WHERE id = :id'
            );
            $updateStaffId3->execute([
                'layout' => $staffId3Layout,
                'id' => (int) $existingStaffId3Id,
            ]);
        }
    }

    // ---- Staff reference template (full id1 design) ----
    $staffReferenceTemplateName = 'Staff ID Card - Blue and Gold';
    $exists->execute(['school_id' => $schoolId, 'card_type' => 'staff']);
    $hasStaffTemplates = $exists->fetchColumn() !== false;
    if ($hasStaffTemplates) {
        $staffReferenceExists = $database->prepare(
            'SELECT id FROM card_templates WHERE school_id = :school_id AND card_type = :card_type AND name = :name LIMIT 1'
        );
        $staffReferenceExists->execute([
            'school_id' => $schoolId,
            'card_type' => 'staff',
            'name' => $staffReferenceTemplateName,
        ]);
        if ($staffReferenceExists->fetchColumn() === false) {
            $staffLayoutPath = dirname(__DIR__) . '/assets/templates/staff-id-card.html';
            $staffLayout = file_get_contents($staffLayoutPath);
            if ($staffLayout === false) {
                throw new RuntimeException('Unable to load the staff ID card template.');
            }

            $insertStaffReference = $database->prepare(
                'INSERT INTO card_templates (school_id, name, card_type, layout, is_default, is_active)
                 VALUES (:school_id, :name, :card_type, :layout, 0, 1)'
            );
            $insertStaffReference->execute([
                'school_id' => $schoolId,
                'name' => $staffReferenceTemplateName,
                'card_type' => 'staff',
                'layout' => $staffLayout,
            ]);
        }
    }
}

function scms_card_add_logo_fallback(string $layout, string $rendered, string $logoUrl): string
{
    return $rendered;
}

function scms_card_render_template(string $layout, array $data): string
{
    $schoolLogo = is_array($data['school_branding'] ?? null)
        ? scms_school_logo_url($data['school_branding'])
        : (string) ($data['school_logo_url'] ?? '');
    if ($schoolLogo !== '' && !preg_match('~^/?uploads/school-logos/[A-Za-z0-9._-]+(?:\?v=\d+)?$~', $schoolLogo)) {
        $schoolLogo = '';
    }

    $schoolPrimary = $data['school_primary_color'] ?? '#123d75';
    $schoolPrimary = is_string($schoolPrimary) && preg_match('/^#[0-9a-fA-F]{6}$/', $schoolPrimary) ? strtolower($schoolPrimary) : '#123d75';
    $schoolSecondary = $data['school_secondary_color'] ?? '#eab308';
    $schoolSecondary = is_string($schoolSecondary) && preg_match('/^#[0-9a-fA-F]{6}$/', $schoolSecondary) ? strtolower($schoolSecondary) : '#eab308';
    $replacements = [
        '{{SCHOOL_NAME}}' => htmlspecialchars((string) ($data['school_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{SCHOOL_CODE}}' => htmlspecialchars((string) ($data['school_code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{SCHOOL_LOGO_URL}}' => htmlspecialchars($schoolLogo, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{SCHOOL_PRIMARY_COLOR}}' => $schoolPrimary,
        '{{SCHOOL_SECONDARY_COLOR}}' => $schoolSecondary,
        '{{PERSON_NAME}}' => htmlspecialchars((string) ($data['person_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{PERSON_CODE}}' => htmlspecialchars((string) ($data['person_code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{PERSON_EMAIL}}' => htmlspecialchars((string) ($data['person_email'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{EMAIL}}' => htmlspecialchars((string) ($data['person_email'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{CARD_NUMBER}}' => htmlspecialchars((string) ($data['card_number'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{QR_PAYLOAD}}' => htmlspecialchars((string) ($data['qr_payload'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{EXPIRY_DATE}}' => htmlspecialchars((string) ($data['expiry_date'] ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{ISSUE_DATE}}' => htmlspecialchars((string) ($data['issue_date'] ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{EXPIRY_DATE_DISPLAY}}' => htmlspecialchars(scms_card_display_date($data['expiry_date'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{ISSUE_DATE_DISPLAY}}' => htmlspecialchars(scms_card_display_date($data['issue_date'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{ACADEMIC_YEAR}}' => htmlspecialchars((string) ($data['academic_year'] ?? scms_card_academic_year()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{DEPARTMENT}}' => htmlspecialchars((string) ($data['department'] ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{ROLE}}' => htmlspecialchars((string) ($data['role'] ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{SECTION}}' => htmlspecialchars((string) ($data['section'] ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{PHOTO_URL}}' => htmlspecialchars((string) ($data['photo_url'] ?? 'assets/images/staff-placeholder.svg'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{SCHOOL_BUILDING_IMG}}' => '',  // ID2 building slot: CSS handles background, img hides itself via onerror
    ];
    $rendered = strtr($layout, $replacements);
    $rendered = str_replace(
        '{{QR_PAYLOAD}}',
        '<span class="scms-card-qr-text">' . htmlspecialchars((string) ($data['qr_payload'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>',
        $rendered
    );

    return scms_card_add_logo_fallback($rendered, $rendered, $schoolLogo);
}

function scms_card_service_render_html(array $card, string $schoolName, string $schoolCode, string $academicYear, array $schoolBranding = []): string
{
    $qrPayload = (string) ($card['qr_payload'] ?? '');
    // If empty or legacy JSON payload, dynamically generate the direct verification URL
    if ($qrPayload === '' || str_starts_with($qrPayload, '{')) {
        $verificationCode = !empty($card['person_code']) ? (string) $card['person_code'] : (string) ($card['card_number'] ?? '');
        if ($verificationCode !== '') {
            $qrPayload = scms_generate_verification_url($verificationCode);
        }
    }

    return scms_card_render_template($card['template_layout'] ?? '', [
        'school_name' => $schoolName,
        'school_code' => $schoolCode,
        'school_branding' => $schoolBranding,
        'school_primary_color' => $schoolBranding['primary_color'] ?? '#123d75',
        'school_secondary_color' => $schoolBranding['secondary_color'] ?? '#eab308',
        'person_name' => $card['person_name'] ?? '',
        'person_code' => $card['person_code'] ?? '',
        'person_email' => $card['person_email'] ?? '',
        'card_number' => $card['card_number'] ?? '',
        'qr_payload' => $qrPayload,
        'issue_date' => $card['issue_date'] ?? '-',
        'expiry_date' => $card['expiry_date'] ?? '-',
        'academic_year' => $academicYear,
        'department' => $card['department'] ?? '-',
        'role' => $card['role'] ?? '-',
        'section' => $card['section'] ?? '-',
        'photo_url' => $card['person_photo'] ?? 'assets/images/staff-placeholder.svg',
    ]);
}
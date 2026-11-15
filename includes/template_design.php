<?php
declare(strict_types=1);

require_once __DIR__ . '/card_service.php';

function scms_template_design_preview(string $layout, array $school = [], string $cardType = 'student'): string
{
    if (!in_array($cardType, ['student', 'staff'], true)) {
        throw new InvalidArgumentException('The preview card type is invalid.');
    }

    $sampleNames = ['Amina Niyonzima', 'Jean Paul Manzi', 'Grace Uwase', 'Daniel Okello'];
    $sampleName = $sampleNames[random_int(0, count($sampleNames) - 1)];
    $schoolName = is_string($school['name'] ?? null) && $school['name'] !== '' ? $school['name'] : 'Sample Academy';
    $schoolCode = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $schoolName), 0, 7));
    $logo = scms_school_logo_url($school);
    $primary = is_string($school['primary_color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $school['primary_color'])
        ? strtolower($school['primary_color'])
        : '#123d75';
    $secondary = is_string($school['secondary_color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $school['secondary_color'])
        ? strtolower($school['secondary_color'])
        : '#eab308';
    $samplePersonCode = ($cardType === 'staff' ? 'EMP-' : 'STU-') . str_pad((string) random_int(1, 999), 6, '0', STR_PAD_LEFT);
    $samples = [
        '{{SCHOOL_NAME}}' => $schoolName,
        '{{SCHOOL_CODE}}' => $schoolCode !== '' ? $schoolCode : 'SCHOOL',
        '{{SCHOOL_LOGO_URL}}' => $logo,
        '{{SCHOOL_PRIMARY_COLOR}}' => $primary,
        '{{SCHOOL_SECONDARY_COLOR}}' => $secondary,
        '{{PERSON_NAME}}' => $sampleName,
        '{{PERSON_CODE}}' => $samplePersonCode,
        '{{PERSON_EMAIL}}' => 'alex@example.test',
        '{{EMAIL}}' => 'alex@example.test',
        '{{CARD_NUMBER}}' => 'CARD-' . random_int(1000, 9999),
        '{{QR_PAYLOAD}}' => scms_generate_verification_url($samplePersonCode),
        '{{ISSUE_DATE}}' => date('d/m/Y'),
        '{{EXPIRY_DATE}}' => date('d/m/Y', strtotime('+1 year')),
        '{{ISSUE_DATE_DISPLAY}}' => date('d/m/Y'),
        '{{EXPIRY_DATE_DISPLAY}}' => date('d/m/Y', strtotime('+1 year')),
        '{{ACADEMIC_YEAR}}' => scms_template_academic_year(),
        '{{DEPARTMENT}}' => 'Science',
        '{{ROLE}}' => $cardType === 'staff' ? 'Teacher' : 'S2 A',
        '{{PHOTO_URL}}' => $cardType === 'staff' ? 'assets/images/staff-placeholder.svg' : 'assets/images/user-placeholder.svg',
        '{{SCHOOL_BUILDING_IMG}}' => '',   // ID2: no building image in preview; CSS handles the look
        '{{SECTION}}' => 'A',
    ];

    $replacements = [];
    foreach ($samples as $token => $value) {
        $replacements[$token] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    $rendered = strtr($layout, $replacements);
    return scms_card_add_logo_fallback($layout, $rendered, $logo);
}

function scms_template_academic_year(): string
{
    $year = (int) date('Y');
    return date('n') >= 8 ? $year . ' - ' . ($year + 1) : ($year - 1) . ' - ' . $year;
}

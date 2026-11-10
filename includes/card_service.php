<?php
declare(strict_types=1);

function scms_card_service_generate(PDO $database, array $data): int
{
    // Wrapper hook for future centralization; currently delegates to cards.php inline logic.
    return 0;
}

function scms_card_service_render_html(array $card, string $schoolName, string $schoolCode, string $academicYear, array $schoolBranding = []): string
{
    return scms_card_render_template($card['template_layout'] ?? '', [
        'school_name' => $schoolName,
        'school_code' => $schoolCode,
        'school_logo_url' => $schoolBranding['logo_url'] ?? '',
        'school_primary_color' => $schoolBranding['primary_color'] ?? '#123d75',
        'school_secondary_color' => $schoolBranding['secondary_color'] ?? '#eab308',
        'person_name' => $card['person_name'] ?? '',
        'person_code' => $card['person_code'] ?? '',
        'person_email' => $card['person_email'] ?? '',
        'card_number' => $card['card_number'] ?? '',
        'qr_payload' => $card['qr_payload'] ?? '',
        'issue_date' => $card['issue_date'] ?? '-',
        'expiry_date' => $card['expiry_date'] ?? '-',
        'academic_year' => $academicYear,
        'department' => $card['department'] ?? '-',
        'role' => $card['role'] ?? '-',
        'photo_url' => $card['person_photo'] ?? 'assets/images/staff-placeholder.svg',
    ]);
}

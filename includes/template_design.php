<?php
declare(strict_types=1);

function scms_template_validate_design(mixed $design, ?string $requestedPrimary = null): array
{
    $keys = ['variant', 'primary', 'accent', 'surface', 'text'];
    if (!is_array($design) || array_diff(array_keys($design), $keys) !== [] || array_diff($keys, array_keys($design)) !== []) {
        throw new InvalidArgumentException('The generated design has an invalid structure.');
    }

    $variants = ['classic', 'split', 'minimal', 'bold'];
    if (!is_string($design['variant']) || !in_array($design['variant'], $variants, true)) {
        throw new InvalidArgumentException('The generated design uses an unsupported layout.');
    }

    $validated = ['variant' => $design['variant']];
    foreach (['primary', 'accent', 'surface', 'text'] as $colorName) {
        $color = $design[$colorName];
        if (!is_string($color) || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new InvalidArgumentException('The generated design contains an invalid color.');
        }
        $validated[$colorName] = strtolower($color);
    }

    if ($requestedPrimary !== null) {
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $requestedPrimary)) {
            throw new InvalidArgumentException('The requested primary color is invalid.');
        }
        $validated['primary'] = strtolower($requestedPrimary);
    }

    if (scms_template_contrast_ratio($validated['text'], $validated['surface']) < 4.5) {
        throw new InvalidArgumentException('The generated text and background colors do not have sufficient contrast. Try again.');
    }

    return $validated;
}

function scms_template_contrast_ratio(string $foreground, string $background): float
{
    $luminance = static function (string $color): float {
        $channels = [
            hexdec(substr($color, 1, 2)) / 255,
            hexdec(substr($color, 3, 2)) / 255,
            hexdec(substr($color, 5, 2)) / 255,
        ];
        $linear = array_map(
            static fn (float $channel): float => $channel <= 0.04045
                ? $channel / 12.92
                : (($channel + 0.055) / 1.055) ** 2.4,
            $channels
        );

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    };

    $first = $luminance($foreground);
    $second = $luminance($background);
    $lighter = max($first, $second);
    $darker = min($first, $second);

    return ($lighter + 0.05) / ($darker + 0.05);
}

function scms_template_design_layout(array $design, string $cardType): string
{
    if (!in_array($cardType, ['staff', 'student'], true)) {
        throw new InvalidArgumentException('The card type is invalid.');
    }
    $design = scms_template_validate_design($design);

    $typeLabel = $cardType === 'staff' ? 'Staff' : 'Student';
    $photoLabel = $cardType === 'staff' ? 'Staff photo' : 'Student photo';

    return '<div class="scms-card-print scms-card-' . $cardType . ' scms-card-ai scms-card-ai-' . $design['variant'] . '"'
        . ' style="--scms-ai-primary:' . $design['primary'] . ';--scms-ai-accent:' . $design['accent']
        . ';--scms-ai-surface:' . $design['surface'] . ';--scms-ai-text:' . $design['text'] . '">'
        . '<div class="scms-card-band"></div>'
        . '<div class="scms-card-body">'
        . '<div class="scms-card-school">{{SCHOOL_NAME}}</div>'
        . '<div class="scms-card-type">' . $typeLabel . ' Identification Card</div>'
        . '<div class="scms-card-photo-wrap"><img class="scms-card-photo" src="{{PHOTO_URL}}" alt="' . $photoLabel . '"></div>'
        . '<div class="scms-card-details">'
        . '<div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>'
        . '<div class="scms-card-field"><span class="scms-card-label">ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>'
        . '<div class="scms-card-field"><span class="scms-card-label">Department</span><span class="scms-card-value">{{DEPARTMENT}}</span></div>'
        . '<div class="scms-card-field"><span class="scms-card-label">Role</span><span class="scms-card-value">{{ROLE}}</span></div>'
        . '</div></div>'
        . '<div class="scms-card-foot"><div class="scms-card-number">{{CARD_NUMBER}}</div>'
        . '<div class="scms-card-qr">{{QR_PAYLOAD}}</div>'
        . '<div class="scms-card-valid">Valid until {{EXPIRY_DATE}}</div></div></div>';
}

function scms_template_design_preview(string $layout): string
{
    $samples = [
        '{{SCHOOL_NAME}}' => 'Sample Academy',
        '{{SCHOOL_CODE}}' => 'SAMPLE',
        '{{PERSON_NAME}}' => 'Alex Morgan',
        '{{PERSON_CODE}}' => 'SC-2048',
        '{{PERSON_EMAIL}}' => 'alex@example.test',
        '{{EMAIL}}' => 'alex@example.test',
        '{{CARD_NUMBER}}' => 'CARD-2048',
        '{{QR_PAYLOAD}}' => 'Preview QR',
        '{{EXPIRY_DATE}}' => '2027-06-30',
        '{{ACADEMIC_YEAR}}' => '2026-2027',
        '{{DEPARTMENT}}' => 'Science',
        '{{ROLE}}' => 'Teacher',
        '{{PHOTO_URL}}' => 'assets/images/staff-placeholder.svg',
    ];

    $replacements = [];
    foreach ($samples as $token => $value) {
        $replacements[$token] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    return strtr($layout, $replacements);
}

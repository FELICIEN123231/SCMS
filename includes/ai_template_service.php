<?php
declare(strict_types=1);

final class ScmsTemplateGenerationException extends RuntimeException
{
    public int $httpStatus;

    public function __construct(string $message, int $httpStatus)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}

function scms_template_ai_generate_design(string $prompt, string $cardType, string $primary): array
{
    $apiKey = getenv('SCMS_AI_API_KEY');
    if ($apiKey === false || trim($apiKey) === '') {
        return scms_template_local_generate_design($prompt, $cardType, $primary);
    }
    if (!function_exists('curl_init')) {
        throw new ScmsTemplateGenerationException('The server does not have the PHP cURL extension enabled.', 503);
    }

    $endpoint = getenv('SCMS_AI_API_URL');
    if ($endpoint === false || trim($endpoint) === '') {
        $endpoint = 'https://api.openai.com/v1/chat/completions';
    }
    $urlParts = parse_url($endpoint);
    $localHttpHost = is_array($urlParts)
        && ($urlParts['scheme'] ?? '') === 'http'
        && in_array(strtolower($urlParts['host'] ?? ''), ['localhost', '127.0.0.1', '::1'], true);
    if (!is_array($urlParts) || (!in_array($urlParts['scheme'] ?? '', ['https'], true) && !$localHttpHost)) {
        throw new ScmsTemplateGenerationException('The configured AI endpoint must use HTTPS.', 503);
    }

    $model = getenv('SCMS_AI_MODEL');
    if ($model === false || trim($model) === '') {
        $model = 'gpt-4o-mini';
    }
    $systemPrompt = 'Design a print-ready school identification card theme. Return only a JSON object with exactly these keys: '
        . 'variant, primary, accent, surface, text. variant must be one of classic, split, minimal, bold. '
        . 'Each color must be a six-digit hex color. Ensure text has at least 4.5:1 contrast against surface. '
        . 'Do not return HTML, CSS, SVG, image URLs, instructions, or extra keys. '
        . 'Use the requested primary color exactly. Choose an appropriate accent, background, text color, and variant '
        . 'based on the user style prompt. The design is for a ' . $cardType . ' ID card. Requested primary: ' . $primary . '.';

    $requestBody = json_encode([
        'model' => $model,
        'temperature' => 0.8,
        'max_tokens' => 200,
        'response_format' => ['type' => 'json_object'],
        'messages' => [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $prompt],
        ],
    ], JSON_UNESCAPED_SLASHES);
    if ($requestBody === false) {
        throw new ScmsTemplateGenerationException('The generation request could not be prepared.', 500);
    }

    $responseBody = '';
    $maxResponseBytes = 16384;
    $curl = curl_init($endpoint);
    if ($curl === false) {
        throw new ScmsTemplateGenerationException('The AI service could not be reached. Please try again later.', 502);
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, $maxResponseBytes): int {
            if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) {
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);

    $completed = curl_exec($curl);
    $curlError = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($completed === false) {
        error_log('SCMS AI provider transport failure: ' . $curlError);
        throw new ScmsTemplateGenerationException('The AI service could not complete the request. Please try again later.', 502);
    }
    if ($status < 200 || $status >= 300) {
        error_log('SCMS AI provider returned HTTP ' . $status);
        throw new ScmsTemplateGenerationException('The AI service rejected the generation request. Please try again later.', 502);
    }

    $providerResponse = json_decode($responseBody, true);
    $content = $providerResponse['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) {
        error_log('SCMS AI provider returned an unexpected response structure.');
        throw new ScmsTemplateGenerationException('The AI service returned an invalid response. Please try again.', 502);
    }

    $design = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        error_log('SCMS AI provider returned malformed design JSON.');
        throw new ScmsTemplateGenerationException('The AI service returned an invalid design. Please try again.', 502);
    }

    try {
        return scms_template_validate_design($design, $primary);
    } catch (InvalidArgumentException $exception) {
        error_log('SCMS AI design validation failure: ' . $exception->getMessage());
        throw new ScmsTemplateGenerationException($exception->getMessage(), 502);
    }
}

function scms_template_generation_mode(): string
{
    $apiKey = getenv('SCMS_AI_API_KEY');
    return $apiKey === false || trim($apiKey) === '' ? 'local' : 'provider';
}

function scms_template_local_generate_design(string $prompt, string $cardType, string $primary): array
{
    $normalizedPrompt = strtolower(trim($prompt));
    $variants = ['classic', 'split', 'minimal', 'bold'];
    $variant = null;
    foreach ([
        'minimal' => 'minimal',
        'simple' => 'minimal',
        'clean' => 'minimal',
        'split' => 'split',
        'side-by-side' => 'split',
        'bold' => 'bold',
        'strong' => 'bold',
        'classic' => 'classic',
        'traditional' => 'classic',
    ] as $keyword => $candidate) {
        if (str_contains($normalizedPrompt, $keyword)) {
            $variant = $candidate;
            break;
        }
    }

    $seed = hash('sha256', $normalizedPrompt . ':' . $cardType);
    if ($variant === null) {
        $variant = $variants[hexdec(substr($seed, 0, 2)) % count($variants)];
    }

    $accentChoices = [
        'gold' => '#d4a017',
        'yellow' => '#eab308',
        'teal' => '#0f766e',
        'green' => '#15803d',
        'purple' => '#7e22ce',
        'violet' => '#6d28d9',
        'red' => '#b91c1c',
        'orange' => '#c2410c',
        'pink' => '#be185d',
        'blue' => '#1d4ed8',
    ];
    $accent = null;
    foreach ($accentChoices as $keyword => $color) {
        if (str_contains($normalizedPrompt, $keyword)) {
            $accent = $color;
            break;
        }
    }
    if ($accent === null) {
        $palette = array_values($accentChoices);
        $accent = $palette[hexdec(substr($seed, 2, 2)) % count($palette)];
    }

    $isDark = preg_match('/\b(dark|night|black|midnight)\b/', $normalizedPrompt) === 1;
    $design = [
        'variant' => $variant,
        'primary' => $primary,
        'accent' => $accent,
        'surface' => $isDark ? '#111827' : '#ffffff',
        'text' => $isDark ? '#f9fafb' : '#111827',
    ];

    return scms_template_validate_design($design, $primary);
}

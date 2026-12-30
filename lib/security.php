<?php
declare(strict_types=1);

/**
 * Pure security helpers shared by the web application and CLI tools.
 */

function cspNonce(): string
{
    static $nonce = '';
    if ($nonce === '') {
        $nonce = base64_encode(random_bytes(18));
    }
    return $nonce;
}

function nonceAttribute(): string
{
    return ' nonce="' . htmlspecialchars(cspNonce(), ENT_QUOTES, 'UTF-8') . '"';
}

function securityHeaders(?string $nonce = null): array
{
    $nonce ??= cspNonce();
    $csp = "default-src 'self'; script-src 'self' 'nonce-" . $nonce . "'; style-src 'self'; "
        . "img-src 'self' data: blob: https: http:; media-src 'self' blob:; frame-src 'self'; object-src 'none'; "
        . "base-uri 'self'; form-action 'self'; frame-ancestors 'self'";
    return [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Content-Security-Policy' => $csp,
    ];
}

function sendSecurityHeaders(?string $nonce = null): void
{
    if (headers_sent()) {
        return;
    }
    foreach (securityHeaders($nonce) as $name => $value) {
        header($name . ': ' . $value);
    }
}

/**
 * Relative luminance of a #rrggbb colour as defined by WCAG 2.x.
 */
function relativeLuminance(string $hex): float
{
    $hex = ltrim(trim($hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
        throw new InvalidArgumentException('Некорректный цвет: ' . $hex);
    }
    $channels = [];
    foreach ([0, 2, 4] as $offset) {
        $value = hexdec(substr($hex, $offset, 2)) / 255;
        $channels[] = $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }
    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

function contrastRatio(string $foreground, string $background): float
{
    $left = relativeLuminance($foreground);
    $right = relativeLuminance($background);
    $lighter = max($left, $right);
    $darker = min($left, $right);
    return ($lighter + 0.05) / ($darker + 0.05);
}

/**
 * Automated WCAG contrast check for the key colour pairs of both themes.
 * Returns a list of ['theme', 'pair', 'foreground', 'background', 'ratio', 'ok'].
 */
function themeContrastChecks(): array
{
    $palettes = [
        'light' => [
            'ink' => '#17292f', 'ink-soft' => '#44585b', 'ink-muted' => '#617172',
            'paper' => '#f3f3ec', 'sheet' => '#fbfbf7', 'rail' => '#e7ece5',
            'route' => '#c9e64c', 'route-hover' => '#d8f177', 'on-route' => '#17292f',
            'success-ink' => '#315d3b', 'success-surface' => '#e8f1dd',
            'error-ink' => '#842f1c', 'signal-soft' => '#f7e3da',
            'focus' => '#1d7173',
        ],
        'dark' => [
            'ink' => '#e7eee9', 'ink-soft' => '#b9c8c4', 'ink-muted' => '#93a5a3',
            'paper' => '#101b1f', 'sheet' => '#16262b', 'rail' => '#132126',
            'route' => '#c9e64c', 'route-hover' => '#dcf57a', 'on-route' => '#17292f',
            'success-ink' => '#b9e4bd', 'success-surface' => '#1e3428',
            'error-ink' => '#ffc3b0', 'signal-soft' => '#3b241f',
            'focus' => '#7ad7d9',
        ],
    ];
    $pairs = [
        ['ink', 'paper', 4.5],
        ['ink', 'sheet', 4.5],
        ['ink-soft', 'sheet', 4.5],
        ['ink-muted', 'sheet', 4.0],
        ['on-route', 'route', 4.5],
        ['on-route', 'route-hover', 4.5],
        ['success-ink', 'success-surface', 4.5],
        ['error-ink', 'signal-soft', 4.5],
        ['focus', 'paper', 3.0],
    ];
    $report = [];
    foreach ($palettes as $theme => $palette) {
        foreach ($pairs as [$fgKey, $bgKey, $minimum]) {
            $fg = $palette[$fgKey];
            $bg = $palette[$bgKey];
            $ratio = contrastRatio($fg, $bg);
            $report[] = [
                'theme' => $theme,
                'pair' => $fgKey . ' на ' . $bgKey,
                'foreground' => $fg,
                'background' => $bg,
                'ratio' => round($ratio, 2),
                'minimum' => $minimum,
                'ok' => $ratio >= $minimum,
            ];
        }
    }
    return $report;
}

function etagMatches(string $etag): bool
{
    $header = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    if ($header === '') {
        return false;
    }
    foreach (explode(',', $header) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
            return true;
        }
    }
    return false;
}

/**
 * Send validators for a private dynamic response. Returns true when the
 * client already has the current representation (a 304 has been emitted).
 */
function sendEtagHeaders(string $content, string $cacheControl = 'private, no-cache'): bool
{
    // CSP nonces are unique per request, so they must not affect the ETag.
    $normalized = preg_replace('/\snonce="[^"]*"/', '', $content) ?? $content;
    $etag = '"' . sha1($normalized) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: ' . $cacheControl);
    if (etagMatches($etag)) {
        http_response_code(304);
        header('Content-Length: 0');
        return true;
    }
    return false;
}

function base32Alphabet(): string
{
    return 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
}

function base32Encode(string $bytes): string
{
    $alphabet = base32Alphabet();
    $bits = '';
    $length = strlen($bytes);
    for ($i = 0; $i < $length; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 5) as $chunk) {
        if ($chunk === '') {
            continue;
        }
        $output .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    while (strlen($output) % 8 !== 0) {
        $output .= '=';
    }
    return $output;
}

function base32Decode(string $encoded): string
{
    $alphabet = base32Alphabet();
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
    if ($clean === '') {
        return '';
    }
    $bits = '';
    $length = strlen($clean);
    for ($i = 0; $i < $length; $i++) {
        $value = strpos($alphabet, $clean[$i]);
        if ($value === false) {
            return '';
        }
        $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
    }
    $output = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $output .= chr(bindec($chunk));
        }
    }
    return $output;
}

function totpCode(string $secretBase32, ?int $timestamp = null, int $period = 30, int $digits = 6): string
{
    $key = base32Decode($secretBase32);
    if ($key === '') {
        return '';
    }
    $counter = intdiv($timestamp ?? time(), $period);
    $binaryCounter = pack('N*', 0, $counter);
    $hash = hash_hmac('sha1', $binaryCounter, $key, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $binary = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    $modulo = 10 ** $digits;
    return str_pad((string) ($binary % $modulo), $digits, '0', STR_PAD_LEFT);
}

function verifyTotp(string $secretBase32, string $code, int $window = 1, ?int $timestamp = null): bool
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (preg_match('/^\d{6}$/', $code) !== 1 || base32Decode($secretBase32) === '') {
        return false;
    }
    $now = $timestamp ?? time();
    for ($offset = -$window; $offset <= $window; $offset++) {
        if (hash_equals(totpCode($secretBase32, $now + $offset * 30), $code)) {
            return true;
        }
    }
    return false;
}

function totpProvisioningUri(string $secretBase32, string $account, string $issuer = 'Самопомощь'): string
{
    $label = rawurlencode($issuer . ':' . $account);
    return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secretBase32)
        . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}

/**
 * Generate a comma-separated and RFC 4180 compatible CSV string.
 */
function csvEncode(array $headers, array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        return '';
    }
    fputcsv($handle, $headers, ';', '"', '\\', "\r\n");
    foreach ($rows as $row) {
        fputcsv($handle, array_map(static fn($value): string => (string) $value, $row), ';', '"', '\\', "\r\n");
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return $csv === false ? '' : $csv;
}

function sendCsvDownload(string $filename, array $headers, array $rows): never
{
    $csv = csvEncode($headers, $rows);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '-', $filename) . '"');
    header('Content-Length: ' . (string) strlen($csv));
    header('Cache-Control: no-store');
    echo $csv;
    exit;
}

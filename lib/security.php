<?php
declare(strict_types=1);

/**
 * Pure security helpers shared by the web application and CLI tools.
 */

function securityHeaders(): array
{
    return [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
    ];
}

function sendSecurityHeaders(): void
{
    if (headers_sent()) {
        return;
    }
    foreach (securityHeaders() as $name => $value) {
        header($name . ': ' . $value);
    }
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

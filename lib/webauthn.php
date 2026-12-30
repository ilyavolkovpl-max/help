<?php
declare(strict_types=1);

require_once __DIR__ . '/oidc.php';

// Passkeys / WebAuthn (ES256 and RS256). No external libraries: a compact CBOR
// decoder, COSE-key to PEM conversion and signature verification on top of
// OpenSSL. Challenges are single-use values kept in the PHP session.

function cborDecode(string $bytes, int &$offset = 0, int $depth = 0): mixed
{
    if ($depth > 16) {
        throw new RuntimeException('CBOR: слишком глубокая вложенность.');
    }
    $length = strlen($bytes);
    if ($offset >= $length) {
        throw new RuntimeException('CBOR: неожиданный конец данных.');
    }
    $initial = ord($bytes[$offset++]);
    $major = $initial >> 5;
    $additional = $initial & 0x1F;
    $readUint = static function (int $additional, int $value) use ($bytes, $length, &$offset): int {
        if ($additional < 24) {
            return $additional;
        }
        $count = match ($additional) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new RuntimeException('CBOR: некорректная длина.'),
        };
        if ($offset + $count > $length) {
            throw new RuntimeException('CBOR: неожиданный конец данных.');
        }
        $result = 0;
        for ($i = 0; $i < $count; $i++) {
            $result = ($result << 8) | ord($bytes[$offset++]);
        }
        return $result;
    };
    switch ($major) {
        case 0:
            return $readUint($additional, 0);
        case 1:
            return -1 - $readUint($additional, 0);
        case 2:
            $size = $readUint($additional, 0);
            if ($offset + $size > $length) {
                throw new RuntimeException('CBOR: неожиданный конец данных.');
            }
            $value = substr($bytes, $offset, $size);
            $offset += $size;
            return $value;
        case 3:
            $size = $readUint($additional, 0);
            if ($offset + $size > $length) {
                throw new RuntimeException('CBOR: неожиданный конец данных.');
            }
            $value = substr($bytes, $offset, $size);
            $offset += $size;
            return $value;
        case 4:
            $size = $readUint($additional, 0);
            $items = [];
            for ($i = 0; $i < $size; $i++) {
                $items[] = cborDecode($bytes, $offset, $depth + 1);
            }
            return $items;
        case 5:
            $size = $readUint($additional, 0);
            $map = [];
            for ($i = 0; $i < $size; $i++) {
                $key = cborDecode($bytes, $offset, $depth + 1);
                $value = cborDecode($bytes, $offset, $depth + 1);
                if (is_int($key) || is_string($key)) {
                    $map[$key] = $value;
                }
            }
            return $map;
        case 6:
            $readUint($additional, 0);
            return cborDecode($bytes, $offset, $depth + 1);
        case 7:
            return match ($additional) {
                20 => false,
                21 => true,
                22, 23 => null,
                24 => ord($bytes[$offset++] ?? "\0"),
                25 => unpack('E', str_pad(substr($bytes, $offset, 2), 2, "\0"))[1] ?? 0.0,
                26 => unpack('G', str_pad(substr($bytes, $offset, 4), 4, "\0"))[1] ?? 0.0,
                27 => unpack('E', str_pad(substr($bytes, $offset, 8), 8, "\0"))[1] ?? 0.0,
                default => null,
            };
        default:
            throw new RuntimeException('CBOR: неизвестный тип.');
    }
}

function webauthnDerOid(string $oid): string
{
    $bytes = '';
    foreach (explode('.', $oid) as $index => $part) {
        $value = (int) $part;
        if ($index === 0) {
            $bytes .= chr($value * 40 + (int) (explode('.', $oid)[1] ?? 0));
            continue;
        }
        if ($index === 1) {
            continue;
        }
        if ($value < 128) {
            $bytes .= chr($value);
            continue;
        }
        $chunk = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $chunk = chr($byte | ($chunk !== '' ? 0x80 : 0)) . $chunk;
        } while ($value > 0);
        $bytes .= $chunk;
    }
    return "\x06" . derLength(strlen($bytes)) . $bytes;
}

function webauthnDerBitString(string $bytes): string
{
    return "\x03" . derLength(strlen($bytes) + 1) . "\x00" . $bytes;
}

function webauthnPem(string $der): string
{
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * Convert a decoded COSE_Key map (WebAuthn ES256 or RS256) into a PEM public key.
 *
 * @return array{alg: int, kty: int, pem: string}
 */
function webauthnCoseToPem(array $key): array
{
    $kty = (int) ($key[1] ?? 0);
    $alg = (int) ($key[3] ?? 0);
    if ($kty === 2) {
        $crv = (int) ($key[-1] ?? 0);
        $x = (string) ($key[-2] ?? '');
        $y = (string) ($key[-3] ?? '');
        if ($crv !== 1 || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new RuntimeException('Passkey: ожидается ключ P-256.');
        }
        $algorithm = webauthnDerOid('1.2.840.10045.2.1');
        $curve = webauthnDerOid('1.2.840.10045.3.1.7');
        $spki = derSequence(derSequence($algorithm . $curve) . webauthnDerBitString("\x04" . $x . $y));
        return ['alg' => -7, 'kty' => 2, 'pem' => webauthnPem($spki)];
    }
    if ($kty === 3) {
        $n = (string) ($key[-1] ?? '');
        $e = (string) ($key[-2] ?? '');
        if ($n === '' || $e === '') {
            throw new RuntimeException('Passkey: некорректный RSA-ключ.');
        }
        $rsa = derSequence(derInteger($n) . derInteger($e));
        $algorithm = derSequence(webauthnDerOid('1.2.840.113549.1.1.1') . "\x05\x00");
        $spki = derSequence($algorithm . webauthnDerBitString($rsa));
        return ['alg' => -257, 'kty' => 3, 'pem' => webauthnPem($spki)];
    }
    throw new RuntimeException('Passkey: неподдерживаемый тип ключа.');
}

function webauthnEcdsaRawToDer(string $signature): string
{
    if (strlen($signature) !== 64) {
        throw new RuntimeException('Passkey: ожидается подпись ES256 из 64 байт.');
    }
    $r = ltrim(substr($signature, 0, 32), "\x00");
    $s = ltrim(substr($signature, 32, 32), "\x00");
    return derSequence(derInteger($r) . derInteger($s));
}

/**
 * Verify a WebAuthn assertion signature for the given credential PEM.
 */
function webauthnVerifySignature(string $pem, int $alg, string $data, string $signature): bool
{
    if ($signature === '' || $pem === '') {
        return false;
    }
    if ($alg === -7) {
        try {
            $signature = webauthnEcdsaRawToDer($signature);
        } catch (Throwable $error) {
            return false;
        }
    }
    $key = openssl_pkey_get_public($pem);
    if ($key === false) {
        return false;
    }
    $result = openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256);
    return $result === 1;
}

function webauthnChallenge(): string
{
    return base64UrlEncode(random_bytes(32));
}

function webauthnRpId(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/:\d+$/', '', $host) ?? $host;
    return strtolower($host !== '' ? $host : 'localhost');
}

function webauthnOrigin(): string
{
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $scheme = $https ? 'https' : 'http';
    return $scheme . '://' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
}

function webauthnRegistrationOptions(string $username, string $displayName, array $existing): array
{
    $challenge = webauthnChallenge();
    $_SESSION['webauthn_challenge'] = [
        'value' => $challenge,
        'type' => 'registration',
        'username' => $username,
        'expires' => time() + 300,
    ];
    $exclude = [];
    foreach ($existing as $credential) {
        if (is_array($credential) && isset($credential['id'])) {
            $exclude[] = ['type' => 'public-key', 'id' => (string) $credential['id']];
        }
    }
    $options = [
        'challenge' => $challenge,
        'rp' => ['name' => 'Самопомощь · База знаний', 'id' => webauthnRpId()],
        'user' => [
            'id' => base64UrlEncode(hash('sha256', $username, true)),
            'name' => $username,
            'displayName' => $displayName !== '' ? $displayName : $username,
        ],
        'pubKeyCredParams' => [
            ['type' => 'public-key', 'alg' => -7],
            ['type' => 'public-key', 'alg' => -257],
        ],
        'timeout' => 120000,
        'attestation' => 'none',
        'authenticatorSelection' => [
            'authenticatorAttachment' => 'platform',
            'residentKey' => 'preferred',
            'userVerification' => 'preferred',
        ],
    ];
    if ($exclude !== []) {
        $options['excludeCredentials'] = $exclude;
    }
    return $options;
}

function webauthnLoginOptions(string $username, array $credentials): array
{
    $challenge = webauthnChallenge();
    $_SESSION['webauthn_challenge'] = [
        'value' => $challenge,
        'type' => 'authentication',
        'username' => $username,
        'expires' => time() + 300,
    ];
    $allow = [];
    foreach ($credentials as $credential) {
        if (is_array($credential) && isset($credential['id'])) {
            $allow[] = ['type' => 'public-key', 'id' => (string) $credential['id']];
        }
    }
    return [
        'challenge' => $challenge,
        'rpId' => webauthnRpId(),
        'timeout' => 120000,
        'userVerification' => 'preferred',
        'allowCredentials' => $allow,
    ];
}

/**
 * Parse and verify clientDataJSON. Returns decoded data or throws.
 */
function webauthnCheckClientData(string $clientDataJson, string $expectedType, string $expectedChallenge, string $expectedOrigin): array
{
    $data = json_decode($clientDataJson, true);
    if (!is_array($data)) {
        throw new RuntimeException('Passkey: некорректный clientDataJSON.');
    }
    if ((string) ($data['type'] ?? '') !== $expectedType) {
        throw new RuntimeException('Passkey: неверный тип операции.');
    }
    $challenge = (string) ($data['challenge'] ?? '');
    if ($challenge === '' || !hash_equals($expectedChallenge, $challenge)) {
        throw new RuntimeException('Passkey: challenge не совпадает.');
    }
    $origin = rtrim((string) ($data['origin'] ?? ''), '/');
    if ($origin === '' || !hash_equals(rtrim($expectedOrigin, '/'), $origin)) {
        throw new RuntimeException('Passkey: origin не совпадает.');
    }
    return $data;
}

/**
 * Verify an attestation object and return the new credential data.
 *
 * @return array{id: string, pem: string, alg: int, sign_count: int}
 */
function webauthnVerifyRegistration(string $clientDataJson, string $attestationObject, string $challenge, string $origin, string $rpId): array
{
    webauthnCheckClientData($clientDataJson, 'webauthn.create', $challenge, $origin);
    $attestationBytes = base64UrlDecode($attestationObject);
    if ($attestationBytes === '') {
        throw new RuntimeException('Passkey: пустой attestationObject.');
    }
    $offset = 0;
    $attestation = cborDecode($attestationBytes, $offset);
    if (!is_array($attestation) || !is_string($attestation['authData'] ?? null)) {
        throw new RuntimeException('Passkey: некорректный attestationObject.');
    }
    $authData = $attestation['authData'];
    if (strlen($authData) < 37) {
        throw new RuntimeException('Passkey: слишком короткие данные аутентификатора.');
    }
    if (!hash_equals(hash('sha256', $rpId, true), substr($authData, 0, 32))) {
        throw new RuntimeException('Passkey: rpIdHash не совпадает.');
    }
    $flags = ord($authData[32]);
    if (($flags & 0x01) === 0) {
        throw new RuntimeException('Passkey: пользователь не подтвердил присутствие.');
    }
    if (($flags & 0x40) === 0) {
        throw new RuntimeException('Passkey: в ответе нет данных ключа.');
    }
    $signCount = unpack('N', substr($authData, 33, 4))[1] ?? 0;
    $credentialLength = unpack('n', substr($authData, 53, 2))[1] ?? 0;
    if ($credentialLength < 1 || $credentialLength > 1023 || strlen($authData) < 55 + $credentialLength) {
        throw new RuntimeException('Passkey: некорректная длина идентификатора ключа.');
    }
    $credentialId = substr($authData, 55, $credentialLength);
    $coseBytes = substr($authData, 55 + $credentialLength);
    $coseOffset = 0;
    $coseKey = cborDecode($coseBytes, $coseOffset);
    if (!is_array($coseKey)) {
        throw new RuntimeException('Passkey: некорректный ключ.');
    }
    $parsed = webauthnCoseToPem($coseKey);
    return [
        'id' => base64UrlEncode($credentialId),
        'pem' => $parsed['pem'],
        'alg' => $parsed['alg'],
        'sign_count' => $signCount,
    ];
}

/**
 * Verify an authentication assertion against a stored credential.
 *
 * @return array{sign_count: int}
 */
function webauthnVerifyAssertion(array $credential, string $clientDataJson, string $authenticatorData, string $signature, string $challenge, string $origin, string $rpId): array
{
    webauthnCheckClientData($clientDataJson, 'webauthn.get', $challenge, $origin);
    $authData = base64UrlDecode($authenticatorData);
    if (strlen($authData) < 37) {
        throw new RuntimeException('Passkey: слишком короткие данные аутентификатора.');
    }
    if (!hash_equals(hash('sha256', $rpId, true), substr($authData, 0, 32))) {
        throw new RuntimeException('Passkey: rpIdHash не совпадает.');
    }
    $flags = ord($authData[32]);
    if (($flags & 0x01) === 0) {
        throw new RuntimeException('Passkey: пользователь не подтвердил присутствие.');
    }
    $signCount = unpack('N', substr($authData, 33, 4))[1] ?? 0;
    $sigBytes = base64UrlDecode($signature);
    $signed = $authData . hash('sha256', $clientDataJson, true);
    $pem = (string) ($credential['pem'] ?? '');
    $alg = (int) ($credential['alg'] ?? -7);
    if (!webauthnVerifySignature($pem, $alg, $signed, $sigBytes)) {
        throw new RuntimeException('Passkey: подпись не прошла проверку.');
    }
    return ['sign_count' => $signCount];
}

function webauthnUserCredentials(string $username): array
{
    foreach (readUsers() as $account) {
        if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
            return is_array($account['webauthn'] ?? null) ? array_values($account['webauthn']) : [];
        }
    }
    return [];
}

function webauthnFindCredential(string $username, string $credentialId): ?array
{
    foreach (webauthnUserCredentials($username) as $credential) {
        if (is_array($credential) && isset($credential['id']) && hash_equals((string) $credential['id'], $credentialId)) {
            return $credential;
        }
    }
    return null;
}

function webauthnAddCredential(string $username, array $credential, string $name): void
{
    $name = trim($name);
    if (unicodeLength($name) > 60) {
        $name = firstCharacters($name, 60);
    }
    if ($name === '') {
        $name = 'Passkey';
    }
    $entry = [
        'id' => (string) $credential['id'],
        'pem' => (string) $credential['pem'],
        'alg' => (int) $credential['alg'],
        'name' => $name,
        'sign_count' => (int) ($credential['sign_count'] ?? 0),
        'created_at' => time(),
        'last_used_at' => 0,
    ];
    updateUsers(static function (array $users) use ($username, $entry): array {
        foreach ($users as &$account) {
            if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
                $list = is_array($account['webauthn'] ?? null) ? array_values($account['webauthn']) : [];
                foreach ($list as $existing) {
                    if (is_array($existing) && ($existing['id'] ?? '') === $entry['id']) {
                        throw new RuntimeException('Этот passkey уже зарегистрирован.');
                    }
                }
                $list[] = $entry;
                $account['webauthn'] = $list;
                break;
            }
        }
        unset($account);
        return $users;
    });
}

function webauthnRemoveCredential(string $username, string $credentialId): bool
{
    $removed = false;
    updateUsers(static function (array $users) use ($username, $credentialId, &$removed): array {
        foreach ($users as &$account) {
            if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
                $list = is_array($account['webauthn'] ?? null) ? array_values($account['webauthn']) : [];
                $kept = [];
                foreach ($list as $credential) {
                    if (is_array($credential) && isset($credential['id']) && hash_equals((string) $credential['id'], $credentialId)) {
                        $removed = true;
                        continue;
                    }
                    $kept[] = $credential;
                }
                $account['webauthn'] = $kept;
                break;
            }
        }
        unset($account);
        return $users;
    });
    return $removed;
}

function webauthnTouchCredential(string $username, string $credentialId, int $signCount): void
{
    updateUsers(static function (array $users) use ($username, $credentialId, $signCount): array {
        foreach ($users as &$account) {
            if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
                foreach ((array) ($account['webauthn'] ?? []) as $index => $credential) {
                    if (is_array($credential) && isset($credential['id']) && hash_equals((string) $credential['id'], $credentialId)) {
                        $account['webauthn'][$index]['last_used_at'] = time();
                        if ($signCount > (int) ($credential['sign_count'] ?? 0)) {
                            $account['webauthn'][$index]['sign_count'] = $signCount;
                        }
                    }
                }
                break;
            }
        }
        unset($account);
        return $users;
    });
}

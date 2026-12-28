<?php
declare(strict_types=1);

// Optional OIDC and LDAP integrations. Configuration files are runtime-only
// (data/oidc.json, data/ldap.json) and never committed with secrets.

function oidcConfig(): ?array
{
    if (!is_file(OIDC_CONFIG_FILE)) {
        return null;
    }
    $config = json_decode((string) @file_get_contents(OIDC_CONFIG_FILE), true);
    if (!is_array($config) || empty($config['enabled'])) {
        return null;
    }
    foreach (['issuer', 'client_id', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
        if (!is_string($config[$key] ?? null) || trim($config[$key]) === '') {
            return null;
        }
    }
    foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
        $scheme = strtolower((string) parse_url((string) $config[$key], PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
    }
    $config['scopes'] = is_string($config['scopes'] ?? null) ? $config['scopes'] : 'openid email profile';
    $config['default_role'] = ($config['default_role'] ?? 'editor') === 'admin' ? 'admin' : 'editor';
    $config['admin_users'] = array_values(array_map('strval', is_array($config['admin_users'] ?? null) ? $config['admin_users'] : []));
    $config['allowed_domains'] = array_values(array_map('strtolower', array_map('strval', is_array($config['allowed_domains'] ?? null) ? $config['allowed_domains'] : [])));
    $config['username_claim'] = is_string($config['username_claim'] ?? null) ? $config['username_claim'] : 'preferred_username';
    return $config;
}

function ldapConfig(): ?array
{
    if (!is_file(LDAP_CONFIG_FILE)) {
        return null;
    }
    $config = json_decode((string) @file_get_contents(LDAP_CONFIG_FILE), true);
    if (!is_array($config) || empty($config['enabled']) || !is_string($config['host'] ?? null) || trim($config['host']) === '') {
        return null;
    }
    $config['port'] = (int) ($config['port'] ?? 389);
    $config['base_dn'] = (string) ($config['base_dn'] ?? '');
    $config['user_filter'] = (string) ($config['user_filter'] ?? '(uid={username})');
    $config['bind_dn'] = (string) ($config['bind_dn'] ?? '');
    $config['bind_password'] = (string) ($config['bind_password'] ?? '');
    $config['starttls'] = !empty($config['starttls']);
    $config['default_role'] = ($config['default_role'] ?? 'editor') === 'admin' ? 'admin' : 'editor';
    $config['admin_users'] = array_values(array_map('strval', is_array($config['admin_users'] ?? null) ? $config['admin_users'] : []));
    return $config;
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $padded = str_pad(strtr($data, '-_', '+/'), (int) (ceil(strlen($data) / 4) * 4), '=', STR_PAD_RIGHT);
    $decoded = base64_decode($padded, true);
    return $decoded === false ? '' : $decoded;
}

function requestBaseUrl(): string
{
    $https = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $scheme = $https ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base = preg_replace('~/[^/]*$~', '', $script) ?? '';
    return $scheme . '://' . $host . ($base === '' ? '' : $base) . '/';
}

function oidcRedirectUri(array $config): string
{
    return is_string($config['redirect_uri'] ?? null) && trim($config['redirect_uri']) !== ''
        ? trim($config['redirect_uri'])
        : requestBaseUrl() . '?action=oidc-callback';
}

function oidcAuthorizeUrl(array $config, string $state, string $nonce, string $verifier): string
{
    $params = [
        'response_type' => 'code',
        'client_id' => (string) $config['client_id'],
        'redirect_uri' => oidcRedirectUri($config),
        'scope' => (string) $config['scopes'],
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => base64UrlEncode(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ];
    $separator = str_contains((string) $config['authorization_endpoint'], '?') ? '&' : '?';
    return (string) $config['authorization_endpoint'] . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function oidcHttp(string $url, array $options = []): array
{
    $method = strtoupper((string) ($options['method'] ?? 'GET'));
    $headers = (array) ($options['headers'] ?? []);
    $body = $options['body'] ?? null;
    $timeout = (int) ($options['timeout'] ?? 8);
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Не удалось подготовить HTTP-запрос.');
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'HelpOIDC/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = $response === false ? curl_error($curl) : '';
        unset($curl);
        if ($response === false) {
            throw new RuntimeException('Сервер входа недоступен: ' . $error);
        }
        return ['status' => $status, 'body' => (string) $response];
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers) . "\r\nUser-Agent: HelpOIDC/1.0\r\n",
        'content' => is_string($body) ? $body : '',
        'timeout' => $timeout,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        throw new RuntimeException('Сервер входа недоступен.');
    }
    $status = 0;
    $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : [];
    if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', (string) $responseHeaders[0], $match) === 1) {
        $status = (int) $match[1];
    }
    return ['status' => $status, 'body' => $response];
}

function oidcFetchJwks(array $config, bool $force = false): array
{
    if (!$force && is_file(OIDC_JWKS_FILE)) {
        $cached = json_decode((string) @file_get_contents(OIDC_JWKS_FILE), true);
        if (is_array($cached) && is_array($cached['keys'] ?? null) && time() - (int) ($cached['fetched_at'] ?? 0) < 3600) {
            return $cached['keys'];
        }
    }
    $response = oidcHttp((string) $config['jwks_uri']);
    if ($response['status'] < 200 || $response['status'] >= 300) {
        throw new RuntimeException('Не удалось получить ключи OIDC.');
    }
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded) || !is_array($decoded['keys'] ?? null)) {
        throw new RuntimeException('Сервер OIDC вернул некорректные ключи.');
    }
    try {
        writeJsonAtomic(OIDC_JWKS_FILE, ['fetched_at' => time(), 'keys' => $decoded['keys']]);
    } catch (Throwable $error) {
        error_log('Help OIDC JWKS cache failed: ' . $error->getMessage());
    }
    return $decoded['keys'];
}

function derLength(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 0xFF) . $bytes;
        $length >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function derSequence(string $contents): string
{
    return "\x30" . derLength(strlen($contents)) . $contents;
}

function derInteger(string $bytes): string
{
    $bytes = ltrim($bytes, "\x00");
    if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
        $bytes = "\x00" . $bytes;
    }
    return "\x02" . derLength(strlen($bytes)) . $bytes;
}

function oidcJwkToPem(array $jwk): string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) {
        throw new RuntimeException('Поддерживаются только RSA-ключи OIDC.');
    }
    $modulus = base64UrlDecode($jwk['n']);
    $exponent = base64UrlDecode($jwk['e']);
    if ($modulus === '' || $exponent === '') {
        throw new RuntimeException('Некорректный RSA-ключ OIDC.');
    }
    $rsaPublicKey = derSequence(derInteger($modulus) . derInteger($exponent));
    $algorithm = derSequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
    $subjectPublicKeyInfo = derSequence($algorithm . "\x03" . derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey);
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function oidcVerifyIdToken(string $jwt, array $config, ?string $expectedNonce = null): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new RuntimeException('Некорректный id_token.');
    }
    [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
    $header = json_decode(base64UrlDecode($encodedHeader), true);
    $claims = json_decode(base64UrlDecode($encodedPayload), true);
    $signature = base64UrlDecode($encodedSignature);
    if (!is_array($header) || !is_array($claims) || $signature === '') {
        throw new RuntimeException('Некорректный id_token.');
    }
    $alg = (string) ($header['alg'] ?? '');
    $algorithms = ['RS256' => OPENSSL_ALGO_SHA256, 'RS384' => OPENSSL_ALGO_SHA384, 'RS512' => OPENSSL_ALGO_SHA512];
    if (!isset($algorithms[$alg])) {
        throw new RuntimeException('Неподдерживаемый алгоритм подписи id_token.');
    }
    $keys = oidcFetchJwks($config);
    $key = null;
    foreach ($keys as $candidate) {
        if (is_array($candidate) && isset($candidate['kid'], $header['kid']) && hash_equals((string) $candidate['kid'], (string) $header['kid'])) {
            $key = $candidate;
            break;
        }
    }
    if ($key === null) {
        $keys = oidcFetchJwks($config, true);
        foreach ($keys as $candidate) {
            if (is_array($candidate) && isset($candidate['kid'], $header['kid']) && hash_equals((string) $candidate['kid'], (string) $header['kid'])) {
                $key = $candidate;
                break;
            }
        }
    }
    if ($key === null && count($keys) === 1 && is_array($keys[0])) {
        $key = $keys[0];
    }
    if ($key === null) {
        throw new RuntimeException('Ключ подписи id_token не найден.');
    }
    $verified = openssl_verify($encodedHeader . '.' . $encodedPayload, $signature, oidcJwkToPem($key), $algorithms[$alg]);
    if ($verified !== 1) {
        throw new RuntimeException('Подпись id_token не подтверждена.');
    }
    $issuer = rtrim((string) $config['issuer'], '/');
    if (rtrim((string) ($claims['iss'] ?? ''), '/') !== $issuer) {
        throw new RuntimeException('Издатель id_token не совпадает.');
    }
    $aud = $claims['aud'] ?? '';
    $audiences = is_array($aud) ? $aud : [$aud];
    if (!in_array((string) $config['client_id'], array_map('strval', $audiences), true)) {
        throw new RuntimeException('Получатель id_token не совпадает.');
    }
    $now = time();
    if ((int) ($claims['exp'] ?? 0) <= $now - 60) {
        throw new RuntimeException('Срок действия id_token истёк.');
    }
    if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + 60) {
        throw new RuntimeException('id_token ещё не действует.');
    }
    if ($expectedNonce !== null && !hash_equals($expectedNonce, (string) ($claims['nonce'] ?? ''))) {
        throw new RuntimeException('Nonce id_token не совпадает.');
    }
    return $claims;
}

function oidcTokenRequest(array $config, string $code, string $verifier): array
{
    $body = http_build_query([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => oidcRedirectUri($config),
        'client_id' => (string) $config['client_id'],
        'client_secret' => (string) ($config['client_secret'] ?? ''),
        'code_verifier' => $verifier,
    ], '', '&', PHP_QUERY_RFC3986);
    $response = oidcHttp((string) $config['token_endpoint'], [
        'method' => 'POST',
        'headers' => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        'body' => $body,
    ]);
    $decoded = json_decode($response['body'], true);
    if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($decoded) || !is_string($decoded['id_token'] ?? null)) {
        throw new RuntimeException('Сервер OIDC не выдал id_token.');
    }
    return $decoded;
}

function externalIdentityProvision(string $username, string $email, string $roleDefault, array $adminUsers, string $source, string $subject = ''): array
{
    $username = trim($username);
    if (preg_match('/^[\p{L}\p{N}._-]{3,32}$/u', $username) !== 1) {
        $username = 'user-' . substr(hash('sha256', $subject !== '' ? $subject : $email), 0, 10);
    }
    $email = trim($email);
    $role = in_array($username, $adminUsers, true) ? 'admin' : $roleDefault;
    $found = null;
    updateUsers(static function (array $users) use ($username, $email, $role, $source, $subject, $adminUsers, &$found): array {
        foreach ($users as &$candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $sameName = isset($candidate['username']) && strcasecmp((string) $candidate['username'], $username) === 0;
            $sameEmail = $email !== '' && strcasecmp((string) ($candidate['email'] ?? ''), $email) === 0;
            $sameSub = $subject !== '' && isset($candidate['oidc_sub']) && hash_equals((string) $candidate['oidc_sub'], $subject);
            if ($sameSub || $sameName || $sameEmail) {
                if ($email !== '') {
                    $candidate['email'] = $email;
                }
                if ($source === 'oidc' && $subject !== '') {
                    $candidate['oidc_sub'] = $subject;
                }
                if (in_array((string) $candidate['username'], $adminUsers, true)) {
                    $candidate['role'] = 'admin';
                }
                $candidate['auth_source'] = $source;
                $found = $candidate;
                break;
            }
        }
        unset($candidate);
        if ($found !== null) {
            return $users;
        }
        $record = [
            'username' => $username,
            'password_hash' => password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            'role' => $role,
            'email' => $email,
            'auth_source' => $source,
            'session_version' => 0,
        ];
        if ($source === 'oidc' && $subject !== '') {
            $record['oidc_sub'] = $subject;
        }
        $users[] = $record;
        $found = $record;
        return $users;
    });
    return $found ?? [];
}

function ldapAuthenticate(string $username, string $password): ?array
{
    $config = ldapConfig();
    if ($config === null || $password === '' || !function_exists('ldap_connect')) {
        return null;
    }
    $connection = @ldap_connect((string) $config['host'], (int) $config['port']);
    if ($connection === false) {
        return null;
    }
    @ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
    @ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
    if ($config['starttls'] && !@ldap_start_tls($connection)) {
        @ldap_unbind($connection);
        return null;
    }
    try {
        $bindDn = (string) $config['bind_dn'];
        if ($bindDn !== '') {
            if (!@ldap_bind($connection, $bindDn, (string) $config['bind_password'])) {
                return null;
            }
        } else {
            @ldap_bind($connection);
        }
        $escaped = function_exists('ldap_escape') ? ldap_escape($username, '', LDAP_ESCAPE_FILTER) : addcslashes($username, '\\*()' . "\0");
        $filter = str_replace('{username}', $escaped, (string) $config['user_filter']);
        $search = @ldap_search($connection, (string) $config['base_dn'], $filter, ['dn', 'mail', 'displayName', 'cn']);
        if ($search === false) {
            return null;
        }
        $entries = @ldap_get_entries($connection, $search);
        $entry = is_array($entries) && ($entries['count'] ?? 0) > 0 ? $entries[0] : null;
        if (!is_array($entry) || !isset($entry['dn'])) {
            return null;
        }
        if (!@ldap_bind($connection, (string) $entry['dn'], $password)) {
            return null;
        }
        return [
            'dn' => (string) $entry['dn'],
            'email' => (string) ($entry['mail'][0] ?? ''),
            'display_name' => (string) ($entry['displayname'][0] ?? $entry['cn'][0] ?? $username),
        ];
    } finally {
        @ldap_unbind($connection);
    }
}

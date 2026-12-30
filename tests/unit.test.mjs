import crypto from 'node:crypto';
import { spawnSync } from 'node:child_process';
import test from 'node:test';
import assert from 'node:assert/strict';
import { REPO_ROOT, findPhp, phpExtensionArgs } from './lib.mjs';

function phpEval(code) {
  const php = findPhp();
  const result = spawnSync(php, [...phpExtensionArgs(php), '-d', 'display_errors=1', '-r', code], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  });
  assert.equal(result.status, 0, result.stderr || result.stdout);
  return result.stdout.trim();
}

function phpRun(code) {
  const php = findPhp();
  return spawnSync(php, [...phpExtensionArgs(php), '-d', 'display_errors=1', '-r', code], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  });
}

function phpJson(code) {
  const output = phpEval(code);
  return JSON.parse(output);
}

test('Russian search stems unify common word forms', () => {
  const data = phpJson(`
    require 'lib/search.php';
    echo json_encode([
      'parol' => ruStem('пароль'),
      'paroli' => ruStem('пароли'),
      'printer' => ruStem('принтер'),
      'printery' => ruStem('принтеры'),
      'nastroyka' => ruStem('настройка'),
      'nastroyki' => ruStem('настройки'),
      'stems' => searchStems('Настройка рабочей сети и паролей'),
    ], JSON_UNESCAPED_UNICODE);
  `);
  assert.equal(data.parol, data.paroli);
  assert.equal(data.printer, data.printery);
  assert.equal(data.nastroyka, data.nastroyki);
  assert.ok(data.stems.includes(data.parol));
  assert.ok(data.stems.includes(data.nastroyka));
});

test('TOTP implementation matches RFC 6238 test vector and verifies codes', () => {
  const data = phpJson(`
    require 'lib/security.php';
    $secret = base32Encode('12345678901234567890');
    $code8 = totpCode($secret, 59, 30, 8);
    $code6 = totpCode($secret, 1700000000);
    echo json_encode([
      'secret' => $secret,
      'code8' => $code8,
      'verify' => verifyTotp($secret, $code6, 1, 1700000000),
      'reject' => verifyTotp($secret, '000000', 0, 1700000000),
      'roundtrip' => base32Decode($secret),
    ]);
  `);
  assert.equal(data.secret, 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
  assert.equal(data.code8, '94287082');
  assert.equal(data.verify, true);
  assert.equal(data.reject, false);
  assert.equal(data.roundtrip, '12345678901234567890');
});

test('CSV encoder quotes separators, quotes and newlines', () => {
  const csv = phpEval(`
    require 'lib/security.php';
    echo csvEncode(['actor', 'details'], [['админ', 'строка; с "кавычками"']]);
  `);
  assert.match(csv, /^actor;details/);
  assert.match(csv, /"строка; с ""кавычками"""/);
});

test('security helpers expose required headers and safe backup paths', () => {
  const data = phpJson(`
    require 'lib/security.php';
    require 'lib/backup.php';
    echo json_encode([
      'headers' => securityHeaders(),
      'good' => backupIsValidRelativePath('articles/demo/article.md'),
      'dotdot' => backupIsValidRelativePath('articles/../users.json'),
      'absolute' => backupIsValidRelativePath('/etc/passwd'),
      'windows' => backupIsValidRelativePath('C:\\\\temp\\\\file'),
    ]);
  `);
  assert.equal(data.headers['X-Frame-Options'], 'SAMEORIGIN');
  assert.equal(data.headers['X-Content-Type-Options'], 'nosniff');
  assert.ok(data.headers['Referrer-Policy']);
  assert.ok(data.headers['Permissions-Policy']);
  assert.equal(data.good, true);
  assert.equal(data.dotdot, false);
  assert.equal(data.absolute, false);
  assert.equal(data.windows, false);
});

test('heavy images get a WebP thumbnail when GD is available', (t) => {
  const data = phpJson(`
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
      echo json_encode(['skip' => true]);
      exit;
    }
    require 'lib/files.php';
    $base = sys_get_temp_dir() . '/help-thumb-' . bin2hex(random_bytes(4));
    $source = $base . '.png';
    $target = $source . '.thumb.webp';
    $image = imagecreatetruecolor(900, 300);
    imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
    imagepng($image, $source);
    unset($image);
    $created = generateImageThumbnail($source, $target, 640);
    $info = $created ? getimagesize($target) : false;
    $exists = is_file($target);
    removeImageThumbnails($source);
    $removed = !file_exists($target);
    @unlink($source);
    echo json_encode([
      'skip' => false,
      'created' => $created,
      'exists' => $exists,
      'removed' => $removed,
      'width' => (int) ($info[0] ?? 0),
      'mime' => (string) ($info['mime'] ?? ''),
    ]);
  `);
  if (data.skip) {
    t.skip('GD extension with WebP support is not available');
    return;
  }
  assert.equal(data.created, true);
  assert.equal(data.exists, true);
  assert.equal(data.removed, true);
  assert.equal(data.width, 640);
  assert.equal(data.mime, 'image/webp');
});

test('external URL guard blocks local, private and malformed addresses', () => {
  const data = phpJson(`
    require 'lib/import.php';
    require 'lib/extensions.php';
    $probe = httpProbeUrl('http://127.0.0.1:8080/secret');
    echo json_encode([
      'public' => remoteUrlIsPublic('https://example.com/page'),
      'local' => remoteUrlIsPublic('http://localhost/'),
      'loopback' => remoteUrlIsPublic('http://127.0.0.1/'),
      'private' => remoteUrlIsPublic('http://192.168.1.10/'),
      'metadata' => remoteUrlIsPublic('http://169.254.169.254/latest/meta-data/'),
      'userinfo' => remoteUrlIsPublic('https://user:pass@example.com/'),
      'ftp' => remoteUrlIsPublic('ftp://example.com/'),
      'probe_ok' => $probe['ok'],
      'probe_status' => $probe['status'],
      'probe_note' => str_contains($probe['note'], 'не проверяется'),
    ]);
  `);
  assert.equal(data.public, true);
  assert.equal(data.local, false);
  assert.equal(data.loopback, false);
  assert.equal(data.private, false);
  assert.equal(data.metadata, false);
  assert.equal(data.userinfo, false);
  assert.equal(data.ftp, false);
  assert.equal(data.probe_ok, false);
  assert.equal(data.probe_status, 0);
  assert.equal(data.probe_note, true);
});

test('OIDC id_token verification checks signature, claims and nonce', (t) => {
  if (!phpJson(`echo json_encode(['openssl' => extension_loaded('openssl')]);`).openssl) {
    t.skip('OpenSSL extension is not available');
    return;
  }
  const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  const pem = privateKey.export({ type: 'pkcs8', format: 'pem' }).replace(/\r/g, '').trim().split('\n').join('\\n');
  const publicJwk = JSON.stringify({ ...publicKey.export({ format: 'jwk' }), kid: 'unit-key', alg: 'RS256', use: 'sig' });
  const result = phpRun(`
    require 'lib/security.php';
    require 'lib/oidc.php';
    $temp = sys_get_temp_dir() . '/help-oidc-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('OIDC_JWKS_FILE', $temp . '/jwks.json');
    $key = openssl_pkey_get_private("${pem}");
    $b64 = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $jwk = json_decode('${publicJwk}', true);
    file_put_contents(OIDC_JWKS_FILE, json_encode(['fetched_at' => time(), 'keys' => [$jwk]]));
    $config = ['issuer' => 'https://id.example.com', 'client_id' => 'help', 'jwks_uri' => 'https://id.example.com/jwks'];
    $sign = static function (array $claims, array $header = ['alg' => 'RS256', 'kid' => 'unit-key']) use ($key, $b64): string {
      $head = $b64(json_encode($header));
      $body = $b64(json_encode($claims));
      openssl_sign($head . '.' . $body, $signature, $key, OPENSSL_ALGO_SHA256);
      return $head . '.' . $body . '.' . $b64($signature);
    };
    $claims = ['iss' => 'https://id.example.com', 'aud' => 'help', 'sub' => 'u1', 'nonce' => 'n1', 'exp' => time() + 120, 'preferred_username' => 'unit-user'];
    $valid = oidcVerifyIdToken($sign($claims), $config, 'n1');
    $errors = [];
    foreach ([
      'nonce' => $sign($claims),
      'audience' => $sign(['aud' => 'other'] + $claims),
      'issuer' => $sign(['iss' => 'https://evil.example.com'] + $claims),
      'expired' => $sign(['exp' => time() - 300] + $claims),
    ] as $label => $token) {
      try {
        oidcVerifyIdToken($token, $config, $label === 'nonce' ? 'wrong' : 'n1');
      } catch (RuntimeException $error) {
        $errors[$label] = $error->getMessage();
      }
    }
    $forged = $sign($claims);
    $parts = explode('.', $forged);
    $parts[1] = $b64(json_encode(['preferred_username' => 'admin'] + $claims));
    try {
      oidcVerifyIdToken(implode('.', $parts), $config, 'n1');
    } catch (RuntimeException $error) {
      $errors['signature'] = $error->getMessage();
    }
    echo json_encode(['sub' => $valid['sub'], 'errors' => array_keys($errors)], JSON_UNESCAPED_UNICODE);
    array_map('unlink', glob($temp . '/*') ?: []);
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.sub, 'u1');
  assert.deepEqual(data.errors.sort(), ['audience', 'expired', 'issuer', 'nonce', 'signature']);
});

test('external identity provisioning assigns roles and reuses existing accounts', () => {
  const result = phpRun(`
    $temp = sys_get_temp_dir() . '/help-provision-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('DATA_DIR', $temp);
    define('USERS_FILE', $temp . '/users.json');
    require 'lib/auth.php';
    require 'lib/oidc.php';
    $first = externalIdentityProvision('oidc-admin', 'a@example.com', 'editor', ['oidc-admin'], 'oidc', 'sub-1');
    $regular = externalIdentityProvision('regular', 'r@example.com', 'editor', ['oidc-admin'], 'oidc', 'sub-2');
    $again = externalIdentityProvision('oidc-admin', 'new@example.com', 'editor', ['oidc-admin'], 'oidc', 'sub-1');
    $same = externalIdentityProvision('someone-else', 'new@example.com', 'editor', [], 'oidc', 'sub-9');
    echo json_encode([
      'first_role' => $first['role'],
      'first_source' => $first['auth_source'],
      'first_sub' => $first['oidc_sub'],
      'regular_role' => $regular['role'],
      'again_name' => $again['username'],
      'again_email' => $again['email'],
      'same_name' => $same['username'],
      'count' => count(readUsers()),
    ]);
    @unlink(USERS_FILE);
    @unlink($temp . '/users.lock');
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.first_role, 'admin');
  assert.equal(data.first_source, 'oidc');
  assert.equal(data.first_sub, 'sub-1');
  assert.equal(data.regular_role, 'editor');
  assert.equal(data.again_name, 'oidc-admin');
  assert.equal(data.again_email, 'new@example.com');
  assert.equal(data.same_name, 'oidc-admin');
  assert.equal(data.count, 2);
});

test('WebAuthn helpers decode CBOR and verify ES256 signatures', () => {
  const { publicKey, privateKey } = crypto.generateKeyPairSync('ec', { namedCurve: 'P-256' });
  const jwk = publicKey.export({ format: 'jwk' });
  const payload = 'webauthn-unit-payload';
  const signature = crypto.sign('sha256', Buffer.from(payload), {
    key: privateKey,
    dsaEncoding: 'ieee-p1363',
  });
  const result = phpRun(`
    require 'lib/oidc.php';
    require 'lib/webauthn.php';
    $cose = [
      1 => 2,
      3 => -7,
      -1 => 1,
      -2 => base64_decode('${jwk.x.replace(/-/g, '+').replace(/_/g, '/')}='),
      -3 => base64_decode('${jwk.y.replace(/-/g, '+').replace(/_/g, '/')}='),
    ];
    $parsed = webauthnCoseToPem($cose);
    $signature = base64_decode('${signature.toString('base64')}');
    $cbor = cborDecode(hex2bin('a2010203f5'));
    $nested = cborDecode(hex2bin('a1616102'));
    $truncated = false;
    try {
      cborDecode(hex2bin('a201'));
    } catch (Throwable $error) {
      $truncated = true;
    }
    echo json_encode([
      'alg' => $parsed['alg'],
      'pem' => str_starts_with($parsed['pem'], '-----BEGIN PUBLIC KEY-----'),
      'ok' => webauthnVerifySignature($parsed['pem'], $parsed['alg'], '${payload}', $signature),
      'tampered' => webauthnVerifySignature($parsed['pem'], $parsed['alg'], 'tampered', $signature),
      'cbor' => ($cbor[1] ?? null) === 2 && ($cbor[3] ?? null) === true,
      'nested' => ($nested['a'] ?? null) === 2,
      'truncated' => $truncated,
    ]);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.alg, -7);
  assert.equal(data.pem, true);
  assert.equal(data.ok, true);
  assert.equal(data.tampered, false);
  assert.equal(data.cbor, true);
  assert.equal(data.nested, true);
  assert.equal(data.truncated, true);
});

test('OIDC id_token verification rejects wrong nonce, expired tokens and unknown issuers', () => {
  const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  const jwk = { ...publicKey.export({ format: 'jwk' }), kid: 'unit-key', alg: 'RS256', use: 'sig' };
  const b64url = (value) => Buffer.from(value).toString('base64url');
  const now = Math.floor(Date.now() / 1000);
  const makeToken = (claims, header = { alg: 'RS256', typ: 'JWT', kid: 'unit-key' }) => {
    const head = b64url(JSON.stringify(header));
    const body = b64url(JSON.stringify(claims));
    const signature = crypto.sign('RSA-SHA256', Buffer.from(`${head}.${body}`), privateKey).toString('base64url');
    return `${head}.${body}.${signature}`;
  };
  const base = {
    iss: 'https://issuer.example',
    aud: 'client-id',
    sub: 'subject-1',
    exp: now + 600,
    iat: now,
    nonce: 'expected-nonce',
  };
  const tokens = {
    valid: makeToken(base),
    wrongNonce: makeToken({ ...base, nonce: 'other-nonce' }),
    expired: makeToken({ ...base, exp: now - 300 }),
    wrongAud: makeToken({ ...base, aud: 'someone-else' }),
    wrongIss: makeToken({ ...base, iss: 'https://evil.example' }),
    notBefore: makeToken({ ...base, nbf: now + 600 }),
    algNone: makeToken(base, { alg: 'none', typ: 'JWT', kid: 'unit-key' }),
  };
  const result = phpRun(`
    require 'lib/helpers.php';
    require 'lib/security.php';
    require 'lib/oidc.php';
    $temp = sys_get_temp_dir() . '/help-oidc-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('OIDC_JWKS_FILE', $temp . '/oidc-jwks.json');
    writeJsonAtomic(OIDC_JWKS_FILE, ['fetched_at' => time(), 'keys' => [json_decode('${JSON.stringify(jwk)}', true)]]);
    $config = [
      'issuer' => 'https://issuer.example',
      'client_id' => 'client-id',
      'jwks_uri' => 'https://issuer.example/jwks',
    ];
    $tokens = json_decode('${JSON.stringify(tokens)}', true);
    $probe = function (string $jwt) use ($config): bool {
      try {
        oidcVerifyIdToken($jwt, $config, 'expected-nonce');
        return true;
      } catch (Throwable $error) {
        return false;
      }
    };
    $valid = oidcVerifyIdToken($tokens['valid'], $config, 'expected-nonce');
    echo json_encode([
      'sub' => $valid['sub'] ?? '',
      'wrongNonce' => $probe($tokens['wrongNonce']),
      'expired' => $probe($tokens['expired']),
      'wrongAud' => $probe($tokens['wrongAud']),
      'wrongIss' => $probe($tokens['wrongIss']),
      'notBefore' => $probe($tokens['notBefore']),
      'algNone' => $probe($tokens['algNone']),
    ]);
    @unlink(OIDC_JWKS_FILE);
    @unlink($temp . '/oidc-jwks.json.lock');
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.sub, 'subject-1');
  assert.equal(data.wrongNonce, false);
  assert.equal(data.expired, false);
  assert.equal(data.wrongAud, false);
  assert.equal(data.wrongIss, false);
  assert.equal(data.notBefore, false);
  assert.equal(data.algNone, false);
});

test('LDAP configuration normalizes defaults and never authenticates an empty password', () => {
  const result = phpRun(`
    require 'lib/security.php';
    require 'lib/oidc.php';
    $temp = sys_get_temp_dir() . '/help-ldap-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('LDAP_CONFIG_FILE', $temp . '/ldap.json');
    $missing = ldapConfig();
    file_put_contents(LDAP_CONFIG_FILE, json_encode(['enabled' => false, 'host' => 'ldap.example.test']));
    $disabled = ldapConfig();
    file_put_contents(LDAP_CONFIG_FILE, json_encode([
      'enabled' => true,
      'host' => 'ldap.example.test',
      'port' => '636',
      'starttls' => 1,
      'base_dn' => 'dc=example,dc=test',
      'default_role' => 'admin',
      'admin_users' => ['boss'],
    ]));
    $config = ldapConfig();
    echo json_encode([
      'missing' => $missing === null,
      'disabled' => $disabled === null,
      'port' => $config['port'] ?? 0,
      'starttls' => $config['starttls'] ?? false,
      'filter' => $config['user_filter'] ?? '',
      'role' => $config['default_role'] ?? '',
      'admins' => $config['admin_users'] ?? [],
      'empty_password' => ldapAuthenticate('user', '') === null,
    ]);
    @unlink(LDAP_CONFIG_FILE);
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.missing, true);
  assert.equal(data.disabled, true);
  assert.equal(data.port, 636);
  assert.equal(data.starttls, true);
  assert.equal(data.filter, '(uid={username})');
  assert.equal(data.role, 'admin');
  assert.deepEqual(data.admins, ['boss']);
  assert.equal(data.empty_password, true);
});

test('rate limit buckets block after the threshold, stay isolated and can be cleared', () => {
  const result = phpRun(`
    $temp = sys_get_temp_dir() . '/help-rate-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('RATE_LIMIT_FILE', $temp . '/rate-limit.json');
    require 'lib/security.php';
    require 'lib/helpers.php';
    require 'lib/extensions.php';
    require 'lib/auth.php';
    $first = rateLimitRegister('bucket-a', 3, 60);
    $second = rateLimitRegister('bucket-a', 3, 60);
    $third = rateLimitRegister('bucket-a', 3, 60);
    $blocked = rateLimitBlockedSeconds('bucket-a', 3, 60);
    $other = rateLimitBlockedSeconds('bucket-b', 3, 60);
    rateLimitClear('bucket-a');
    $cleared = rateLimitBlockedSeconds('bucket-a', 3, 60);
    echo json_encode([
      'first' => $first,
      'second' => $second,
      'blocked' => $blocked > 0,
      'third' => $third > 0,
      'other' => $other,
      'cleared' => $cleared,
    ]);
    @unlink(RATE_LIMIT_FILE);
    @unlink(RATE_LIMIT_FILE . '.lock');
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.first, 0);
  assert.equal(data.second, 0);
  assert.equal(data.blocked, true);
  assert.equal(data.third, true);
  assert.equal(data.other, 0);
  assert.equal(data.cleared, 0);
});

test('audit log HMAC chain detects tampering and broken links', () => {
  const result = phpRun(`
    $temp = sys_get_temp_dir() . '/help-audit-test-' . bin2hex(random_bytes(4));
    @mkdir($temp, 0700, true);
    define('AUDIT_FILE', $temp . '/audit.jsonl');
    define('AUDIT_KEY_FILE', $temp . '/audit.key');
    require 'lib/helpers.php';
    require 'lib/security.php';
    require 'lib/logs.php';
    $key = 'unit-audit-key';
    $first = ['at' => '2026-01-01T10:00:00+00:00', 'actor' => 'admin', 'action' => 'first', 'details' => 'one'];
    $first['prev'] = 'genesis';
    $first['mac'] = auditEntryMac($first, $key);
    $second = ['at' => '2026-01-01T10:01:00+00:00', 'actor' => 'admin', 'action' => 'second', 'details' => 'two'];
    $second['prev'] = $first['mac'];
    $second['mac'] = auditEntryMac($second, $key);
    $valid = verifyAuditChain([$first, $second], $key);
    $tampered = $second;
    $tampered['details'] = 'changed';
    $badMac = verifyAuditChain([$first, $tampered], $key);
    $replaced = $second;
    $replaced['prev'] = 'other-mac';
    $replaced['mac'] = auditEntryMac($replaced, $key);
    $badChain = verifyAuditChain([$first, $replaced], $key);
    $legacy = verifyAuditChain([['at' => '2025-01-01T00:00:00+00:00', 'action' => 'old'], $first], $key);
    $noKey = verifyAuditChain([$first, $second], '');
    echo json_encode([
      'valid' => $valid,
      'badMac' => $badMac,
      'badChain' => $badChain,
      'legacy' => $legacy,
      'noKey' => $noKey,
    ]);
    @rmdir($temp);
  `);
  assert.equal(result.status, 0, result.stderr || result.stdout);
  const data = JSON.parse(result.stdout);
  assert.equal(data.valid.ok, true);
  assert.equal(data.valid.checked, 2);
  assert.equal(data.badMac.ok, false);
  assert.equal(data.badChain.ok, false);
  assert.equal(data.legacy.ok, true);
  assert.equal(data.noKey.ok, false);
});

test('theme contrast checks pass WCAG for both light and dark palettes', () => {
  const checks = phpJson(`
    require 'lib/security.php';
    echo json_encode(themeContrastChecks(), JSON_UNESCAPED_UNICODE);
  `);
  assert.ok(checks.length >= 10);
  for (const check of checks) {
    assert.equal(check.ok, true, `${check.theme} ${check.pair}: ${check.ratio}`);
  }
  assert.ok(checks.some((check) => check.theme === 'dark' && check.pair.includes('ink')));
});

test('demo page matches data/articles', () => {
  const php = findPhp();
  const result = spawnSync(php, ['tools/sync-docs.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stdout);
  assert.match(result.stdout, /расхождений нет/i);
});

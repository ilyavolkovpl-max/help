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

test('demo page matches data/articles', () => {
  const php = findPhp();
  const result = spawnSync(php, ['tools/sync-docs.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stdout);
  assert.match(result.stdout, /расхождений нет/i);
});

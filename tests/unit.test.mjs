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

test('demo page matches data/articles', () => {
  const php = findPhp();
  const result = spawnSync(php, ['tools/sync-docs.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stdout);
  assert.match(result.stdout, /расхождений нет/i);
});

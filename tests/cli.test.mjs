import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import test from 'node:test';
import assert from 'node:assert/strict';
import { copyProject, findPhp, makeWorkdir, phpExtensionArgs, cleanupWorkdir } from './lib.mjs';

const php = findPhp();
const extArgs = phpExtensionArgs(php);
const BACKUP_KEY = 'cli-test-backup-key';

function runPhp(workdir, script, args = [], extraEnv = {}) {
  const env = { ...process.env, ...extraEnv };
  if (!('HELP_BACKUP_KEY' in extraEnv)) delete env.HELP_BACKUP_KEY;
  return spawnSync(php, [...extArgs, path.join(workdir, 'tools', script), ...args], {
    cwd: workdir,
    encoding: 'utf8',
    env,
  });
}

function listBackupFiles(backupDir) {
  if (!fs.existsSync(backupDir)) return [];
  return fs.readdirSync(backupDir).filter((name) => /^backup-.*\.zip(\.enc)?$/.test(name)).sort();
}

function makeProject(t) {
  const workdir = makeWorkdir('help-cli-');
  copyProject(workdir);
  t.after(() => cleanupWorkdir(workdir));
  return workdir;
}

test('check-data migrates a fresh data copy and reports a healthy state', (t) => {
  const workdir = makeProject(t);
  const dataDir = path.join(workdir, 'data');
  // The copied data directory may contain runtime files left by local runs;
  // start from the legacy layout (no schema, index or snippets) for this test.
  for (const name of ['schema.json', 'schema.json.lock', 'search-index.json', 'search-index.json.lock', 'snippets.json']) {
    fs.rmSync(path.join(dataDir, name), { force: true });
  }
  assert.equal(fs.existsSync(path.join(dataDir, 'schema.json')), false);
  assert.equal(fs.existsSync(path.join(dataDir, 'search-index.json')), false);
  const result = runPhp(workdir, 'check-data.php', ['--json']);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  const report = JSON.parse(result.stdout);
  assert.equal(report.ok, true);
  assert.deepEqual(report.issues, []);
  assert.equal(report.pages, 6);
  assert.equal(report.indexed, 6);
  assert.equal(report.schema, 2);
  assert.equal(JSON.parse(fs.readFileSync(path.join(dataDir, 'schema.json'), 'utf8')).version, 2);
  assert.equal(fs.existsSync(path.join(dataDir, 'snippets.json')), true);
  const meta = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8'));
  for (const entry of Object.values(meta.pages)) {
    assert.ok(['article', 'instruction', 'faq', 'checklist', 'policy'].includes(entry.type), `unexpected type ${entry.type}`);
    assert.ok(Array.isArray(entry.tags));
  }
  assert.equal(meta.pages['dostup-k-pochte'].type, 'instruction');
  assert.ok(meta.pages['dostup-k-pochte'].tags.includes('почта'));
  const again = runPhp(workdir, 'check-data.php');
  assert.equal(again.status, 0, again.stdout + again.stderr);
  assert.match(again.stdout, /Данные в порядке/);
});

test('check-data reports broken JSON, stale search index and bad backup checksum', (t) => {
  const workdir = makeProject(t);
  const dataDir = path.join(workdir, 'data');
  assert.equal(runPhp(workdir, 'check-data.php').status, 0);

  fs.writeFileSync(path.join(dataDir, 'snippets.json'), '{broken');
  let result = runPhp(workdir, 'check-data.php', ['--json']);
  assert.equal(result.status, 1);
  let report = JSON.parse(result.stdout);
  assert.ok(report.issues.some((issue) => issue.includes('snippets.json')));
  fs.writeFileSync(path.join(dataDir, 'snippets.json'), '{"snippets":[]}');

  const staleIndex = JSON.parse(fs.readFileSync(path.join(dataDir, 'search-index.json'), 'utf8'));
  staleIndex.pages = staleIndex.pages.slice(0, 4);
  fs.writeFileSync(path.join(dataDir, 'search-index.json'), JSON.stringify(staleIndex));
  result = runPhp(workdir, 'check-data.php', ['--json']);
  assert.equal(result.status, 1);
  report = JSON.parse(result.stdout);
  assert.ok(report.issues.some((issue) => issue.includes('Поисковый индекс устарел')));

  result = runPhp(workdir, 'search-reindex.php');
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /статей 6/);
  assert.equal(runPhp(workdir, 'check-data.php').status, 0);

  const backup = runPhp(workdir, 'backup.php', ['--quiet']);
  assert.equal(backup.status, 0, backup.stderr);
  assert.equal(backup.stdout, '');
  const backupDir = path.join(dataDir, 'backup');
  const [name] = listBackupFiles(backupDir);
  assert.ok(name);
  const sidecar = path.join(backupDir, name + '.sha256');
  assert.equal(fs.readFileSync(sidecar, 'utf8').trim(), crypto.createHash('sha256').update(fs.readFileSync(path.join(backupDir, name))).digest('hex'));
  fs.writeFileSync(sidecar, '0'.repeat(64) + '\n');
  result = runPhp(workdir, 'check-data.php', ['--json']);
  assert.equal(result.status, 1);
  report = JSON.parse(result.stdout);
  assert.ok(report.issues.some((issue) => issue.includes('контрольная сумма')));
});

test('backup CLI rotates copies and encrypts them when the policy is enabled', (t) => {
  const workdir = makeProject(t);
  const dataDir = path.join(workdir, 'data');
  const backupDir = path.join(dataDir, 'backup');
  for (let i = 0; i < 3; i++) {
    const result = runPhp(workdir, 'backup.php', ['--keep=2']);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Создана резервная копия/);
    assert.match(result.stdout, /SHA-256: [0-9a-f]{64}/);
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 1100);
  }
  let files = listBackupFiles(backupDir);
  assert.equal(files.length, 2);
  assert.ok(files.every((name) => name.endsWith('.zip')));
  assert.equal(fs.readdirSync(backupDir).filter((name) => name.endsWith('.sha256')).length, 2);

  // Turn on encryption via site settings: without a key the tool must fail.
  const settingsPath = path.join(dataDir, 'settings.json');
  const settings = JSON.parse(fs.readFileSync(settingsPath, 'utf8'));
  settings.backup_encrypt = true;
  fs.writeFileSync(settingsPath, JSON.stringify(settings, null, 4));
  const noKey = runPhp(workdir, 'backup.php');
  assert.equal(noKey.status, 1);
  assert.match(noKey.stderr, /HELP_BACKUP_KEY/);

  const encrypted = runPhp(workdir, 'backup.php', ['--keep=2'], { HELP_BACKUP_KEY: BACKUP_KEY });
  assert.equal(encrypted.status, 0, encrypted.stderr);
  files = listBackupFiles(backupDir);
  assert.equal(files.length, 2);
  assert.ok(files.some((name) => name.endsWith('.zip.enc')));
  const encName = files.find((name) => name.endsWith('.zip.enc'));
  const encBytes = fs.readFileSync(path.join(backupDir, encName));
  assert.equal(encBytes.subarray(0, 8).toString(), 'HELPENC1');
  assert.equal(encBytes.includes(Buffer.from('PK\x03\x04')), false);
  assert.equal(
    fs.readFileSync(path.join(backupDir, encName + '.sha256'), 'utf8').trim(),
    crypto.createHash('sha256').update(encBytes).digest('hex'),
  );
  assert.equal(runPhp(workdir, 'check-data.php', [], { HELP_BACKUP_KEY: BACKUP_KEY }).status, 0);
});

test('restore-backup CLI restores plain and encrypted archives with safety copies', (t) => {
  const workdir = makeProject(t);
  const dataDir = path.join(workdir, 'data');
  const backupDir = path.join(dataDir, 'backup');
  const settingsPath = path.join(dataDir, 'settings.json');
  const originalSettings = fs.readFileSync(settingsPath, 'utf8');

  // Plain backup.
  let result = runPhp(workdir, 'backup.php', ['--keep=2']);
  assert.equal(result.status, 0, result.stderr);
  const plainFile = listBackupFiles(backupDir).find((name) => name.endsWith('.zip'));
  assert.ok(plainFile);
  fs.writeFileSync(settingsPath, originalSettings.replace('"auto"', '"dark"'));
  result = runPhp(workdir, 'restore-backup.php', [path.join(backupDir, plainFile), '--yes', '--no-safety-copy']);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.match(result.stdout, /Восстановлено файлов/);
  assert.equal(fs.readFileSync(settingsPath, 'utf8'), originalSettings);
  assert.equal(fs.readdirSync(backupDir).some((name) => name.startsWith('before-restore-')), false);

  // Restore with the default safety copy.
  fs.writeFileSync(settingsPath, originalSettings.replace('"auto"', '"light"'));
  result = runPhp(workdir, 'restore-backup.php', [path.join(backupDir, plainFile), '--yes']);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.equal(fs.readFileSync(settingsPath, 'utf8'), originalSettings);
  assert.equal(fs.readdirSync(backupDir).some((name) => name.startsWith('before-restore-')), true);

  // Encrypted backup.
  const settings = JSON.parse(fs.readFileSync(settingsPath, 'utf8'));
  settings.backup_encrypt = true;
  fs.writeFileSync(settingsPath, JSON.stringify(settings, null, 4));
  result = runPhp(workdir, 'backup.php', ['--keep=3'], { HELP_BACKUP_KEY: BACKUP_KEY });
  assert.equal(result.status, 0, result.stderr);
  const encFile = listBackupFiles(backupDir).find((name) => name.endsWith('.zip.enc'));
  assert.ok(encFile);
  const encPath = path.join(backupDir, encFile);
  const settingsWithoutEncrypt = originalSettings;
  fs.writeFileSync(settingsPath, settingsWithoutEncrypt);

  result = runPhp(workdir, 'restore-backup.php', [encPath, '--yes', '--no-safety-copy']);
  assert.equal(result.status, 1);
  assert.match(result.stderr, /HELP_BACKUP_KEY/);

  result = runPhp(workdir, 'restore-backup.php', [encPath, '--yes', '--no-safety-copy'], { HELP_BACKUP_KEY: 'wrong-key' });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Не удалось расшифровать/);
  assert.equal(fs.readFileSync(settingsPath, 'utf8'), settingsWithoutEncrypt);

  result = runPhp(workdir, 'restore-backup.php', [encPath, '--yes', '--no-safety-copy'], { HELP_BACKUP_KEY: BACKUP_KEY });
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.match(result.stdout, /Восстановлено файлов/);
  assert.equal(JSON.parse(fs.readFileSync(settingsPath, 'utf8')).backup_encrypt, true);

  // Tampered checksum blocks restore.
  fs.writeFileSync(encPath + '.sha256', 'f'.repeat(64) + '\n');
  result = runPhp(workdir, 'restore-backup.php', [encPath, '--yes'], { HELP_BACKUP_KEY: BACKUP_KEY });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /Контрольная сумма/);
  assert.equal(runPhp(workdir, 'check-data.php', ['--json'], { HELP_BACKUP_KEY: BACKUP_KEY }).status, 1);
});

test('restore-backup CLI rejects missing archive and accepts piped confirmation', (t) => {
  const workdir = makeProject(t);
  const dataDir = path.join(workdir, 'data');
  const settingsPath = path.join(dataDir, 'settings.json');
  let result = runPhp(workdir, 'restore-backup.php', []);
  assert.equal(result.status, 2);
  result = runPhp(workdir, 'restore-backup.php', ['no-such-file.zip']);
  assert.equal(result.status, 1);
  result = runPhp(workdir, 'backup.php', [], { HELP_BACKUP_KEY: '' });
  assert.equal(result.status, 0, result.stderr);
  const file = listBackupFiles(path.join(dataDir, 'backup')).find((name) => name.endsWith('.zip'));
  result = runPhp(workdir, 'restore-backup.php', [path.join(dataDir, 'backup', file)]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.match(result.stdout, /Отменено/);
  // Piped "y" confirms interactive restore.
  const env = { ...process.env };
  delete env.HELP_BACKUP_KEY;
  const confirmed = spawnSync(php, [...extArgs, path.join(workdir, 'tools', 'restore-backup.php'), path.join(dataDir, 'backup', file), '--no-safety-copy'], {
    cwd: workdir,
    encoding: 'utf8',
    env,
    input: 'y\n',
  });
  assert.equal(confirmed.status, 0, confirmed.stdout + confirmed.stderr);
  assert.match(confirmed.stdout, /Восстановлено файлов/);
});

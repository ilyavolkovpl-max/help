import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import {
  Client, cleanupWorkdir, copyProject, createChecker, formChunk, makeWorkdir, parseForm,
  startServer, stopServer,
} from './lib.mjs';

const workdir = makeWorkdir('help-features-');
const checker = createChecker();
const { check } = checker;
let server;
let exitCode = 0;

function decodeBase32(value) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  const clean = value.toUpperCase().replace(/[^A-Z2-7]/g, '');
  let bits = '';
  for (const char of clean) bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
  const bytes = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(bytes);
}

function totp(secret) {
  const counter = Math.floor(Date.now() / 1000 / 30);
  const buffer = Buffer.alloc(8);
  buffer.writeUInt32BE(counter, 4);
  const hash = crypto.createHmac('sha1', decodeBase32(secret)).update(buffer).digest();
  const offset = hash[hash.length - 1] & 0x0f;
  const binary = ((hash[offset] & 0x7f) << 24)
    | (hash[offset + 1] << 16)
    | (hash[offset + 2] << 8)
    | hash[offset + 3];
  return String(binary % 1_000_000).padStart(6, '0');
}

function listBackups(directory) {
  if (!fs.existsSync(directory)) return [];
  return fs.readdirSync(directory)
    .filter((name) => /^backup-.*\.zip$/.test(name))
    .map((name) => ({ name, mtime: fs.statSync(path.join(directory, name)).mtimeMs }))
    .sort((a, b) => b.mtime - a.mtime);
}

try {
  copyProject(workdir);
  server = await startServer(workdir);
  const { base } = server;
  const dataDir = path.join(workdir, 'data');

  const admin = new Client(base, { name: 'admin' });
  let r = await admin.get('?action=setup');
  const setupForm = parseForm(r.text, '?action=setup');
  r = await admin.post('?action=setup', {
    ...setupForm,
    username: 'feature-admin',
    password: 'FeaturePassword123!',
    password_confirmation: 'FeaturePassword123!',
  });
  check(r.status === 303, 'feature test admin created');

  const anon = new Client(base, { name: 'anon' });

  // Search metadata and theme defaults.
  r = await anon.get('');
  check(r.text.includes('data-search-stems="'), 'catalogue exposes Russian stem metadata for search');
  check(r.text.includes('id="recent-pages"') && r.text.includes('id="recent-page-links"'), 'recently read sidebar container is rendered');
  check(/<meta name="theme-default" content="(auto|light|dark)">/.test(r.text), 'theme default meta tag is rendered');

  // Appearance settings: default theme, IP storage switch and audit retention.
  r = await admin.get('?action=appearance');
  check(r.text.includes('name="default_theme"') && r.text.includes('name="audit_store_ip"') && r.text.includes('name="audit_retention_days"'), 'appearance page contains theme and journal settings');
  let appearance = parseForm(r.text, '?action=save-appearance');
  appearance.default_theme = 'dark';
  appearance.audit_store_ip = '1';
  appearance.audit_retention_days = '30';
  r = await admin.post('?action=save-appearance', appearance);
  check(r.status === 303, 'appearance save redirects');
  r = await anon.get('');
  check(r.text.includes('<meta name="theme-default" content="dark">'), 'saved default theme is applied to pages');
  r = await admin.get('?action=appearance');
  appearance = parseForm(r.text, '?action=save-appearance');
  check(appearance.default_theme === 'dark' && appearance.audit_store_ip === '1' && appearance.audit_retention_days === '30', 'appearance settings persist');
  appearance.default_theme = 'auto';
  delete appearance.audit_store_ip;
  appearance.audit_retention_days = '180';
  r = await admin.post('?action=save-appearance', appearance);
  check(r.status === 303, 'appearance settings restored');

  // Attention center on the admin overview.
  r = await admin.get('?action=admin');
  check(r.status === 200 && r.text.includes('attention-center') && r.text.includes('attention-badge') && r.text.includes('data-attention-badge'), 'admin overview has attention center and badge');
  check(r.text.includes('attention-list'), 'attention center lists actionable items for unviewed demo articles');

  // Statistics and feedback CSV exports.
  r = await admin.get('?action=export-reading-csv');
  check(r.status === 200 && /text\/csv/i.test(r.contentType) && r.text.includes('title;slug;category;views') && r.text.includes('dostup-k-pochte'), 'reading statistics CSV export works');
  check(/attachment/i.test(r.headers.get('content-disposition') || ''), 'CSV export is served as an attachment');
  r = await admin.get('?action=export-feedback-csv');
  check(r.status === 200 && /text\/csv/i.test(r.contentType) && r.text.includes('at;slug;title;helpful'), 'feedback CSV export works');

  // Rename an article: other articles are rewritten and the old URL redirects with 301.
  r = await admin.get('?action=edit&page=kak-oformit-zayavku');
  const renameForm = parseForm(r.text, '?action=save');
  check(Boolean(renameForm), 'editor form for rename is available');
  renameForm.slug = 'kak-oformit-zayavku-new';
  r = await admin.post('?action=save', renameForm);
  check(r.status === 303, 'rename save redirects');
  const oldUrl = await anon.request('?page=kak-oformit-zayavku');
  check(oldUrl.status === 301 && oldUrl.location.includes('page=kak-oformit-zayavku-new'), 'old article slug returns permanent 301 redirect');
  r = await anon.get('?page=kak-oformit-zayavku-new');
  check(r.status === 200 && r.text.includes('Как оформить заявку'), 'renamed article is available on the new slug');
  r = await anon.get('?page=dostup-k-pochte');
  check(r.status === 200 && r.text.includes('?page=kak-oformit-zayavku-new') && !r.text.includes('?page=kak-oformit-zayavku"'), 'internal links in other articles are rewritten after rename');
  const redirects = JSON.parse(fs.readFileSync(path.join(dataDir, 'redirects.json'), 'utf8'));
  check(redirects.redirects['kak-oformit-zayavku'] === 'kak-oformit-zayavku-new', 'redirect map is written to data/redirects.json');
  check(fs.existsSync(path.join(dataDir, 'articles/kak-oformit-zayavku-new/article.md')) && !fs.existsSync(path.join(dataDir, 'articles/kak-oformit-zayavku/article.md')), 'article directory moved to the new slug');
  check(fs.existsSync(path.join(dataDir, 'history/kak-oformit-zayavku-new')), 'article history moved with the renamed article');

  // Server-side backup, download, and restore with a safety copy.
  r = await admin.get('?action=status');
  check(r.text.includes('action="?action=create-backup"') && r.text.includes('action="?action=restore-backup"'), 'status page exposes create and restore backup forms');
  const createForm = parseForm(r.text, '?action=create-backup');
  r = await admin.post('?action=create-backup', createForm);
  check(r.status === 303, 'create backup redirects');
  const backups = listBackups(path.join(dataDir, 'backup'));
  check(backups.length === 1, 'server backup ZIP is created in data/backup');
  r = await admin.get('?action=status');
  check(r.text.includes('action=download-backup') && r.text.includes(backups[0]?.name || ''), 'status page lists the server backup for download');
  r = await admin.get('?action=download-backup&name=' + encodeURIComponent(backups[0].name));
  check(r.status === 200 && /application\/zip/i.test(r.contentType) && r.buffer.subarray(0, 2).toString() === 'PK', 'backup archive download returns a ZIP');
  const badDownload = await admin.get('?action=download-backup&name=../users.json');
  check(badDownload.status === 400, 'backup download rejects unsafe file names');

  const settingsPath = path.join(dataDir, 'settings.json');
  const settingsBefore = fs.readFileSync(settingsPath, 'utf8');
  fs.writeFileSync(settingsPath, settingsBefore.replace('"auto"', '"light"'));
  const restorePage = await admin.get('?action=status');
  const restoreCsrf = (restorePage.text.match(/name="csrf" value="([^"]+)"/) || [])[1];
  const mp = new FormData();
  mp.append('csrf', restoreCsrf);
  mp.append('confirm', '1');
  mp.append('archive', new Blob([r.buffer], { type: 'application/zip' }), backups[0].name);
  let restoreResponse = await admin.request('?action=restore-backup', { method: 'POST', body: mp });
  check(restoreResponse.status === 303, 'restore backup redirects');
  restoreResponse = await admin.get('?action=status');
  check(restoreResponse.status === 200 && /восстановлен/i.test(restoreResponse.text), 'restore flash message is shown');
  check(fs.readFileSync(settingsPath, 'utf8') === settingsBefore, 'restore returns data files to the archived content');
  check(fs.readdirSync(path.join(dataDir, 'backup')).some((name) => name.startsWith('before-restore-')), 'restore creates a safety copy before overwriting data');

  // TOTP 2FA for editors/administrators.
  r = await admin.get('?action=account');
  const secretMatch = r.text.match(/<code class="totp-secret">([^<]+)<\/code>/);
  const secret = secretMatch ? secretMatch[1].replace(/\s+/g, '') : '';
  check(Boolean(secret) && r.text.includes('otpauth://totp/'), 'account page shows TOTP secret and provisioning link');
  let enableForm = parseForm(r.text, '?action=enable-2fa');
  enableForm.code = totp(secret);
  r = await admin.post('?action=enable-2fa', enableForm);
  check(r.status === 303, 'enable 2FA redirects');
  let users = JSON.parse(fs.readFileSync(path.join(dataDir, 'users.json'), 'utf8'));
  let adminRecord = users.users.find((user) => user.username === 'feature-admin');
  check(adminRecord?.totp_enabled === true && adminRecord?.totp_secret === secret, '2FA secret and flag are stored for the account');

  const twoFactorClient = new Client(base, { name: 'two-factor-login' });
  r = await twoFactorClient.get('?action=login');
  const loginForm = parseForm(r.text, '?action=login');
  r = await twoFactorClient.post('?action=login', { ...loginForm, username: 'feature-admin', password: 'FeaturePassword123!' });
  check(r.status === 303 && r.location.includes('action=2fa'), 'password login with 2FA redirects to code form');
  r = await twoFactorClient.get('?action=2fa');
  const codeForm = parseForm(r.text, '?action=2fa');
  check(Boolean(codeForm), '2FA code form is rendered');
  r = await twoFactorClient.post('?action=2fa', { ...codeForm, code: totp(secret) });
  check(r.status === 303, 'valid TOTP code completes login');
  r = await twoFactorClient.get('');
  check(r.status === 200 && r.text.includes('Админка'), 'logged in after 2FA');

  const wrongClient = new Client(base, { name: 'wrong-2fa' });
  r = await wrongClient.get('?action=login');
  const wrongLogin = parseForm(r.text, '?action=login');
  r = await wrongClient.post('?action=login', { ...wrongLogin, username: 'feature-admin', password: 'FeaturePassword123!' });
  r = await wrongClient.get('?action=2fa');
  const wrongForm = parseForm(r.text, '?action=2fa');
  r = await wrongClient.post('?action=2fa', { ...wrongForm, code: '000000' });
  check(r.status === 303 && r.location.includes('action=2fa'), 'wrong TOTP code stays on the 2FA step');
  r = await wrongClient.request('?action=admin');
  check(r.status === 303 && !r.text.includes('Центр внимания') && r.location.includes('action=login'), 'wrong TOTP code does not create an authenticated session');

  r = await admin.get('?action=account');
  let disableForm = parseForm(r.text, '?action=disable-2fa');
  disableForm.current_password = 'FeaturePassword123!';
  disableForm.code = totp(secret);
  r = await admin.post('?action=disable-2fa', disableForm);
  check(r.status === 303, 'disable 2FA redirects');
  users = JSON.parse(fs.readFileSync(path.join(dataDir, 'users.json'), 'utf8'));
  adminRecord = users.users.find((user) => user.username === 'feature-admin');
  check(!adminRecord?.totp_enabled && !adminRecord?.totp_secret, '2FA can be disabled with password and code');

  // Duplicate headings get unique anchors.
  r = await admin.get('?action=edit&page=dostup-k-pochte');
  const dupForm = parseForm(r.text, '?action=save');
  dupForm.content += '\n\n## Повтор\nПервый абзац.\n\n## Повтор\nВторой абзац.\n';
  await admin.post('?action=save', dupForm);
  r = await anon.get('?page=dostup-k-pochte');
  const duplicateAnchors = [...r.text.matchAll(/<a class="heading-anchor" href="#([^"]+)"/g)].map((match) => match[1]);
  check(duplicateAnchors.includes('povtor') && duplicateAnchors.includes('povtor-2'), 'duplicate headings receive unique anchor ids');

  const phpLog = path.join(workdir, 'php-error.log');
  const phpErrors = fs.existsSync(phpLog) ? fs.readFileSync(phpLog, 'utf8').trim() : '';
  check(phpErrors === '', 'PHP error log is empty during feature checks' + (phpErrors ? ': ' + phpErrors.slice(0, 400) : ''));

  if (checker.failures.length > 0) {
    console.error(`\n${checker.failures.length} FAILED, ${checker.passed} passed`);
    exitCode = 1;
  } else {
    console.log(`\nALL ${checker.passed} FEATURE CHECKS PASSED`);
  }
} catch (error) {
  console.error(error);
  exitCode = 1;
} finally {
  stopServer(server?.child);
  cleanupWorkdir(workdir);
}
process.exit(exitCode);

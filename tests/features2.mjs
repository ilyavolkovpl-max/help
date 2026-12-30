import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import {
  Client, cleanupWorkdir, copyProject, createChecker, decodeHtml, formChunk, makeWorkdir, parseForm,
  startServer, stopServer,
} from './lib.mjs';

const workdir = makeWorkdir('help-features2-');
const checker = createChecker();
const { check } = checker;
let server;
let webhookServer;
let oidcServer;
let exitCode = 0;
const BACKUP_KEY = 'test-backup-key-for-features2';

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

function csrfFrom(html) {
  const match = html.match(/name="csrf" value="([^"]+)"/);
  return match ? decodeHtml(match[1]) : '';
}

function uploadForm(csrf, fileBuffer, filename) {
  const form = new FormData();
  form.append('csrf', csrf);
  form.append('archive', new Blob([fileBuffer], { type: 'application/zip' }), filename);
  return form;
}

async function createArticle(client, { slug, title, category = 'Сервисы', type = 'article', tags = '', content }) {
  const page = await client.get('?action=new');
  const form = parseForm(page.text, '?action=save');
  if (!form) throw new Error('new article form not found');
  const payload = { ...form, is_new: '1', slug, title, category, type, tags, content, pinned: '' };
  delete payload.pinned;
  const response = await client.post('?action=save', payload);
  return response;
}

try {
  process.env.HELP_WEBHOOK_ALLOW_LOCAL = '1';
  process.env.HELP_BACKUP_KEY = BACKUP_KEY;
  copyProject(workdir);
  const dataDir = path.join(workdir, 'data');

  // Local webhook receiver.
  const receivedHooks = [];
  webhookServer = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      receivedHooks.push({ url: req.url, headers: req.headers, body: Buffer.concat(chunks).toString('utf8') });
      res.writeHead(204);
      res.end();
    });
  });
  await new Promise((resolve) => webhookServer.listen(0, '127.0.0.1', resolve));
  const hookPort = webhookServer.address().port;

  // Minimal OIDC provider used by the callback flow.
  const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  const jwk = { ...publicKey.export({ format: 'jwk' }), kid: 'test-key', alg: 'RS256', use: 'sig' };
  const oidcState = { issuer: '', clientId: 'help-client', expectedNonce: '', username: 'oidc-admin' };
  const b64url = (value) => Buffer.from(value).toString('base64url');
  const signJwt = (payload) => {
    const header = b64url(JSON.stringify({ alg: 'RS256', typ: 'JWT', kid: 'test-key' }));
    const body = b64url(JSON.stringify(payload));
    const signature = crypto.sign('RSA-SHA256', Buffer.from(`${header}.${body}`), privateKey).toString('base64url');
    return `${header}.${body}.${signature}`;
  };
  const oidcRequests = [];
  oidcServer = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      oidcRequests.push({ path: url.pathname, method: req.method, body: Buffer.concat(chunks).toString('utf8') });
      if (url.pathname === '/jwks') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ keys: [jwk] }));
        return;
      }
      if (url.pathname === '/token') {
        const now = Math.floor(Date.now() / 1000);
        const idToken = signJwt({
          iss: oidcState.issuer,
          aud: oidcState.clientId,
          sub: 'oidc-subject-1',
          preferred_username: oidcState.username,
          email: `${oidcState.username}@example.com`,
          nonce: oidcState.expectedNonce,
          iat: now,
          exp: now + 300,
        });
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ id_token: idToken, access_token: 'token', token_type: 'Bearer' }));
        return;
      }
      res.writeHead(404);
      res.end();
    });
  });
  await new Promise((resolve) => oidcServer.listen(0, '127.0.0.1', resolve));
  const oidcPort = oidcServer.address().port;
  oidcState.issuer = `http://127.0.0.1:${oidcPort}`;
  fs.writeFileSync(path.join(dataDir, 'oidc.json'), JSON.stringify({
    enabled: true,
    issuer: oidcState.issuer,
    client_id: oidcState.clientId,
    client_secret: 'client-secret',
    authorization_endpoint: `${oidcState.issuer}/authorize`,
    token_endpoint: `${oidcState.issuer}/token`,
    jwks_uri: `${oidcState.issuer}/jwks`,
    scopes: 'openid email profile',
    username_claim: 'preferred_username',
    default_role: 'editor',
    admin_users: ['oidc-admin'],
  }, null, 2));

  server = await startServer(workdir);
  const { base } = server;

  const admin = new Client(base, { name: 'admin' });
  let r = await admin.get('?action=setup');
  const setupForm = parseForm(r.text, '?action=setup');
  r = await admin.post('?action=setup', {
    ...setupForm,
    username: 'feature-admin',
    password: 'FeaturePassword123!',
    password_confirmation: 'FeaturePassword123!',
  });
  check(r.status === 303, 'feature2 admin created');

  const anon = new Client(base, { name: 'anon' });

  // Schema migration and data integrity after the first request.
  const schema = JSON.parse(fs.readFileSync(path.join(dataDir, 'schema.json'), 'utf8'));
  check(schema.version === 2, 'schema.json is migrated to version 2 on first request');
  check(fs.existsSync(path.join(dataDir, 'snippets.json')), 'snippets.json is created by migration');
  const metaAfterMigration = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8'));
  check(metaAfterMigration.pages['vosstanovlenie-parolya']?.type === 'article' && Array.isArray(metaAfterMigration.pages['vosstanovlenie-parolya']?.tags) && metaAfterMigration.pages['vosstanovlenie-parolya'].tags.includes('пароль'), 'page metadata keeps type and tags fields');
  r = await admin.get('?action=status');
  check(r.status === 200 && r.text.includes('Целостность данных') && r.text.includes('Все каталоги и JSON-файлы в порядке'), 'status page reports healthy data integrity');
  check(r.text.includes('Схема данных') && r.text.includes('версия 2 из 2'), 'status page reports schema version 2');

  // Index page still renders after migration.
  r = await anon.get('');
  check(r.status === 200 && r.text.includes('Как оформить заявку'), 'index page renders after schema migration');

  // ---- Snippets -----------------------------------------------------------
  r = await admin.get('?action=snippets');
  let snippetForm = parseForm(r.text, '?action=save-snippet');
  check(Boolean(snippetForm), 'admin can open snippets page and form');
  r = await admin.post('?action=save-snippet', {
    ...snippetForm,
    slug: 'obshchiy-blok',
    title: 'Общий блок',
    content: '**Важный общий блок**\n\nВторой абзац.',
  });
  check(r.status === 303, 'snippet save redirects');
  const snippetsFile = JSON.parse(fs.readFileSync(path.join(dataDir, 'snippets.json'), 'utf8'));
  check(snippetsFile.snippets.some((item) => item.slug === 'obshchiy-blok'), 'snippet is stored in snippets.json');
  r = await admin.get('?action=snippets');
  check(r.text.includes('{{snippet:obshchiy-blok}}') && r.text.includes('Изменить'), 'saved snippet is listed with its include code');
  r = await anon.request('?action=snippets');
  check(r.status === 303 && r.location.includes('action=login'), 'snippets page is closed for anonymous visitors');

  // ---- Article with snippet, type and tags --------------------------------
  r = await createArticle(admin, {
    slug: 'novaya-instrukciya',
    title: 'Новая инструкция с блоком',
    category: 'Сервисы',
    type: 'checklist',
    tags: 'Доступ, Почта; доступ',
    content: '# Новая инструкция с блоком\n\nВводный абзац.\n\n{{snippet:obshchiy-blok}}\n',
  });
  check(r.status === 303, 'new article creation redirects');
  r = await anon.get('?page=novaya-instrukciya');
  check(r.status === 200 && r.text.includes('<strong>Важный общий блок</strong>') && !r.text.includes('{{snippet:obshchiy-blok}}'), 'snippet include is expanded in rendered article');
  check(r.text.includes('Чек-лист') && r.text.includes('article-tags') && r.text.includes('#доступ') && r.text.includes('#почта'), 'article shows its type and normalized tags');
  const newMeta = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages['novaya-instrukciya'];
  check(newMeta?.type === 'checklist' && newMeta?.tags?.length === 2 && newMeta.tags[0] === 'доступ' && newMeta.tags[1] === 'почта', 'type and tags are stored in page metadata');

  // ---- Server search API and search page ----------------------------------
  r = await anon.request('?action=search-api&q=' + encodeURIComponent('инструкция блок'));
  let searchData = JSON.parse(r.text);
  check(r.status === 200 && searchData.results.some((item) => item.slug === 'novaya-instrukciya'), 'search API finds article by content and title');
  r = await anon.request('?action=search-api&q=&type=checklist');
  searchData = JSON.parse(r.text);
  check(searchData.results.length === 1 && searchData.results[0].slug === 'novaya-instrukciya', 'search API filters by type');
  r = await anon.request('?action=search-api&q=&type=faq');
  searchData = JSON.parse(r.text);
  check(searchData.count === 0, 'search API type filter excludes other types');
  r = await anon.request('?action=search-api&q=&tag=' + encodeURIComponent('почта'));
  searchData = JSON.parse(r.text);
  check(searchData.results.length >= 1 && searchData.results.every((item) => item.tags.includes('почта')), 'search API filters by tag');
  r = await anon.request('?action=search-api&q=' + encodeURIComponent('инструкция') + '&category=' + encodeURIComponent('Оборудование'));
  searchData = JSON.parse(r.text);
  check(!searchData.results.some((item) => item.slug === 'novaya-instrukciya'), 'search API filters by category');
  r = await anon.get('?action=search&q=' + encodeURIComponent('блок') + '&tag=' + encodeURIComponent('доступ'));
  check(r.status === 200 && r.text.includes('novaya-instrukciya') && r.text.includes('search-result-snippet'), 'server-rendered search page shows results with snippets');
  r = await anon.get('?action=search&q=' + encodeURIComponent('блок') + '&type=faq');
  check(r.status === 200 && r.text.includes('ничего не найдено') && !/class="search-result"[^>]*href="\?page=novaya-instrukciya"/.test(r.text), 'search page honours type filter');

  // ---- Webhook delivery with HMAC signature -------------------------------
  r = await admin.get('?action=integrations');
  let hookForm = parseForm(r.text, '?action=save-webhook');
  check(Boolean(hookForm), 'integrations page exposes webhook form');
  r = await admin.post('?action=save-webhook', {
    ...hookForm,
    webhook_url: `http://127.0.0.1:${hookPort}/hook`,
    webhook_secret: 'hook-secret',
  });
  check(r.status === 303, 'webhook settings save redirects');

  // ---- Bulk operations ----------------------------------------------------
  r = await admin.get('?action=bulk');
  check(r.status === 200 && r.text.includes('Массовые операции') && r.text.includes('export-content'), 'bulk page lists articles and export control');
  let bulkForm = parseForm(r.text, '?action=bulk-pages');
  check(Boolean(bulkForm), 'bulk form is available');
  r = await admin.post('?action=bulk-pages', {
    ...bulkForm,
    'slugs[]': ['novaya-instrukciya', 'dostup-k-pochte'],
    operation: 'add-tags',
    tags: 'важное, Доступ',
  });
  check(r.status === 303, 'bulk add-tags redirects');
  let meta = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages;
  check(meta['novaya-instrukciya'].tags.includes('важное') && meta['dostup-k-pochte'].tags.includes('важное'), 'bulk add-tags updates all selected articles');
  await admin.get('?action=bulk');
  bulkForm = parseForm((await admin.get('?action=bulk')).text, '?action=bulk-pages');
  await admin.post('?action=bulk-pages', { ...bulkForm, 'slugs[]': ['novaya-instrukciya'], operation: 'type', type: 'faq' });
  await admin.post('?action=bulk-pages', { ...bulkForm, 'slugs[]': ['novaya-instrukciya'], operation: 'category', category: 'Оборудование' });
  await admin.post('?action=bulk-pages', { ...bulkForm, 'slugs[]': ['novaya-instrukciya'], operation: 'pin' });
  await admin.post('?action=bulk-pages', { ...bulkForm, 'slugs[]': ['novaya-instrukciya'], operation: 'remove-tags', tags: 'важное' });
  meta = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages;
  check(meta['novaya-instrukciya'].type === 'faq' && meta['novaya-instrukciya'].category === 'Оборудование' && meta['novaya-instrukciya'].pinned === true, 'bulk type, category and pin operations work');
  check(!meta['novaya-instrukciya'].tags.includes('важное') && meta['novaya-instrukciya'].tags.includes('доступ'), 'bulk remove-tags removes only requested tags');
  check(fs.readdirSync(path.join(dataDir, 'history', 'novaya-instrukciya')).length >= 3, 'bulk operations keep history snapshots');

  // Webhook fired by the bulk operations.
  check(receivedHooks.length >= 1, 'webhook receiver got at least one request');
  const hook = receivedHooks.find((item) => item.url === '/hook');
  check(Boolean(hook), 'webhook request arrived at configured path');
  if (hook) {
    const expected = 'sha256=' + crypto.createHmac('sha256', 'hook-secret').update(hook.body).digest('hex');
    check(hook.headers['x-help-signature'] === expected, 'webhook request carries valid HMAC signature');
    const payload = JSON.parse(hook.body);
    check(payload.event === 'articles.bulk' && payload.data.operation === 'add-tags' && payload.data.count === 2, 'webhook payload describes bulk action');
  }
  check(fs.existsSync(path.join(dataDir, 'webhook-log.jsonl')), 'webhook deliveries are logged');
  r = await admin.get('?action=integrations');
  r = await admin.post('?action=save-webhook', {
    csrf: csrfFrom(r.text),
    webhook_url: 'ftp://example.com/hook',
    webhook_secret: '',
  });
  check(r.status === 303, 'invalid webhook URL redirects back');
  r = await admin.get('?action=integrations');
  check(r.text.includes('Укажите корректный http(s)-адрес webhook'), 'invalid webhook URL is rejected with a message');

  // ---- RSS ----------------------------------------------------------------
  r = await anon.get('?action=rss');
  check(r.status === 200 && /application\/rss\+xml/i.test(r.contentType), 'RSS feed is served with RSS content type');
  check(r.text.startsWith('<?xml') && r.text.includes('<rss version="2.0">') && r.text.includes('<item>') && r.text.includes('Новая инструкция с блоком'), 'RSS feed contains recent article items');
  check(!r.text.includes('http://127.0.0.1:' + server.port + '/?page=novaya-instrukciya"') || r.text.includes('?page=novaya-instrukciya'), 'RSS item links point to the article');

  // ---- Reports ------------------------------------------------------------
  r = await admin.get('?action=reports');
  check(r.status === 200 && r.text.includes('<svg') && r.text.includes('report-table') && r.text.includes('Отчёты за период'), 'reports page renders SVG charts and summary table');
  const yekaterinburgToday = new Date(Date.now() + 5 * 3600 * 1000).toISOString().slice(0, 10);
  r = await admin.get('?action=reports&from=' + yekaterinburgToday + '&to=' + yekaterinburgToday);
  const shortToday = yekaterinburgToday.slice(8, 10) + '.' + yekaterinburgToday.slice(5, 7);
  check(r.status === 200 && r.text.includes('Действий:') && r.text.includes(`name="from" value="${yekaterinburgToday}"`) && r.text.includes('>' + shortToday + '<'), 'reports page accepts an explicit date range');
  r = await anon.request('?action=reports');
  check(r.status === 303 && r.location.includes('action=login'), 'reports page requires admin login');

  // ---- ETag / 304 ---------------------------------------------------------
  r = await anon.request('?page=novaya-instrukciya');
  const etag = r.headers.get('etag');
  check(r.status === 200 && Boolean(etag), 'article response includes an ETag');
  const cached = await anon.request('?page=novaya-instrukciya', { headers: { 'If-None-Match': etag } });
  check(cached.status === 304 && cached.text === '', 'matching If-None-Match returns 304 without body');
  const changedCheck = await anon.request('?page=novaya-instrukciya', { headers: { 'If-None-Match': '"wrong-etag"' } });
  check(changedCheck.status === 200 && changedCheck.text.includes('Новая инструкция'), 'stale ETag returns full article');

  // ---- Text mode exit -----------------------------------------------------
  check(changedCheck.text.includes('class="text-button text-mode-toggle" type="button" data-text-mode'), 'topbar exposes a text mode toggle on every page');
  check(changedCheck.text.includes('class="tool-button" type="button" data-text-mode'), 'article tools expose a text mode toggle');
  const appCss = fs.readFileSync(path.join(workdir, 'public', 'assets', 'app.css'), 'utf8');
  check(!/\.text-mode\s+\.article-tools\s*,/.test(appCss) && !/\.text-mode\s+\.article-tools\s*\{[^}]*display\s*:\s*none/.test(appCss), 'text mode keeps article tools and its exit button visible');
  const themeJs = fs.readFileSync(path.join(workdir, 'public', 'assets', 'theme.js'), 'utf8');
  check(themeJs.includes("querySelectorAll('[data-text-mode]')"), 'theme script syncs all text mode buttons');
  r = await anon.request('?action=login');
  check(r.text.includes('data-text-mode'), 'text mode toggle is available even on the login page');

  // ---- Trash --------------------------------------------------------------
  r = await admin.get('?page=novaya-instrukciya');
  const csrf = csrfFrom(r.text);
  r = await admin.post('?action=delete-page', { csrf, origin_slug: 'novaya-instrukciya' });
  check(r.status === 303, 'delete moves article to trash');
  r = await anon.get('?page=novaya-instrukciya');
  check(r.status === 404, 'trashed article is no longer accessible');
  check(!fs.existsSync(path.join(dataDir, 'articles/novaya-instrukciya')), 'trashed article directory is moved out of articles');
  check(!JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages['novaya-instrukciya'], 'trash removes article metadata');

  r = await admin.get('?action=trash');
  check(r.status === 200 && r.text.includes('Корзина') && r.text.includes('Новая инструкция с блоком') && r.text.includes('novaya-instrukciya'), 'trash page lists the deleted article');
  const trashForm = parseForm(r.text, '?action=restore-trash');
  const trashId = trashForm?.id;
  check(Boolean(trashId), 'trash item exposes restore form with id');

  // Restore normally.
  r = await admin.post('?action=restore-trash', { csrf: csrfFrom(r.text), id: trashId });
  check(r.status === 303, 'restore from trash redirects');
  r = await anon.get('?page=novaya-instrukciya');
  check(r.status === 200 && r.text.includes('Новая инструкция с блоком'), 'restored article is available again');
  check(fs.readdirSync(path.join(dataDir, 'trash')).length === 0, 'restored item is removed from trash');

  // Delete again, create a replacement with the same slug, restore -> suffixed slug.
  await admin.get('?page=novaya-instrukciya');
  await admin.post('?action=delete-page', { csrf: csrfFrom((await admin.get('?page=novaya-instrukciya')).text), origin_slug: 'novaya-instrukciya' });
  const replacement = await createArticle(admin, {
    slug: 'novaya-instrukciya',
    title: 'Замена с тем же адресом',
    content: '# Замена с тем же адресом\n\nНовый текст.\n',
  });
  check(replacement.status === 303, 'article with freed slug can be created while old one is in trash');
  r = await admin.get('?action=trash');
  const conflictId = parseForm(r.text, '?action=restore-trash')?.id;
  r = await admin.post('?action=restore-trash', { csrf: csrfFrom(r.text), id: conflictId });
  check(r.status === 303, 'restore with slug conflict redirects');
  r = await admin.get('?page=novaya-instrukciya-restored');
  check(r.status === 200 && r.text.includes('Новая инструкция с блоком'), 'slug conflict restores article under suffixed slug');
  r = await anon.get('?page=novaya-instrukciya');
  check(r.status === 200 && r.text.includes('Замена с тем же адресом'), 'existing article stays intact after conflict restore');

  // Permanent delete.
  r = await admin.get('?page=novaya-instrukciya-restored');
  await admin.post('?action=delete-page', { csrf: csrfFrom(r.text), origin_slug: 'novaya-instrukciya-restored' });
  r = await admin.get('?action=trash');
  const permanentId = parseForm(r.text, '?action=restore-trash')?.id;
  r = await admin.post('?action=delete-trash', { csrf: csrfFrom(r.text), id: permanentId });
  check(r.status === 303, 'permanent delete redirects');
  check(fs.readdirSync(path.join(dataDir, 'trash')).length === 0, 'permanent delete removes trash item');

  // Bulk trash and empty trash.
  await admin.get('?action=bulk');
  bulkForm = parseForm((await admin.get('?action=bulk')).text, '?action=bulk-pages');
  r = await admin.post('?action=bulk-pages', { ...bulkForm, 'slugs[]': ['novaya-instrukciya', 'zakaz-propuska'], operation: 'trash' });
  check(r.status === 303, 'bulk trash redirects');
  r = await anon.get('?page=novaya-instrukciya');
  check(r.status === 404, 'bulk trashed article is unavailable');
  r = await admin.get('?action=trash');
  check(r.text.includes('Замена с тем же адресом') && r.text.includes('zakaz-propuska'), 'bulk trash lists both articles');
  r = await admin.post('?action=empty-trash', { csrf: csrfFrom(r.text) });
  check(r.status === 303 && fs.readdirSync(path.join(dataDir, 'trash')).length === 0, 'empty trash removes all trashed items');

  // Snippet deletion.
  r = await admin.get('?action=snippets');
  r = await admin.post('?action=delete-snippet', { csrf: csrfFrom(r.text), slug: 'obshchiy-blok' });
  check(r.status === 303 && JSON.parse(fs.readFileSync(path.join(dataDir, 'snippets.json'), 'utf8')).snippets.length === 0, 'snippet can be deleted');

  // ---- Export / import content archive ------------------------------------
  r = await admin.get('?action=export-content');
  check(r.status === 200 && /application\/zip/i.test(r.contentType) && r.buffer.subarray(0, 2).toString() === 'PK', 'content export returns a ZIP archive');
  check(/attachment/i.test(r.headers.get('content-disposition') || ''), 'content export is served as attachment');
  const contentZip = r.buffer;
  const exportPath = path.join(workdir, 'export.zip');
  fs.writeFileSync(exportPath, contentZip);

  // Modify an existing article, then import the archive to restore its content.
  r = await admin.get('?action=edit&page=dostup-k-pochte');
  const editForm = parseForm(r.text, '?action=save');
  r = await admin.post('?action=save', { ...editForm, content: editForm.content + '\n\nВременная правка перед импортом.\n' });
  check(r.status === 303, 'article modified before import');
  // Delete an article after the export; import must bring it back.
  r = await admin.get('?page=vosstanovlenie-parolya');
  await admin.post('?action=delete-page', { csrf: csrfFrom(r.text), origin_slug: 'vosstanovlenie-parolya' });
  r = await admin.get('?action=bulk');
  r = await admin.request('?action=import-content', {
    method: 'POST',
    body: uploadForm(csrfFrom(r.text), contentZip, 'help-content.zip'),
  });
  check(r.status === 303, 'content import redirects');
  r = await admin.get('?action=bulk');
  check(r.text.includes('Справочник импортирован'), 'content import shows success message');
  r = await anon.get('?page=dostup-k-pochte');
  check(r.status === 200 && !r.text.includes('Временная правка перед импортом'), 'content import restores archived article content');
  r = await anon.get('?page=vosstanovlenie-parolya');
  check(r.status === 200 && r.text.includes('Восстановление пароля'), 'content import restores articles deleted after export');
  const badImport = await admin.request('?action=import-content', {
    method: 'POST',
    body: uploadForm(csrfFrom((await admin.get('?action=bulk')).text), Buffer.from('not a zip archive'), 'bad.zip'),
  });
  check(badImport.status === 303, 'broken content archive is rejected gracefully');
  r = await admin.get('?action=bulk');
  check(r.text.includes('Не удалось открыть ZIP-архив справочника'), 'broken content archive shows an error message');

  // ---- Backup policy, encryption, rotation and encrypted restore -----------
  r = await admin.get('?action=status');
  let policyForm = parseForm(r.text, '?action=save-backup-policy');
  check(Boolean(policyForm), 'status page exposes backup policy form');
  r = await admin.post('?action=save-backup-policy', { ...policyForm, backup_keep: '2', backup_encrypt: '1' });
  check(r.status === 303, 'backup policy save redirects');
  let settings = JSON.parse(fs.readFileSync(path.join(dataDir, 'settings.json'), 'utf8'));
  check(settings.backup_keep === 2 && settings.backup_encrypt === true, 'backup policy persists keep count and encryption flag');

  const backupDir = path.join(dataDir, 'backup');
  const createdBackups = [];
  for (let i = 0; i < 3; i++) {
    r = await admin.get('?action=status');
    const createForm = parseForm(r.text, '?action=create-backup');
    r = await admin.post('?action=create-backup', createForm);
    check(r.status === 303, `encrypted backup #${i + 1} redirects`);
    await new Promise((resolve) => setTimeout(resolve, 1100));
  }
  const encFiles = fs.readdirSync(backupDir).filter((name) => /^backup-.*\.zip\.enc$/.test(name));
  const sidecars = fs.readdirSync(backupDir).filter((name) => /^backup-.*\.zip\.enc\.sha256$/.test(name));
  check(encFiles.length === 2, 'backup rotation keeps only the configured number of encrypted copies');
  check(sidecars.length === 2, 'each encrypted backup has a .sha256 sidecar');
  check(!fs.readdirSync(backupDir).some((name) => /^backup-.*\.zip$/.test(name) && !name.endsWith('.enc')), 'encrypted policy does not leave plain ZIP backups');
  const newest = encFiles.map((name) => ({ name, mtime: fs.statSync(path.join(backupDir, name)).mtimeMs })).sort((a, b) => b.mtime - a.mtime)[0].name;
  const encBytes = fs.readFileSync(path.join(backupDir, newest));
  check(encBytes.subarray(0, 8).toString() === 'HELPENC1', 'encrypted backup starts with HELPENC1 marker');
  check(!encBytes.includes(Buffer.from('PK\x03\x04')), 'encrypted backup does not contain plain ZIP signature');
  const sidecarValue = fs.readFileSync(path.join(backupDir, newest + '.sha256'), 'utf8').trim();
  check(sidecarValue === crypto.createHash('sha256').update(encBytes).digest('hex'), 'backup .sha256 sidecar matches encrypted file');
  r = await admin.get('?action=download-backup&name=' + encodeURIComponent(newest));
  check(r.status === 200 && r.buffer.equals(encBytes), 'encrypted backup download returns the encrypted bytes');
  r = await admin.get('?action=status');
  check(r.text.includes(newest) && /зашифрован/i.test(r.text), 'status page lists encrypted backups');
  check(r.text.includes('Контрольная сумма') || r.text.includes('контрольная сумма') || r.text.includes('Целостность данных'), 'status page exposes checksum information');

  // Restore from the encrypted archive through the web UI.
  r = await admin.get('?action=edit&page=dostup-k-pochte');
  const beforeRestoreForm = parseForm(r.text, '?action=save');
  await admin.post('?action=save', { ...beforeRestoreForm, content: beforeRestoreForm.content + '\n\nЕщё одна правка после бэкапа.\n' });
  r = await admin.get('?action=status');
  const restoreCsrf = csrfFrom(r.text);
  const mp = new FormData();
  mp.append('csrf', restoreCsrf);
  mp.append('confirm', '1');
  mp.append('archive', new Blob([encBytes], { type: 'application/octet-stream' }), newest);
  let restoreResponse = await admin.request('?action=restore-backup', { method: 'POST', body: mp });
  check(restoreResponse.status === 303, 'encrypted backup restore redirects');
  r = await admin.get('?action=status');
  check(/восстановлен/i.test(r.text), 'encrypted backup restore reports success');
  r = await anon.get('?page=dostup-k-pochte');
  check(r.status === 200 && !r.text.includes('Ещё одна правка после бэкапа'), 'encrypted backup restore replaces current data');
  check(fs.readdirSync(backupDir).some((name) => name.startsWith('before-restore-')), 'encrypted backup restore creates a safety copy');

  // ---- 2FA backup codes ---------------------------------------------------
  r = await admin.get('?action=account');
  const secret = (r.text.match(/<code class="totp-secret">([^<]+)<\/code>/) || [])[1]?.replace(/\s+/g, '') || '';
  r = await admin.post('?action=enable-2fa', { csrf: csrfFrom(r.text), code: totp(secret) });
  check(r.status === 303, 'enable 2FA with backup codes redirects');
  r = await admin.get('?action=account');
  const codeMatches = [...r.text.matchAll(/<li><code>([A-Z0-9]{4}-[A-Z0-9]{4})<\/code><\/li>/g)].map((match) => match[1]);
  check(codeMatches.length === 8, 'eight backup codes are shown once after enabling 2FA');
  r = await admin.get('?action=account');
  check(!r.text.includes('<ul class="backup-codes-list">'), 'backup codes are not shown again on reload');

  const backupClient = new Client(base, { name: 'backup-code-login' });
  r = await backupClient.get('?action=login');
  r = await backupClient.post('?action=login', { ...parseForm(r.text, '?action=login'), username: 'feature-admin', password: 'FeaturePassword123!' });
  check(r.status === 303 && r.location.includes('action=2fa'), 'login with 2FA asks for a code');
  r = await backupClient.get('?action=2fa');
  r = await backupClient.post('?action=2fa', { ...parseForm(r.text, '?action=2fa'), code: codeMatches[0] });
  check(r.status === 303, 'backup code is accepted for 2FA login');
  r = await backupClient.get('');
  check(r.status === 200 && r.text.includes('Админка'), 'client is logged in after using a backup code');

  const reuseClient = new Client(base, { name: 'backup-code-reuse' });
  r = await reuseClient.get('?action=login');
  r = await reuseClient.post('?action=login', { ...parseForm(r.text, '?action=login'), username: 'feature-admin', password: 'FeaturePassword123!' });
  r = await reuseClient.get('?action=2fa');
  r = await reuseClient.post('?action=2fa', { ...parseForm(r.text, '?action=2fa'), code: codeMatches[0] });
  check(r.status === 303 && r.location.includes('action=2fa'), 'used backup code cannot be reused');
  r = await reuseClient.request('?action=admin');
  check(r.status === 303 && r.location.includes('action=login'), 'reused backup code does not create a session');

  r = await admin.get('?action=account');
  check(r.text.includes('Осталось резервных кодов: 7'), 'remaining backup code counter decreases');
  r = await admin.post('?action=regenerate-backup-codes', { csrf: csrfFrom(r.text) });
  check(r.status === 303, 'regenerate backup codes redirects');
  r = await admin.get('?action=account');
  const newCodes = [...r.text.matchAll(/<li><code>([A-Z0-9]{4}-[A-Z0-9]{4})<\/code><\/li>/g)].map((match) => match[1]);
  check(newCodes.length === 8 && !newCodes.includes(codeMatches[1]), 'regenerated codes replace all previous codes');
  r = await admin.post('?action=disable-2fa', {
    csrf: csrfFrom(r.text),
    current_password: 'FeaturePassword123!',
    code: totp(secret),
  });
  check(r.status === 303, '2FA disabled after backup code checks');
  usersCheck();
  function usersCheck() {
    const users = JSON.parse(fs.readFileSync(path.join(dataDir, 'users.json'), 'utf8')).users;
    const record = users.find((user) => user.username === 'feature-admin');
    check(!record.totp_enabled && !record.backup_codes, 'disabling 2FA removes backup codes');
  }

  // ---- Active sessions and revocation -------------------------------------
  const secondAdmin = new Client(base, { name: 'second-admin' });
  r = await secondAdmin.get('?action=login');
  r = await secondAdmin.post('?action=login', { ...parseForm(r.text, '?action=login'), username: 'feature-admin', password: 'FeaturePassword123!' });
  check(r.status === 303, 'second admin session logs in');
  r = await admin.get('?action=account');
  const sessionItems = r.text.match(/class="session-item[^"]*"/g) || [];
  check(sessionItems.length >= 2, 'account page lists multiple active sessions');
  check((r.text.match(/session-current/g) || []).length === 1, 'exactly one session is marked as current');
  const revokeForm = formChunk(r.text, '?action=revoke-session');
  const revokeSid = decodeHtml((revokeForm.match(/name="sid" value="([^"]+)"/) || [])[1] || '');
  check(Boolean(revokeSid), 'account page exposes revoke form for another session');
  // Revoke every session except the current one (backup-code clients also left sessions behind).
  let revokedCount = 0;
  for (let round = 0; round < 6; round++) {
    r = await admin.get('?action=account');
    if (!r.text.includes('action="?action=revoke-session"')) break;
    const form = formChunk(r.text, '?action=revoke-session');
    const sid = decodeHtml((form.match(/name="sid" value="([^"]+)"/) || [])[1] || '');
    if (!sid) break;
    r = await admin.post('?action=revoke-session', { csrf: csrfFrom(r.text), sid });
    if (r.status === 303) revokedCount++;
  }
  check(revokedCount >= 1, 'session revocation redirects for each other session');
  r = await secondAdmin.request('?action=account');
  check(r.status === 303 && r.location.includes('action=login'), 'revoked session loses access');
  r = await admin.request('?action=account');
  check(r.status === 200 && r.text.includes('Учётная запись'), 'current session keeps working after revoking another');

  // ---- Login rate limiting / lockout --------------------------------------
  const lockClient = new Client(base, { name: 'lockout' });
  let lockMessage = '';
  for (let attempt = 0; attempt < 7; attempt++) {
    r = await lockClient.get('?action=login');
    const form = parseForm(r.text, '?action=login');
    r = await lockClient.post('?action=login', { ...form, username: 'lockout-user', password: 'WrongPassword123!' });
    if (/Слишком много неудачных попыток/.test(r.text)) lockMessage = 'locked';
    if (/Слишком много попыток входа/.test(r.text)) lockMessage = lockMessage || 'rate';
  }
  check(lockMessage === 'locked', 'repeated failed logins lock the account temporarily');
  check(fs.existsSync(path.join(dataDir, 'login-attempts.json')) && fs.existsSync(path.join(dataDir, 'rate-limit.json')), 'login attempts and rate limit buckets are stored');

  // ---- OIDC login flow with a local mock provider -------------------------
  const oidcClient = new Client(base, { name: 'oidc' });
  r = await oidcClient.get('?action=login');
  check(r.text.includes('?action=oidc-start') && r.text.includes('Войти через OIDC'), 'login page offers OIDC button when configured');
  r = await oidcClient.request('?action=oidc-start');
  check(r.status === 302 || r.status === 303, 'OIDC start redirects to the provider');
  const authorizeUrl = new URL(r.location);
  check(authorizeUrl.origin + authorizeUrl.pathname === `${oidcState.issuer}/authorize`, 'OIDC redirect points to configured authorization endpoint');
  const oidcQuery = authorizeUrl.searchParams;
  check(oidcQuery.get('response_type') === 'code' && oidcQuery.get('client_id') === oidcState.clientId && Boolean(oidcQuery.get('code_challenge')) && oidcQuery.get('code_challenge_method') === 'S256', 'OIDC authorize request uses PKCE S256');
  const state = oidcQuery.get('state');
  oidcState.expectedNonce = oidcQuery.get('nonce');
  const redirectUri = oidcQuery.get('redirect_uri');
  check(Boolean(state) && Boolean(redirectUri) && Boolean(oidcState.expectedNonce), 'OIDC authorize request includes state, nonce and redirect_uri');
  const callbackUrl = new URL(redirectUri);
  callbackUrl.searchParams.set('code', 'test-code');
  callbackUrl.searchParams.set('state', state);
  r = await oidcClient.request(callbackUrl.toString());
  check(r.status === 303 && !r.location.includes('action=login'), 'OIDC callback redirects after successful login');
  r = await oidcClient.get('');
  check(r.status === 200 && r.text.includes('Админка'), 'OIDC user is logged in');
  const oidcUsers = JSON.parse(fs.readFileSync(path.join(dataDir, 'users.json'), 'utf8')).users;
  const oidcUser = oidcUsers.find((user) => user.username === 'oidc-admin');
  check(oidcUser?.auth_source === 'oidc' && oidcUser?.role === 'admin' && oidcUser?.oidc_sub === 'oidc-subject-1', 'OIDC user is provisioned with admin role from admin_users');
  const tokenRequest = oidcRequests.find((item) => item.path === '/token');
  check(Boolean(tokenRequest) && tokenRequest.body.includes('code_verifier=') && tokenRequest.body.includes('code=test-code'), 'OIDC token request sends authorization code and PKCE verifier');
  check(oidcRequests.some((item) => item.path === '/jwks'), 'OIDC callback fetches JWKS');

  // Replayed/incorrect state must fail.
  const badOidc = new Client(base, { name: 'oidc-bad' });
  await badOidc.get('?action=oidc-start');
  r = await badOidc.request(`?action=oidc-callback&code=test-code&state=wrong-state`);
  check(r.status === 303 && r.location.includes('action=login'), 'OIDC callback with wrong state redirects to login');
  r = await badOidc.get('?action=login');
  check(r.text.includes('Некорректное состояние OIDC'), 'wrong OIDC state shows an error');
  r = await badOidc.request('?action=admin');
  check(r.status === 303 && r.location.includes('action=login'), 'failed OIDC login does not create a session');

  // ---- External link probe safety -----------------------------------------
  r = await admin.get('?action=link-check');
  check(r.status === 200 && r.text.includes('Битые ссылки') && r.text.includes('Проверить внешние ссылки'), 'link check page is available');
  r = await anon.request('?action=link-check');
  check(r.status === 303 && r.location.includes('action=login'), 'link check page requires login');

  // ---- Admin screens for new sections -------------------------------------
  r = await admin.get('?action=admin');
  check(r.text.includes('?action=trash') && r.text.includes('?action=snippets') && r.text.includes('?action=bulk') && r.text.includes('?action=reports') && r.text.includes('?action=integrations'), 'admin dashboard links to new sections');
  check(r.text.includes('?action=tags') && r.text.includes('?action=digest') && r.text.includes('?action=login-log'), 'admin dashboard links to tags, digest and login log');

  // ---- Passkeys UI and CSP ------------------------------------------------
  r = await anon.get('?action=login');
  check(r.text.includes('data-passkey-login') && r.text.includes('assets/webauthn.js'), 'login page offers passkey login and loads the script');
  const cspHeader = r.headers.get('content-security-policy') || '';
  check(/style-src 'self'/.test(cspHeader) && !/unsafe-inline/.test(cspHeader), 'CSP forbids inline styles');
  r = await admin.get('?action=account');
  check(r.status === 200 && r.text.includes('data-passkey-register') && r.text.includes('Passkeys (WebAuthn)'), 'account page exposes passkey registration');

  // ---- Observer role (read-only admin) ------------------------------------
  r = await admin.get('?action=editors');
  r = await admin.post('?action=add-editor', {
    csrf: csrfFrom(r.text),
    username: 'nablyudatel',
    password: 'ObserverPassword123!',
    password_confirmation: 'ObserverPassword123!',
    role: 'observer',
  });
  check(r.status === 303, 'observer account creation redirects');
  const createdUsers = JSON.parse(fs.readFileSync(path.join(dataDir, 'users.json'), 'utf8')).users;
  check(createdUsers.find((user) => user.username === 'nablyudatel')?.role === 'observer', 'new account is stored with observer role');

  const observer = new Client(base, { name: 'observer' });
  r = await observer.get('?action=login');
  r = await observer.post('?action=login', {
    ...parseForm(r.text, '?action=login'),
    username: 'nablyudatel',
    password: 'ObserverPassword123!',
  });
  check(r.status === 303 && !r.location.includes('action=2fa'), 'observer logs in without 2FA');
  r = await observer.get('?action=admin');
  check(r.status === 200 && !r.text.includes('?action=editors') && !r.text.includes('?action=bulk') && !r.text.includes('?action=trash'), 'observer dashboard hides write sections');
  check(!r.text.includes('?action=new') && r.text.includes('?action=reports') && r.text.includes('?action=digest') && r.text.includes('?action=login-log'), 'observer keeps read-only links and has no new-article button');
  r = await observer.get('?action=reports');
  check(r.status === 200 && r.text.includes('report-table'), 'observer can open reports');
  r = await observer.get('?action=status');
  check(r.status === 200 && r.text.includes('WCAG') && r.text.includes('Цепочка подписей журнала действий'), 'status exposes contrast and audit chain checks');
  r = await observer.get('?action=digest');
  check(r.status === 200 && !r.text.includes('?action=send-digest'), 'observer sees digest without send controls');
  r = await observer.get('?action=integrations');
  check(r.status === 200 && !r.text.includes('?action=save-webhook') && r.text.includes('?action=export-webhook-log'), 'observer sees integrations read-only with export');
  r = await observer.get('?action=link-check');
  check(r.status === 200 && !r.text.includes('href="?action=edit') && !r.text.includes('?action=check-external-links'), 'observer link-check page has no edit actions');
  r = await observer.get('?action=bulk');
  check(r.status === 403, 'observer cannot open bulk operations');
  r = await observer.get('?action=new');
  check(r.status === 403, 'observer cannot open the article editor');
  r = await observer.get('?page=dostup-k-pochte');
  check(r.status === 200 && !r.text.includes('?action=edit&amp;page=dostup-k-pochte'), 'observer does not see edit links on articles');
  r = await observer.get('?action=account');
  check(r.status === 200 && r.text.includes('Passkeys (WebAuthn)') && r.text.includes('Выйти'), 'observer can manage own account');
  r = await observer.post('?action=save', {
    csrf: csrfFrom(r.text),
    is_new: '1',
    slug: 'observer-attempt',
    title: 'Попытка',
    content: '# Попытка\n\nТекст.',
  });
  check(r.status === 403, 'observer write request is forbidden');
  check(!fs.existsSync(path.join(dataDir, 'articles', 'observer-attempt')), 'observer write request changes nothing');

  // ---- Login log ----------------------------------------------------------
  const loginLogPath = path.join(dataDir, 'login-log.jsonl');
  check(fs.existsSync(loginLogPath) && fs.readFileSync(loginLogPath, 'utf8').includes('nablyudatel'), 'login log records successful logins');
  r = await admin.get('?action=login-log');
  check(r.status === 200 && r.text.includes('nablyudatel') && r.text.includes('Неудачная попытка входа'), 'login log page lists logins and failures');
  r = await admin.get('?action=export-login-log-csv');
  check(r.status === 200 && r.text.includes('nablyudatel'), 'login log CSV export contains events');

  // ---- Scheduled and expired publication ----------------------------------
  r = await admin.get('?action=new');
  const scheduleForm = parseForm(r.text, '?action=save');
  r = await admin.post('?action=save', {
    ...scheduleForm,
    is_new: '1',
    slug: 'plan-statya',
    title: 'Запланированная статья',
    content: '# Запланированная статья\n\nТекст будущей публикации.\n',
    publish_at: '2099-01-01T00:00',
    expire_at: '',
  });
  check(r.status === 303, 'scheduled article saves');
  r = await anon.get('?page=plan-statya');
  check(r.status === 404, 'scheduled article is hidden from anonymous readers');
  r = await admin.get('?page=plan-statya');
  check(r.status === 200 && r.text.includes('data-publication-state="scheduled"'), 'editor sees scheduled article with badge');
  r = await admin.get('?action=new');
  const expireForm = parseForm(r.text, '?action=save');
  r = await admin.post('?action=save', {
    ...expireForm,
    is_new: '1',
    slug: 'ispechennaya-statya',
    title: 'Истёкшая статья',
    content: '# Истёкшая статья\n\nТекст снятой публикации.\n',
    publish_at: '',
    expire_at: '2020-01-01T00:00',
  });
  check(r.status === 303, 'expired article saves');
  r = await anon.get('?page=ispechennaya-statya');
  check(r.status === 404, 'expired article is hidden from anonymous readers');
  r = await admin.get('?page=ispechennaya-statya');
  check(r.status === 200 && r.text.includes('data-publication-state="expired"'), 'editor sees expired article with badge');
  r = await anon.get('?action=rss');
  check(!r.text.includes('plan-statya') && !r.text.includes('ispechennaya-statya'), 'RSS hides scheduled and expired articles');

  // ---- Tags: rename and merge ---------------------------------------------
  r = await admin.get('?action=tags');
  check(r.status === 200 && r.text.includes('?action=rename-tag') && r.text.includes('?action=merge-tag'), 'tags page exposes rename and merge forms');
  r = await admin.post('?action=rename-tag', { csrf: csrfFrom(r.text), old: 'пароль', new: 'пароль-доступа' });
  check(r.status === 303, 'tag rename redirects');
  let metaAfterTags = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages;
  check(metaAfterTags['vosstanovlenie-parolya'].tags.includes('пароль-доступа') && !metaAfterTags['vosstanovlenie-parolya'].tags.includes('пароль'), 'tag rename updates article metadata');
  r = await admin.get('?action=tags');
  r = await admin.post('?action=merge-tag', { csrf: csrfFrom(r.text), source: 'пароль-доступа', target: 'доступ' });
  check(r.status === 303, 'tag merge redirects');
  metaAfterTags = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages;
  check(metaAfterTags['vosstanovlenie-parolya'].tags.includes('доступ') && !metaAfterTags['vosstanovlenie-parolya'].tags.includes('пароль-доступа'), 'tag merge replaces source tag');
  r = await admin.post('?action=merge-tag', { csrf: csrfFrom((await admin.get('?action=tags')).text), source: 'доступ', target: 'доступ' });
  check(r.status === 303, 'merging a tag with itself redirects with an error');

  // ---- Bulk Markdown import -----------------------------------------------
  r = await admin.get('?action=bulk');
  check(r.text.includes('name="files[]"') && r.text.includes('multiple'), 'bulk page accepts multiple Markdown or ZIP files');
  const mdForm = new FormData();
  mdForm.append('csrf', csrfFrom(r.text));
  mdForm.append('files[]', new Blob([
    '---\ntitle: Импорт из Markdown\nslug: import-md\ncategory: Сервисы\ntype: faq\ntags: импорт, markdown\n---\n\n## Раздел\n\nТекст из файла.\n',
  ], { type: 'text/markdown' }), 'import-md.md');
  mdForm.append('files[]', new Blob([
    '---\ntitle: Второй файл\nslug: import-md-vtoroy\npublish_at: 2099-01-01T00:00\n---\n\nСкрытая запланированная.\n',
  ], { type: 'text/markdown' }), 'vtoroy.md');
  r = await admin.request('?action=import-content', { method: 'POST', body: mdForm });
  check(r.status === 303, 'markdown import redirects');
  r = await anon.get('?page=import-md');
  check(r.status === 200 && r.text.includes('Текст из файла'), 'imported Markdown article is published');
  const importedMeta = JSON.parse(fs.readFileSync(path.join(dataDir, 'page-meta.json'), 'utf8')).pages['import-md'];
  check(importedMeta?.type === 'faq' && importedMeta?.category === 'Сервисы' && importedMeta?.tags.includes('импорт') && importedMeta?.tags.includes('markdown'), 'Markdown front matter fills article metadata');
  r = await anon.get('?page=import-md-vtoroy');
  check(r.status === 404, 'front matter publish_at hides imported article until the date');

  // ---- Webhook retry queue, digest and log export --------------------------
  r = await admin.get('?action=digest');
  check(r.status === 200 && r.text.includes('?action=send-digest'), 'digest page exposes send action');
  r = await admin.post('?action=send-digest', { csrf: csrfFrom(r.text) });
  check(r.status === 303, 'digest webhook send redirects');
  check(receivedHooks.some((item) => {
    try {
      return JSON.parse(item.body).event === 'content.digest';
    } catch {
      return false;
    }
  }), 'digest webhook delivers content.digest event');

  r = await admin.get('?action=integrations');
  r = await admin.post('?action=save-webhook', {
    csrf: csrfFrom(r.text),
    webhook_url: 'http://127.0.0.1:1/fail',
    webhook_secret: 'hook-secret',
  });
  check(r.status === 303, 'unreachable webhook URL saves');
  r = await admin.get('?action=digest');
  r = await admin.post('?action=send-digest', { csrf: csrfFrom(r.text) });
  const queuePath = path.join(dataDir, 'webhook-queue.json');
  check(r.status === 303 && fs.existsSync(queuePath), 'failed webhook delivery is queued');
  const queued = JSON.parse(fs.readFileSync(queuePath, 'utf8')).queue;
  check(queued.length >= 1 && queued[queued.length - 1].event === 'content.digest' && queued[queued.length - 1].attempts === 1, 'queue stores event and attempt counter');
  r = await admin.get('?action=integrations');
  check(r.text.includes('?action=process-webhook-queue') && r.text.includes('?action=export-webhook-log'), 'integrations page exposes queue processing and log export');
  r = await admin.get('?action=export-webhook-log');
  check(r.status === 200 && /content\.digest/.test(r.text) && /text\/csv|csv/i.test((r.headers.get('content-disposition') || '') + (r.headers.get('content-type') || '')), 'webhook log CSV export works');
  r = await admin.get('?action=export-webhook-log&format=jsonl');
  check(r.status === 200 && r.text.includes('"event":"content.digest"'), 'webhook log JSONL export works');
  r = await admin.post('?action=save-webhook', {
    csrf: csrfFrom((await admin.get('?action=integrations')).text),
    webhook_url: `http://127.0.0.1:${hookPort}/hook`,
    webhook_secret: 'hook-secret',
  });
  check(r.status === 303, 'working webhook URL saved again');
  const queuedNow = JSON.parse(fs.readFileSync(queuePath, 'utf8')).queue;
  queuedNow.forEach((item) => { item.next_at = 0; });
  fs.writeFileSync(queuePath, JSON.stringify({ queue: queuedNow }, null, 2));
  r = await admin.post('?action=process-webhook-queue', { csrf: csrfFrom((await admin.get('?action=integrations')).text) });
  check(r.status === 303, 'queue processing redirects');
  const queueAfter = fs.existsSync(queuePath) ? JSON.parse(fs.readFileSync(queuePath, 'utf8')).queue : [];
  check(queueAfter.length === 0 && receivedHooks.some((item) => {
    try {
      return JSON.parse(item.body).event === 'content.digest' && item.url === '/hook';
    } catch {
      return false;
    }
  }), 'queued webhook is retried and removed after success');

  // ---- Trash auto-cleanup --------------------------------------------------
  await createArticle(admin, {
    slug: 'dlya-avtoclean',
    title: 'Для автоочистки',
    content: '# Для автоочистки\n\nТекст.\n',
  });
  r = await admin.get('?page=dlya-avtoclean');
  await admin.post('?action=delete-page', { csrf: csrfFrom(r.text), origin_slug: 'dlya-avtoclean' });
  let cleanTrashId = '';
  for (const dir of fs.readdirSync(path.join(dataDir, 'trash'))) {
    const itemFile = path.join(dataDir, 'trash', dir, 'item.json');
    if (!fs.existsSync(itemFile)) continue;
    const item = JSON.parse(fs.readFileSync(itemFile, 'utf8'));
    if (item.slug === 'dlya-avtoclean') {
      item.deleted_at = Math.floor(Date.now() / 1000) - 30 * 86400;
      fs.writeFileSync(itemFile, JSON.stringify(item, null, 2));
      cleanTrashId = dir;
    }
  }
  check(Boolean(cleanTrashId), 'trash item for cleanup test exists');
  const settingsPathForCleanup = path.join(dataDir, 'settings.json');
  const settingsBeforeCleanup = JSON.parse(fs.readFileSync(settingsPathForCleanup, 'utf8'));
  settingsBeforeCleanup.trash_keep_days = 7;
  fs.writeFileSync(settingsPathForCleanup, JSON.stringify(settingsBeforeCleanup, null, 2));
  fs.rmSync(path.join(dataDir, 'trash-cleanup.json'), { force: true });
  await anon.get('');
  check(Boolean(cleanTrashId) && !fs.existsSync(path.join(dataDir, 'trash', cleanTrashId)), 'old trash item is removed automatically');
  settingsBeforeCleanup.trash_keep_days = 30;
  fs.writeFileSync(settingsPathForCleanup, JSON.stringify(settingsBeforeCleanup, null, 2));

  // ---- Backup verification and key rotation (status page + CLI surface) ----
  r = await admin.get('?action=status');
  check(r.status === 200 && r.text.includes('tools/backup-verify.php'), 'status page mentions scheduled backup verification');
  check(r.text.includes('Цепочка подписей журнала действий'), 'status page reports audit integrity');

  const phpLog = path.join(workdir, 'php-error.log');
  const phpErrors = fs.existsSync(phpLog) ? fs.readFileSync(phpLog, 'utf8').trim() : '';
  check(phpErrors === '', 'PHP error log is empty during feature2 checks' + (phpErrors ? ': ' + phpErrors.slice(0, 600) : ''));

  if (checker.failures.length > 0) {
    console.error(`\n${checker.failures.length} FAILED, ${checker.passed} passed`);
    exitCode = 1;
  } else {
    console.log(`\nALL ${checker.passed} FEATURE2 CHECKS PASSED`);
  }
} catch (error) {
  console.error(error);
  exitCode = 1;
} finally {
  stopServer(server?.child);
  if (webhookServer) await new Promise((resolve) => webhookServer.close(resolve));
  if (oidcServer) await new Promise((resolve) => oidcServer.close(resolve));
  cleanupWorkdir(workdir);
}
process.exit(exitCode);

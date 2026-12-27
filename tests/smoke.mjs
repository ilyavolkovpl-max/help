import fs from 'node:fs';
import path from 'node:path';
import {
  Client, cleanupWorkdir, copyProject, createChecker, formChunk, makeWorkdir, parseForm,
  startServer, stopServer,
} from './lib.mjs';

const workdir = makeWorkdir();
const checker = createChecker();
const { check } = checker;
let server;
let exitCode = 0;

try {
  copyProject(workdir);
  server = await startServer(workdir);
  const { base } = server;

  const anon = new Client(base, { name: 'anon' });
  let r = await anon.get('');
  check(r.status === 200, 'first visit -> 200 setup page');
  check(r.text.includes('Создайте редактора'), 'first visit asks to create an admin');
  check(r.text.includes('Портал сотрудника') && r.text.includes('portal.example.com'), 'setup uses neutral default site links');
  check(!r.text.includes('ЕЦУ') && !r.text.includes('ГКУ') && !r.text.includes('permkrai'), 'setup has no organization identifiers');
  check(r.text.includes('База знаний'), 'branding is neutral');
  check(/^(SAMEORIGIN|DENY)/i.test(r.headers.get('x-frame-options') || ''), 'X-Frame-Options header is sent');
  check((r.headers.get('x-content-type-options') || '').toLowerCase() === 'nosniff', 'X-Content-Type-Options header is sent');
  check((r.headers.get('referrer-policy') || '') === 'same-origin', 'Referrer-Policy header is sent');
  check((r.headers.get('permissions-policy') || '').length > 0, 'Permissions-Policy header is sent');

  // First-run setup
  const admin = new Client(base, { name: 'admin' });
  r = await admin.get('?action=setup');
  check(r.status === 200 && r.text.includes('Создайте редактора'), 'setup page available without users.json');
  const setupForm = parseForm(r.text, '?action=setup');
  r = await admin.post('?action=setup', { ...setupForm, username: 'demo-admin', password: 'DemoPassword123!', password_confirmation: 'DemoPassword123!' });
  check(r.status === 303, 'setup POST -> 303');
  r = await admin.get('');
  check(r.status === 200 && r.text.includes('Админка') && r.text.includes('Новая статья') && r.text.includes('demo-admin'), 'admin is logged in after setup');

  // Public catalogue
  r = await anon.get('');
  check(r.status === 200, 'home -> 200');
  const home = r.text;
  check(home.includes('Как оформить заявку в поддержку'), 'home shows pinned demo article');
  check(home.includes('Начало работы') && home.includes('Сервисы') && home.includes('Оборудование'), 'home shows all demo categories');
  check(home.includes('6 статей'), 'home shows 6 demo articles');
  check(home.includes('Доступ к рабочей почте'), 'home lists demo articles');
  check(!home.includes('ЕЦУ') && !home.includes('ГКУ') && !home.includes('permkrai'), 'home has no organization identifiers');
  check(home.includes('data-search-stems') || home.includes('data-search='), 'search metadata is present');

  // Article page
  r = await anon.get('?page=dostup-k-pochte');
  check(r.status === 200, 'article dostup-k-pochte -> 200');
  check(r.text.includes('Доступ к рабочей почте'), 'article title rendered');
  check(r.text.includes('?page=kak-oformit-zayavku'), 'internal link rendered');
  check(r.text.includes('На этой странице'), 'table of contents rendered');
  check(r.text.includes('Статья помогла?'), 'feedback block rendered');
  check(r.text.includes('heading-anchor') || r.text.includes('id="pervyy-vhod"'), 'article headings have ids');
  check(!r.text.includes('ЕЦУ') && !r.text.includes('ГКУ'), 'article page has no organization identifiers');

  r = await anon.get('?page=kak-oformit-zayavku');
  check(r.status === 200, 'article kak-oformit-zayavku -> 200');
  check(r.text.includes('<table>'), 'markdown table rendered');
  for (const slug of ['dostup-k-pochte', 'podklyuchenie-k-seti', 'pechat-i-skanirovanie', 'zakaz-propuska', 'vosstanovlenie-parolya']) {
    check(r.text.includes('?page=' + slug), `internal link to ${slug} rendered`);
  }

  // Theme assets
  check(home.includes('assets/theme.js'), 'theme helper script is included');
  check(home.includes('data-theme-toggle'), 'theme toggle button is rendered');

  // Admin pages
  for (const [url, marker] of [
    ['?action=admin', 'Обзор'], ['?action=reading', 'Статистика чтения'], ['?action=audit', 'Журнал действий'],
    ['?action=review', 'Актуальность'], ['?action=feedback', 'Обратная связь'], ['?action=icons', 'Значки'],
    ['?action=sections', 'Разделы'], ['?action=status', 'Состояние системы'], ['?action=search-insights', 'Поисковые запросы'],
    ['?action=editors', 'Редакторы'], ['?action=links', 'Ссылки'], ['?action=appearance', 'Оформление'],
    ['?action=link-check', 'Битые ссылки'], ['?action=account', 'Учётная запись'],
  ]) {
    r = await admin.get(url);
    check(r.status === 200 && r.text.includes(marker), `admin page ${url} -> 200`);
  }

  // Editing an existing demo article
  r = await admin.get('?action=edit&page=dostup-k-pochte');
  check(r.status === 200, 'editor form -> 200');
  let form = parseForm(r.text, '?action=save');
  check(form && form.csrf && form.base_version && form.content, 'editor form parsed with csrf, version and content');
  form.content += '\n\n## Проверка\nТестовый абзац после сохранения.\n';
  r = await admin.post('?action=save', form);
  check(r.status === 303, 'save -> 303');
  r = await anon.get('?page=dostup-k-pochte');
  check(r.status === 200 && r.text.includes('Тестовый абзац после сохранения.'), 'saved article shows new text');
  check(fs.existsSync(path.join(workdir, 'data/history/dostup-k-pochte')), 'history directory created');

  // Audit log
  const auditRaw = fs.readFileSync(path.join(workdir, 'data/audit.jsonl'), 'utf8');
  const auditEntries = auditRaw.trim().split(/\r?\n/).map((line) => JSON.parse(line));
  const auditWithUa = auditEntries.find((entry) => entry.browser === 'Chrome');
  check(Boolean(auditWithUa) && auditWithUa.os === 'Windows 10/11' && auditWithUa.device === 'компьютер' && auditWithUa.ua.startsWith('Chrome 131 '), 'audit has normalized client label');
  check(!auditRaw.includes('Mozilla/5.0'), 'audit contains no raw User-Agent');
  const auditPg = await admin.get('?action=audit');
  check(auditPg.status === 200 && auditPg.text.includes('audit-pagination') && auditPg.text.includes('audit-filter'), 'audit page has filter and pagination controls');
  const filteredAudit = await admin.get('?action=audit&q=' + encodeURIComponent('Сохранена'));
  check(filteredAudit.status === 200 && filteredAudit.text.includes('Сохранена'), 'audit filter finds matching action');
  const auditCsv = await admin.get('?action=export-audit-csv');
  check(auditCsv.status === 200 && /text\/csv/i.test(auditCsv.contentType) && auditCsv.text.includes('actor'), 'audit CSV export works');

  // Page views are counted
  const views = JSON.parse(fs.readFileSync(path.join(workdir, 'data/page-views.json'), 'utf8'));
  check(views.pages['dostup-k-pochte'] && views.pages['dostup-k-pochte'].views >= 1, 'page views recorded');
  check(views.pages['dostup-k-pochte'].browsers.Chrome >= 1 && views.pages['dostup-k-pochte'].devices['компьютер'] >= 1, 'device and browser counters recorded');

  const phpLog = path.join(workdir, 'php-error.log');
  const phpErrors = fs.existsSync(phpLog) ? fs.readFileSync(phpLog, 'utf8').trim() : '';
  check(phpErrors === '', 'PHP error log is empty' + (phpErrors ? ': ' + phpErrors.slice(0, 400) : ''));

  if (checker.failures.length > 0) {
    console.error(`\n${checker.failures.length} FAILED, ${checker.passed} passed`);
    exitCode = 1;
  } else {
    console.log(`\nALL ${checker.passed} CHECKS PASSED`);
  }
} catch (error) {
  console.error(error);
  exitCode = 1;
} finally {
  stopServer(server?.child);
  cleanupWorkdir(workdir);
}
process.exit(exitCode);

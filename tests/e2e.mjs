// Optional browser E2E checks. Playwright is not a project dependency: install
// it locally (`npm i -D playwright && npx playwright install chromium`) to run
// this file. Without Playwright the script prints a skip notice and exits 0.

import assert from 'node:assert/strict';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import {
  REPO_ROOT, cleanupWorkdir, copyProject, makeWorkdir, startServer, stopServer,
} from './lib.mjs';

let chromium;
try {
  ({ chromium } = await import('playwright'));
} catch {
  console.log('SKIP: playwright is not installed; browser E2E checks were not run.');
  process.exit(0);
}

const workdir = makeWorkdir('help-e2e-');
let server;
let browser;
let passed = 0;
const failures = [];

async function check(name, callback) {
  try {
    await callback();
    passed++;
    console.log('ok -', name);
  } catch (error) {
    failures.push(name);
    console.error('not ok -', name);
    console.error(error?.message || error);
  }
}

try {
  copyProject(workdir);
  server = await startServer(workdir);
  browser = await chromium.launch();
  const context = await browser.newContext();
  const page = await context.newPage();

  await page.goto(server.base, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector('.article-body');

  await check('article text is readable in light and dark themes', async () => {
    const light = await page.$eval('.article-body', (node) => getComputedStyle(node).color);
    assert.notEqual(light, 'rgb(0, 0, 0)');
    await page.click('[data-theme-toggle]');
    assert.equal(await page.getAttribute('html', 'data-theme'), 'dark');
    const dark = await page.$eval('.article-body', (node) => getComputedStyle(node).color);
    assert.notEqual(dark, 'rgb(0, 0, 0)');
    assert.notEqual(dark, light);
  });

  await check('T toggles text mode and shows compact table of contents', async () => {
    await page.keyboard.press('t');
    assert.equal(await page.$eval('html', (node) => node.classList.contains('text-mode')), true);
    assert.ok(await page.locator('.toc').count() > 0);
    await page.keyboard.press('t');
    assert.equal(await page.$eval('html', (node) => node.classList.contains('text-mode')), false);
  });

  await check('+/- change font size and / focuses search, Esc clears it', async () => {
    await page.keyboard.press('+');
    assert.equal(await page.getAttribute('html', 'data-font-size'), 'large');
    await page.keyboard.press('-');
    assert.equal(await page.getAttribute('html', 'data-font-size'), 'normal');
    await page.keyboard.press('/');
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'page-search');
    await page.keyboard.type('пароль');
    assert.ok((await page.inputValue('#page-search')).length > 0);
    await page.keyboard.press('Escape');
    assert.equal(await page.inputValue('#page-search'), '');
  });

  const demoUrl = pathToFileURL(path.join(REPO_ROOT, 'docs', 'index.html')).href;
  await page.goto(demoUrl, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector('#side-nav a');

  await check('demo filters narrow articles by type and tag', async () => {
    const total = await page.locator('#side-nav a').count();
    assert.ok(total > 1);
    await page.selectOption('#demo-type', 'faq');
    const faqCount = await page.locator('#side-nav a').count();
    assert.ok(faqCount > 0 && faqCount < total);
    await page.selectOption('#demo-type', '');
    const tagValue = await page.$eval('#demo-tag', (select) => select.options[1]?.value || '');
    assert.ok(tagValue.length > 0);
    await page.selectOption('#demo-tag', tagValue);
    assert.ok(await page.locator('#side-nav a').count() > 0);
    await page.selectOption('#demo-tag', '');
  });

  await check('demo article supports text mode with table of contents and the T key', async () => {
    await page.selectOption('#demo-type', '');
    await page.locator('#side-nav a').first().click();
    await page.waitForSelector('.article-body');
    await page.click('[data-demo-text-mode]');
    assert.equal(await page.$eval('#app-article', (node) => node.classList.contains('text-mode')), true);
    await page.keyboard.press('t');
    assert.equal(await page.$eval('#app-article', (node) => node.classList.contains('text-mode')), false);
  });
} catch (error) {
  failures.push('unexpected error');
  console.error('not ok - unexpected error');
  console.error(error?.stack || error);
} finally {
  await browser?.close().catch(() => {});
  stopServer(server?.child);
  cleanupWorkdir(workdir);
}

console.log(`E2E: ${passed} passed, ${failures.length} failed`);
if (failures.length > 0) process.exit(1);

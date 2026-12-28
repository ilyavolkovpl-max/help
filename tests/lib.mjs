import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

export function findPhp() {
  const candidate = process.env.PHP_BIN || 'php';
  const result = spawnSync(candidate, ['-r', 'echo PHP_BINARY;'], { encoding: 'utf8' });
  if (result.status !== 0) {
    throw new Error('PHP CLI not found. Install PHP 8.5 or set PHP_BIN.');
  }
  return result.stdout.trim();
}

function extensionLoaded(php, name) {
  const result = spawnSync(php, ['-r', `echo extension_loaded('${name}') ? 1 : 0;`], { encoding: 'utf8' });
  return result.stdout.trim() === '1';
}

/** PHP flags needed to start the built-in server with the extensions the app uses. */
export function phpExtensionArgs(php) {
  const dir = path.dirname(php);
  const args = [];
  const wanted = ['openssl', 'curl', 'mbstring', 'zip', 'gd'];
  const extDir = path.join(dir, 'ext');
  for (const ext of wanted) {
    if (extensionLoaded(php, ext)) continue;
    const dll = path.join(extDir, `php_${ext}.dll`);
    const so = path.join(extDir, `${ext}.so`);
    if (fs.existsSync(dll) || fs.existsSync(so)) {
      args.push('-d', `extension_dir=${extDir}`, '-d', `extension=${ext}`);
    }
  }
  return args;
}

export function copyProject(target) {
  for (const name of ['public', 'tools', 'lib', 'data']) {
    fs.cpSync(path.join(REPO_ROOT, name), path.join(target, name), { recursive: true });
  }
  return target;
}

export function makeWorkdir(prefix = 'help-test-') {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

export function freePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

export async function startServer(workdir, { logFile } = {}) {
  const php = findPhp();
  const port = await freePort();
  const args = [
    ...phpExtensionArgs(php),
    '-d', 'error_reporting=E_ALL',
    '-d', 'display_errors=0',
    '-d', 'log_errors=1',
    '-d', `error_log=${logFile || path.join(workdir, 'php-error.log')}`,
    '-d', 'upload_max_filesize=64M',
    '-d', 'post_max_size=70M',
    '-S', `127.0.0.1:${port}`,
    '-t', path.join(workdir, 'public'),
  ];
  const child = spawn(php, args, { cwd: workdir, stdio: 'ignore' });
  const base = `http://127.0.0.1:${port}/`;
  const deadline = Date.now() + 15000;
  for (;;) {
    try {
      const response = await fetch(base, { redirect: 'manual' });
      if (response.status > 0) break;
    } catch {
      // not ready yet
    }
    if (Date.now() > deadline) {
      stopServer(child);
      throw new Error('PHP built-in server did not start in time');
    }
    await new Promise((resolve) => setTimeout(resolve, 120));
  }
  return { child, base, port, php, workdir };
}

export function stopServer(child) {
  if (!child || child.exitCode !== null) return;
  try {
    if (process.platform === 'win32') {
      spawnSync('taskkill', ['/pid', String(child.pid), '/T', '/F'], { stdio: 'ignore' });
    } else {
      child.kill('SIGTERM');
    }
  } catch {
    // ignore
  }
}

export function cleanupWorkdir(dir) {
  if (!dir) return;
  try {
    fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5, retryDelay: 120 });
  } catch {
    // Windows may keep a file handle briefly; harmless for tests.
  }
}

export function decodeHtml(value) {
  return String(value)
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&#x([0-9a-f]+);/gi, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
    .replace(/&amp;/g, '&');
}

export class Client {
  constructor(base, { ua, name = 'client' } = {}) {
    this.base = base;
    this.name = name;
    this.ua = ua || 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    this.cookies = new Map();
    this.csrf = '';
  }

  async request(url, options = {}) {
    const headers = { ...(options.headers || {}), 'User-Agent': options.ua || this.ua };
    if (this.cookies.size > 0 && !headers.Cookie) {
      headers.Cookie = [...this.cookies].map(([key, value]) => `${key}=${value}`).join('; ');
    }
    let body = options.body;
    if (options.form) {
      headers['Content-Type'] = 'application/x-www-form-urlencoded';
      const params = new URLSearchParams();
      for (const [key, value] of Object.entries(options.form)) {
        if (Array.isArray(value)) {
          for (const item of value) params.append(key, String(item));
        } else if (value !== undefined && value !== null) {
          params.append(key, String(value));
        }
      }
      body = params.toString();
    }
    const response = await fetch(url.startsWith('http') ? url : this.base + url, { ...options, body, headers, redirect: 'manual' });
    const setCookies = typeof response.headers.getSetCookie === 'function' ? response.headers.getSetCookie() : [];
    for (const cookie of setCookies) {
      const pair = cookie.split(';')[0];
      const index = pair.indexOf('=');
      if (index > 0) {
        const name = pair.slice(0, index);
        const value = pair.slice(index + 1);
        if (value === '' || /max-age=0/i.test(cookie)) this.cookies.delete(name); else this.cookies.set(name, value);
      }
    }
    const buffer = Buffer.from(await response.arrayBuffer());
    const text = buffer.toString('utf8');
    const csrfMatch = text.match(/name="csrf" value="([^"]+)"/);
    if (csrfMatch) this.csrf = decodeHtml(csrfMatch[1]);
    return {
      status: response.status,
      headers: response.headers,
      text,
      buffer,
      location: response.headers.get('location') || '',
      contentType: response.headers.get('content-type') || '',
    };
  }

  /** GET following application redirects (303/302/301), keeping cookies. */
  async get(url, options = {}) {
    let response = await this.request(url, options);
    for (let hop = 0; hop < 6 && [301, 302, 303, 307, 308].includes(response.status); hop++) {
      const next = response.location;
      if (!next) break;
      response = await this.request(next.startsWith('http') ? next : new URL(next, this.base + url).toString(), options);
    }
    return response;
  }

  post(url, form, options = {}) {
    return this.request(url, { ...options, method: 'POST', form });
  }
}

/** Extract inputs/textarea/select values from the form whose action attribute matches `action`. */
export function parseForm(html, action) {
  const needle = `action="${action}"`;
  let idx = html.indexOf(needle);
  if (idx < 0) {
    const escaped = action.replace(/&/g, '&amp;');
    idx = html.indexOf(`action="${escaped}"`);
  }
  if (idx < 0) return null;
  const start = html.lastIndexOf('<form', idx);
  const end = html.indexOf('</form>', idx);
  const chunk = html.slice(start, end);
  const data = {};
  for (const match of chunk.matchAll(/<input\b[^>]*>/g)) {
    const tag = match[0];
    const name = (tag.match(/\bname="([^"]*)"/) || [])[1];
    if (!name) continue;
    const type = (tag.match(/\btype="([^"]*)"/) || [])[1] || 'text';
    if ((type === 'checkbox' || type === 'radio') && !/\bchecked\b/.test(tag)) continue;
    if (type === 'submit' || type === 'button' || type === 'file') continue;
    data[name] = decodeHtml((tag.match(/\bvalue="([^"]*)"/) || [])[1] || '');
  }
  for (const match of chunk.matchAll(/<textarea\b[^>]*name="([^"]*)"[^>]*>([\s\S]*?)<\/textarea>/g)) {
    data[match[1]] = decodeHtml(match[2]);
  }
  for (const match of chunk.matchAll(/<select\b[^>]*name="([^"]*)"[^>]*>([\s\S]*?)<\/select>/g)) {
    const options = match[2];
    const selected = options.match(/<option\b[^>]*value="([^"]*)"[^>]*\bselected\b/);
    data[match[1]] = decodeHtml(selected ? selected[1] : ((options.match(/<option\b[^>]*value="([^"]*)"/) || [])[1] || ''));
  }
  return data;
}

/** Returns the HTML of the form matching `action`. */
export function formChunk(html, action) {
  const idx = html.indexOf(`action="${action}"`);
  if (idx < 0) return '';
  const start = html.lastIndexOf('<form', idx);
  const end = html.indexOf('</form>', idx);
  return html.slice(start, end);
}

export function createChecker() {
  let passed = 0;
  const failures = [];
  return {
    check(condition, message) {
      if (condition) {
        passed++;
        console.log('ok -', message);
      } else {
        failures.push(message);
        console.error('not ok -', message);
      }
    },
    get passed() {
      return passed;
    },
    get failures() {
      return failures;
    },
  };
}

export function stripTags(html) {
  return decodeHtml(String(html).replace(/<script[\s\S]*?<\/script>/gi, ' ').replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim();
}

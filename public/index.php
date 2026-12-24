<?php
declare(strict_types=1);

$timezone = getenv('HELP_TIMEZONE');
date_default_timezone_set(is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Yekaterinburg');

const ROOT = __DIR__ . '/..';
const DATA_DIR = ROOT . '/data';
const PAGES_DIR = DATA_DIR . '/pages';
const ARTICLES_DIR = DATA_DIR . '/articles';
const UPLOADS_DIR = DATA_DIR . '/uploads';
const STAGING_DIR = DATA_DIR . '/staging';
const ICONS_DIR = DATA_DIR . '/icons';
const ICON_SETS_FILE = DATA_DIR . '/icon-sets.json';
const USERS_FILE = DATA_DIR . '/users.json';
const SITE_LINKS_FILE = DATA_DIR . '/site-links.json';
const SETTINGS_FILE = DATA_DIR . '/settings.json';
const PAGE_META_FILE = DATA_DIR . '/page-meta.json';
const UPLOAD_META_FILE = DATA_DIR . '/upload-meta.json';
const FEEDBACK_FILE = DATA_DIR . '/feedback.jsonl';
const FEEDBACK_ARCHIVE_FILE = DATA_DIR . '/feedback-archive.jsonl';
const FEEDBACK_STATS_FILE = DATA_DIR . '/feedback-stats.json';
const FEEDBACK_THROTTLE_FILE = DATA_DIR . '/feedback-throttle.json';
const REVIEW_SOON_DAYS = 14;
const STAGING_TTL_SECONDS = 172800;
const STAGING_CLEANUP_INTERVAL = 3600;
const FEEDBACK_THROTTLE_WINDOW = 600;
const FEEDBACK_THROTTLE_MAX_VOTER = 10;
const FEEDBACK_THROTTLE_MAX_IP = 60;
const FEEDBACK_THROTTLE_MIN_INTERVAL = 1;
const AUDIT_FILE = DATA_DIR . '/audit.jsonl';
const SEARCH_LOG_FILE = DATA_DIR . '/search-log.jsonl';
const SYNONYMS_FILE = DATA_DIR . '/search-synonyms.json';
const HISTORY_DIR = DATA_DIR . '/history';
const DRAFTS_DIR = DATA_DIR . '/drafts';
const LOGIN_ATTEMPTS_FILE = DATA_DIR . '/login-attempts.json';
const FEEDBACK_STATUS_FILE = DATA_DIR . '/feedback-status.json';
const PAGE_VIEWS_FILE = DATA_DIR . '/page-views.json';
const MAX_UPLOAD_BYTES = 1_000_000_000;
const SESSION_TIMEOUT_SECONDS = 3600;
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_LOCK_SECONDS = 900;

foreach ([DATA_DIR, PAGES_DIR, ARTICLES_DIR, UPLOADS_DIR, STAGING_DIR, ICONS_DIR, HISTORY_DIR, DRAFTS_DIR] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог данных: ' . $directory);
    }
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('help_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// One-time move from data/pages/<slug>.md + data/uploads to data/articles/<slug>/.
try {
    migrateLegacyStorage();
} catch (Throwable $migrationError) {
    error_log('Help storage migration failed: ' . $migrationError->getMessage());
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function iniSizeBytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $number = (int) $value;
    return match (strtolower(substr($value, -1))) {
        'g' => $number * 1024 ** 3,
        'm' => $number * 1024 ** 2,
        'k' => $number * 1024,
        default => $number,
    };
}

function effectiveUploadLimit(): int
{
    $limits = [MAX_UPLOAD_BYTES];
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
        $bytes = iniSizeBytes((string) ini_get($setting));
        if ($bytes > 0) {
            $limits[] = $bytes;
        }
    }
    return min($limits);
}

function formatByteSize(int $bytes): string
{
    foreach ([[1_000_000_000, 'ГБ'], [1_000_000, 'МБ'], [1_000, 'КБ']] as [$unitBytes, $unit]) {
        if ($bytes >= $unitBytes) {
            $value = $bytes / $unitBytes;
            return ($value >= 10 ? (string) round($value) : rtrim(rtrim(number_format($value, 1, ',', ' '), '0'), ',')) . ' ' . $unit;
        }
    }
    return $bytes . ' Б';
}

function redirectTo(string $query = ''): never
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base = preg_replace('~/[^/]*$~', '', $script) ?? '';
    header('Location: ' . ($base === '' ? '/' : $base . '/') . ($query === '' ? '' : '?' . $query), true, 303);
    exit;
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . h((string) $_SESSION['csrf']) . '">';
}

function requireCsrf(): void
{
    $provided = $_POST['csrf'] ?? '';
    if (!is_string($provided) || !hash_equals((string) $_SESSION['csrf'], $provided)) {
        http_response_code(400);
        exit('Срок действия формы истёк. Вернитесь назад и попробуйте ещё раз.');
    }
}

function currentUser(): ?array
{
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user) || !isset($user['username']) || !is_string($user['username'])) {
        return null;
    }
    $lastSeen = (int) ($_SESSION['last_seen'] ?? 0);
    if ($lastSeen > 0 && time() - $lastSeen > SESSION_TIMEOUT_SECONDS) {
        unset($_SESSION['user'], $_SESSION['last_seen']);
        return null;
    }
    $_SESSION['last_seen'] = time();
    return $user;
}

function requireEditor(): array
{
    $user = currentUser();
    if ($user === null) {
        redirectTo('action=login');
    }
    foreach (readUsers() as $candidate) {
        if (is_array($candidate)
            && isset($candidate['username'])
            && is_string($candidate['username'])
            && hash_equals($candidate['username'], $user['username'])) {
            $version = (int) ($candidate['session_version'] ?? 0);
            $sessionVersion = (int) ($user['sv'] ?? 0);
            if ($version !== $sessionVersion) {
                unset($_SESSION['user'], $_SESSION['last_seen']);
                session_regenerate_id(true);
                redirectTo('action=login');
            }
            $role = (string) ($candidate['role'] ?? 'editor');
            $_SESSION['user'] = ['username' => $candidate['username'], 'role' => $role, 'sv' => $version];
            $_SESSION['last_seen'] = time();
            return ['username' => $candidate['username'], 'role' => $role, 'sv' => $version];
        }
    }

    unset($_SESSION['user'], $_SESSION['last_seen']);
    session_regenerate_id(true);
    redirectTo('action=login');
}

function requireAdmin(): array
{
    $editor = requireEditor();
    if (($editor['role'] ?? 'editor') !== 'admin') {
        http_response_code(403);
        exit('Эта страница доступна только администратору.');
    }
    return $editor;
}

function loginAttemptKey(string $username): string
{
    return hash('sha256', lowerText(trim($username)) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

function readLoginAttempts(): array
{
    if (!is_file(LOGIN_ATTEMPTS_FILE)) {
        return [];
    }
    $contents = file_get_contents(LOGIN_ATTEMPTS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['attempts']) && is_array($decoded['attempts'])
        ? $decoded['attempts']
        : [];
}

function updateLoginAttempts(callable $update): array
{
    $lock = fopen(LOGIN_ATTEMPTS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось проверить попытки входа.');
    }
    try {
        $attempts = $update(readLoginAttempts());
        $cutoff = time() - 86_400;
        foreach ($attempts as $key => $entry) {
            if (!is_array($entry) || (int) ($entry['last'] ?? 0) < $cutoff) {
                unset($attempts[$key]);
            }
        }
        writeJsonAtomic(LOGIN_ATTEMPTS_FILE, ['attempts' => $attempts]);
        return $attempts;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function loginLockSeconds(string $username): int
{
    $entry = readLoginAttempts()[loginAttemptKey($username)] ?? null;
    if (!is_array($entry)) {
        return 0;
    }
    return max(0, (int) ($entry['blocked_until'] ?? 0) - time());
}

function registerLoginFailure(string $username): void
{
    $key = loginAttemptKey($username);
    updateLoginAttempts(static function (array $attempts) use ($key): array {
        $now = time();
        $entry = is_array($attempts[$key] ?? null) ? $attempts[$key] : ['count' => 0, 'first' => $now];
        if ($now - (int) ($entry['first'] ?? 0) > LOGIN_WINDOW_SECONDS) {
            $entry = ['count' => 0, 'first' => $now];
        }
        $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
        $entry['last'] = $now;
        if ($entry['count'] >= LOGIN_MAX_ATTEMPTS) {
            $entry['blocked_until'] = $now + LOGIN_LOCK_SECONDS;
        }
        $attempts[$key] = $entry;
        return $attempts;
    });
}

function clearLoginFailures(string $username): void
{
    $key = loginAttemptKey($username);
    updateLoginAttempts(static function (array $attempts) use ($key): array {
        unset($attempts[$key]);
        return $attempts;
    });
}

function ensureAdminAccount(): void
{
    static $checked = false;
    if ($checked || !is_file(USERS_FILE)) {
        return;
    }
    $checked = true;
    $users = readUsers();
    foreach ($users as $candidate) {
        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
            return;
        }
    }
    if ($users === []) {
        return;
    }
    $promoted = '';
    updateUsers(static function (array $users) use (&$promoted): array {
        foreach ($users as &$candidate) {
            if (is_array($candidate) && isset($candidate['username'])) {
                $candidate['role'] = 'admin';
                $promoted = (string) $candidate['username'];
                break;
            }
        }
        unset($candidate);
        return $users;
    });
    if (isset($_SESSION['user']['username'])
        && $promoted !== ''
        && hash_equals((string) $_SESSION['user']['username'], $promoted)) {
        $_SESSION['user']['role'] = 'admin';
    }
}

function readUsers(): array
{
    if (!is_file(USERS_FILE)) {
        return [];
    }

    $contents = file_get_contents(USERS_FILE);
    $users = $contents === false ? null : json_decode($contents, true);
    if (!is_array($users) || !isset($users['users']) || !is_array($users['users'])) {
        throw new RuntimeException('Файл data/users.json повреждён или имеет неверный формат.');
    }
    return $users['users'];
}

function persistUsers(array $users): void
{
    $json = json_encode(['users' => $users], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $temporary = tempnam(DATA_DIR, 'users-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить файл пользователей.');
    }
    try {
        if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
            || !chmod($temporary, 0600)
            || !rename($temporary, USERS_FILE)) {
            throw new RuntimeException('Не удалось сохранить файл пользователей.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function writeUsers(array $users, bool $onlyIfMissing = false): bool
{
    $lock = fopen(DATA_DIR . '/users.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать файл пользователей.');
    }

    try {
        if ($onlyIfMissing && is_file(USERS_FILE)) {
            return false;
        }
        persistUsers($users);
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function updateUsers(callable $update): array
{
    $lock = fopen(DATA_DIR . '/users.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать файл пользователей.');
    }

    try {
        $users = $update(readUsers());
        if (!is_array($users)) {
            throw new RuntimeException('Не удалось обновить список редакторов.');
        }
        persistUsers($users);
        return $users;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function writeJsonAtomic(string $path, array $data, int $mode = 0640): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $temporary = tempnam(dirname($path), 'help-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить файл данных.');
    }
    try {
        if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
            || !chmod($temporary, $mode)
            || !rename($temporary, $path)) {
            throw new RuntimeException('Не удалось сохранить файл данных: ' . basename($path));
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function readJsonLines(string $path, int $limit = 0): array
{
    if (!is_file($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }
    if ($limit > 0) {
        $lines = array_slice($lines, -$limit);
    }
    $entries = [];
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }
    return $entries;
}

function appendJsonLine(string $path, array $entry): void
{
    $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Не удалось записать журнал: ' . basename($path));
    }
}

function defaultPageMeta(): array
{
    return [
        'category' => 'Общее',
        'pinned' => false,
        'width' => '',
        'updated_at' => 0,
        'updated_by' => '',
        'review_due' => '',
        'reviewed_at' => 0,
        'reviewed_by' => '',
    ];
}

function validReviewDate(string $value): ?string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
        return null;
    }
    $year = (int) $matches[1];
    if ($year < 2000 || $year > 2100 || !checkdate((int) $matches[2], (int) $matches[3], $year)) {
        return null;
    }
    return $value;
}

function formatReviewDate(int $timestamp): string
{
    return $timestamp > 0 ? date('d.m.Y', $timestamp) : '';
}

function reviewDaysLeft(string $due): ?int
{
    if (validReviewDate($due) === null) {
        return null;
    }
    $today = new DateTimeImmutable('today');
    $target = DateTimeImmutable::createFromFormat('!Y-m-d', $due);
    if ($target === false) {
        return null;
    }
    return (int) $today->diff($target)->format('%r%a');
}

/**
 * Review state of an article: overdue, soon (due within REVIEW_SOON_DAYS),
 * scheduled (later) or none (no due date set).
 */
function pageReviewState(array $meta, ?int $soonDays = REVIEW_SOON_DAYS): string
{
    $due = (string) ($meta['review_due'] ?? '');
    $days = reviewDaysLeft($due);
    if ($days === null) {
        return 'none';
    }
    if ($days < 0) {
        return 'overdue';
    }
    return $days <= ($soonDays ?? REVIEW_SOON_DAYS) ? 'soon' : 'scheduled';
}

function pluralRu(int $number, string $one, string $few, string $many): string
{
    $absolute = abs($number) % 100;
    $last = $absolute % 10;
    if ($absolute > 10 && $absolute < 20) {
        return $many;
    }
    if ($last === 1) {
        return $one;
    }
    if ($last >= 2 && $last <= 4) {
        return $few;
    }
    return $many;
}

function freshnessBadge(array $meta): string
{
    $due = (string) ($meta['review_due'] ?? '');
    $days = reviewDaysLeft($due);
    $reviewedAt = (int) ($meta['reviewed_at'] ?? 0);
    $reviewedBy = (string) ($meta['reviewed_by'] ?? '');
    $dueLabel = $days !== null && validReviewDate($due) !== null ? date('d.m.Y', (int) strtotime($due . ' 12:00:00')) : '';
    if ($days !== null && $days < 0) {
        $overdue = abs($days);
        return '<span class="freshness-badge freshness-overdue" data-review-state="overdue">Требует пересмотра с ' . h($dueLabel)
            . ' · просрочено на ' . $overdue . ' ' . pluralRu($overdue, 'день', 'дня', 'дней') . '</span>';
    }
    if ($reviewedAt > 0) {
        $text = 'Проверено ' . h(formatReviewDate($reviewedAt)) . ($reviewedBy !== '' ? ', ' . h($reviewedBy) : '');
        if ($days !== null) {
            $text .= ' · актуально до ' . h($dueLabel);
        }
        return '<span class="freshness-badge freshness-ok" data-review-state="reviewed">' . $text . '</span>';
    }
    if ($days !== null) {
        return '<span class="freshness-badge freshness-planned" data-review-state="planned">Проверить до ' . h($dueLabel) . '</span>';
    }
    return '';
}

function pageBodyFromMarkdown(string $markdown): string
{
    return ltrim(preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown);
}

/**
 * True when the article's review deadline has passed or arrives within the
 * "soon" window. Articles without a deadline are not counted here; the review
 * queue lists them separately so editors can schedule a check.
 */
function pageNeedsReview(array $meta, ?int $soonDays = REVIEW_SOON_DAYS): bool
{
    return in_array(pageReviewState($meta, $soonDays), ['overdue', 'soon'], true);
}

function pageContentHash(string $markdown): string
{
    return hash('sha256', $markdown);
}

function readPageMetaMap(): array
{
    if (is_array($GLOBALS['help_page_meta_cache'] ?? null)) {
        return $GLOBALS['help_page_meta_cache'];
    }
    if (!is_file(PAGE_META_FILE)) {
        return $GLOBALS['help_page_meta_cache'] = [];
    }
    $contents = file_get_contents(PAGE_META_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded) || !isset($decoded['pages']) || !is_array($decoded['pages'])) {
        throw new RuntimeException('Файл data/page-meta.json повреждён.');
    }
    return $GLOBALS['help_page_meta_cache'] = $decoded['pages'];
}

function writePageMetaMap(array $pages): void
{
    writeJsonAtomic(PAGE_META_FILE, ['pages' => $pages]);
    $GLOBALS['help_page_meta_cache'] = $pages;
}

function pageMetaFor(string $slug): array
{
    $map = readPageMetaMap();
    $meta = isset($map[$slug]) && is_array($map[$slug]) ? $map[$slug] : [];
    $meta = array_replace(defaultPageMeta(), $meta);
    if ((int) $meta['updated_at'] <= 0 && is_file(pagePath($slug))) {
        $modified = filemtime(pagePath($slug));
        if ($modified !== false) {
            $meta['updated_at'] = $modified;
        }
    }
    return $meta;
}

function updatePageMeta(string $slug, array $fields): void
{
    $lock = fopen(PAGE_META_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать данные статей.');
    }
    try {
        $pages = readPageMetaMap();
        $pages[$slug] = array_replace(defaultPageMeta(), $pages[$slug] ?? [], $fields);
        writePageMetaMap($pages);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function removePageMeta(string $slug): void
{
    $lock = fopen(PAGE_META_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        return;
    }
    try {
        $pages = readPageMetaMap();
        if (isset($pages[$slug])) {
            unset($pages[$slug]);
            writePageMetaMap($pages);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function historyPathFor(string $slug): string
{
    if (!validSlug($slug)) {
        throw new InvalidArgumentException('Некорректный адрес статьи.');
    }
    return HISTORY_DIR . '/' . $slug;
}

function snapshotPage(string $slug, string $markdown, string $author): void
{
    $directory = historyPathFor($slug);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог истории статьи.');
    }
    $id = date('Ymd\THis') . '-' . bin2hex(random_bytes(3));
    $revision = [
        'id' => $id,
        'title' => pageTitle($markdown, $slug),
        'markdown' => $markdown,
        'author' => $author,
        'saved_at' => date('c'),
    ];
    writeJsonAtomic($directory . '/' . $id . '.json', $revision);

    $revisions = glob($directory . '/*.json') ?: [];
    usort($revisions, static fn(string $a, string $b): int => strcmp(basename($b), basename($a)));
    foreach (array_slice($revisions, 50) as $old) {
        if (is_file($old)) {
            unlink($old);
        }
    }
}

function listPageHistory(string $slug): array
{
    $directory = historyPathFor($slug);
    $revisions = [];
    foreach (glob($directory . '/*.json') ?: [] as $path) {
        $contents = file_get_contents($path);
        $decoded = $contents === false ? null : json_decode($contents, true);
        if (!is_array($decoded) || !isset($decoded['id'], $decoded['markdown'])) {
            continue;
        }
        $revisions[] = [
            'id' => (string) $decoded['id'],
            'title' => (string) ($decoded['title'] ?? $slug),
            'author' => (string) ($decoded['author'] ?? ''),
            'saved_at' => (string) ($decoded['saved_at'] ?? ''),
            'markdown' => (string) $decoded['markdown'],
        ];
    }
    usort($revisions, static fn(array $a, array $b): int => strcmp($b['saved_at'], $a['saved_at']));
    return $revisions;
}

function readPageHistory(string $slug, string $id): ?array
{
    if (preg_match('/^[0-9]{8}T[0-9]{6}-[a-f0-9]{6}$/', $id) !== 1) {
        return null;
    }
    $path = historyPathFor($slug) . '/' . $id . '.json';
    if (!is_file($path)) {
        return null;
    }
    $contents = file_get_contents($path);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['markdown']) ? $decoded : null;
}

function diffLines(string $old, string $new): array
{
    $oldLines = preg_split('/\R/u', $old) ?: [];
    $newLines = preg_split('/\R/u', $new) ?: [];
    if (count($oldLines) > 4000 || count($newLines) > 4000) {
        return [['type' => 'notice', 'text' => 'Версии слишком большие для построчного сравнения. Откройте нужную версию для просмотра.']];
    }
    $result = [];
    $i = 0;
    $j = 0;
    $oldCount = count($oldLines);
    $newCount = count($newLines);
    while ($i < $oldCount || $j < $newCount) {
        if ($i < $oldCount && $j < $newCount && $oldLines[$i] === $newLines[$j]) {
            $result[] = ['type' => 'same', 'text' => $oldLines[$i]];
            $i++;
            $j++;
            continue;
        }
        $nextOld = null;
        for ($k = 1; $k <= 40 && $j + $k < $newCount; $k++) {
            if ($i < $oldCount && $newLines[$j + $k] === $oldLines[$i]) {
                $nextOld = $k;
                break;
            }
        }
        $nextNew = null;
        for ($k = 1; $k <= 40 && $i + $k < $oldCount; $k++) {
            if ($j < $newCount && $oldLines[$i + $k] === $newLines[$j]) {
                $nextNew = $k;
                break;
            }
        }
        if ($nextOld !== null && ($nextNew === null || $nextOld <= $nextNew)) {
            for ($k = 0; $k < $nextOld; $k++) {
                $result[] = ['type' => 'add', 'text' => $newLines[$j + $k]];
            }
            $j += $nextOld;
        } elseif ($nextNew !== null) {
            for ($k = 0; $k < $nextNew; $k++) {
                $result[] = ['type' => 'remove', 'text' => $oldLines[$i + $k]];
            }
            $i += $nextNew;
        } else {
            if ($i < $oldCount) {
                $result[] = ['type' => 'remove', 'text' => $oldLines[$i++]];
            }
            if ($j < $newCount) {
                $result[] = ['type' => 'add', 'text' => $newLines[$j++]];
            }
        }
    }
    return $result;
}

/**
 * Convert a diffLines() script into replacement hunks against the old text.
 * Each hunk replaces old lines [start, end) with lines[].
 */
function diffHunks(string $base, string $variant): array
{
    $baseLines = preg_split('/\R/u', $base) ?: [];
    $hunks = [];
    $current = null;
    $baseIndex = 0;
    foreach (diffLines($base, $variant) as $op) {
        $type = (string) ($op['type'] ?? 'same');
        $text = (string) ($op['text'] ?? '');
        if ($type === 'same') {
            if ($current !== null) {
                $hunks[] = $current;
                $current = null;
            }
            $baseIndex++;
            continue;
        }
        if ($type === 'notice') {
            return [['start' => 0, 'end' => count($baseLines), 'lines' => preg_split('/\R/u', $variant) ?: []]];
        }
        if ($current === null) {
            $current = ['start' => $baseIndex, 'end' => $baseIndex, 'lines' => []];
        }
        if ($type === 'remove') {
            $baseIndex++;
            $current['end'] = $baseIndex;
        } elseif ($type === 'add') {
            $current['lines'][] = $text;
        }
    }
    if ($current !== null) {
        $hunks[] = $current;
    }
    return $hunks;
}

/**
 * Two hunks conflict when they change the same base lines or insert at the
 * same position. Insertions touching a replacement boundary are compatible.
 */
function mergeHunksOverlap(array $a, array $b): bool
{
    $aEmpty = $a['start'] === $a['end'];
    $bEmpty = $b['start'] === $b['end'];
    if ($aEmpty && $bEmpty) {
        return $a['start'] === $b['start'];
    }
    if ($aEmpty) {
        return $b['start'] < $a['start'] && $a['start'] < $b['end'];
    }
    if ($bEmpty) {
        return $a['start'] < $b['start'] && $b['start'] < $a['end'];
    }
    return max($a['start'], $b['start']) < min($a['end'], $b['end']);
}

function mergeApplyHunks(array $baseLines, array $hunks, int $start, int $end): array
{
    $lines = array_slice($baseLines, $start, $end - $start);
    for ($index = count($hunks) - 1; $index >= 0; $index--) {
        $hunk = $hunks[$index];
        if ($hunk['start'] < $start || $hunk['end'] > $end) {
            continue;
        }
        $from = $hunk['start'] - $start;
        $to = $hunk['end'] - $start;
        array_splice($lines, $from, $to - $from, $hunk['lines']);
    }
    return $lines;
}

/**
 * Line-based three-way merge. Non-overlapping edits from both sides are
 * combined; intersecting edits are wrapped in conflict markers and counted.
 *
 * @return array{text: string, conflicts: int}
 */
function mergeTextThreeWay(string $base, string $current, string $yours): array
{
    $normalize = static fn(string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
    $base = $normalize($base);
    $current = $normalize($current);
    $yours = $normalize($yours);
    if ($current === $yours) {
        return ['text' => $current, 'conflicts' => 0];
    }
    if ($base === $current) {
        return ['text' => $yours, 'conflicts' => 0];
    }
    if ($base === $yours) {
        return ['text' => $current, 'conflicts' => 0];
    }
    $baseLines = explode("\n", $base);
    $currentHunks = diffHunks($base, $current);
    $yoursHunks = diffHunks($base, $yours);
    $currentCount = count($currentHunks);
    $yoursCount = count($yoursHunks);
    $output = [];
    $conflicts = 0;
    $cursor = 0;
    $i = 0;
    $j = 0;
    $appendBase = static function (int $until) use (&$output, &$cursor, $baseLines): void {
        for (; $cursor < $until; $cursor++) {
            $output[] = $baseLines[$cursor] ?? '';
        }
    };
    while ($i < $currentCount || $j < $yoursCount) {
        $hunkA = $currentHunks[$i] ?? null;
        $hunkB = $yoursHunks[$j] ?? null;
        if ($hunkA !== null && $hunkB !== null && mergeHunksOverlap($hunkA, $hunkB)) {
            $start = min($hunkA['start'], $hunkB['start']);
            $end = max($hunkA['end'], $hunkB['end']);
            $clusterA = [];
            $clusterB = [];
            do {
                $expanded = false;
                while ($i < $currentCount) {
                    $hunk = $currentHunks[$i];
                    $inside = ($hunk['start'] < $end && $hunk['end'] > $start)
                        || ($hunk['start'] === $hunk['end'] && $hunk['start'] >= $start && $hunk['start'] <= $end);
                    if (!$inside) {
                        break;
                    }
                    $clusterA[] = $hunk;
                    $i++;
                    $newStart = min($start, $hunk['start']);
                    $newEnd = max($end, $hunk['end']);
                    if ($newStart !== $start || $newEnd !== $end) {
                        $start = $newStart;
                        $end = $newEnd;
                        $expanded = true;
                    }
                }
                while ($j < $yoursCount) {
                    $hunk = $yoursHunks[$j];
                    $inside = ($hunk['start'] < $end && $hunk['end'] > $start)
                        || ($hunk['start'] === $hunk['end'] && $hunk['start'] >= $start && $hunk['start'] <= $end);
                    if (!$inside) {
                        break;
                    }
                    $clusterB[] = $hunk;
                    $j++;
                    $newStart = min($start, $hunk['start']);
                    $newEnd = max($end, $hunk['end']);
                    if ($newStart !== $start || $newEnd !== $end) {
                        $start = $newStart;
                        $end = $newEnd;
                        $expanded = true;
                    }
                }
            } while ($expanded);
            $baseRegion = array_slice($baseLines, $start, $end - $start);
            $regionA = mergeApplyHunks($baseLines, $clusterA, $start, $end);
            $regionB = mergeApplyHunks($baseLines, $clusterB, $start, $end);
            if ($regionA === $regionB) {
                $chosen = $regionA;
            } elseif ($regionA === $baseRegion) {
                $chosen = $regionB;
            } elseif ($regionB === $baseRegion) {
                $chosen = $regionA;
            } else {
                $conflicts++;
                $chosen = array_merge(
                    ['<<<<<<< Ваша версия'],
                    $regionB,
                    ['======='],
                    $regionA,
                    ['>>>>>>> Версия на сайте']
                );
            }
            $appendBase($start);
            foreach ($chosen as $line) {
                $output[] = $line;
            }
            $cursor = $end;
            continue;
        }
        $takeA = $hunkA !== null && (
            $hunkB === null
            || $hunkA['start'] < $hunkB['start']
            || ($hunkA['start'] === $hunkB['start'] && $hunkA['end'] <= $hunkB['end'])
        );
        if ($takeA) {
            $appendBase($hunkA['start']);
            foreach ($hunkA['lines'] as $line) {
                $output[] = $line;
            }
            $cursor = max($cursor, $hunkA['end']);
            $i++;
        } else {
            $appendBase($hunkB['start']);
            foreach ($hunkB['lines'] as $line) {
                $output[] = $line;
            }
            $cursor = max($cursor, $hunkB['end']);
            $j++;
        }
    }
    $appendBase(count($baseLines));
    return ['text' => implode("\n", $output), 'conflicts' => $conflicts];
}

function draftPath(string $username, bool $isNew, string $slug): string
{
    $key = hash('sha256', $username);
    $suffix = $isNew ? 'new' : 'page-' . $slug;
    return DRAFTS_DIR . '/' . $key . '-' . $suffix . '.json';
}

function readServerDraft(string $username, bool $isNew, string $slug): ?array
{
    $path = draftPath($username, $isNew, $slug);
    if (!is_file($path)) {
        return null;
    }
    $contents = file_get_contents($path);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded) || !isset($decoded['content'])) {
        return null;
    }
    return $decoded;
}

function saveServerDraft(string $username, bool $isNew, string $slug, array $draft): void
{
    $draft['updated_at'] = time();
    $draft['username'] = $username;
    writeJsonAtomic(draftPath($username, $isNew, $slug), $draft);
}

function deleteServerDraft(string $username, bool $isNew, string $slug): void
{
    $path = draftPath($username, $isNew, $slug);
    if (is_file($path)) {
        unlink($path);
    }
}

/**
 * Приблизительно разбирает User-Agent: браузер, ОС, тип устройства и признак бота.
 * Сырая строка нигде не сохраняется — только короткая подпись и хеш для сравнения.
 */
function describeUserAgent(?string $raw = null): array
{
    $raw = $raw ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $raw = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
    $raw = function_exists('mb_substr') ? mb_substr($raw, 0, 400) : substr($raw, 0, 400);
    $key = $raw === '' ? '' : substr(hash('sha256', $raw), 0, 16);

    if ($raw === '') {
        return [
            'browser' => 'Неизвестный клиент',
            'version' => '',
            'os' => 'Неизвестная ОС',
            'device' => 'бот',
            'is_bot' => true,
            'label' => 'Неизвестный клиент · вероятно, скрипт',
            'key' => '',
        ];
    }

    $os = 'Неизвестная ОС';
    if (stripos($raw, 'Windows Phone') !== false) {
        $os = 'Windows Phone';
    } elseif (stripos($raw, 'Windows') !== false) {
        if (preg_match('/Windows NT 10\.0/i', $raw) === 1) {
            $os = 'Windows 10/11';
        } elseif (preg_match('/Windows NT 6\.3/i', $raw) === 1) {
            $os = 'Windows 8.1';
        } elseif (preg_match('/Windows NT 6\.1/i', $raw) === 1) {
            $os = 'Windows 7';
        } else {
            $os = 'Windows';
        }
    } elseif (preg_match('/Android(?:\s+(\d+(?:\.\d+)?))?/i', $raw, $osMatch) === 1) {
        $os = 'Android' . (isset($osMatch[1]) && $osMatch[1] !== '' ? ' ' . $osMatch[1] : '');
    } elseif (preg_match('/(?:iPhone|iPad|iPod)/i', $raw) === 1) {
        $os = preg_match('/OS (\d+)[_.]/', $raw, $osMatch) === 1 ? 'iOS ' . $osMatch[1] : 'iOS';
    } elseif (preg_match('/Mac OS X/i', $raw) === 1) {
        $os = 'macOS';
    } elseif (preg_match('/CrOS/i', $raw) === 1) {
        $os = 'ChromeOS';
    } elseif (preg_match('/Linux/i', $raw) === 1) {
        $os = 'Linux';
    }

    $botLabel = '';
    foreach ([
        'Googlebot' => 'Googlebot',
        'YandexBot' => 'YandexBot',
        'Bingbot' => 'Bingbot',
        'Mail.RU_Bot' => 'Mail.RU Bot',
        'DuckDuckBot' => 'DuckDuckBot',
        'Applebot' => 'Applebot',
        'TelegramBot' => 'TelegramBot',
        'HeadlessChrome' => 'Headless Chrome',
    ] as $needle => $label) {
        if (stripos($raw, $needle) !== false) {
            $botLabel = $label;
            break;
        }
    }
    if ($botLabel === ''
        && preg_match('/bot|crawler|spider|slurp|headless|curl\/|wget\/|python-requests|go-http-client|node-fetch|undici|libwww|okhttp|monitor/i', $raw) === 1) {
        $botLabel = 'Бот';
    }
    if ($botLabel !== '') {
        return [
            'browser' => $botLabel,
            'version' => '',
            'os' => $os,
            'device' => 'бот',
            'is_bot' => true,
            'label' => $botLabel . ' · бот',
            'key' => $key,
        ];
    }

    $device = 'компьютер';
    if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $raw) === 1
        || (stripos($raw, 'Android') !== false && stripos($raw, 'Mobile') === false)) {
        $device = 'планшет';
    } elseif (preg_match('/Mobi|iPhone|iPod|Windows Phone/i', $raw) === 1) {
        $device = 'смартфон';
    }

    $browser = 'Другой браузер';
    $version = '';
    foreach ([
        ['/YaBrowser\/(\d+)/i', 'Яндекс Браузер'],
        ['/SamsungBrowser\/(\d+)/i', 'Samsung Internet'],
        ['/Edg(?:e|A|iOS)?\/(\d+)/i', 'Edge'],
        ['/OPR\/(\d+)/i', 'Opera'],
        ['/Vivaldi\/(\d+)/i', 'Vivaldi'],
        ['/FxiOS\/(\d+)/i', 'Firefox'],
        ['/Firefox\/(\d+)/i', 'Firefox'],
        ['/CriOS\/(\d+)/i', 'Chrome'],
        ['/Chrome\/(\d+)/i', 'Chrome'],
        ['/Version\/(\d+)[\d.]*.*Safari\//i', 'Safari'],
        ['/MSIE (\d+)/i', 'Internet Explorer'],
        ['/Trident\//i', 'Internet Explorer'],
    ] as [$pattern, $name]) {
        if (preg_match($pattern, $raw, $browserMatch) === 1) {
            $browser = $name;
            $version = (string) ($browserMatch[1] ?? '');
            break;
        }
    }

    return [
        'browser' => $browser,
        'version' => $version,
        'os' => $os,
        'device' => $device,
        'is_bot' => false,
        'label' => $browser . ($version !== '' ? ' ' . $version : '') . ' · ' . $os . ' · ' . $device,
        'key' => $key,
    ];
}

function auditLog(string $action, string $details = ''): void
{
    try {
        $ua = describeUserAgent();
        appendJsonLine(AUDIT_FILE, [
            'at' => date('c'),
            'actor' => (string) (currentUser()['username'] ?? 'система'),
            'action' => $action,
            'details' => $details,
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'ua' => $ua['label'],
            'browser' => $ua['browser'],
            'os' => $ua['os'],
            'device' => $ua['device'],
        ]);
    } catch (Throwable $error) {
        error_log('Help audit log failed: ' . $error->getMessage());
    }
}

function readSynonyms(): array
{
    if (!is_file(SYNONYMS_FILE)) {
        return [];
    }
    $contents = file_get_contents(SYNONYMS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded) || !isset($decoded['groups']) || !is_array($decoded['groups'])) {
        return [];
    }
    $groups = [];
    foreach ($decoded['groups'] as $group) {
        if (!is_array($group)) {
            continue;
        }
        $words = array_values(array_filter(array_map(
            static fn($word): string => is_string($word) ? trim(lowerText($word)) : '',
            $group
        )));
        if (count($words) >= 2) {
            $groups[] = array_values(array_unique($words));
        }
    }
    return $groups;
}

function saveSynonyms(array $groups): void
{
    $lock = fopen(SYNONYMS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать настройки поиска.');
    }
    try {
        writeJsonAtomic(SYNONYMS_FILE, ['groups' => array_values($groups)]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function parseSynonymText(string $text): array
{
    $groups = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $words = array_values(array_filter(array_map(
            static fn(string $word): string => trim(lowerText($word)),
            explode(',', $line)
        ), static fn(string $word): bool => $word !== ''));
        $words = array_values(array_unique($words));
        if ($words !== []) {
            if (count($words) < 2) {
                throw new RuntimeException('В каждой строке должно быть не меньше двух слов через запятую.');
            }
            if (count($words) > 12) {
                throw new RuntimeException('В одной группе синонимов может быть не больше 12 слов.');
            }
            $groups[] = $words;
        }
    }
    if (count($groups) > 100) {
        throw new RuntimeException('Можно сохранить не больше 100 групп синонимов.');
    }
    return $groups;
}

function feedbackEntries(int $limit = 300): array
{
    return array_reverse(readJsonLines(FEEDBACK_FILE, $limit));
}

function feedbackArchiveEntries(int $limit = 0): array
{
    return array_reverse(readJsonLines(FEEDBACK_ARCHIVE_FILE, $limit));
}

function defaultFeedbackStats(): array
{
    return ['helpful' => 0, 'unhelpful' => 0, 'updated_at' => 0, 'updated_by' => ''];
}

function readFeedbackStats(): array
{
    if (!is_file(FEEDBACK_STATS_FILE)) {
        return [];
    }
    $contents = file_get_contents(FEEDBACK_STATS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])
        ? $decoded['pages']
        : [];
}

function feedbackCountsBySlug(bool $includeArchive = true): array
{
    $counts = [];
    $files = $includeArchive ? [FEEDBACK_FILE, FEEDBACK_ARCHIVE_FILE] : [FEEDBACK_FILE];
    foreach ($files as $file) {
        foreach (readJsonLines($file) as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $counts[$slug] ??= ['helpful' => 0, 'unhelpful' => 0];
            if (!empty($entry['helpful'])) {
                $counts[$slug]['helpful']++;
            } else {
                $counts[$slug]['unhelpful']++;
            }
        }
    }
    return $counts;
}

function feedbackStatsFor(string $slug, ?array $storedStats = null, ?array $allCounts = null): array
{
    $stored = $storedStats ?? readFeedbackStats();
    if (isset($stored[$slug]) && is_array($stored[$slug])) {
        $stats = array_replace(defaultFeedbackStats(), $stored[$slug]);
        $stats['helpful'] = max(0, (int) $stats['helpful']);
        $stats['unhelpful'] = max(0, (int) $stats['unhelpful']);
        return $stats;
    }
    $derived = ($allCounts ?? feedbackCountsBySlug(true))[$slug] ?? ['helpful' => 0, 'unhelpful' => 0];
    return array_replace(defaultFeedbackStats(), $derived);
}

/**
 * Store plus/minus counters for an article. $compute receives the current
 * [helpful, unhelpful] pair (stored manually or counted from feedback) and
 * returns the new pair.
 */
function writeFeedbackStats(string $slug, callable $compute, string $updatedBy): array
{
    $lock = fopen(FEEDBACK_STATS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить статистику отзывов.');
    }
    try {
        $pages = readFeedbackStats();
        $stored = isset($pages[$slug]) && is_array($pages[$slug]) ? $pages[$slug] : null;
        if ($stored === null) {
            $stored = feedbackCountsBySlug(true)[$slug] ?? ['helpful' => 0, 'unhelpful' => 0];
        }
        [$helpful, $unhelpful] = $compute(
            max(0, (int) ($stored['helpful'] ?? 0)),
            max(0, (int) ($stored['unhelpful'] ?? 0))
        );
        $pages[$slug] = [
            'helpful' => max(0, (int) $helpful),
            'unhelpful' => max(0, (int) $unhelpful),
            'updated_at' => time(),
            'updated_by' => $updatedBy,
        ];
        writeJsonAtomic(FEEDBACK_STATS_FILE, ['pages' => $pages]);
        return $pages[$slug];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function archiveFeedbackForSlug(string $slug, string $archivedBy): int
{
    $lock = fopen(FEEDBACK_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось перенести отзывы в архив.');
    }
    try {
        $remaining = [];
        $archived = 0;
        $archivedAt = date('c');
        foreach (readJsonLines(FEEDBACK_FILE) as $entry) {
            if ((string) ($entry['slug'] ?? '') !== $slug) {
                $remaining[] = $entry;
                continue;
            }
            $entry['archived_at'] = $archivedAt;
            $entry['archived_by'] = $archivedBy;
            appendJsonLine(FEEDBACK_ARCHIVE_FILE, $entry);
            $archived++;
        }
        if ($archived > 0) {
            $contents = '';
            foreach ($remaining as $entry) {
                $contents .= json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
            }
            writeTextAtomic(FEEDBACK_FILE, $contents);
        }
        return $archived;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Stable anonymous reader id for one vote per article. Stored in a long-lived
 * cookie and mirrored in the session when cookies are unavailable.
 */
function feedbackVoterId(bool $create = true): string
{
    static $voter = null;
    if (is_string($voter)) {
        return $voter;
    }
    $cookie = $_COOKIE['help_voter'] ?? '';
    if (is_string($cookie) && preg_match('/^[a-f0-9]{32}$/', $cookie) === 1) {
        $_SESSION['feedback_voter'] = $cookie;
        return $voter = $cookie;
    }
    $sessionVoter = $_SESSION['feedback_voter'] ?? '';
    if (is_string($sessionVoter) && preg_match('/^[a-f0-9]{32}$/', $sessionVoter) === 1) {
        $voter = $sessionVoter;
        if (!headers_sent()) {
            setcookie('help_voter', $voter, [
                'expires' => time() + 31536000,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        return $voter;
    }
    if (!$create) {
        return '';
    }
    $voter = bin2hex(random_bytes(16));
    $_SESSION['feedback_voter'] = $voter;
    if (!headers_sent()) {
        setcookie('help_voter', $voter, [
            'expires' => time() + 31536000,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $voter;
}

function feedbackVoteFor(string $slug, string $voterId): ?array
{
    if ($voterId === '') {
        return null;
    }
    $voterHash = hash('sha256', $voterId);
    foreach (readJsonLines(FEEDBACK_FILE) as $entry) {
        $stored = is_string($entry['voter'] ?? null) ? $entry['voter'] : '';
        if ((string) ($entry['slug'] ?? '') === $slug && $stored !== '' && hash_equals($stored, $voterHash)) {
            return $entry;
        }
    }
    return null;
}

/**
 * Simple anti-spam throttle: per-voter burst limit (and a much looser per-IP
 * ceiling that also covers visitors who clear cookies). Records the attempt.
 */
function feedbackThrottle(string $ip, string $voterId): void
{
    $now = time();
    $voterKey = 'voter:' . hash('sha256', $voterId);
    $ipKey = 'ip:' . hash('sha256', $ip !== '' ? $ip : 'unknown');
    $lock = fopen(FEEDBACK_THROTTLE_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось проверить частоту отзывов. Повторите через минуту.');
    }
    try {
        $buckets = [];
        if (is_file(FEEDBACK_THROTTLE_FILE)) {
            $decoded = json_decode((string) file_get_contents(FEEDBACK_THROTTLE_FILE), true);
            if (is_array($decoded) && isset($decoded['buckets']) && is_array($decoded['buckets'])) {
                $buckets = $decoded['buckets'];
            }
        }
        $recent = [];
        foreach ($buckets as $key => $timestamps) {
            if (!is_array($timestamps)) {
                continue;
            }
            $kept = [];
            foreach ($timestamps as $timestamp) {
                $timestamp = (int) $timestamp;
                if ($timestamp > $now - FEEDBACK_THROTTLE_WINDOW && $timestamp <= $now + 60) {
                    $kept[] = $timestamp;
                }
            }
            if ($kept !== []) {
                $recent[(string) $key] = $kept;
            }
        }
        $voterAttempts = $recent[$voterKey] ?? [];
        $lastAttempt = $voterAttempts === [] ? 0 : max($voterAttempts);
        if ($lastAttempt > 0 && $now - $lastAttempt < FEEDBACK_THROTTLE_MIN_INTERVAL) {
            throw new RuntimeException('Слишком часто отправляете отзыв. Подождите пару секунд и попробуйте снова.');
        }
        if (count($voterAttempts) >= FEEDBACK_THROTTLE_MAX_VOTER) {
            $wait = max(1, (int) ceil((min($voterAttempts) + FEEDBACK_THROTTLE_WINDOW - $now) / 60));
            throw new RuntimeException('Слишком много отзывов подряд. Попробуйте через ' . $wait . ' мин.');
        }
        $ipAttempts = $recent[$ipKey] ?? [];
        if (count($ipAttempts) >= FEEDBACK_THROTTLE_MAX_IP) {
            $wait = max(1, (int) ceil((min($ipAttempts) + FEEDBACK_THROTTLE_WINDOW - $now) / 60));
            throw new RuntimeException('Слишком много отзывов с этого адреса. Попробуйте через ' . $wait . ' мин.');
        }
        $recent[$voterKey] = array_merge($voterAttempts, [$now]);
        $recent[$ipKey] = array_merge($ipAttempts, [$now]);
        writeJsonAtomic(FEEDBACK_THROTTLE_FILE, ['buckets' => $recent]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Create or update the reader's vote for an article. One reader keeps one
 * active entry per article, so changing the choice never double-counts it.
 *
 * @return array{status: string, old_helpful: ?bool, new_helpful: bool}
 */
function recordFeedbackVote(string $slug, string $voterHash, bool $helpful, string $comment, string $actor, string $ip): array
{
    $lock = fopen(FEEDBACK_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить отзыв. Попробуйте ещё раз.');
    }
    try {
        $entries = readJsonLines(FEEDBACK_FILE);
        $now = date('c');
        $index = null;
        foreach ($entries as $entryIndex => $entry) {
            $stored = is_string($entry['voter'] ?? null) ? $entry['voter'] : '';
            if ((string) ($entry['slug'] ?? '') === $slug && $voterHash !== '' && $stored !== '' && hash_equals($stored, $voterHash)) {
                $index = $entryIndex;
                break;
            }
        }
        if ($index === null) {
            $entry = [
                'at' => $now,
                'slug' => $slug,
                'helpful' => $helpful,
                'comment' => $comment,
                'actor' => $actor,
                'ip' => $ip,
            ];
            if ($voterHash !== '') {
                $entry['voter'] = $voterHash;
            }
            appendJsonLine(FEEDBACK_FILE, $entry);
            return ['status' => 'created', 'old_helpful' => null, 'new_helpful' => $helpful];
        }
        $existing = $entries[$index];
        $oldHelpful = !empty($existing['helpful']);
        $oldComment = (string) ($existing['comment'] ?? '');
        $nextComment = $comment !== '' ? $comment : $oldComment;
        if ($oldHelpful === $helpful && $nextComment === $oldComment) {
            return ['status' => 'same', 'old_helpful' => $oldHelpful, 'new_helpful' => $helpful];
        }
        $entries[$index] = array_replace($existing, [
            'helpful' => $helpful,
            'comment' => $nextComment,
            'at' => $now,
            'updated_at' => $now,
            'actor' => $actor !== '' ? $actor : (string) ($existing['actor'] ?? ''),
            'ip' => $ip,
            'voter' => $voterHash,
        ]);
        $contents = '';
        foreach ($entries as $entry) {
            $contents .= json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
        }
        writeTextAtomic(FEEDBACK_FILE, $contents);
        return ['status' => 'updated', 'old_helpful' => $oldHelpful, 'new_helpful' => $helpful];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function searchLogEntries(int $limit = 5000): array
{
    return readJsonLines(SEARCH_LOG_FILE, $limit);
}

function auditEntries(int $limit = 200): array
{
    return array_reverse(readJsonLines(AUDIT_FILE, $limit));
}

function defaultFeedbackStatus(): array
{
    return ['status' => 'new', 'assignee' => '', 'response' => '', 'updated_at' => 0, 'updated_by' => ''];
}

function readFeedbackStatuses(): array
{
    if (!is_file(FEEDBACK_STATUS_FILE)) {
        return [];
    }
    $contents = file_get_contents(FEEDBACK_STATUS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])
        ? $decoded['pages']
        : [];
}

function feedbackStatusFor(string $slug): array
{
    $statuses = readFeedbackStatuses();
    $status = isset($statuses[$slug]) && is_array($statuses[$slug]) ? $statuses[$slug] : [];
    $status = array_replace(defaultFeedbackStatus(), $status);
    if (!in_array($status['status'], ['new', 'progress', 'resolved'], true)) {
        $status['status'] = 'new';
    }
    return $status;
}

function updateFeedbackStatus(string $slug, array $fields): void
{
    $lock = fopen(FEEDBACK_STATUS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить статус отзыва.');
    }
    try {
        $pages = readFeedbackStatuses();
        $pages[$slug] = array_replace(defaultFeedbackStatus(), $pages[$slug] ?? [], $fields);
        writeJsonAtomic(FEEDBACK_STATUS_FILE, ['pages' => $pages]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function readPageViews(): array
{
    if (!is_file(PAGE_VIEWS_FILE)) {
        return [];
    }
    $contents = file_get_contents(PAGE_VIEWS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])
        ? $decoded['pages']
        : [];
}

function recordPageView(string $slug): void
{
    if (!validSlug($slug)) {
        return;
    }
    $ua = describeUserAgent();
    if ($ua['is_bot']) {
        return;
    }
    $lock = fopen(PAGE_VIEWS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        return;
    }
    try {
        $pages = readPageViews();
        $entry = isset($pages[$slug]) && is_array($pages[$slug]) ? $pages[$slug] : [];
        $devices = isset($entry['devices']) && is_array($entry['devices']) ? $entry['devices'] : [];
        $browsers = isset($entry['browsers']) && is_array($entry['browsers']) ? $entry['browsers'] : [];
        $devices[$ua['device']] = (int) ($devices[$ua['device']] ?? 0) + 1;
        $browsers[$ua['browser']] = (int) ($browsers[$ua['browser']] ?? 0) + 1;
        $pages[$slug] = [
            'views' => (int) ($entry['views'] ?? 0) + 1,
            'first_viewed' => (int) ($entry['first_viewed'] ?? time()),
            'last_viewed' => time(),
            'devices' => $devices,
            'browsers' => $browsers,
        ];
        writeJsonAtomic(PAGE_VIEWS_FILE, ['pages' => $pages]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function internalLinkSlugs(string $markdown): array
{
    preg_match_all('/\[\[([a-z0-9-]+)(?:\|[^\]]+)?\]\]/i', $markdown, $matches);
    return array_values(array_unique(array_map('strtolower', $matches[1] ?? [])));
}

function missingInternalLinks(string $markdown, array $existingSlugs): array
{
    $missing = [];
    foreach (internalLinkSlugs($markdown) as $slug) {
        if (!in_array($slug, $existingSlugs, true)) {
            $missing[] = $slug;
        }
    }
    return $missing;
}

function backlinkPages(string $slug, array $pages): array
{
    $backlinks = [];
    foreach ($pages as $page) {
        if ($page['slug'] === $slug) {
            continue;
        }
        $markdown = file_get_contents(pagePath($page['slug']));
        if (is_string($markdown) && in_array($slug, internalLinkSlugs($markdown), true)) {
            $backlinks[] = $page;
        }
    }
    return $backlinks;
}

function brokenInternalLinks(array $pages): array
{
    $existing = array_map(static fn(array $page): string => (string) $page['slug'], $pages);
    $broken = [];
    foreach ($pages as $page) {
        $markdown = file_get_contents(pagePath($page['slug']));
        if (!is_string($markdown)) {
            continue;
        }
        $missing = missingInternalLinks($markdown, $existing);
        if ($missing !== []) {
            $broken[$page['slug']] = $missing;
        }
    }
    return $broken;
}

function validSlug(string $slug): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) === 1;
}

function articleDirectory(string $slug): string
{
    if (!validSlug($slug)) {
        throw new InvalidArgumentException('Укажите адрес статьи латинскими буквами, цифрами и дефисами.');
    }
    return ARTICLES_DIR . '/' . $slug;
}

function pagePath(string $slug): string
{
    return articleDirectory($slug) . '/article.md';
}

function ensureArticleDirectory(string $slug): string
{
    $directory = articleDirectory($slug);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог статьи: ' . $slug);
    }
    return $directory;
}

function removeArticleDirectory(string $slug): void
{
    $directory = articleDirectory($slug);
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            @rmdir($path);
        } elseif (!@unlink($path)) {
            throw new RuntimeException('Не удалось удалить файл статьи: ' . basename($path));
        }
    }
    if (!@rmdir($directory) && is_dir($directory)) {
        throw new RuntimeException('Не удалось удалить каталог статьи.');
    }
}

function writeTextAtomic(string $path, string $contents, int $mode = 0640): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог: ' . $directory);
    }
    $temporary = tempnam($directory, 'help-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить файл данных.');
    }
    try {
        if (file_put_contents($temporary, $contents, LOCK_EX) === false
            || !chmod($temporary, $mode)
            || !rename($temporary, $path)) {
            throw new RuntimeException('Не удалось сохранить файл: ' . basename($path));
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function attachmentNamePattern(): string
{
    return '[a-f0-9]{16}\.[a-z0-9]{2,8}';
}

/**
 * Move legacy flat pages and their uploads into per-article directories.
 * Legacy URLs like ?action=file&name=... are rewritten to include the article slug.
 */
function migrateLegacyStorage(): void
{
    $marker = DATA_DIR . '/.articles-migrated';
    if (is_file($marker)) {
        return;
    }
    $legacyPages = glob(PAGES_DIR . '/*.md') ?: [];
    if ($legacyPages !== []) {
        $backupDirectory = DATA_DIR . '/backup/legacy-' . date('Ymd-His');
        if (!is_dir($backupDirectory . '/pages') && !mkdir($backupDirectory . '/pages', 0750, true) && !is_dir($backupDirectory . '/pages')) {
            throw new RuntimeException('Не удалось создать резервную копию перед переносом статей.');
        }
        if (!is_dir($backupDirectory . '/uploads') && !mkdir($backupDirectory . '/uploads', 0750, true) && !is_dir($backupDirectory . '/uploads')) {
            throw new RuntimeException('Не удалось создать резервную копию вложений.');
        }
        foreach ($legacyPages as $path) {
            if (is_file($path)) {
                copy($path, $backupDirectory . '/pages/' . basename($path));
            }
        }
        foreach (glob(UPLOADS_DIR . '/*') ?: [] as $uploadPath) {
            if (is_file($uploadPath) && basename($uploadPath) !== '.gitkeep') {
                copy($uploadPath, $backupDirectory . '/uploads/' . basename($uploadPath));
            }
        }
    }
    $usage = [];
    $markdownBySlug = [];
    $namesBySlug = [];
    foreach ($legacyPages as $path) {
        $slug = basename($path, '.md');
        if (!validSlug($slug)) {
            continue;
        }
        $markdown = file_get_contents($path);
        if ($markdown === false) {
            continue;
        }
        $markdownBySlug[$slug] = $markdown;
        $names = array_keys(attachmentReferences($markdown));
        $namesBySlug[$slug] = $names;
        foreach ($names as $name) {
            $usage[$name][] = $slug;
        }
    }

    $namePattern = attachmentNamePattern();
    foreach ($markdownBySlug as $slug => $markdown) {
        $targetDirectory = ensureArticleDirectory($slug);
        $rewritten = preg_replace_callback(
            '/\?action=file&(?:amp;)?name=(' . $namePattern . ')(?![a-z0-9.])/i',
            static function (array $match) use ($slug): string {
                return '?action=file&page=' . $slug . '&name=' . $match[1];
            },
            $markdown
        ) ?? $markdown;
        $targetFile = $targetDirectory . '/article.md';
        if (!is_file($targetFile)) {
            writeTextAtomic($targetFile, rtrim($rewritten) . PHP_EOL);
        }
        foreach ($namesBySlug[$slug] ?? [] as $name) {
            $source = UPLOADS_DIR . '/' . $name;
            $destination = $targetDirectory . '/' . $name;
            if (is_file($source) && !is_file($destination)) {
                if (!copy($source, $destination)) {
                    throw new RuntimeException('Не удалось перенести вложение ' . $name . ' в статью ' . $slug . '.');
                }
                @chmod($destination, 0640);
            }
        }
        $legacyPath = PAGES_DIR . '/' . $slug . '.md';
        if (is_file($legacyPath)) {
            @unlink($legacyPath);
        }
    }

    foreach (array_keys($usage) as $name) {
        $source = UPLOADS_DIR . '/' . $name;
        if (is_file($source)) {
            @unlink($source);
        }
    }
    foreach (glob(UPLOADS_DIR . '/.gitkeep') ?: [] as $keep) {
        // Keep the legacy folder for backwards compatibility with rollbacks.
        unset($keep);
    }
    if (!is_file(UPLOAD_META_FILE) || trim((string) file_get_contents(UPLOAD_META_FILE)) !== '') {
        writeJsonAtomic(UPLOAD_META_FILE, ['uploads' => []]);
    }
    file_put_contents($marker, date('c') . PHP_EOL, LOCK_EX);
}

function stagingToken(): string
{
    $username = (string) ($_SESSION['user']['username'] ?? 'guest');
    return substr(hash('sha256', session_id() . '|' . $username), 0, 16);
}

function stagingDirectory(): string
{
    $directory = STAGING_DIR . '/' . stagingToken();
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать временный каталог вложений.');
    }
    return $directory;
}

function cleanStagingUploads(): void
{
    $directory = stagingDirectory();
    foreach (glob($directory . '/*') ?: [] as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Remove abandoned staging folders/files older than the TTL. Runs at most
 * once per STAGING_CLEANUP_INTERVAL to keep page requests cheap.
 */
function cleanupStaleStaging(int $maxAge = STAGING_TTL_SECONDS, bool $force = false): int
{
    if (!is_dir(STAGING_DIR)) {
        return 0;
    }
    $marker = DATA_DIR . '/.staging-cleanup';
    if (!$force && is_file($marker) && time() - (int) @filemtime($marker) < STAGING_CLEANUP_INTERVAL) {
        return 0;
    }
    @touch($marker);
    $cutoff = time() - $maxAge;
    $removed = 0;
    foreach (scandir(STAGING_DIR) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = STAGING_DIR . '/' . $entry;
        if (is_link($path)) {
            continue;
        }
        if (is_file($path)) {
            if ((int) @filemtime($path) < $cutoff && @unlink($path)) {
                $removed++;
            }
            continue;
        }
        if (!is_dir($path) || preg_match('/^[a-f0-9]{16}$/', $entry) !== 1) {
            continue;
        }
        $empty = true;
        foreach (scandir($path) ?: [] as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $childPath = $path . '/' . $child;
            if (is_file($childPath) && !is_link($childPath)) {
                if ((int) @filemtime($childPath) >= $cutoff) {
                    $empty = false;
                } elseif (@unlink($childPath)) {
                    $removed++;
                } else {
                    $empty = false;
                }
            } else {
                $empty = false;
            }
        }
        if ($empty) {
            @rmdir($path);
        }
    }
    return $removed;
}

function maybeCleanupStaging(): void
{
    try {
        cleanupStaleStaging();
    } catch (Throwable $cleanupError) {
        error_log('Help staging cleanup failed: ' . $cleanupError->getMessage());
    }
}

function pageTitle(string $markdown, string $fallback): string
{
    if (preg_match('/^\s*#\s+(.+)$/m', $markdown, $matches) === 1) {
        return trim($matches[1]);
    }
    return $fallback;
}

function plainSearchText(string $markdown): string
{
    $text = preg_replace('/^#{1,6}\s*/m', '', $markdown) ?? $markdown;
    $text = preg_replace('/!\[([^\]]*)\]\([^)]+\)/', '$1', $text) ?? $text;
    $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $text) ?? $text;
    $text = preg_replace('/\[\[[a-z0-9-]+\|([^\]]+)\]\]/i', '$1', $text) ?? $text;
    $text = preg_replace('/\[\[([a-z0-9-]+)\]\]/i', '$1', $text) ?? $text;
    $text = str_replace(['**', '__', '`'], '', $text);
    $text = preg_replace('/^\s*[-*+]\s+/m', '', $text) ?? $text;
    return trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? $text);
}

function getPages(): array
{
    $pages = [];
    foreach (glob(ARTICLES_DIR . '/*/article.md') ?: [] as $path) {
        $slug = basename(dirname($path));
        if (!validSlug($slug)) {
            continue;
        }
        $markdown = file_get_contents($path);
        if ($markdown === false) {
            throw new RuntimeException('Не удалось прочитать статью: ' . $slug);
        }
        $meta = pageMetaFor($slug);
        $pages[] = [
            'slug' => $slug,
            'title' => pageTitle($markdown, $slug),
            'searchText' => plainSearchText($markdown),
            'category' => (string) $meta['category'],
            'pinned' => (bool) $meta['pinned'],
            'width' => (string) ($meta['width'] ?? ''),
            'updated_at' => (int) $meta['updated_at'],
            'updated_by' => (string) $meta['updated_by'],
        ];
    }
    usort($pages, static fn(array $a, array $b): int => strcasecmp($a['title'], $b['title']));
    return $pages;
}

function pageCategories(array $pages): array
{
    $categories = [];
    foreach ($pages as $page) {
        $category = trim((string) ($page['category'] ?? ''));
        if ($category === '') {
            $category = 'Общее';
        }
        $categories[$category] = true;
    }
    $names = array_keys($categories);
    usort($names, static function (string $a, string $b): int {
        if ($a === 'Общее') {
            return 1;
        }
        if ($b === 'Общее') {
            return -1;
        }
        return strcasecmp($a, $b);
    });
    return $names;
}

function relatedPages(string $slug, array $pages): array
{
    $bySlug = [];
    foreach ($pages as $page) {
        $bySlug[$page['slug']] = $page;
    }
    $scores = [];
    $current = is_file(pagePath($slug)) ? file_get_contents(pagePath($slug)) : '';
    if (is_string($current) && $current !== '') {
        preg_match_all('/\[\[([a-z0-9-]+)/i', $current, $links);
        foreach (array_unique($links[1] ?? []) as $linked) {
            if ($linked !== $slug && isset($bySlug[$linked])) {
                $scores[$linked] = ($scores[$linked] ?? 0) + 3;
            }
        }
        foreach ($pages as $page) {
            if ($page['slug'] === $slug) {
                continue;
            }
            $markdown = file_get_contents(pagePath($page['slug']));
            if (is_string($markdown) && preg_match('/\[\[(?:' . preg_quote($slug, '/') . ')(?:\||\]\])/i', $markdown) === 1) {
                $scores[$page['slug']] = ($scores[$page['slug']] ?? 0) + 2;
            }
        }
    }
    foreach ($pages as $page) {
        if ($page['slug'] === $slug) {
            continue;
        }
        $currentCategory = $bySlug[$slug]['category'] ?? 'Общее';
        if (($page['category'] ?? 'Общее') === $currentCategory) {
            $scores[$page['slug']] = ($scores[$page['slug']] ?? 0) + 1;
        }
    }
    arsort($scores);
    $related = [];
    foreach (array_keys($scores) as $relatedSlug) {
        if (isset($bySlug[$relatedSlug])) {
            $related[] = $bySlug[$relatedSlug];
        }
        if (count($related) >= 3) {
            break;
        }
    }
    return $related;
}

function safeMarkdownUrl(string $url): ?string
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '' || preg_match('/[\r\n\x00]/', $url) === 1) {
        return null;
    }
    if (preg_match('/^#[-a-zA-Z0-9_]+$/', $url) === 1) {
        return $url;
    }
    if (preg_match('/^\?action=file&([^#\s]+)$/', $url, $matches) === 1) {
        parse_str(str_replace('&amp;', '&', $matches[1]), $query);
        $name = is_string($query['name'] ?? null) ? $query['name'] : '';
        if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
            return null;
        }
        $canonical = '?action=file';
        $page = is_string($query['page'] ?? null) ? $query['page'] : '';
        $stage = is_string($query['stage'] ?? null) ? $query['stage'] : '';
        if ($page !== '' && validSlug($page)) {
            $canonical .= '&page=' . $page;
        } elseif ($stage !== '' && preg_match('/^[a-f0-9]{16}$/', $stage) === 1) {
            $canonical .= '&stage=' . $stage;
        } elseif ($page !== '' || $stage !== '') {
            return null;
        }
        $canonical .= '&name=' . $name;
        $width = is_string($query['width'] ?? null) ? $query['width'] : '';
        if (in_array($width, ['25', '50', '75', '100'], true)) {
            $canonical .= '&width=' . $width;
        }
        return $canonical;
    }
    if (preg_match('/^\?action=icon&set=([a-f0-9]{16})&name=([a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp))$/i', $url, $matches) === 1) {
        return '?action=icon&set=' . strtolower($matches[1]) . '&name=' . strtolower($matches[2]);
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
        return $url;
    }
    return null;
}

function inlineMarkdown(string $text): string
{
    $text = h($text);
    $protected = [];
    $protect = static function (string $html) use (&$protected): string {
        $key = "\x1A" . count($protected) . "\x1A";
        $protected[$key] = $html;
        return $key;
    };
    $scaleControls = static function (int $selected = 100): string {
        $controls = '';
        foreach ([25, 50, 75, 100] as $scale) {
            $controls .= '<button class="image-scale-button" type="button" data-image-scale="' . $scale
                . '" aria-label="Ширина ' . $scale . '%" aria-pressed="' . ($scale === $selected ? 'true' : 'false') . '">'
                . $scale . '%</button>';
        }
        return '<span class="image-scale-controls" role="group" aria-label="Ширина медиа">' . $controls . '</span>';
    };
    $mediaScale = static function (string $url): int {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $params);
        $width = (string) ($params['width'] ?? '100');
        return in_array($width, ['25', '50', '75', '100'], true) ? (int) $width : 100;
    };

    $text = preg_replace_callback('/\[\[([a-z0-9-]+)(?:\|([^\]]+))?\]\]/', static function (array $matches) use ($protect): string {
        $slug = $matches[1];
        $label = $matches[2] ?? $slug;
        return $protect('<a href="?page=' . rawurlencode($slug) . '">' . $label . '</a>');
    }, $text) ?? $text;

    $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)]+)\)/', static function (array $matches) use ($protect, $scaleControls, $mediaScale): string {
        $url = safeMarkdownUrl($matches[2]);
        if ($url === null) {
            return h($matches[1]);
        }
        $label = h($matches[1]);
        if (str_starts_with($url, '?action=icon&')) {
            return $protect('<img class="inline-icon" src="' . h($url) . '" alt="' . $label . '" loading="lazy" decoding="async">');
        }
        $scale = $mediaScale($url);
        $controls = $scaleControls($scale);
        return $protect('<figure class="article-image-figure" data-scale="' . $scale . '">'
            . '<img class="article-image" src="' . h($url) . '" alt="' . $label . '" loading="lazy" decoding="async" tabindex="0" data-lightbox>'
            . '<figcaption class="media-caption"><span>' . ($label !== '' ? $label : 'Изображение') . '</span>'
            . $controls . '</figcaption>'
            . '</figure>');
    }, $text) ?? $text;

    $text = preg_replace_callback('/\[(video|slides):([^\]]+)\]\(([^)]+)\)/', static function (array $matches) use ($protect, $scaleControls, $mediaScale): string {
        $url = safeMarkdownUrl($matches[3]);
        if ($url === null || preg_match('/^\?action=file&(?:[^#\s]*&)?name=[a-f0-9]{16}\.(mp4|webm|ogv|pdf)(?:&[^#\s]*)?$/i', $url, $file) !== 1) {
            return h($matches[2]);
        }
        $label = h($matches[2]);
        $scale = $mediaScale($url);
        $controls = $scaleControls($scale);
        if ($matches[1] === 'video' && in_array(strtolower($file[1]), ['mp4', 'webm', 'ogv'], true)) {
            $mime = match (strtolower($file[1])) {
                'mp4' => 'video/mp4',
                'webm' => 'video/webm',
                default => 'video/ogg',
            };
            return $protect('<figure class="article-video" data-scale="' . $scale . '"><video controls preload="metadata" playsinline>'
                . '<source src="' . h($url) . '#t=0.1" type="' . $mime . '">'
                . 'Ваш браузер не поддерживает встроенное видео.</video>'
                . '<figcaption class="media-caption"><span>' . $label . '</span>'
                . '<span class="media-caption-actions">' . $controls
                . '<a href="' . h($url) . '" download>Скачать видео</a></span></figcaption></figure>');
        }
        if ($matches[1] === 'slides' && strtolower($file[1]) === 'pdf') {
            return $protect('<section class="article-slides" data-scale="' . $scale . '" aria-label="Презентация: ' . $label . '">'
                . '<iframe src="' . h($url) . '" title="Презентация: ' . $label . '" loading="lazy"></iframe>'
                . '<p class="media-caption"><span>' . $label . '</span>'
                . '<span class="media-caption-actions">' . $controls
                . '<a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">Открыть презентацию отдельно</a></span></p>'
                . '</section>');
        }
        return h($matches[2]);
    }, $text) ?? $text;

    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', static function (array $matches) use ($protect): string {
        $url = safeMarkdownUrl($matches[2]);
        if ($url === null) {
            return $matches[1];
        }
        $external = preg_match('/^https?:/i', $url) === 1;
        $attributes = $external ? ' target="_blank" rel="noopener noreferrer"' : '';
        return $protect('<a href="' . h($url) . '"' . $attributes . '>' . $matches[1] . '</a>');
    }, $text) ?? $text;

    $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text) ?? $text;
    $text = preg_replace('/\*\*(.+?)\*\*|__(.+?)__/', '<strong>$1$2</strong>', $text) ?? $text;
    $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)|(?<!_)_([^_]+)_(?!_)/', '<em>$1$2</em>', $text) ?? $text;

    return strtr($text, $protected);
}

function headingId(string $text, int $number): string
{
    return 'section-' . $number;
}

function unicodeLength(string $value): int
{
    $count = preg_match_all('/./us', $value);
    return $count === false ? PHP_INT_MAX : $count;
}

function lowerText(string $value): string
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value);
    }
    $lower = strtolower($value);
    return strtr($lower, [
        'А' => 'а', 'Б' => 'б', 'В' => 'в', 'Г' => 'г', 'Д' => 'д', 'Е' => 'е', 'Ё' => 'ё',
        'Ж' => 'ж', 'З' => 'з', 'И' => 'и', 'Й' => 'й', 'К' => 'к', 'Л' => 'л', 'М' => 'м',
        'Н' => 'н', 'О' => 'о', 'П' => 'п', 'Р' => 'р', 'С' => 'с', 'Т' => 'т', 'У' => 'у',
        'Ф' => 'ф', 'Х' => 'х', 'Ц' => 'ц', 'Ч' => 'ч', 'Ш' => 'ш', 'Щ' => 'щ', 'Ъ' => 'ъ',
        'Ы' => 'ы', 'Ь' => 'ь', 'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я',
    ]);
}

function firstCharacters(string $value, int $limit): string
{
    if ($limit <= 0) {
        return '';
    }
    return preg_match('/^.{0,' . $limit . '}/us', $value, $matches) === 1 ? $matches[0] : $value;
}

function defaultSiteLinks(): array
{
    return [
        ['id' => '1111111111111111', 'label' => 'Портал сотрудника', 'url' => 'https://portal.example.com/'],
        ['id' => '2222222222222222', 'label' => 'Веб-почта', 'url' => 'https://mail.example.com/'],
        ['id' => '3333333333333333', 'label' => 'Телефонный справочник', 'url' => 'https://phonebook.example.com/'],
    ];
}

function validateSiteLink(string $label, string $url): array
{
    $label = trim($label);
    $url = trim($url);
    if ($label === '' || unicodeLength($label) > 50 || preg_match('/[\p{C}]/u', $label) === 1) {
        throw new RuntimeException('Название ссылки должно содержать от 1 до 50 печатных символов.');
    }
    if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
        throw new RuntimeException('Укажите корректный адрес ссылки без пробелов.');
    }
    $parts = parse_url($url);
    $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
    if (!is_array($parts)
        || !in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)
        || (in_array($scheme, ['http', 'https'], true) && empty($parts['host']))
        || (in_array($scheme, ['mailto', 'tel'], true) && empty($parts['path']))
        || isset($parts['user'])
        || isset($parts['pass'])) {
        throw new RuntimeException('Разрешены только полные адреса http, https, mailto и tel.');
    }
    return ['label' => $label, 'url' => $url];
}

function readSiteLinks(): array
{
    if (!is_file(SITE_LINKS_FILE)) {
        return defaultSiteLinks();
    }
    $contents = file_get_contents(SITE_LINKS_FILE);
    $stored = $contents === false ? null : json_decode($contents, true);
    if (!is_array($stored) || !isset($stored['links']) || !is_array($stored['links']) || count($stored['links']) > 12) {
        throw new RuntimeException('Файл data/site-links.json повреждён или имеет неверный формат.');
    }

    $links = [];
    foreach ($stored['links'] as $link) {
        if (!is_array($link)
            || !isset($link['id'], $link['label'], $link['url'])
            || !is_string($link['id'])
            || preg_match('/^[a-f0-9]{16}$/', $link['id']) !== 1
            || !is_string($link['label'])
            || !is_string($link['url'])) {
            throw new RuntimeException('В data/site-links.json обнаружена некорректная ссылка.');
        }
        $links[] = ['id' => $link['id']] + validateSiteLink($link['label'], $link['url']);
    }
    return $links;
}

function updateSiteLinks(callable $update): array
{
    $lock = fopen(DATA_DIR . '/site-links.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать список полезных ссылок.');
    }
    $temporary = null;
    try {
        $links = $update(readSiteLinks());
        if (!is_array($links) || count($links) > 12) {
            throw new RuntimeException('Можно сохранить не более 12 полезных ссылок.');
        }
        $json = json_encode(['links' => $links], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $temporary = tempnam(DATA_DIR, 'links-');
        if ($temporary === false
            || file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
            || !chmod($temporary, 0640)
            || !rename($temporary, SITE_LINKS_FILE)) {
            throw new RuntimeException('Не удалось сохранить список полезных ссылок.');
        }
        return $links;
    } finally {
        if (is_string($temporary) && is_file($temporary)) {
            unlink($temporary);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function articleWidthChoices(): array
{
    return [
        'narrow' => 'Узкая — 680 px',
        'medium' => 'Средняя — 860 px',
        'wide' => 'Широкая — 1040 px',
        'full' => 'На всю ширину',
    ];
}

function fontChoices(): array
{
    return [
        'segoe' => '"Segoe UI", Arial, sans-serif',
        'arial' => 'Arial, Helvetica, sans-serif',
        'verdana' => 'Verdana, Geneva, sans-serif',
        'georgia' => 'Georgia, "Times New Roman", serif',
        'times' => '"Times New Roman", Times, serif',
        'system' => 'system-ui, -apple-system, "Segoe UI", sans-serif',
        'consolas' => 'Consolas, "Courier New", monospace',
        'courier' => '"Courier New", Courier, monospace',
    ];
}

function fontGroups(): array
{
    return [
        'article' => ['label' => 'Текст статьи', 'font' => 'segoe', 'size' => 15, 'min' => 11, 'max' => 30],
        'h1' => ['label' => 'Заголовок H1', 'font' => 'segoe', 'size' => 52, 'min' => 20, 'max' => 96],
        'h2' => ['label' => 'Заголовки H2', 'font' => 'segoe', 'size' => 20, 'min' => 13, 'max' => 48],
        'h3' => ['label' => 'Заголовки H3', 'font' => 'segoe', 'size' => 16, 'min' => 12, 'max' => 36],
        'menu' => ['label' => 'Меню и навигация', 'font' => 'segoe', 'size' => 14, 'min' => 10, 'max' => 24],
        'button' => ['label' => 'Кнопки', 'font' => 'segoe', 'size' => 12, 'min' => 9, 'max' => 20],
        'caption' => ['label' => 'Подписи и служебный текст', 'font' => 'segoe', 'size' => 11, 'min' => 8, 'max' => 20],
        'code' => ['label' => 'Код', 'font' => 'consolas', 'size' => 13, 'min' => 9, 'max' => 24],
    ];
}

function defaultFontSettings(): array
{
    $fonts = [];
    foreach (fontGroups() as $key => $group) {
        $fonts[$key] = ['family' => $group['font'], 'size' => $group['size']];
    }
    return $fonts;
}

function defaultSettings(): array
{
    return [
        'default_page' => '',
        'article_width' => 'wide',
        'fonts' => defaultFontSettings(),
        'category_order' => [],
    ];
}

function normalizeSettings(array $stored): array
{
    $settings = defaultSettings();
    if (isset($stored['default_page']) && is_string($stored['default_page']) && ($stored['default_page'] === '' || validSlug($stored['default_page']))) {
        $settings['default_page'] = $stored['default_page'];
    }
    if (isset($stored['article_width']) && is_string($stored['article_width']) && isset(articleWidthChoices()[$stored['article_width']])) {
        $settings['article_width'] = $stored['article_width'];
    }
    if (isset($stored['fonts']) && is_array($stored['fonts'])) {
        $families = fontChoices();
        foreach (fontGroups() as $key => $group) {
            $entry = $stored['fonts'][$key] ?? null;
            if (!is_array($entry)) {
                continue;
            }
            $family = is_string($entry['family'] ?? null) && isset($families[$entry['family']]) ? $entry['family'] : $group['font'];
            $size = (int) ($entry['size'] ?? $group['size']);
            $size = max((int) $group['min'], min((int) $group['max'], $size));
            $settings['fonts'][$key] = ['family' => $family, 'size' => $size];
        }
    }
    if (isset($stored['category_order']) && is_array($stored['category_order'])) {
        $order = [];
        foreach ($stored['category_order'] as $category) {
            if (!is_string($category)) {
                continue;
            }
            $category = trim($category);
            if ($category !== '' && unicodeLength($category) <= 60 && preg_match('/[\p{C}]/u', $category) !== 1 && !in_array($category, $order, true)) {
                $order[] = $category;
            }
        }
        $settings['category_order'] = $order;
    }
    return $settings;
}

function readSettings(): array
{
    if (!is_file(SETTINGS_FILE)) {
        return defaultSettings();
    }
    $contents = file_get_contents(SETTINGS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Файл data/settings.json повреждён или имеет неверный формат.');
    }
    return normalizeSettings($decoded);
}

function updateSettings(callable $update): array
{
    $lock = fopen(DATA_DIR . '/settings.json.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать настройки сайта.');
    }
    try {
        $current = readSettings();
        $updated = $update($current);
        $settings = normalizeSettings(array_replace($current, is_array($updated) ? $updated : []));
        writeJsonAtomic(SETTINGS_FILE, $settings);
        return $settings;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function appearanceStyle(array $settings): string
{
    $families = fontChoices();
    $fonts = $settings['fonts'] ?? defaultFontSettings();
    $rules = [];
    foreach (fontGroups() as $key => $group) {
        $entry = $fonts[$key] ?? ['family' => $group['font'], 'size' => $group['size']];
        $family = $families[$entry['family'] ?? $group['font']] ?? $families[$group['font']];
        $rules[] = '--font-' . $key . ': ' . $family;
        $rules[] = '--size-' . $key . ': ' . (int) $entry['size'] . 'px';
    }
    return implode('; ', $rules) . ';';
}

function orderedCategories(array $pages, ?array $settings = null): array
{
    $settings ??= readSettings();
    $present = [];
    foreach ($pages as $page) {
        $category = trim((string) ($page['category'] ?? ''));
        $present[$category !== '' ? $category : 'Общее'] = true;
    }
    $order = array_values(array_filter(
        (array) ($settings['category_order'] ?? []),
        static fn($category): bool => is_string($category) && isset($present[$category])
    ));
    $rest = [];
    foreach (array_keys($present) as $category) {
        if (!in_array($category, $order, true)) {
            $rest[] = $category;
        }
    }
    usort($rest, static function (string $a, string $b): int {
        if ($a === 'Общее') {
            return 1;
        }
        if ($b === 'Общее') {
            return -1;
        }
        return strcmp(lowerText($a), lowerText($b));
    });
    return array_merge($order, $rest);
}

function validSectionName(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    if ($name === '' || unicodeLength($name) > 60 || preg_match('/[\p{C}]/u', $name) === 1) {
        throw new RuntimeException('Название раздела должно содержать от 1 до 60 печатных символов.');
    }
    return $name;
}

function allSectionNames(array $settings, array $pages): array
{
    $names = [];
    foreach ((array) ($settings['category_order'] ?? []) as $category) {
        if (is_string($category) && $category !== '' && !in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    foreach (orderedCategories($pages, $settings) as $category) {
        if (!in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    return $names;
}

function iconSetDirectory(string $id): string
{
    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
        throw new RuntimeException('Некорректный набор значков.');
    }
    return ICONS_DIR . '/' . $id;
}

/**
 * Validate a URL for server-side fetching: only public http/https hosts are allowed.
 */
function remoteUrlIsPublic(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return false;
    }
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips[] = $host;
    } else {
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = (string) $record['ip'];
                    }
                    if (!empty($record['ipv6'])) {
                        $ips[] = (string) $record['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }
    }
    if ($ips === []) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (preg_match('/^(100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.)/', $ip) === 1
            || preg_match('/^(fc|fd|fe80|::1|::ffff:127\.)/i', $ip) === 1) {
            return false;
        }
    }
    return true;
}

function resolveRemoteUrl(string $base, string $relative): string
{
    $relative = trim(html_entity_decode($relative, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($relative === '') {
        return '';
    }
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $relative) === 1) {
        return $relative;
    }
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['host'])) {
        return $relative;
    }
    $scheme = (string) ($parts['scheme'] ?? 'https');
    $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (str_starts_with($relative, '//')) {
        return $scheme . ':' . $relative;
    }
    $path = (string) ($parts['path'] ?? '/');
    if (str_starts_with($relative, '#')) {
        return $scheme . '://' . $authority . $path . (isset($parts['query']) ? '?' . $parts['query'] : '') . $relative;
    }
    if (str_starts_with($relative, '?')) {
        return $scheme . '://' . $authority . $path . $relative;
    }
    $pathPart = $relative;
    $tail = '';
    if (preg_match('/^([^?#]*)(.*)$/s', $relative, $match) === 1) {
        $pathPart = $match[1];
        $tail = $match[2];
    }
    $joined = str_starts_with($pathPart, '/')
        ? $pathPart
        : (preg_replace('~/[^/]*$~', '/', $path) ?: '/') . $pathPart;
    $segments = [];
    foreach (explode('/', $joined) as $segment) {
        if ($segment === '.' || $segment === '') {
            continue;
        }
        if ($segment === '..') {
            array_pop($segments);
            continue;
        }
        $segments[] = $segment;
    }
    return $scheme . '://' . $authority . '/' . implode('/', $segments) . $tail;
}

/**
 * Find a CA bundle for TLS verification. PHP on Windows usually ships without
 * curl.cainfo/openssl.cafile, so curl and HTTPS streams fail unless we point
 * them at an existing bundle. A custom bundle can be placed at data/cacert.pem.
 */
function remoteCaBundle(): ?string
{
    static $resolved = false;
    static $bundle = null;
    if ($resolved) {
        return $bundle;
    }
    $resolved = true;
    $candidates = [];
    foreach (['curl.cainfo', 'openssl.cafile'] as $directive) {
        $value = ini_get($directive);
        if (is_string($value) && trim($value) !== '') {
            $candidates[] = trim($value);
        }
    }
    foreach (['CURL_CA_BUNDLE', 'SSL_CERT_FILE'] as $variable) {
        $value = getenv($variable);
        if (is_string($value) && trim($value) !== '') {
            $candidates[] = trim($value);
        }
    }
    $candidates[] = DATA_DIR . '/cacert.pem';
    $candidates[] = DATA_DIR . '/ca-bundle.crt';
    $phpDir = str_replace('\\', '/', dirname(PHP_BINARY));
    $candidates[] = $phpDir . '/extras/ssl/cacert.pem';
    $candidates[] = $phpDir . '/cacert.pem';
    $candidates[] = $phpDir . '/curl-ca-bundle.crt';
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = 'C:/Windows/System32/curl-ca-bundle.crt';
        $bases = [];
        foreach (['ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432'] as $variable) {
            $value = getenv($variable);
            if (is_string($value) && $value !== '') {
                $bases[] = rtrim(str_replace('\\', '/', $value), '/');
            }
        }
        $localAppData = getenv('LOCALAPPDATA');
        if (is_string($localAppData) && $localAppData !== '') {
            $bases[] = rtrim(str_replace('\\', '/', $localAppData), '/') . '/Programs';
        }
        foreach ($bases as $base) {
            $candidates[] = $base . '/Git/mingw64/etc/ssl/certs/ca-bundle.crt';
            $candidates[] = $base . '/Git/mingw64/ssl/certs/ca-bundle.crt';
            $candidates[] = $base . '/Git/usr/ssl/certs/ca-bundle.crt';
            $candidates[] = $base . '/Git/mingw64/etc/ssl/cert.pem';
        }
    } else {
        $candidates[] = '/etc/ssl/certs/ca-certificates.crt';
        $candidates[] = '/etc/pki/tls/certs/ca-bundle.crt';
        $candidates[] = '/etc/ssl/cert.pem';
        $candidates[] = '/usr/local/share/certs/ca-root-nss.crt';
    }
    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $bundle = $candidate;
            break;
        }
    }
    return $bundle;
}

function fetchWithCurl(string $url, int $maxBytes): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_USERAGENT => 'HelpImporter/1.0 (+self-service knowledge base)',
        CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,image/*;q=0.8,*/*;q=0.1'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $caBundle = remoteCaBundle();
    if ($caBundle !== null) {
        curl_setopt($curl, CURLOPT_CAINFO, $caBundle);
    } elseif (PHP_OS_FAMILY === 'Windows' && defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    if (defined('CURLOPT_MAXFILESIZE')) {
        curl_setopt($curl, CURLOPT_MAXFILESIZE, $maxBytes);
    }
    $body = curl_exec($curl);
    if (!is_string($body)) {
        $message = curl_error($curl);
        throw new RuntimeException('Не удалось загрузить страницу: ' . ($message !== '' ? $message : 'сеть недоступна') . '.');
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $location = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
    if (strlen($body) > $maxBytes) {
        throw new RuntimeException('Страница или изображение слишком большого размера.');
    }
    return ['status' => $status, 'body' => $body, 'content_type' => $type, 'location' => $location];
}

function fetchWithStream(string $url, int $maxBytes): array
{
    $headers = "User-Agent: HelpImporter/1.0 (+self-service knowledge base)\r\n"
        . "Accept: text/html,application/xhtml+xml,image/*;q=0.8,*/*;q=0.1\r\n"
        . "Connection: close\r\n";
    $sslOptions = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
    ];
    $caBundle = remoteCaBundle();
    if ($caBundle !== null) {
        $sslOptions['cafile'] = $caBundle;
    }
    $context = stream_context_create([
        'http' => ['method' => 'GET', 'header' => $headers, 'timeout' => 25, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1],
        'https' => ['method' => 'GET', 'header' => $headers, 'timeout' => 25, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1],
        'ssl' => $sslOptions,
    ]);
    $handle = @fopen($url, 'rb', false, $context);
    if ($handle === false) {
        throw new RuntimeException('Не удалось подключиться к сайту. Проверьте адрес и доступность страницы.');
    }
    $meta = stream_get_meta_data($handle);
    $responseHeaders = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
    $body = stream_get_contents($handle, $maxBytes + 1);
    fclose($handle);
    if (!is_string($body)) {
        throw new RuntimeException('Не удалось прочитать ответ сайта.');
    }
    if (strlen($body) > $maxBytes) {
        throw new RuntimeException('Страница или изображение слишком большого размера.');
    }
    $status = 0;
    $contentType = '';
    $location = '';
    foreach ($responseHeaders as $line) {
        if (!is_string($line)) {
            continue;
        }
        if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $line, $match) === 1) {
            $status = (int) $match[1];
            $contentType = '';
            $location = '';
            continue;
        }
        if (stripos($line, 'Content-Type:') === 0) {
            $contentType = trim(substr($line, 13));
        } elseif (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        }
    }
    if ($status === 0) {
        throw new RuntimeException('Сайт вернул некорректный ответ.');
    }
    return ['status' => $status, 'body' => $body, 'content_type' => $contentType, 'location' => $location];
}

function fetchRemoteResource(string $url, int $maxBytes): array
{
    $current = $url;
    for ($hop = 0; $hop < 5; $hop++) {
        if (!remoteUrlIsPublic($current)) {
            throw new RuntimeException('Адрес недоступен для импорта: разрешены только общедоступные страницы http и https.');
        }
        if (str_starts_with(strtolower($current), 'https://') && !extension_loaded('openssl') && !function_exists('curl_init')) {
            throw new RuntimeException('Для импорта по HTTPS включите расширение PHP openssl (или curl).');
        }
        $result = function_exists('curl_init') ? fetchWithCurl($current, $maxBytes) : fetchWithStream($current, $maxBytes);
        if ($result['status'] >= 300 && $result['status'] < 400 && $result['location'] !== '') {
            $current = resolveRemoteUrl($current, (string) $result['location']);
            continue;
        }
        if ($result['status'] < 200 || $result['status'] >= 300) {
            throw new RuntimeException('Сайт ответил кодом ' . $result['status'] . '. Не удалось получить страницу.');
        }
        return ['body' => $result['body'], 'content_type' => (string) $result['content_type'], 'final_url' => $current];
    }
    throw new RuntimeException('Слишком много перенаправлений при загрузке страницы.');
}

function importedMarkdownForNode(DOMNode $node, string $baseUrl, array &$stats): string
{
    if ($node instanceof DOMText) {
        return preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $node->nodeValue ?? '')) ?? '';
    }
    if (!($node instanceof DOMElement)) {
        return '';
    }
    $tag = strtolower($node->nodeName);
    $children = static function (DOMNode $element) use ($baseUrl, &$stats): string {
        $out = '';
        foreach ($element->childNodes as $child) {
            $out .= importedMarkdownForNode($child, $baseUrl, $stats);
        }
        return $out;
    };
    switch ($tag) {
        case 'script':
        case 'style':
        case 'noscript':
        case 'template':
        case 'svg':
        case 'canvas':
        case 'iframe':
        case 'form':
        case 'button':
        case 'input':
        case 'select':
        case 'textarea':
            return '';
        case 'br':
            return "\n";
        case 'h1':
        case 'h2':
        case 'h3':
        case 'h4':
        case 'h5':
        case 'h6':
            $level = min(6, max(2, (int) substr($tag, 1) + 1));
            $text = trim(preg_replace('/\s+/u', ' ', $children($node)) ?? '');
            if ($text === '') {
                return '';
            }
            $stats['headings'][] = preg_replace('/^#+\s*/', '', str_repeat('#', $level) . ' ' . $text);
            return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
        case 'p':
            $text = trim($children($node));
            return $text === '' ? '' : "\n\n" . $text . "\n\n";
        case 'strong':
        case 'b':
            $text = trim($children($node));
            return $text === '' ? '' : '**' . $text . '**';
        case 'em':
        case 'i':
            $text = trim($children($node));
            return $text === '' ? '' : '*' . $text . '*';
        case 'del':
        case 's':
        case 'strike':
            $text = trim($children($node));
            return $text === '' ? '' : '~~' . $text . '~~';
        case 'code':
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent ?? '') ?? '');
            return $text === '' ? '' : '`' . str_replace('`', "'", $text) . '`';
        case 'pre':
            $text = rtrim((string) ($node->textContent ?? ''), "\r\n");
            return $text === '' ? '' : "\n\n```\n" . $text . "\n```\n\n";
        case 'a':
            $text = trim($children($node));
            $href = resolveRemoteUrl($baseUrl, (string) $node->getAttribute('href'));
            // A linked image: keep the generated image markdown intact instead of escaping its brackets.
            if (str_contains($text, '![')) {
                $images = $node->getElementsByTagName('img');
                if ($images->length === 1) {
                    $image = $images->item(0);
                    if ($image instanceof DOMElement) {
                        $imgSrc = trim((string) $image->getAttribute('src'));
                        $imgAlt = trim(preg_replace('/\s+/u', ' ', (string) $image->getAttribute('alt')) ?? '');
                        $visible = trim(preg_replace('/\s+/u', ' ', (string) $node->textContent) ?? '');
                        $remainder = lowerText($visible);
                        if ($imgAlt !== '') {
                            $remainder = str_replace(lowerText($imgAlt), ' ', $remainder);
                        }
                        $remainder = preg_replace('/\b(new|новое|новинка|новый|хит|hot|top|топ|sale|акция|updated)\b/iu', ' ', $remainder) ?? $remainder;
                        $remainder = trim(preg_replace('/[\s\p{P}\p{S}]+/u', '', $remainder) ?? $remainder);
                        // Image card (icon + duplicate name + optional badge): keep only the image,
                        // inline, so sibling cards form a compact gallery in one paragraph.
                        if ($imgSrc !== '' && $remainder === '') {
                            return '![' . str_replace(['[', ']'], ['(', ')'], $imgAlt) . '](' . str_replace([' ', ')'], ['%20', '%29'], $imgSrc) . ') ';
                        }
                    }
                }
                return $text;
            }
            if ($href === '' || preg_match('~^(https?|mailto|tel):~i', $href) !== 1) {
                return $text;
            }
            if ($text === '') {
                $text = $href;
            }
            $text = str_replace(['[', ']'], ['(', ')'], $text);
            return '[' . $text . '](' . str_replace([' ', ')'], ['%20', '%29'], $href) . ')';
        case 'img':
            $src = trim((string) $node->getAttribute('src'));
            $alt = trim(preg_replace('/\s+/u', ' ', (string) $node->getAttribute('alt')) ?? '');
            if ($src === '') {
                return '';
            }
            return "\n\n![" . str_replace(['[', ']'], ['(', ')'], $alt) . '](' . str_replace([' ', ')'], ['%20', '%29'], $src) . ")\n\n";
        case 'ul':
        case 'ol':
            $items = '';
            $number = 1;
            foreach ($node->childNodes as $child) {
                if (!($child instanceof DOMElement) || strtolower($child->nodeName) !== 'li') {
                    continue;
                }
                $item = trim($children($child));
                if ($item === '') {
                    continue;
                }
                $prefix = $tag === 'ol' ? ($number++) . '. ' : '- ';
                $lines = explode("\n", $item);
                $items .= $prefix . array_shift($lines) . "\n";
                foreach ($lines as $line) {
                    if (trim($line) !== '') {
                        $items .= '  ' . trim($line) . "\n";
                    }
                }
            }
            return $items === '' ? '' : "\n\n" . rtrim($items) . "\n\n";
        case 'li':
            return trim($children($node));
        case 'blockquote':
            $text = trim($children($node));
            if ($text === '') {
                return '';
            }
            $quoted = implode("\n", array_map(static fn(string $line): string => '> ' . $line, explode("\n", $text)));
            return "\n\n" . $quoted . "\n\n";
        case 'hr':
            return "\n\n---\n\n";
        case 'table':
            $rows = [];
            foreach ($node->getElementsByTagName('tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $cell) {
                    if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['th', 'td'], true)) {
                        $value = trim(preg_replace('/\s+/u', ' ', $children($cell)) ?? '');
                        $cells[] = str_replace('|', '/', $value);
                    }
                }
                if ($cells !== []) {
                    $rows[] = $cells;
                }
            }
            if ($rows === []) {
                return '';
            }
            $width = max(array_map('count', $rows));
            $table = '';
            foreach ($rows as $index => $cells) {
                $cells = array_pad($cells, $width, '');
                $table .= '| ' . implode(' | ', $cells) . " |\n";
                if ($index === 0) {
                    $table .= '| ' . implode(' | ', array_fill(0, $width, '---')) . " |\n";
                }
            }
            return "\n\n" . $table . "\n";
        case 'figcaption':
            $text = trim($children($node));
            return $text === '' ? '' : "\n\n*" . $text . "*\n\n";
        case 'div':
        case 'section':
        case 'article':
        case 'main':
        case 'figure':
        case 'header':
        case 'footer':
        case 'aside':
        case 'dl':
        case 'dt':
        case 'dd':
            $text = trim($children($node));
            return $text === '' ? '' : "\n\n" . $text . "\n\n";
        default:
            return $children($node);
    }
}

function slugifyTitle(string $title): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh',
        'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o',
        'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts',
        'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    $lower = strtr(lowerText($title), $map);
    $slug = strtolower(preg_replace('/[^a-z0-9]+/', '-', $lower) ?? '');
    $slug = trim(substr($slug, 0, 56), '-');
    if ($slug === '' || !validSlug($slug)) {
        $slug = 'imported-page';
    }
    $candidate = $slug;
    for ($index = 2; $index < 100 && is_file(pagePath($candidate)); $index++) {
        $candidate = $slug . '-' . $index;
    }
    return $candidate;
}

function importPageFromUrl(string $url, string $stageDirectory): array
{
    $page = fetchRemoteResource($url, 3_000_000);
    $contentType = strtolower($page['content_type']);
    if ($contentType !== '' && !str_contains($contentType, 'html')) {
        throw new RuntimeException('По этому адресу находится не HTML-страница, импорт невозможен.');
    }
    $html = (string) $page['body'];
    if (trim($html) === '') {
        throw new RuntimeException('Страница пустая — импортировать нечего.');
    }
    if (class_exists('DOMDocument')) {
        $charset = '';
        if (preg_match('/charset=([a-z0-9_-]+)/i', $contentType, $match) === 1) {
            $charset = strtolower($match[1]);
        } elseif (preg_match('/<meta[^>]+charset=["\']?([a-z0-9_-]+)/i', $html, $match) === 1) {
            $charset = strtolower($match[1]);
        }
        if ($charset !== '' && $charset !== 'utf-8' && $charset !== 'utf8' && function_exists('iconv')) {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $html);
            if (is_string($converted) && $converted !== '') {
                $html = $converted;
            }
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new RuntimeException('Не удалось разобрать HTML страницы.');
        }
        $xpath = new DOMXPath($dom);
        $ogTitle = trim((string) ($xpath->evaluate('string(//meta[@property="og:title"]/@content)') ?? ''));
        $documentTitle = trim(preg_replace('/\s+/u', ' ', (string) ($xpath->evaluate('string(//title)') ?? '')) ?? '');
        // Filter bars and toolbars: blocks where almost all text belongs to buttons
        // (their labels otherwise stay behind as stray "Стихия", "Редкость" lines).
        // Must run before the global //button removal below.
        foreach (iterator_to_array($xpath->query('//*[.//button]') ?: []) as $node) {
            if (!($node instanceof DOMElement)) {
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (in_array($tag, ['html', 'body', 'main', 'article'], true)) {
                continue;
            }
            $contentNodes = $xpath->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6|.//main|.//article|.//table', $node);
            if ($contentNodes !== false && $contentNodes->length > 0) {
                continue;
            }
            $allText = unicodeLength(trim(preg_replace('/\s+/u', ' ', $node->textContent ?? '') ?? ''));
            $buttonText = 0;
            foreach ($xpath->query('.//button', $node) ?: [] as $button) {
                $buttonText += unicodeLength(trim(preg_replace('/\s+/u', ' ', $button->textContent ?? '') ?? ''));
            }
            if ($allText - $buttonText < 40 && $node->parentNode !== null) {
                $node->parentNode->removeChild($node);
            }
        }
        foreach (['//script', '//style', '//noscript', '//template', '//svg', '//canvas', '//iframe', '//object', '//embed', '//form', '//button', '//input', '//select', '//textarea', '//nav', '//aside'] as $query) {
            foreach (iterator_to_array($xpath->query($query) ?: []) as $node) {
                if ($node instanceof DOMNode && $node->parentNode !== null) {
                    $node->parentNode->removeChild($node);
                }
            }
        }
        foreach (iterator_to_array($xpath->query('//*[@role="navigation" or @role="banner" or @role="contentinfo" or @role="complementary" or @role="search"]') ?: []) as $node) {
            if ($node instanceof DOMNode && $node->parentNode !== null) {
                $node->parentNode->removeChild($node);
            }
        }
        foreach (iterator_to_array($xpath->query('//*[@hidden]') ?: []) as $node) {
            if ($node instanceof DOMNode && $node->parentNode !== null) {
                $node->parentNode->removeChild($node);
            }
        }
        $root = null;
        $bestLength = 0;
        foreach (['//main', '//article', '//body'] as $query) {
            foreach ($xpath->query($query) ?: [] as $candidate) {
                if (!($candidate instanceof DOMElement)) {
                    continue;
                }
                $length = unicodeLength(trim(preg_replace('/\s+/u', ' ', $candidate->textContent ?? '') ?? ''));
                if ($query === '//body' || $length > $bestLength) {
                    $root = $candidate;
                    $bestLength = $length;
                }
                if ($query !== '//body' && $length >= 200) {
                    break 2;
                }
            }
        }
        if (!($root instanceof DOMElement)) {
            throw new RuntimeException('На странице не найден текст статьи.');
        }

        // Remove obvious non-content leftovers inside the chosen root. Inside
        // <main>/<article> a header with an H1 is the article header, so keep it
        // to preserve the subtitle/lead; on a <body> root small headers are
        // usually site branding and are still removed.
        $rootIsArticle = in_array(strtolower($root->nodeName), ['main', 'article'], true);
        foreach (['.//header', './/footer'] as $query) {
            foreach (iterator_to_array($xpath->query($query, $root) ?: []) as $node) {
                $textLength = unicodeLength(trim($node->textContent ?? ''));
                if (strtolower($node->nodeName) === 'header' && $rootIsArticle && $textLength < 300) {
                    $h1Nodes = $xpath->query('.//h1', $node);
                    if ($h1Nodes !== false && $h1Nodes->length > 0) {
                        continue;
                    }
                }
                if ($textLength < 300 && $node->parentNode !== null) {
                    $node->parentNode->removeChild($node);
                }
            }
        }

        // The page's own H1 is the best article title.
        $h1Title = '';
        foreach ($xpath->query('.//h1', $root) ?: [] as $h1Node) {
            $h1Text = trim(preg_replace('/\s+/u', ' ', $h1Node->textContent ?? '') ?? '');
            if ($h1Text !== '') {
                $h1Title = $h1Text;
                break;
            }
        }

        $stageToken = stagingToken();
        $downloaded = 0;
        $failedImages = 0;
        $images = iterator_to_array($xpath->query('.//img', $root) ?: []);
        foreach ($images as $image) {
            if (!($image instanceof DOMElement)) {
                continue;
            }
            $alt = trim(preg_replace('/\s+/u', ' ', (string) $image->getAttribute('alt')) ?? '');
            if ($alt === '') {
                $alt = trim((string) $image->getAttribute('title'));
            }
            $src = trim((string) $image->getAttribute('src'));
            if ($src === '' || str_starts_with(strtolower($src), 'data:')) {
                foreach (['data-src', 'data-original', 'data-lazy-src'] as $attribute) {
                    $candidate = trim((string) $image->getAttribute($attribute));
                    if ($candidate !== '') {
                        $src = $candidate;
                        break;
                    }
                }
            }
            if ($src === '') {
                if ($image->parentNode !== null) {
                    $image->parentNode->removeChild($image);
                }
                continue;
            }
            $absolute = resolveRemoteUrl((string) $page['final_url'], $src);
            $saved = null;
            if ($downloaded < 30 && preg_match('~^https?://~i', $absolute) === 1) {
                try {
                    $imageData = fetchRemoteResource($absolute, 5_000_000);
                    $imageType = strtolower($imageData['content_type']);
                    $binary = (string) $imageData['body'];
                    $extension = '';
                    $info = function_exists('getimagesizefromstring') ? @getimagesizefromstring($binary) : false;
                    if (is_array($info) && isset($info[2])) {
                        $extension = match ((int) $info[2]) {
                            IMAGETYPE_PNG => 'png',
                            IMAGETYPE_JPEG => 'jpg',
                            IMAGETYPE_GIF => 'gif',
                            IMAGETYPE_WEBP => 'webp',
                            default => '',
                        };
                    }
                    if ($extension === '') {
                        if (str_contains($imageType, 'png')) {
                            $extension = 'png';
                        } elseif (str_contains($imageType, 'jpeg') || str_contains($imageType, 'jpg')) {
                            $extension = 'jpg';
                        } elseif (str_contains($imageType, 'gif')) {
                            $extension = 'gif';
                        } elseif (str_contains($imageType, 'webp')) {
                            $extension = 'webp';
                        }
                    }
                    if ($extension !== '' && $binary !== '') {
                        $name = bin2hex(random_bytes(8)) . '.' . $extension;
                        if (file_put_contents($stageDirectory . '/' . $name, $binary) !== false) {
                            @chmod($stageDirectory . '/' . $name, 0640);
                            $label = $alt !== '' ? $alt : 'Изображение ' . ($downloaded + 1);
                            $label = firstCharacters(preg_replace('/[\[\]]+/', ' ', $label) ?? $label, 120);
                            recordAttachmentMeta($stageDirectory, $name, $label, $label);
                            $saved = '?action=file&stage=' . $stageToken . '&name=' . $name;
                            $downloaded++;
                        }
                    }
                } catch (Throwable $imageError) {
                    $failedImages++;
                }
            }
            if ($saved === null) {
                if (preg_match('~^https?://~i', $absolute) === 1) {
                    $saved = $absolute;
                } else {
                    if ($image->parentNode !== null) {
                        $image->parentNode->removeChild($image);
                    }
                    continue;
                }
            }
            $image->setAttribute('src', $saved);
        }

        $stats = ['headings' => []];
        $markdown = importedMarkdownForNode($root, (string) $page['final_url'], $stats);
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $markdown = preg_replace('/[ \t]+/u', ' ', $markdown) ?? $markdown;
        $markdown = preg_replace('/ *\n */', "\n", $markdown) ?? $markdown;
        $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown) ?? $markdown;
        $markdown = trim($markdown);
        $title = $h1Title !== '' ? $h1Title : ($ogTitle !== '' ? $ogTitle : $documentTitle);
        $headings = $stats['headings'];
        if ($title === '' && isset($headings[0]) && $headings[0] !== '') {
            $title = (string) $headings[0];
        }
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        // The H1 is kept in the markup so its subtitle/lead survives; drop the
        // leading heading only when it duplicates the article title.
        if ($markdown !== '' && $title !== '') {
            $firstBreak = strpos($markdown, "\n");
            $firstLine = $firstBreak === false ? $markdown : substr($markdown, 0, $firstBreak);
            if (preg_match('/^#{1,6}\s+(.+)$/u', $firstLine, $headingMatch) === 1
                && lowerText(trim($headingMatch[1])) === lowerText($title)) {
                $markdown = $firstBreak === false ? '' : ltrim(substr($markdown, $firstBreak + 1));
            }
        }
        if ($markdown === '') {
            throw new RuntimeException('На странице не найден текст, который можно импортировать.');
        }
        if ($title === '') {
            $host = (string) (parse_url((string) $page['final_url'], PHP_URL_HOST) ?? '');
            $title = $host !== '' ? 'Импорт: ' . $host : 'Импортированная статья';
        }
        if (strlen($markdown) > 450_000) {
            $markdown = firstCharacters($markdown, 450_000);
        }
        $title = firstCharacters($title, 120);
        return ['title' => $title, 'markdown' => $markdown, 'slug' => slugifyTitle($title), 'images' => $downloaded, 'failed_images' => $failedImages, 'external_images' => count(externalMarkdownImageUrls($markdown))];
    }

    // Fallback without DOM: strip tags and keep paragraphs.
    $text = preg_replace('~<(script|style|nav|header|footer|aside)[^>]*>.*?</\1>~is', '', $html) ?? $html;
    if (preg_match('~<title[^>]*>(.*?)</title>~is', $text, $match) === 1) {
        $title = trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    } else {
        $title = 'Импортированная статья';
    }
    $text = preg_replace('~<(h[1-6])[^>]*>(.*?)</\1>~is', "\n\n## $2\n\n", $text) ?? $text;
    $text = preg_replace('~<(br|/p|/div|/li|/tr)[^>]*>~i', "\n", $text) ?? $text;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\n\s*\n+/', "\n\n", $text) ?? $text;
    return ['title' => firstCharacters(trim($title), 120) ?: 'Импортированная статья', 'markdown' => trim($text), 'slug' => slugifyTitle($title), 'images' => 0, 'failed_images' => 0, 'external_images' => count(externalMarkdownImageUrls(trim($text)))];
}

function externalMarkdownImageUrls(string $markdown): array
{
    $urls = [];
    if (preg_match_all('/!\[([^\]]*)\]\((https?:\/\/[^)\s]+)\)/u', $markdown, $matches) > 0) {
        foreach ($matches[2] as $url) {
            $urls[$url] = true;
        }
    }
    return array_keys($urls);
}

function imageExtensionFromData(string $binary, string $contentType): string
{
    $info = function_exists('getimagesizefromstring') ? @getimagesizefromstring($binary) : false;
    if (is_array($info) && isset($info[2])) {
        $extension = match ((int) $info[2]) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
            default => '',
        };
        if ($extension !== '') {
            return $extension;
        }
    }
    if (str_contains($contentType, 'png')) {
        return 'png';
    }
    if (str_contains($contentType, 'jpeg') || str_contains($contentType, 'jpg')) {
        return 'jpg';
    }
    if (str_contains($contentType, 'gif')) {
        return 'gif';
    }
    if (str_contains($contentType, 'webp')) {
        return 'webp';
    }
    return '';
}

/**
 * Download external images referenced from the editor text into the upload
 * scope (article folder or staging) and rewrite their links to local files.
 * At most $limit images are attempted per call; the rest stay for the next click.
 *
 * @param array{directory: string, slug: string, stage: string} $scope
 * @return array{markdown: string, downloaded: int, failed: int, remaining: int, files: array<int, array{name: string, label: string}>}
 */
function fetchExternalMarkdownImages(string $markdown, array $scope, int $limit = 30): array
{
    $directory = $scope['directory'];
    $urlPrefix = $scope['slug'] !== ''
        ? '?action=file&page=' . $scope['slug'] . '&name='
        : '?action=file&stage=' . $scope['stage'] . '&name=';
    $downloaded = 0;
    $failed = 0;
    $files = [];
    $seen = [];
    $result = preg_replace_callback('/!\[([^\]]*)\]\((https?:\/\/[^)\s]+)\)/u', static function (array $match) use (&$downloaded, &$failed, &$files, &$seen, $directory, $urlPrefix, $limit): string {
        $label = $match[1];
        $url = $match[2];
        if (array_key_exists($url, $seen)) {
            return $seen[$url] !== '' ? '![' . $label . '](' . $seen[$url] . ')' : $match[0];
        }
        if ($downloaded + $failed >= $limit) {
            return $match[0];
        }
        $seen[$url] = '';
        try {
            $imageData = fetchRemoteResource($url, 5_000_000);
            $binary = (string) $imageData['body'];
            $extension = imageExtensionFromData($binary, strtolower((string) $imageData['content_type']));
            if ($extension === '' || $binary === '') {
                throw new RuntimeException('Ответ не является изображением.');
            }
            $name = bin2hex(random_bytes(8)) . '.' . $extension;
            if (file_put_contents($directory . '/' . $name, $binary) === false) {
                throw new RuntimeException('Не удалось сохранить изображение.');
            }
            @chmod($directory . '/' . $name, 0640);
            $cleanLabel = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
            if ($cleanLabel === '') {
                $cleanLabel = 'Изображение ' . ($downloaded + 1);
            }
            $cleanLabel = firstCharacters(str_replace(['[', ']'], ' ', $cleanLabel), 120);
            recordAttachmentMeta($directory, $name, $cleanLabel, $cleanLabel);
            $newUrl = $urlPrefix . $name;
            $seen[$url] = $newUrl;
            $downloaded++;
            $files[] = ['name' => $name, 'label' => $cleanLabel];
            return '![' . $label . '](' . $newUrl . ')';
        } catch (Throwable $imageError) {
            $failed++;
            return $match[0];
        }
    }, $markdown);
    $result = $result ?? $markdown;
    return [
        'markdown' => $result,
        'downloaded' => $downloaded,
        'failed' => $failed,
        'remaining' => count(externalMarkdownImageUrls($result)),
        'files' => $files,
    ];
}

function readIconSets(): array
{
    if (!is_file(ICON_SETS_FILE)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents(ICON_SETS_FILE), true);
    if (!is_array($decoded) || !isset($decoded['sets']) || !is_array($decoded['sets'])) {
        return [];
    }
    $sets = [];
    foreach ($decoded['sets'] as $set) {
        if (!is_array($set)
            || !is_string($set['id'] ?? null)
            || preg_match('/^[a-f0-9]{16}$/', $set['id']) !== 1
            || !is_string($set['name'] ?? null)) {
            continue;
        }
        $icons = [];
        foreach ((array) ($set['icons'] ?? []) as $icon) {
            if (!is_array($icon) || !is_string($icon['name'] ?? null)) {
                continue;
            }
            if (preg_match('/^[a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp)$/', $icon['name']) !== 1) {
                continue;
            }
            $icons[] = [
                'name' => $icon['name'],
                'label' => is_string($icon['label'] ?? null) && $icon['label'] !== '' ? $icon['label'] : $icon['name'],
                'added_at' => (int) ($icon['added_at'] ?? 0),
            ];
        }
        $sets[] = ['id' => $set['id'], 'name' => $set['name'], 'icons' => $icons];
    }
    return $sets;
}

function updateIconSets(callable $update): array
{
    $lock = fopen(ICON_SETS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать наборы значков.');
    }
    try {
        $sets = $update(readIconSets());
        writeJsonAtomic(ICON_SETS_FILE, ['sets' => array_values($sets)]);
        return $sets;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function validIconSetName(string $name): string
{
    $name = trim($name);
    if ($name === '' || unicodeLength($name) > 60 || preg_match('/[\p{C}]/u', $name) === 1) {
        throw new RuntimeException('Название набора должно содержать от 1 до 60 печатных символов.');
    }
    return $name;
}

function findIconSet(array $sets, string $id): ?array
{
    foreach ($sets as $set) {
        if (hash_equals($set['id'], $id)) {
            return $set;
        }
    }
    return null;
}

function removeDirectoryTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($directory);
}

function attachmentReferences(string $markdown): array
{
    preg_match_all(
        '/!?\[([^\]]*)\]\(\?action=file&(?:amp;)?([^)\s]+)\)/',
        $markdown,
        $matches,
        PREG_SET_ORDER
    );
    $attachments = [];
    $pattern = '/^' . attachmentNamePattern() . '$/';
    foreach ($matches as $match) {
        parse_str(str_replace('&amp;', '&', $match[2]), $query);
        $name = is_string($query['name'] ?? null) ? $query['name'] : '';
        if (preg_match($pattern, $name) === 1) {
            $attachments[$name] ??= $match[1];
        }
    }
    return $attachments;
}

function uploadIsReferenced(string $name, string $slug = ''): bool
{
    $paths = [];
    if ($slug !== '') {
        if (validSlug($slug) && is_file(pagePath($slug))) {
            $paths[] = pagePath($slug);
        }
    } else {
        $paths = glob(ARTICLES_DIR . '/*/article.md') ?: [];
    }
    foreach ($paths as $path) {
        $markdown = file_get_contents($path);
        if ($markdown === false) {
            throw new RuntimeException('Не удалось проверить ссылки на вложения в статье.');
        }
        if (array_key_exists($name, attachmentReferences($markdown))) {
            return true;
        }
    }
    return false;
}

function readAttachmentMeta(string $directory): array
{
    $path = $directory . '/attachments.json';
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) && isset($decoded['files']) && is_array($decoded['files']) ? $decoded['files'] : [];
}

function updateAttachmentMeta(string $directory, callable $update): void
{
    try {
        $files = $update(readAttachmentMeta($directory));
        writeJsonAtomic($directory . '/attachments.json', ['files' => $files]);
    } catch (Throwable $metaError) {
        error_log('Help attachment meta update failed: ' . $metaError->getMessage());
    }
}

function recordAttachmentMeta(string $directory, string $name, string $label, string $original): void
{
    updateAttachmentMeta($directory, static function (array $files) use ($name, $label, $original): array {
        $files[$name] = [
            'label' => $label,
            'original' => $original,
            'uploaded_at' => time(),
            'uploaded_by' => (string) (currentUser()['username'] ?? ''),
        ];
        return $files;
    });
}

function removeAttachmentMeta(string $directory, string $name): void
{
    updateAttachmentMeta($directory, static function (array $files) use ($name): array {
        unset($files[$name]);
        return $files;
    });
}

function listUploads(string $slug = ''): array
{
    $directory = $slug !== '' && validSlug($slug) && is_dir(articleDirectory($slug))
        ? articleDirectory($slug)
        : stagingDirectory();
    $meta = readAttachmentMeta($directory);
    $labels = [];
    if (is_file($directory . '/article.md')) {
        $labels = attachmentReferences((string) file_get_contents($directory . '/article.md'));
    }
    $pattern = '/^' . attachmentNamePattern() . '$/';
    $files = [];
    foreach (glob($directory . '/*') ?: [] as $path) {
        $name = basename($path);
        if (preg_match($pattern, $name) !== 1 || !is_file($path)) {
            continue;
        }
        $label = (string) ($meta[$name]['label'] ?? $labels[$name] ?? $name);
        $files[] = [
            'name' => $name,
            'label' => $label,
            'original' => (string) ($meta[$name]['original'] ?? $name),
            'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'size' => (int) filesize($path),
            'modified' => (int) filemtime($path),
        ];
    }
    usort($files, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);
    return $files;
}

function cleanupArticleUploads(string $slug, array $candidateNames): array
{
    $directory = articleDirectory($slug);
    $markdown = is_file(pagePath($slug)) ? (string) file_get_contents(pagePath($slug)) : '';
    $referenced = attachmentReferences($markdown);
    $failed = [];
    $pattern = '/^' . attachmentNamePattern() . '$/';
    foreach (array_unique($candidateNames) as $name) {
        if (preg_match($pattern, $name) !== 1 || array_key_exists($name, $referenced)) {
            continue;
        }
        $path = $directory . '/' . $name;
        if (is_file($path) && !unlink($path)) {
            $failed[] = $name;
        } elseif (!is_file($path)) {
            continue;
        } else {
            removeAttachmentMeta($directory, $name);
        }
    }
    return $failed;
}

/**
 * Resolve where an upload belongs: the folder of an existing article or this session's staging folder.
 *
 * @return array{directory: string, slug: string, stage: string}
 */
function uploadScope(string $page, string $stage): array
{
    $page = trim($page);
    if ($page !== '' && validSlug($page) && is_file(pagePath($page))) {
        return ['directory' => articleDirectory($page), 'slug' => $page, 'stage' => ''];
    }
    $stage = trim($stage);
    if ($page === '' && $stage !== '' && preg_match('/^[a-f0-9]{16}$/', $stage) === 1 && hash_equals(stagingToken(), $stage)) {
        $directory = STAGING_DIR . '/' . $stage;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Не удалось создать временный каталог вложений.');
        }
        return ['directory' => $directory, 'slug' => '', 'stage' => $stage];
    }
    throw new RuntimeException('Не удалось определить статью для вложения. Обновите страницу редактора.');
}

/**
 * Move files uploaded for an unsaved article or imported page from staging into the article folder
 * and rewrite their URLs to point at the saved article.
 */
function promoteStagedUploads(string $slug, string $markdown): string
{
    $stageToken = stagingToken();
    $stageDirectory = STAGING_DIR . '/' . $stageToken;
    $targetDirectory = ensureArticleDirectory($slug);
    $pattern = '/\?action=file&(?:amp;)?stage=' . preg_quote($stageToken, '/') . '&(?:amp;)?name=(' . attachmentNamePattern() . ')((?:&(?:amp;)?width=[0-9]{1,3})?)/i';
    $moved = [];
    $rewritten = preg_replace_callback($pattern, static function (array $match) use ($stageDirectory, $targetDirectory, $slug, &$moved): string {
        $name = $match[1];
        $suffix = $match[2];
        $source = $stageDirectory . '/' . $name;
        $destination = $targetDirectory . '/' . $name;
        if (is_file($source) && !is_file($destination)) {
            if (!@rename($source, $destination)) {
                if (!copy($source, $destination)) {
                    return $match[0];
                }
                @unlink($source);
            }
            @chmod($destination, 0640);
        }
        if (is_file($destination)) {
            $meta = readAttachmentMeta($stageDirectory);
            if (isset($meta[$name])) {
                recordAttachmentMeta($targetDirectory, $name, (string) ($meta[$name]['label'] ?? $name), (string) ($meta[$name]['original'] ?? $name));
            }
            $moved[] = $name;
        }
        return '?action=file&page=' . $slug . '&name=' . $name . $suffix;
    }, $markdown);
    return $rewritten ?? $markdown;
}

function editorForm(string $slug, string $title, string $body, string $error = '', bool $isNew = false, array $pages = [], ?array $baseline = null, ?array $meta = null, ?string $suggestedSlug = null, string $baseVersion = '', string $noticeKind = 'error', bool $ignoreDrafts = false): string
{
    $slugValue = $isNew ? (string) ($suggestedSlug ?? '') : $slug;
    $back = $isNew ? './' : '?page=' . rawurlencode($slug);
    $form = $error !== '' ? renderMessage($error, $noticeKind) : '';
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    $baseline ??= ['title' => $title, 'slug' => $slugValue, 'content' => $body];
    $baseline['content'] = str_replace(["\r\n", "\r"], "\n", (string) ($baseline['content'] ?? ''));
    $baselineJson = json_encode(
        $baseline,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    $meta ??= (!$isNew && $slug !== '') ? pageMetaFor($slug) : defaultPageMeta();
    $categories = pageCategories($pages);
    if (!in_array((string) $meta['category'], $categories, true)) {
        $categories[] = (string) $meta['category'];
    }
    $categoryOptions = '';
    foreach ($categories as $category) {
        $categoryOptions .= '<option value="' . h($category) . '"></option>';
    }
    $scopeQuery = $isNew ? 'stage=' . stagingToken() . '&' : 'page=' . $slug . '&';
    $uploads = listUploads($isNew ? '' : $slug);
    $uploadsByName = [];
    foreach ($uploads as $upload) {
        $uploadsByName[$upload['name']] = $upload;
    }
    $savedNames = $isNew ? [] : array_keys(attachmentReferences((string) ($baseline['content'] ?? '')));
    $attachmentItems = '';
    foreach (attachmentReferences($body) as $name => $label) {
        $newUpload = !in_array($name, $savedNames, true);
        $upload = $uploadsByName[$name] ?? null;
        $displayLabel = preg_replace('/^(video|slides):/i', '', $label) ?? $label;
        $displayLabel = $displayLabel !== '' ? $displayLabel : $name;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $sizeLabel = $upload !== null
            ? strtoupper($extension) . ' · ' . formatByteSize((int) $upload['size'])
            : 'Новый файл';
        $replaceable = in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'mp4', 'webm', 'ogv', 'pdf'], true);
        $attachmentItems .= '<div class="attachment-item" data-attachment-name="' . h($name) . '" data-new-upload="' . ($newUpload ? 'true' : 'false') . '" data-attachment-type="' . h($extension) . '">'
            . '<div class="attachment-details"><span class="attachment-name">' . h($displayLabel) . '</span>'
            . '<span class="attachment-meta">' . h($sizeLabel) . '</span>'
            . '<label class="attachment-label-field">Подпись и alt-текст<input type="text" data-attachment-label maxlength="160" value="' . h($displayLabel) . '"></label></div>'
            . '<div class="attachment-actions">'
            . ($replaceable ? '<button class="tool-button" type="button" data-replace-attachment>Заменить файл</button>' : '')
            . '<button class="attachment-remove" type="button" data-remove-attachment>Убрать из статьи</button></div></div>';
    }
    if ($attachmentItems === '') {
        $attachmentItems = '<p class="attachment-empty" id="attachment-empty">Вложений пока нет.</p>';
    }
    $libraryItems = '';
    foreach ($uploads as $upload) {
        $isImage = in_array($upload['extension'], ['png', 'jpg', 'jpeg', 'gif', 'webp'], true);
        $markdown = ($isImage ? '![' : '[') . $upload['label'] . '](?action=file&' . $scopeQuery . 'name=' . $upload['name'] . ')';
        $libraryItems .= '<li class="upload-library-item"><span class="upload-library-name">' . h($upload['label']) . '</span>'
            . '<span class="upload-library-meta">' . h(strtoupper($upload['extension'])) . ' · ' . h(formatByteSize($upload['size'])) . '</span>'
            . '<button class="tool-button" type="button" data-insert-upload="' . h($markdown) . '">Вставить</button></li>';
    }
    if ($libraryItems === '') {
        $libraryItems = '<li class="empty-note">В библиотеке пока нет файлов.</li>';
    }
    $pageOptions = '';
    foreach ($pages as $page) {
        if ($page['slug'] === $slug) {
            continue;
        }
        $pageOptions .= '<option value="' . h($page['slug']) . '" data-title="' . h($page['title']) . '">' . h($page['title']) . '</option>';
    }
    if ($pageOptions === '') {
        $pageOptions = '<option value="" disabled>Других статей пока нет</option>';
    }
    $uploadLimit = effectiveUploadLimit();
    $uploadHelp = 'До ' . formatByteSize($uploadLimit) . '. Видео и PDF-презентации будут встроены в статью; PowerPoint-файлы конвертируются в PDF на сервере.';
    if ($uploadLimit < MAX_UPLOAD_BYTES) {
        $uploadHelp .= ' Сейчас размер ограничен настройками PHP: upload_max_filesize=' . (string) ini_get('upload_max_filesize')
            . ', post_max_size=' . (string) ini_get('post_max_size') . '. Увеличьте их в php.ini или public/.user.ini.';
    }
    $historyLink = $slug !== '' && !$isNew
        ? '<a class="tool-button" href="?action=history&amp;page=' . rawurlencode($slug) . '">История версий</a>'
        : '';
    $templateBar = '';
    if ($isNew) {
        $templateBar = '<div class="editor-toolbar template-bar" aria-label="Шаблоны статьи">'
            . '<span class="editor-toolbar-label">Шаблон:</span>'
            . '<button class="tool-button" type="button" data-template="instruction">Инструкция</button>'
            . '<button class="tool-button" type="button" data-template="problem">Решение проблемы</button>'
            . '<button class="tool-button" type="button" data-template="service">Описание сервиса</button>'
            . '<a class="tool-button" href="?action=import">Импорт со страницы сайта</a>'
            . '</div>';
    }
    $widthOptions = '<option value="">Как задано в оформлении сайта</option>';
    foreach (articleWidthChoices() as $widthValue => $widthLabel) {
        $widthOptions .= '<option value="' . h($widthValue) . '"' . ((string) ($meta['width'] ?? '') === $widthValue ? ' selected' : '') . '>'
            . h($widthLabel) . '</option>';
    }
    $iconSetHtml = '';
    foreach (readIconSets() as $iconSet) {
        if ($iconSet['icons'] === []) {
            continue;
        }
        $iconSetHtml .= '<div class="icon-set-group"><h3>' . h($iconSet['name']) . '</h3><div class="icon-grid">';
        foreach ($iconSet['icons'] as $icon) {
            $iconUrl = '?action=icon&set=' . $iconSet['id'] . '&name=' . $icon['name'];
            $alt = str_replace(['[', ']'], ' ', $icon['label']);
            $iconMarkdown = '![' . $alt . '](' . $iconUrl . ')';
            $iconSetHtml .= '<button class="icon-choice" type="button" data-insert-icon="' . h($iconMarkdown) . '" title="' . h($icon['label']) . '">'
                . '<img src="' . h($iconUrl) . '" alt="' . h($icon['label']) . '" loading="lazy">'
                . '<span>' . h($icon['label']) . '</span></button>';
        }
        $iconSetHtml .= '</div></div>';
    }
    if ($iconSetHtml === '') {
        $iconSetHtml = '<p class="empty-note">Наборы значков пока не добавлены. Администратор может загрузить их в разделе «Значки».</p>';
    }
    $iconComposer = '<section class="icon-composer" data-icon-composer hidden aria-labelledby="icon-composer-title">'
        . '<div class="link-composer-head"><h2 id="icon-composer-title">Значки для вставки</h2>'
        . '<button class="text-button" type="button" data-close-icons aria-label="Закрыть">✕</button></div>'
        . '<p class="field-help">Нажмите на значок, чтобы вставить его в текст в место курсора.</p>'
        . $iconSetHtml
        . '</section>';
    $linkComposer = '<div class="editor-toolbar" aria-label="Вставка ссылок">'
        . '<span class="editor-toolbar-label">Вставить ссылку:</span>'
        . '<button class="tool-button" type="button" data-open-link="page">на статью</button>'
        . '<button class="tool-button" type="button" data-open-link="external">внешнюю</button>'
        . '<button class="tool-button" type="button" data-open-icons>значок</button>'
        . '<span class="field-help">Ctrl+K — внешняя ссылка</span>'
        . '</div>'
        . '<section class="link-composer" data-link-composer hidden aria-labelledby="link-composer-title">'
        . '<div class="link-composer-head"><h2 id="link-composer-title" data-link-title>Ссылка на статью</h2>'
        . '<button class="text-button" type="button" data-close-link aria-label="Закрыть">✕</button></div>'
        . '<label data-link-page-field>Статья<select data-link-page><option value="">Выберите статью…</option>' . $pageOptions . '</select></label>'
        . '<label data-link-url-field hidden>Адрес<input type="text" inputmode="url" data-link-url placeholder="https://example.ru/..." autocomplete="off"><span class="field-help">Можно ввести адрес сайта, почту, mailto: или tel: — https:// подставится автоматически.</span></label>'
        . '<label>Текст ссылки<input type="text" data-link-text maxlength="160" placeholder="Название ссылки"><span class="field-help">Если оставить пустым, подставится название статьи или адрес.</span></label>'
        . '<p class="link-composer-error" data-link-error role="alert"></p>'
        . '<p class="link-composer-preview">В текст: <code data-link-preview></code></p>'
        . '<div class="link-composer-actions">'
        . '<button class="secondary-button" type="button" data-close-link>Отмена</button>'
        . '<button class="primary-button" type="button" data-insert-link>Вставить ссылку</button>'
        . '</div></section>'
        . $iconComposer
        . '<div class="draft-bar" data-draft-bar hidden><span data-draft-status role="status" aria-live="polite"></span>'
        . '<button class="text-button" type="button" data-discard-draft>Удалить черновик</button></div>';
    $form .= '<div class="editor-heading"><a class="back-link" data-cancel-editor href="' . h($back) . '">← Назад к статье</a>'
        . '<h1>' . (!$isNew ? 'Редактировать статью' : 'Новая статья') . '</h1>'
        . '<p>Заголовки, списки, ссылки, выделение и код оформляются Markdown.</p></div>'
        . '<form method="post" action="?action=save" enctype="multipart/form-data" class="editor-form" id="editor-form" data-editor-url="' . h($isNew ? '?action=new' : '?action=edit&page=' . rawurlencode($slug)) . '" data-editor-updated="' . (int) $meta['updated_at'] . '" data-upload-page="' . h($isNew ? '' : $slug) . '" data-upload-stage="' . h(stagingToken()) . '"' . ($ignoreDrafts ? ' data-ignore-drafts="1"' : '') . '>'
        . csrfField()
        . '<script type="application/json" data-editor-baseline>' . $baselineJson . '</script>'
        . (string) '<input type="hidden" name="origin_slug" value="' . h($slug) . '"><input type="hidden" name="is_new" value="' . ($isNew ? '1' : '0') . '">'
        . '<input type="hidden" name="base_version" value="' . h($baseVersion) . '">'
        . '<input type="hidden" name="base_content" value="' . h((string) ($baseline['content'] ?? '')) . '">'
        . '<div class="editor-meta-row">'
        . '<label>Название статьи<input name="title" value="' . h($title) . '" required maxlength="120"></label>'
        . '<label>Раздел<input name="category" list="editor-categories" value="' . h((string) $meta['category']) . '" maxlength="60" placeholder="Например, Рабочее место"><datalist id="editor-categories">' . $categoryOptions . '</datalist></label>'
        . '</div>'
        . '<div class="editor-meta-row">'
        . '<label>Адрес статьи<input name="slug" value="' . h($slugValue) . '" required pattern="[a-z0-9][a-z0-9\-]{0,62}" maxlength="63" placeholder="naprimer-instruktsiya"'
        . (!$isNew ? ' readonly' : '') . '></label>'
        . '<label>Ширина статьи<select name="width">' . $widthOptions . '</select></label>'
        . '</div>'
        . '<div class="editor-meta-row review-meta-row">'
        . '<label>Проверить до<input type="date" name="review_due" min="2000-01-01" max="2100-12-31" value="' . h((string) ($meta['review_due'] ?? '')) . '">'
        . '<span class="field-help">Необязательный срок следующей проверки актуальности. После этой даты статья попадёт в список «Пора проверить».</span></label>'
        . '<div class="review-status-field"><span class="field-help">'
        . ((int) ($meta['reviewed_at'] ?? 0) > 0
            ? 'Последняя проверка: ' . h(formatReviewDate((int) $meta['reviewed_at'])) . (!empty($meta['reviewed_by']) ? ', ' . h((string) $meta['reviewed_by']) : '')
            : 'Актуальность статьи ещё не отмечали.')
        . '</span>'
        . '<label class="checkbox-field"><input type="checkbox" name="mark_reviewed" value="1"' . (!empty($meta['mark_reviewed']) ? ' checked' : '') . '> <span>Актуальность проверена сегодня</span><span class="field-help">Если «Проверить до» уже в прошлом, после отметки этот срок сбросится — назначьте следующий.</span></label></div>'
        . '</div>'
        . '<label class="checkbox-field"><input type="checkbox" name="pinned" value="1"' . (!empty($meta['pinned']) ? ' checked' : '') . '> <span>Закрепить в начале списка</span></label>'
        . $templateBar
        . '<label>Текст статьи<textarea name="content" id="editor-content" rows="18" required spellcheck="false">' . h($body) . '</textarea></label>'
        . '<div class="editor-toolbar markdown-toolbar" aria-label="Форматирование Markdown">'
        . '<span class="editor-toolbar-label">Форматирование:</span>'
        . '<button class="tool-button" type="button" data-md-format="bold" title="Полужирный"><strong>Ж</strong></button>'
        . '<button class="tool-button" type="button" data-md-format="italic" title="Курсив"><em>К</em></button>'
        . '<button class="tool-button" type="button" data-md-format="heading">H2</button>'
        . '<button class="tool-button" type="button" data-md-format="list">Список</button>'
        . '<button class="tool-button" type="button" data-md-format="table">Таблица</button>'
        . '<button class="tool-button" type="button" data-md-format="code">Код</button>'
        . '</div>'
        . '<div class="editor-toolbar" aria-label="Предпросмотр">'
        . '<button class="tool-button" type="button" data-preview-toggle aria-expanded="false">Предпросмотр</button>'
        . $historyLink
        . '<span class="editor-state" data-editor-state aria-live="polite">Все изменения сохранены</span>'
        . '<span class="field-help">Проверьте, как статья выглядит до сохранения.</span>'
        . '</div>'
        . '<section class="markdown-preview" data-preview-panel hidden aria-label="Предпросмотр статьи"><div class="article-body" data-preview-content></div></section>'
        . '<details class="section-sorter" data-section-sorter>'
        . '<summary>Порядок разделов</summary>'
        . '<p class="field-help">Перетащите разделы за маркер, чтобы изменить их порядок в статье. Заголовки <code>##</code> останутся на месте.</p>'
        . '<ol class="section-list" data-section-list></ol>'
        . '</details>'
        . '<details class="media-scale-panel" data-media-scale>'
        . '<summary>Масштаб изображений, видео и презентаций</summary>'
        . '<p class="field-help">Ширина сохраняется отдельно для каждого изображения, видео или презентации прямо в статье. Значки в этот список не входят.</p>'
        . '<div class="media-scale-list" data-media-list></div>'
        . '</details>'
        . $linkComposer
        . '<details class="markdown-help"><summary>Подсказка по Markdown</summary><p><code>## Раздел</code> · <code>**важно**</code> · <code>- пункт</code> · <code>`код`</code>. Ссылки и значки удобнее вставлять кнопками выше.</p></details>'
        . '<div class="external-images-bar" data-external-images-bar hidden>'
        . '<span data-external-images-note></span>'
        . '<button class="tool-button" type="button" data-fetch-external-images>Догрузить внешние изображения</button>'
        . '</div>'
        . '<label class="upload-field">Прикрепить файл<input type="file" name="attachment" accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.txt,.csv,.doc,.docx,.xls,.xlsx,.zip,.mp4,.webm,.ogv,.ppt,.pptx" data-attachment-upload><span class="field-help">' . h($uploadHelp) . '</span></label>'
        . '<input class="visually-hidden" type="file" data-replace-upload accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.mp4,.webm,.ogv">'
        . '<section class="attachment-manager" aria-labelledby="attachment-heading">'
        . '<div class="attachment-heading"><h2 id="attachment-heading">Вложения статьи</h2><p>Файлы хранятся в папке этой статьи. Выберите файл, перетащите его в форму или вставьте скриншот из буфера. Подпись используется как alt-текст и подпись под медиа; изменения сохранятся вместе со статьёй.</p></div>'
        . '<div class="attachment-list" id="attachment-list">' . $attachmentItems . '</div>'
        . '<p class="attachment-status" id="attachment-status" role="status" aria-live="polite">Загрузка начнётся после выбора файла или вставки изображения.</p>'
        . '<progress class="upload-progress" data-upload-progress max="100" value="0" hidden></progress>'
        . '</section>'
        . '<details class="upload-library"><summary>Библиотека вложений</summary><ul>' . $libraryItems . '</ul></details>'
        . '<div class="editor-actions">'
        . (!$isNew
            ? '<button class="danger-button delete-page-button" type="submit" formaction="?action=delete-page" formnovalidate data-confirm="Удалить статью «' . h($title) . '»? Восстановить её можно будет из истории версий.">Удалить статью</button>'
            : '')
        . '<a class="secondary-button" data-cancel-editor href="' . h($back) . '">Отмена</a>'
        . '<button class="primary-button" type="submit">Сохранить статью <span aria-hidden="true">→</span></button></div>'
        . '</form>';
    return $form;
}

/**
 * Editor fields captured from POST so the conflict screen and merge preview
 * can re-render them without losing the editor's work.
 */
function postedEditorFields(): array
{
    $width = is_string($_POST['width'] ?? null) ? $_POST['width'] : '';
    if ($width !== '' && !isset(articleWidthChoices()[$width])) {
        $width = '';
    }
    $category = trim((string) ($_POST['category'] ?? ''));
    if ($category === '' || unicodeLength($category) > 60 || preg_match('/[\p{C}]/u', $category) === 1) {
        $category = 'Общее';
    }
    $reviewDue = trim((string) ($_POST['review_due'] ?? ''));
    if ($reviewDue !== '' && validReviewDate($reviewDue) === null) {
        $reviewDue = '';
    }
    return [
        'title' => trim((string) ($_POST['title'] ?? '')),
        'content' => (string) ($_POST['content'] ?? ''),
        'category' => $category,
        'pinned' => ($_POST['pinned'] ?? '') === '1' ? '1' : '0',
        'width' => $width,
        'review_due' => $reviewDue,
        'mark_reviewed' => ($_POST['mark_reviewed'] ?? '') === '1' ? '1' : '0',
        'base_content' => (string) ($_POST['base_content'] ?? ''),
    ];
}

function conflictHiddenFields(string $slug, string $originSlug, array $fields): string
{
    $html = '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<input type="hidden" name="origin_slug" value="' . h($originSlug) . '">'
        . '<input type="hidden" name="is_new" value="0">';
    foreach (['title', 'content', 'category', 'pinned', 'width', 'review_due', 'mark_reviewed', 'base_content'] as $name) {
        $html .= '<input type="hidden" name="' . h($name) . '" value="' . h((string) ($fields[$name] ?? '')) . '">';
    }
    return $html;
}

function renderSaveConflict(array $editor, string $slug, string $originSlug, array $fields, string $baseVersion, string $currentMarkdown, array $pages): void
{
    http_response_code(409);
    $currentMeta = pageMetaFor($slug);
    $currentTitle = pageTitle($currentMarkdown, $slug);
    $currentBody = pageBodyFromMarkdown($currentMarkdown);
    $currentHash = pageContentHash($currentMarkdown);
    $title = $fields['title'] !== '' ? $fields['title'] : 'Без названия';
    $truncate = static function (string $text): string {
        $limit = 3000;
        return unicodeLength($text) > $limit
            ? firstCharacters($text, $limit) . "\n… (показаны первые " . $limit . " символов)"
            : $text;
    };
    $hidden = conflictHiddenFields($slug, $originSlug, $fields);
    $content = '<div class="editor-heading"><a class="back-link" href="?action=edit&amp;page=' . rawurlencode($slug) . '">← Вернуться в редактор</a>'
        . '<h1>Конфликт версий</h1>'
        . '<p>Пока вы редактировали статью, её сохранил другой редактор. Ничего не потеряно: версия на сайте уже сохранена, а ваш текст остался в черновике. Выберите, как поступить.</p></div>';
    $content .= renderMessage('Статья на сайте изменилась после того, как вы открыли редактор. Объедините правки, перезапишите статью своей версией или сначала посмотрите историю.', 'error');
    $content .= '<div class="conflict-grid">'
        . '<section class="conflict-card"><h2>Сейчас на сайте</h2>'
        . '<p class="conflict-meta"><strong>' . h($currentTitle) . '</strong>'
        . ((int) $currentMeta['updated_at'] > 0 ? ' · сохранено ' . h(formatDateTime((int) $currentMeta['updated_at'])) : '')
        . (!empty($currentMeta['updated_by']) ? ', ' . h((string) $currentMeta['updated_by']) : '') . '</p>'
        . '<pre class="conflict-preview" data-conflict-current>' . h($truncate($currentBody)) . '</pre>'
        . '<a class="tool-button" href="?action=history&amp;page=' . rawurlencode($slug) . '">Открыть историю версий</a></section>'
        . '<section class="conflict-card"><h2>Ваша версия</h2>'
        . '<p class="conflict-meta"><strong>' . h($title) . '</strong> · раздел «' . h($fields['category']) . '»</p>'
        . '<pre class="conflict-preview" data-conflict-yours>' . h($truncate($fields['content'])) . '</pre></section>'
        . '</div>';
    $content .= '<section class="conflict-actions" aria-label="Что сделать с конфликтом">'
        . '<form method="post" action="?action=merge-preview" class="conflict-action">' . csrfField() . $hidden
        . '<input type="hidden" name="base_version" value="' . h($baseVersion) . '">'
        . '<div><strong>Объединить автоматически</strong><p>Несовпадающие правки будут перенесены в общий текст. Если они затронут одни и те же строки, появятся маркеры — их можно поправить в редакторе.</p></div>'
        . '<button class="primary-button" type="submit">Объединить <span aria-hidden="true">→</span></button></form>'
        . '<form method="post" action="?action=save" class="conflict-action" data-confirm="Перезаписать статью вашей версией? Версия, которая сейчас на сайте, сохранится в истории.">' . csrfField() . $hidden
        . '<input type="hidden" name="base_version" value="' . h($currentHash) . '"><input type="hidden" name="overwrite" value="1">'
        . '<div><strong>Перезаписать своей версией</strong><p>Текст на сайте будет заменён вашим. Текущая версия с сайта останется в истории версий.</p></div>'
        . '<button class="danger-button" type="submit">Перезаписать</button></form>'
        . '<div class="conflict-links"><a class="secondary-button" href="?action=history&amp;page=' . rawurlencode($slug) . '">Открыть историю версий</a>'
        . '<a class="secondary-button" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Вернуться в редактор</a></div>'
        . '</section>';
    renderPageShell('Конфликт версий', $pages, $editor, $content, $slug);
    exit;
}

function renderMarkdown(string $markdown, array &$headings): string
{
    $lines = preg_split('/\R/u', $markdown) ?: [];
    $output = [];
    $paragraph = [];
    $listItems = [];
    $listType = '';
    $inCode = false;
    $codeLines = [];
    $headingNumber = 0;

    $flushParagraph = static function () use (&$paragraph, &$output): void {
        if ($paragraph !== []) {
            $text = implode(' ', $paragraph);
            if (count($paragraph) === 1
                && preg_match('/^\s*(?:!\[[^\]]*\]|\[(?:video|slides):[^\]]+\])\([^)]+\)\s*$/', $text) === 1) {
                $output[] = inlineMarkdown($text);
            } else {
                $output[] = '<p>' . inlineMarkdown($text) . '</p>';
            }
            $paragraph = [];
        }
    };
    $flushList = static function () use (&$listItems, &$listType, &$output): void {
        if ($listItems !== []) {
            $tag = $listType === 'ol' ? 'ol' : 'ul';
            $output[] = '<' . $tag . '>' . implode('', array_map(
                static fn(string $item): string => '<li>' . inlineMarkdown($item) . '</li>',
                $listItems
            )) . '</' . $tag . '>';
            $listItems = [];
            $listType = '';
        }
    };

    for ($lineIndex = 0, $lineCount = count($lines); $lineIndex < $lineCount; $lineIndex++) {
        $line = $lines[$lineIndex];
        if (preg_match('/^\s*```/', $line) === 1) {
            $flushParagraph();
            $flushList();
            if ($inCode) {
                $output[] = '<pre><code>' . h(implode("\n", $codeLines)) . '</code></pre>';
                $codeLines = [];
                $inCode = false;
            } else {
                $inCode = true;
            }
            continue;
        }
        if ($inCode) {
            $codeLines[] = $line;
            continue;
        }

        if (str_contains($line, '|')
            && isset($lines[$lineIndex + 1])
            && str_contains($lines[$lineIndex + 1], '|')
            && preg_match('/^\s*\|?[\s:-]*-{3,}[\s|:-]*\|?\s*$/', $lines[$lineIndex + 1]) === 1) {
            $flushParagraph();
            $flushList();
            $cells = static function (string $row): array {
                return array_map('trim', explode('|', trim(trim($row), '|')));
            };
            $headerCells = $cells($line);
            $table = '<table><thead><tr>';
            foreach ($headerCells as $cell) {
                $table .= '<th>' . inlineMarkdown($cell) . '</th>';
            }
            $table .= '</tr></thead><tbody>';
            $lineIndex += 2;
            while ($lineIndex < $lineCount && str_contains($lines[$lineIndex], '|')) {
                $table .= '<tr>';
                foreach ($cells($lines[$lineIndex]) as $cell) {
                    $table .= '<td>' . inlineMarkdown($cell) . '</td>';
                }
                $table .= '</tr>';
                $lineIndex++;
            }
            $lineIndex--;
            $output[] = $table . '</tbody></table>';
            continue;
        }

        if (trim($line) === '') {
            $flushParagraph();
            $flushList();
            continue;
        }
        if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $matches) === 1) {
            $flushParagraph();
            $flushList();
            $level = strlen($matches[1]);
            $label = inlineMarkdown($matches[2]);
            $headingNumber++;
            $id = headingId($matches[2], $headingNumber);
            $output[] = '<h' . $level . ' id="' . h($id) . '">' . $label . '</h' . $level . '>';
            if ($level >= 2 && $level <= 3) {
                $headings[] = ['id' => $id, 'title' => strip_tags($label), 'level' => $level];
            }
            continue;
        }
        if (preg_match('/^\s*(---+|\*\*\*+|___+)\s*$/', $line) === 1) {
            $flushParagraph();
            $flushList();
            $output[] = '<hr>';
            continue;
        }
        if (preg_match('/^\s*>\s?(.*)$/', $line, $matches) === 1) {
            $flushParagraph();
            $flushList();
            $quote = [$matches[1]];
            while ($lineIndex + 1 < $lineCount && preg_match('/^\s*>\s?(.*)$/', $lines[$lineIndex + 1], $nextQuote) === 1) {
                $quote[] = $nextQuote[1];
                $lineIndex++;
            }
            $output[] = '<blockquote><p>' . inlineMarkdown(implode(' ', $quote)) . '</p></blockquote>';
            continue;
        }
        if (preg_match('/^\s*([-*+]|\d+\.)\s+(.+)$/', $line, $matches) === 1) {
            $flushParagraph();
            $type = str_ends_with($matches[1], '.') ? 'ol' : 'ul';
            if ($listType !== '' && $listType !== $type) {
                $flushList();
            }
            $listType = $type;
            $listItems[] = $matches[2];
            continue;
        }
        $flushList();
        $paragraph[] = trim($line);
    }

    if ($inCode) {
        $output[] = '<pre><code>' . h(implode("\n", $codeLines)) . '</code></pre>';
    }
    $flushParagraph();
    $flushList();
    return implode("\n", $output);
}

function renderPageShell(string $title, array $pages, ?array $user, string $content, string $activeSlug = ''): void
{
    $siteLinks = readSiteLinks();
    $settings = readSettings();
    ?>
    <!doctype html>
    <html lang="ru">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <meta name="color-scheme" content="light">
      <title><?= h($title) ?> · Страница самопомощи</title>
      <meta name="csrf" content="<?= h((string) $_SESSION['csrf']) ?>">
      <link rel="stylesheet" href="assets/app.css">
      <link rel="stylesheet" href="?action=appearance-css">
      <script type="application/json" data-search-synonyms><?= json_encode(readSynonyms(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
      <script src="assets/app.js" defer></script>
    </head>
    <body>
    <?php if ($activeSlug !== ''): ?>
      <div class="reading-progress" data-reading-progress hidden><span></span></div>
    <?php endif; ?>
    <header class="topbar">
      <a class="brand" href="./" aria-label="Страница самопомощи — главная">
        <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
        <span class="brand-copy"><strong>Самопомощь</strong><small>База знаний</small></span>
      </a>
      <nav class="utility-links" aria-label="Полезные ссылки">
        <?php foreach ($siteLinks as $siteLink): ?>
          <?php $external = in_array(strtolower((string) parse_url($siteLink['url'], PHP_URL_SCHEME)), ['http', 'https'], true); ?>
          <a href="<?= h($siteLink['url']) ?>"<?= $external ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= h($siteLink['label']) ?><?= $external ? '<span aria-hidden="true">↗</span>' : '' ?></a>
        <?php endforeach; ?>
      </nav>
      <div class="account-area">
        <?php if ($user !== null): ?>
          <?php if (($user['role'] ?? 'editor') === 'admin'): ?>
            <a class="account-link" href="?action=admin">Админка</a>
          <?php endif; ?>
          <a class="account-link" href="?action=drafts">Черновики</a>
          <a class="account-link" href="?action=review">Актуальность</a>
          <?php if (($user['role'] ?? 'editor') === 'admin'): ?>
            <a class="account-link" href="?action=links">Ссылки</a>
          <?php endif; ?>
          <a class="account-link account-name" href="?action=account" title="Настройки учётной записи"><?= h((string) $user['username']) ?></a>
          <form method="post" action="?action=logout" class="inline-form">
            <?= csrfField() ?>
            <button class="text-button" type="submit">Выйти</button>
          </form>
        <?php else: ?>
          <a class="login-link" href="?action=login">Вход редактора <span aria-hidden="true">↗</span></a>
        <?php endif; ?>
      </div>
    </header>
    <div class="workspace">
      <aside class="sidebar" aria-label="Навигация по статьям">
        <div class="sidebar-title">
          <span class="overline">СПРАВОЧНИК</span>
          <span class="page-count"><?= count($pages) ?> <?= count($pages) === 1 ? 'статья' : 'статей' ?></span>
        </div>
        <label class="search-field">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
          <input type="search" id="page-search" placeholder="Найти инструкцию" autocomplete="off" aria-label="Поиск по статьям" aria-controls="search-results" aria-expanded="false">
          <kbd>⌕</kbd>
        </label>
        <nav class="page-list" id="page-list">
          <div class="page-links" id="page-links">
          <?php
            $groups = [];
            $pinnedPages = [];
            foreach ($pages as $page) {
                if (!empty($page['pinned'])) {
                    $pinnedPages[] = $page;
                }
            }
            if ($pinnedPages !== []) {
                $groups['Закреплено'] = $pinnedPages;
            }
            foreach ($pages as $page) {
                if (!empty($page['pinned'])) {
                    continue;
                }
                $category = trim((string) ($page['category'] ?? ''));
                $groups[$category !== '' ? $category : 'Общее'][] = $page;
            }
            $groupNames = array_keys($groups);
            $categoryOrder = orderedCategories($pages, $settings);
            usort($groupNames, static function (string $a, string $b) use ($categoryOrder): int {
                if ($a === 'Закреплено') return -1;
                if ($b === 'Закреплено') return 1;
                $left = array_search($a, $categoryOrder, true);
                $right = array_search($b, $categoryOrder, true);
                $left = $left === false ? PHP_INT_MAX : $left;
                $right = $right === false ? PHP_INT_MAX : $right;
                if ($left !== $right) {
                    return $left <=> $right;
                }
                if ($a === 'Общее') return 1;
                if ($b === 'Общее') return -1;
                return strcasecmp($a, $b);
            });
          ?>
          <?php foreach ($groupNames as $groupName): ?>
            <div class="page-group" data-page-group>
              <p class="page-group-title"><?= h($groupName) ?></p>
              <?php foreach ($groups[$groupName] as $page): ?>
                <?php $searchText = $page['title'] . ' ' . $page['searchText'] . ' ' . $page['category']; ?>
                <a class="page-link<?= $page['slug'] === $activeSlug ? ' is-active' : '' ?><?= !empty($page['pinned']) ? ' is-pinned' : '' ?>"
                   href="?page=<?= rawurlencode($page['slug']) ?>"
                   data-title="<?= h($page['title']) ?>"
                   data-search="<?= h($searchText) ?>">
                  <span class="page-link-mark" aria-hidden="true"></span>
                  <span><?= h($page['title']) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
          <?php if ($pages === []): ?>
            <p class="empty-note">Статей пока нет.</p>
          <?php endif; ?>
          </div>
          <p class="search-count" id="search-count" hidden></p>
          <div class="search-results" id="search-results" aria-label="Найденные статьи" hidden></div>
          <p class="empty-note search-empty" id="search-empty" hidden>По запросу ничего не найдено.</p>
          <p class="visually-hidden" id="search-status" role="status" aria-live="polite"></p>
        </nav>
        <?php if ($user !== null): ?>
          <a class="new-page-link" href="?action=new"><span aria-hidden="true">＋</span> Новая статья</a>
        <?php endif; ?>
        <div class="sidebar-foot">
          <span class="status-dot"></span>
          <span>Локальная база знаний</span>
        </div>
      </aside>
      <main class="main-content">
        <?= $content ?>
      </main>
    </div>
    <?php if ($activeSlug !== ''): ?>
      <button class="back-to-top" type="button" data-back-to-top hidden aria-label="Вернуться наверх">↑ Наверх</button>
    <?php endif; ?>
    <footer class="site-footer">
      <span>© <?= date('Y') ?> Страница самопомощи</span>
      <span>База знаний</span>
    </footer>
    </body>
    </html>
    <?php
}

function renderFormPage(string $heading, string $description, string $form, array $pages = [], string $panelClass = ''): void
{
    ob_start();
    ?>
    <section class="form-panel <?= h($panelClass) ?>">
      <p class="overline">СТРАНИЦА САМОПОМОЩИ</p>
      <h1><?= h($heading) ?></h1>
      <p class="form-description"><?= h($description) ?></p>
      <?= $form ?>
    </section>
    <?php
    renderPageShell($heading, $pages, currentUser(), (string) ob_get_clean());
}

function renderMessage(string $message, string $kind = 'error'): string
{
    return '<div class="notice notice-' . h($kind) . '" role="status">' . h($message) . '</div>';
}

function sendJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function renderEditorManagement(array $users, array $editor, string $flash = '', string $flashKind = 'success'): void
{
    requireAdmin();
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $accounts = '';
    $otherEditors = 0;
    $adminCount = 0;
    foreach ($users as $candidate) {
        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
            $adminCount++;
        }
    }
    foreach ($users as $candidate) {
        if (!is_array($candidate) || !isset($candidate['username']) || !is_string($candidate['username'])) {
            continue;
        }
        $username = $candidate['username'];
        $role = (string) ($candidate['role'] ?? 'editor');
        $roleLabel = $role === 'admin' ? 'Администратор' : 'Редактор';
        $isCurrent = hash_equals((string) $editor['username'], $username);
        if (!$isCurrent) {
            $otherEditors++;
        }
        $lastLoginAt = (int) ($candidate['last_login_at'] ?? 0);
        $lastLoginUa = (string) ($candidate['last_login_ua'] ?? '');
        $accounts .= '<li class="editor-account"><span class="editor-account-name">' . h($username) . '</span>';
        if ($lastLoginAt > 0) {
            $accounts .= '<span class="editor-last-login">Последний вход: ' . h(formatDateTime($lastLoginAt)) . ($lastLoginUa !== '' ? ' · ' . h($lastLoginUa) : '') . '</span>';
        }
        $accounts .= '<span class="role-badge role-' . h($role) . '">' . h($roleLabel) . '</span>';
        if ($isCurrent) {
            $accounts .= '<span class="editor-current">Вы</span>';
        } else {
            $roleAction = $role === 'admin' && $adminCount <= 1 ? '' : '<form method="post" action="?action=set-role">'
                . csrfField() . '<input type="hidden" name="username" value="' . h($username) . '">'
                . '<input type="hidden" name="role" value="' . ($role === 'admin' ? 'editor' : 'admin') . '">'
                . '<button class="tool-button" type="submit">' . ($role === 'admin' ? 'Сделать редактором' : 'Сделать администратором') . '</button></form>';
            $accounts .= $roleAction
                . '<form method="post" action="?action=delete-editor" data-confirm="Удалить редактора ' . h($username) . '?">'
                . csrfField() . '<input type="hidden" name="username" value="' . h($username) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form>';
        }
        $accounts .= '</li>';
    }

    $content .= '<section class="editor-management">'
        . '<div class="management-section"><h2>Список редакторов</h2>'
        . ($otherEditors === 0 ? '<p class="empty-note">Пока есть только ваша учётная запись. Добавьте коллег, которым нужно обновлять инструкции.</p>' : '')
        . '<ul class="editor-accounts">' . $accounts . '</ul></div>'
        . '<div class="management-section"><h2>Добавить редактора</h2>'
        . '<form method="post" action="?action=add-editor" class="stack-form">'
        . csrfField()
        . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="off"></label>'
        . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Роль<select name="role"><option value="editor">Редактор — создаёт и правит статьи</option><option value="admin">Администратор — управляет доступом и настройками</option></select></label>'
        . '<button class="primary-button" type="submit">Добавить редактора <span aria-hidden="true">→</span></button>'
        . '</form><p class="fine-print">Пароль хранится только в виде криптографического хеша.</p></div>'
        . '</section>';
    renderFormPage('Редакторы', 'Добавляйте коллег, которым нужно создавать и обновлять инструкции.', $content, getPages(), 'wide-form-panel');
}

function renderSiteLinksManagement(array $links, array $pages, array $settings, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $defaultPage = (string) ($settings['default_page'] ?? '');
    $pageOptions = '<option value="">Первая статья в списке</option>';
    $defaultFound = $defaultPage === '';
    foreach ($pages as $page) {
        $selected = $defaultPage === $page['slug'];
        if ($selected) {
            $defaultFound = true;
        }
        $pageOptions .= '<option value="' . h((string) $page['slug']) . '"' . ($selected ? ' selected' : '') . '>'
            . h((string) $page['title']) . '</option>';
    }
    if (!$defaultFound) {
        $pageOptions .= '<option value="' . h($defaultPage) . '" selected>Статья не найдена — выберите другую</option>';
    }

    $items = '';
    foreach ($links as $link) {
        $items .= '<li class="site-link-item" data-link-id="' . h((string) $link['id']) . '">'
            . '<span class="site-link-drag" data-link-drag draggable="true" title="Перетащите, чтобы изменить порядок" aria-hidden="true">⋮⋮</span>'
            . '<div class="site-link-body">'
            . '<form method="post" action="?action=update-site-link" class="site-link-edit">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<label>Название<input name="label" value="' . h((string) $link['label']) . '" required maxlength="50"></label>'
            . '<label>Адрес<input name="url" type="text" inputmode="url" value="' . h((string) $link['url']) . '" required></label>'
            . '<button class="tool-button" type="submit">Сохранить</button>'
            . '</form>'
            . '<div class="site-link-actions">'
            . '<form method="post" action="?action=move-site-link" class="inline-form">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="up" title="Выше" aria-label="Поднять ссылку «' . h((string) $link['label']) . '»">↑</button>'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="down" title="Ниже" aria-label="Опустить ссылку «' . h((string) $link['label']) . '»">↓</button>'
            . '</form>'
            . '<form method="post" action="?action=delete-site-link" data-confirm="Убрать ссылку «' . h((string) $link['label']) . '» из верхней панели?">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<button class="danger-button" type="submit">Убрать</button>'
            . '</form></div></div></li>';
    }
    if ($items === '') {
        $items = '<li class="empty-note">Ссылок пока нет. Добавьте нужные адреса для верхней панели.</li>';
    }

    $content .= '<section class="editor-management site-link-management">'
        . '<div class="management-section site-default-section"><h2>Статья при открытии</h2>'
        . '<p class="fine-print">Выберите статью, которая открывается на главной странице базы знаний. Если оставить «Первую статью в списке», будет показана верхняя статья справочника.</p>'
        . '<form method="post" action="?action=save-site-settings" class="stack-form">' . csrfField()
        . '<label>Статья по умолчанию<select name="default_page">' . $pageOptions . '</select></label>'
        . '<button class="primary-button" type="submit">Сохранить настройку <span aria-hidden="true">→</span></button>'
        . '</form></div>'
        . '<div class="management-section site-links-section"><h2>Ссылки в верхней панели</h2>'
        . '<p class="fine-print">Измените название и адрес, перетащите ссылку за маркер <strong>⋮⋮</strong> или используйте кнопки ↑/↓. Изменения вступают в силу сразу после сохранения.</p>'
        . '<ul class="site-link-list" data-sortable-links>' . $items . '</ul>'
        . '<p class="site-link-status" data-links-status role="status" aria-live="polite" hidden></p></div>'
        . '<div class="management-section"><h2>Добавить ссылку</h2>'
        . '<form method="post" action="?action=add-site-link" class="stack-form">'
        . csrfField()
        . '<label>Название<input name="label" required maxlength="50" placeholder="Например, портал заявок"></label>'
        . '<label>Адрес<input name="url" required type="text" inputmode="url" placeholder="https://example.local"></label>'
        . '<span class="field-help">Поддерживаются адреса http, https, mailto и tel. Максимум — 12 ссылок.</span>'
        . '<button class="primary-button" type="submit">Добавить ссылку <span aria-hidden="true">→</span></button>'
        . '</form></div>'
        . '</section>';
    renderFormPage('Ссылки и главная', 'Настройте статью, которая открывается по умолчанию, и ссылки в верхней панели сайта.', $content, $pages, 'wide-form-panel');
}

function renderAppearanceSettings(array $settings, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $widthOptions = '';
    foreach (articleWidthChoices() as $value => $label) {
        $widthOptions .= '<option value="' . h($value) . '"' . ($settings['article_width'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $families = fontChoices();
    $fontRows = '';
    foreach (fontGroups() as $key => $group) {
        $entry = $settings['fonts'][$key] ?? ['family' => $group['font'], 'size' => $group['size']];
        $familyOptions = '';
        foreach ($families as $familyKey => $familyStack) {
            $familyOptions .= '<option value="' . h($familyKey) . '"' . ($entry['family'] === $familyKey ? ' selected' : '') . '>'
                . h(match ($familyKey) {
                    'segoe' => 'Segoe UI',
                    'arial' => 'Arial',
                    'verdana' => 'Verdana',
                    'georgia' => 'Georgia',
                    'times' => 'Times New Roman',
                    'system' => 'Системный шрифт',
                    'consolas' => 'Consolas',
                    'courier' => 'Courier New',
                    default => $familyKey,
                }) . '</option>';
        }
        $fontRows .= '<div class="font-setting-row" data-font-row="' . h($key) . '">'
            . '<strong>' . h($group['label']) . '</strong>'
            . '<label>Шрифт<select name="fonts[' . h($key) . '][family]" data-font-family="' . h($key) . '">' . $familyOptions . '</select></label>'
            . '<label>Размер, px<input type="number" name="fonts[' . h($key) . '][size]" min="' . (int) $group['min'] . '" max="' . (int) $group['max'] . '" value="' . (int) $entry['size'] . '" data-font-size="' . h($key) . '"></label>'
            . '</div>';
    }
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Оформление</h1>'
        . '<p>Ширина статей по умолчанию и шрифты интерфейса. Для отдельной статьи ширину можно переопределить в редакторе.</p></div>'
        . '<form method="post" action="?action=save-appearance" class="editor-form appearance-form">' . csrfField()
        . '<section class="editor-management"><div class="management-section"><h2>Ширина статьи по умолчанию</h2>'
        . '<label>Ширина<select name="article_width">' . $widthOptions . '</select></label>'
        . '<p class="field-help">Действует для статей, у которых в редакторе выбрано «Как задано в оформлении сайта».</p></div>'
        . '<div class="management-section"><h2>Шрифты по группам элементов</h2>'
        . '<p class="field-help">Выберите семейство шрифта и размер в пикселях. Значения применяются ко всему сайту сразу после сохранения.</p>'
        . '<div class="font-settings">' . $fontRows . '</div></div>'
        . '<div class="editor-actions"><button class="primary-button" type="submit">Сохранить оформление <span aria-hidden="true">→</span></button></div>'
        . '</section></form>';
    renderPageShell('Оформление', $pages, currentUser(), $content);
}

function renderSectionManagement(array $settings, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $counts = [];
    foreach ($pages as $page) {
        $category = trim((string) ($page['category'] ?? ''));
        $category = $category !== '' ? $category : 'Общее';
        $counts[$category] = ($counts[$category] ?? 0) + 1;
    }
    $names = [];
    foreach ((array) ($settings['category_order'] ?? []) as $category) {
        if (is_string($category) && !in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    foreach (array_keys($counts) as $category) {
        if (!in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    $items = '';
    foreach ($names as $category) {
        $count = $counts[$category] ?? 0;
        $items .= '<li class="section-row" data-section-name="' . h($category) . '">'
            . '<span class="section-drag" data-section-drag draggable="true" title="Перетащите, чтобы изменить порядок" aria-hidden="true">⋮⋮</span>'
            . '<div class="section-row-body">'
            . '<form method="post" action="?action=rename-section" class="section-rename-form">' . csrfField()
            . '<input type="hidden" name="old_name" value="' . h($category) . '">'
            . '<label>Название раздела<input name="name" value="' . h($category) . '" required maxlength="60"></label>'
            . '<button class="tool-button" type="submit">Переименовать</button>'
            . '</form>'
            . '<div class="section-row-meta"><span>Статей: ' . $count . '</span>'
            . '<span class="section-row-actions">'
            . '<form method="post" action="?action=move-section" class="inline-form">' . csrfField()
            . '<input type="hidden" name="name" value="' . h($category) . '">'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="up" title="Выше" aria-label="Поднять раздел «' . h($category) . '»">↑</button>'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="down" title="Ниже" aria-label="Опустить раздел «' . h($category) . '»">↓</button>'
            . '</form>'
            . '<a class="tool-button" href="?action=new">Добавить статью</a>'
            . '</span></div></div>';
        if ($count === 0) {
            $items .= '<form method="post" action="?action=delete-section" class="section-delete-form" data-confirm="Удалить пустой раздел «' . h($category) . '»?">' . csrfField()
                . '<input type="hidden" name="name" value="' . h($category) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form>';
        }
        $items .= '</li>';
    }
    if ($items === '') {
        $items = '<li class="empty-note">Разделов пока нет.</li>';
    }
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Разделы</h1>'
        . '<p>Отдельное управление разделами справочника: переименование, порядок в боковом меню и удаление пустых разделов.</p></div>'
        . '<section class="editor-management">'
        . '<div class="management-section"><h2>Порядок и названия разделов</h2>'
        . '<p class="field-help">Перетащите раздел за маркер <strong>⋮⋮</strong> или используйте кнопки ↑/↓. Переименование сразу переносит в новый раздел все статьи старого. Раздел «Общее» используется для статей без раздела.</p>'
        . '<ul class="section-row-list" data-sortable-sections>' . $items . '</ul>'
        . '<p class="site-link-status" data-sections-status role="status" aria-live="polite" hidden></p></div>'
        . '<div class="management-section"><h2>Добавить раздел</h2>'
        . '<form method="post" action="?action=add-section" class="stack-form">' . csrfField()
        . '<label>Название<input name="name" required maxlength="60" placeholder="Например, Рабочее место"></label>'
        . '<button class="primary-button" type="submit">Добавить раздел <span aria-hidden="true">→</span></button></form></div>'
        . '</section>';
    renderPageShell('Разделы', $pages, currentUser(), $content);
}

function renderIconManagement(array $sets, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Наборы значков</h1>'
        . '<p>Маленькие изображения для вставки в текст статей. Значки группируются в наборы; в редакторе они доступны по кнопке «значок».</p></div>';
    if ($sets === []) {
        $content .= '<p class="empty-note">Наборов значков пока нет. Создайте первый набор ниже и загрузите в него изображения.</p>';
    }
    $content .= '<div class="icon-admin-grid">';
    foreach ($sets as $set) {
        $icons = '';
        foreach ($set['icons'] as $icon) {
            $url = '?action=icon&set=' . $set['id'] . '&name=' . $icon['name'];
            $icons .= '<li class="icon-admin-item"><img src="' . h($url) . '" alt="' . h($icon['label']) . '" loading="lazy">'
                . '<span>' . h($icon['label']) . '</span>'
                . '<form method="post" action="?action=delete-icon" data-confirm="Удалить значок «' . h($icon['label']) . '»?">' . csrfField()
                . '<input type="hidden" name="set" value="' . h($set['id']) . '"><input type="hidden" name="name" value="' . h($icon['name']) . '">'
                . '<button class="attachment-remove" type="submit">Удалить</button></form></li>';
        }
        if ($icons === '') {
            $icons = '<li class="empty-note">В наборе пока нет значков.</li>';
        }
        $content .= '<section class="editor-management icon-set-card">'
            . '<div class="management-section"><h2>' . h($set['name']) . '</h2>'
            . '<div class="icon-set-tools">'
            . '<form method="post" action="?action=rename-icon-set" class="inline-form">' . csrfField()
            . '<input type="hidden" name="id" value="' . h($set['id']) . '">'
            . '<label>Название набора<input name="name" value="' . h($set['name']) . '" required maxlength="60"></label>'
            . '<button class="tool-button" type="submit">Переименовать</button></form>'
            . '<form method="post" action="?action=delete-icon-set" data-confirm="Удалить набор «' . h($set['name']) . '» вместе со всеми значками? Статьи, где они использованы, потеряют изображения.">' . csrfField()
            . '<input type="hidden" name="id" value="' . h($set['id']) . '">'
            . '<button class="danger-button" type="submit">Удалить набор</button></form></div>'
            . '<ul class="icon-admin-list">' . $icons . '</ul>'
            . '<form method="post" action="?action=upload-icon" enctype="multipart/form-data" class="stack-form icon-upload-form">' . csrfField()
            . '<input type="hidden" name="set" value="' . h($set['id']) . '">'
            . '<label>Подпись значка<input name="label" required maxlength="80" placeholder="Например, Готово"></label>'
            . '<label>Файл значка<input type="file" name="icon" required accept=".png,.jpg,.jpeg,.gif,.webp"><span class="field-help">PNG, JPEG, GIF или WebP до 2 МБ. Рекомендуется квадратное изображение от 32×32 до 128×128.</span></label>'
            . '<button class="primary-button" type="submit">Загрузить значок <span aria-hidden="true">→</span></button></form>'
            . '</div></section>';
    }
    $content .= '</div>'
        . '<section class="editor-management"><div class="management-section"><h2>Создать набор</h2>'
        . '<form method="post" action="?action=add-icon-set" class="stack-form">' . csrfField()
        . '<label>Название набора<input name="name" required maxlength="60" placeholder="Например, Интерфейс"></label>'
        . '<button class="primary-button" type="submit">Создать набор <span aria-hidden="true">→</span></button></form></div></section>';
    renderPageShell('Наборы значков', $pages, currentUser(), $content);
}

function renderImportPage(array $pages, string $flash = '', string $flashKind = 'success', string $url = ''): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=new">← К новой статье</a><h1>Импорт страницы сайта</h1>'
        . '<p>Укажите адрес страницы в интернете. Сайт скачает заголовок, текст и изображения, а затем откроет редактор новой статьи с готовым черновиком.</p></div>'
        . '<form method="post" action="?action=import-page" class="editor-form stack-form">' . csrfField()
        . '<label>Адрес страницы<input type="text" name="url" inputmode="url" required value="' . h($url) . '" placeholder="https://example.ru/instrukciya"></label>'
        . '<p class="field-help">Поддерживаются только общедоступные страницы http и https. Скрипты, меню и служебные блоки отбрасываются, изображения сохраняются вложениями новой статьи. Ничего не сохраняется в справочник, пока вы не нажмёте «Сохранить статью».</p>'
        . '<div class="editor-actions"><a class="secondary-button" href="?action=new">Отмена</a>'
        . '<button class="primary-button" type="submit">Импортировать страницу <span aria-hidden="true">→</span></button></div>'
        . '</form>';
    renderPageShell('Импорт страницы сайта', $pages, currentUser(), $content);
}

function listServerDrafts(string $username): array
{
    $prefix = hash('sha256', $username) . '-';
    $drafts = [];
    foreach (glob(DRAFTS_DIR . '/*.json') ?: [] as $path) {
        $name = basename($path);
        if (!str_starts_with($name, $prefix)) {
            continue;
        }
        $contents = file_get_contents($path);
        $decoded = $contents === false ? null : json_decode($contents, true);
        if (!is_array($decoded) || !isset($decoded['content'])) {
            continue;
        }
        $drafts[] = $decoded + [
            'title' => '',
            'slug' => '',
            'is_new' => false,
            'updated_at' => 0,
        ];
    }
    usort($drafts, static fn(array $a, array $b): int => (int) $b['updated_at'] <=> (int) $a['updated_at']);
    return $drafts;
}

function formatDateTime(int $timestamp): string
{
    if ($timestamp <= 0) {
        return '';
    }
    return date('d.m.Y, H:i', $timestamp);
}

function renderHistoryPage(string $slug, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $revisions = listPageHistory($slug);
    $current = is_file(pagePath($slug)) ? (string) file_get_contents(pagePath($slug)) : '';
    $compareId = is_string($_GET['compare'] ?? null) ? $_GET['compare'] : '';
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=edit&amp;page=' . rawurlencode($slug) . '">← К редактору</a>'
        . '<h1>История версий</h1><p>Здесь сохраняются копии статьи перед каждым изменением. Можно сравнить и восстановить любую версию.</p></div>';
    if ($revisions === []) {
        $content .= '<p class="empty-note">История пока пуста. Она начнёт заполняться после следующего сохранения статьи.</p>';
    }
    $content .= '<section class="history-list">';
    foreach ($revisions as $revision) {
        $isCompared = $compareId !== '' && $revision['id'] === $compareId;
        $content .= '<article class="history-item' . ($isCompared ? ' is-compared' : '') . '">'
            . '<div class="history-head"><div><strong>' . h($revision['saved_at'] !== '' ? date('d.m.Y, H:i', strtotime($revision['saved_at']) ?: time()) : 'Без даты') . '</strong>'
            . '<span class="history-author">' . h($revision['author'] !== '' ? $revision['author'] : 'неизвестный редактор') . '</span></div>'
            . '<div class="history-actions"><a class="tool-button" href="?action=history&amp;page=' . rawurlencode($slug) . '&amp;compare=' . rawurlencode($revision['id']) . '">Сравнить</a>'
            . '<form method="post" action="?action=restore" data-confirm="Восстановить версию от ' . h(date('d.m.Y, H:i', strtotime($revision['saved_at']) ?: time())) . '? Текущая версия тоже сохранится в истории.">'
            . csrfField() . '<input type="hidden" name="slug" value="' . h($slug) . '"><input type="hidden" name="revision" value="' . h($revision['id']) . '">'
            . '<button class="secondary-button" type="submit">Восстановить</button></form></div></div>';
        if ($isCompared) {
            $content .= '<p class="history-compare-note">Сравнение с текущей версией: <span class="diff-add">добавлено</span>, <span class="diff-remove">удалено</span>.</p>';
            $content .= '<pre class="history-diff">';
            foreach (diffLines($revision['markdown'], $current) as $line) {
                $content .= '<span class="diff-' . h($line['type']) . '">' . h(($line['type'] === 'add' ? '+ ' : ($line['type'] === 'remove' ? '− ' : '  ')) . $line['text']) . '</span>' . "\n";
            }
            $content .= '</pre>';
        } else {
            $content .= '<pre class="history-preview">' . h(firstCharacters($revision['markdown'], 600)) . (unicodeLength($revision['markdown']) > 600 ? '…' : '') . '</pre>';
        }
        $content .= '</article>';
    }
    $content .= '</section>';
    renderPageShell('История версий', $pages, currentUser(), $content, $slug);
}

function renderDraftsPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $drafts = listServerDrafts((string) $user['username']);
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><h1>Серверные черновики</h1><p>Черновики сохраняются на сервере и доступны с любого устройства после входа под своей учётной записью.</p></div>';
    if ($drafts === []) {
        $content .= '<p class="empty-note">Серверных черновиков нет. Начните новую статью или откройте существующую — прогресс будет сохраняться автоматически.</p>';
    } else {
        $content .= '<ul class="draft-list">';
        foreach ($drafts as $draft) {
            $slug = (string) ($draft['slug'] ?? '');
            $editUrl = !empty($draft['is_new']) || $slug === ''
                ? '?action=new'
                : '?action=edit&amp;page=' . rawurlencode($slug);
            $content .= '<li class="draft-item"><div><strong>' . h((string) ($draft['title'] !== '' ? $draft['title'] : 'Без названия')) . '</strong>'
                . '<span class="draft-meta">' . h(!empty($draft['is_new']) ? 'Новая статья' : ($slug !== '' ? 'Статья: ' . $slug : 'Черновик'))
                . ' · ' . h(formatDateTime((int) ($draft['updated_at'] ?? 0))) . '</span></div>'
                . '<div class="draft-actions"><a class="tool-button" href="' . $editUrl . '">Продолжить</a>'
                . '<form method="post" action="?action=delete-draft" data-confirm="Удалить этот серверный черновик?">'
                . csrfField() . '<input type="hidden" name="is_new" value="' . (!empty($draft['is_new']) ? '1' : '0') . '">'
                . '<input type="hidden" name="slug" value="' . h($slug) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form></div></li>';
        }
        $content .= '</ul>';
    }
    renderPageShell('Серверные черновики', $pages, $user, $content);
}

function renderAdminDashboard(array $pages): void
{
    $user = requireAdmin();
    $feedback = feedbackEntries(1000);
    $feedbackCount = count($feedback);
    $negative = 0;
    foreach ($feedback as $entry) {
        if (empty($entry['helpful'])) {
            $negative++;
        }
    }
    $searchQueries = searchLogEntries();
    $zero = 0;
    foreach ($searchQueries as $entry) {
        if ((int) ($entry['results'] ?? 0) === 0) {
            $zero++;
        }
    }
    $reviewOverdue = 0;
    $reviewSoon = 0;
    $reviewUnscheduled = 0;
    foreach ($pages as $reviewPage) {
        $reviewMeta = pageMetaFor((string) $reviewPage['slug']);
        $reviewState = pageReviewState($reviewMeta);
        if ($reviewState === 'overdue') {
            $reviewOverdue++;
        } elseif ($reviewState === 'soon') {
            $reviewSoon++;
        } elseif ($reviewState === 'none' && (int) ($reviewMeta['reviewed_at'] ?? 0) <= 0) {
            $reviewUnscheduled++;
        }
    }
    $content = '<div class="editor-heading"><h1>Администрирование</h1><p>Управление доступом, качеством статей и состоянием хранилища.</p></div>'
        . '<div class="admin-grid">'
        . '<a class="admin-card" href="?action=review"><span class="admin-card-value">' . $reviewOverdue . '</span><strong>Актуальность статей</strong><span>Просрочено: ' . $reviewOverdue . ' · скоро: ' . $reviewSoon . ' · без срока: ' . $reviewUnscheduled . '</span></a>'
        . '<a class="admin-card" href="?action=feedback"><span class="admin-card-value">' . $feedbackCount . '</span><strong>Отзывы о статьях</strong><span>' . $negative . ' отметили, что статья не помогла</span></a>'
        . '<a class="admin-card" href="?action=search-insights"><span class="admin-card-value">' . count($searchQueries) . '</span><strong>Поисковые запросы</strong><span>' . $zero . ' без результатов</span></a>'
        . '<a class="admin-card" href="?action=link-check"><span class="admin-card-value">' . count(brokenInternalLinks($pages)) . '</span><strong>Битые ссылки</strong><span>Статьи с несуществующими переходами</span></a>'
        . '<a class="admin-card" href="?action=reading"><span class="admin-card-value">' . array_sum(array_map(static fn(array $entry): int => (int) ($entry['views'] ?? 0), readPageViews())) . '</span><strong>Статистика чтения</strong><span>Популярные и забытые статьи</span></a>'
        . '<a class="admin-card" href="?action=audit"><span class="admin-card-value">' . count(auditEntries(200)) . '</span><strong>Журнал действий</strong><span>Последние изменения в справочнике</span></a>'
        . '<a class="admin-card" href="?action=status"><span class="admin-card-value">' . count($pages) . '</span><strong>Состояние системы</strong><span>Права, лимиты и резервная копия</span></a>'
        . '<a class="admin-card" href="?action=editors"><span class="admin-card-value">' . count(readUsers()) . '</span><strong>Редакторы</strong><span>Учётные записи и роли</span></a>'
        . '<a class="admin-card" href="?action=links"><span class="admin-card-value">' . count(readSiteLinks()) . '</span><strong>Ссылки и главная</strong><span>Верхняя панель и статья по умолчанию</span></a>'
        . '<a class="admin-card" href="?action=sections"><span class="admin-card-value">' . count(pageCategories($pages)) . '</span><strong>Разделы</strong><span>Порядок и переименование разделов</span></a>'
        . '<a class="admin-card" href="?action=appearance"><span class="admin-card-value">' . h(explode(' — ', (string) (articleWidthChoices()[readSettings()['article_width']] ?? ''))[0]) . '</span><strong>Оформление</strong><span>Ширина статей и шрифты</span></a>'
        . '<a class="admin-card" href="?action=icons"><span class="admin-card-value">' . count(readIconSets()) . '</span><strong>Наборы значков</strong><span>Маленькие изображения для статей</span></a>'
        . '<a class="admin-card" href="?action=import"><span class="admin-card-value">URL</span><strong>Импорт страницы</strong><span>Создать статью из страницы сайта</span></a>'
        . '</div>';
    renderPageShell('Администрирование', $pages, $user, $content);
}

/**
 * Review queue: articles that are overdue, due soon, or have no review
 * deadline yet and have never been marked as checked.
 */
function renderReviewQueue(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $overdue = [];
    $soon = [];
    $unscheduled = [];
    $fine = 0;
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $meta = pageMetaFor($slug);
        $state = pageReviewState($meta);
        $item = ['page' => $page, 'meta' => $meta, 'days' => reviewDaysLeft((string) $meta['review_due']) ?? 0];
        if ($state === 'overdue') {
            $overdue[] = $item;
        } elseif ($state === 'soon') {
            $soon[] = $item;
        } elseif ($state === 'none' && (int) ($meta['reviewed_at'] ?? 0) <= 0) {
            $unscheduled[] = $item;
        } else {
            $fine++;
        }
    }
    usort($overdue, static fn(array $a, array $b): int => $a['days'] <=> $b['days']);
    usort($soon, static fn(array $a, array $b): int => $a['days'] <=> $b['days']);

    $row = static function (array $item): string {
        $page = $item['page'];
        $meta = $item['meta'];
        $slug = (string) $page['slug'];
        $badge = freshnessBadge($meta);
        if ($badge === '') {
            $badge = '<span class="freshness-badge freshness-none">Проверка не назначена</span>';
        }
        $checked = (int) ($meta['reviewed_at'] ?? 0) > 0
            ? '<span class="review-item-checked">Последняя проверка: ' . h(formatReviewDate((int) $meta['reviewed_at']))
                . (!empty($meta['reviewed_by']) ? ', ' . h((string) $meta['reviewed_by']) : '') . '</span>'
            : '';
        return '<li class="review-item"><div class="review-item-main">'
            . '<a href="?page=' . rawurlencode($slug) . '"><strong>' . h((string) $page['title']) . '</strong></a>'
            . '<span class="review-item-meta">' . h((string) $page['category']) . '</span>'
            . $badge . $checked
            . '</div>'
            . '<form method="post" action="?action=review-page" class="review-item-action">' . csrfField()
            . '<input type="hidden" name="slug" value="' . h($slug) . '">'
            . '<button class="tool-button" type="submit">Отметить проверенной</button>'
            . '</form></li>';
    };
    $list = static function (array $items) use ($row): string {
        $html = '<ul class="review-list">';
        foreach ($items as $item) {
            $html .= $row($item);
        }
        return $html . '</ul>';
    };

    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Актуальность статей</h1>'
        . '<p>Статьи, у которых истёк или скоро истекает срок проверки («Проверить до»), и статьи, которые ещё ни разу не отмечали проверенными. Срок и отметку можно изменить в редакторе статьи.</p></div>';
    $summary = '<p class="review-summary"><span class="review-summary-item review-summary-overdue">Просрочено: <strong>' . count($overdue) . '</strong></span>'
        . '<span class="review-summary-item review-summary-soon">Скоро (до ' . REVIEW_SOON_DAYS . ' дней): <strong>' . count($soon) . '</strong></span>'
        . '<span class="review-summary-item">Без срока: <strong>' . count($unscheduled) . '</strong></span>'
        . '<span class="review-summary-item">В порядке: <strong>' . $fine . '</strong></span></p>';
    $content .= $summary;
    if ($overdue === [] && $soon === []) {
        $content .= renderMessage('Просроченных статей и статей с близким сроком проверки нет.', 'success');
    }
    if ($overdue !== []) {
        $content .= '<section class="review-section" aria-labelledby="review-overdue-title"><h2 id="review-overdue-title">Просрочены</h2>' . $list($overdue) . '</section>';
    }
    if ($soon !== []) {
        $content .= '<section class="review-section" aria-labelledby="review-soon-title"><h2 id="review-soon-title">Пора проверить в ближайшие ' . REVIEW_SOON_DAYS . ' дней</h2>' . $list($soon) . '</section>';
    }
    if ($unscheduled !== []) {
        $content .= '<details class="review-section review-unscheduled"><summary>Без срока проверки — ' . count($unscheduled) . '</summary>'
            . '<p class="field-help">Эти статьи ещё не отмечали проверенными и не назначили им срок. Отметьте проверку здесь или укажите дату в редакторе.</p>'
            . $list($unscheduled) . '</details>';
    }
    $content .= '<p class="field-help">«Отметить проверенной» записывает сегодняшнюю дату и ваше имя. Если срок «Проверить до» уже прошёл, он сбрасывается — назначьте следующий срок в редакторе.</p>';
    renderPageShell('Актуальность статей', $pages, $user, $content);
}

function feedbackStatsForm(string $slug, array $stats, string $return = 'admin'): string
{
    return '<form method="post" action="?action=save-feedback-stats" class="feedback-manual-form">' . csrfField()
        . '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<input type="hidden" name="return" value="' . h($return) . '">'
        . '<label>Плюсы<input type="number" name="helpful" min="0" max="1000000" step="1" required value="' . (int) $stats['helpful'] . '"></label>'
        . '<label>Минусы<input type="number" name="unhelpful" min="0" max="1000000" step="1" required value="' . (int) $stats['unhelpful'] . '"></label>'
        . '<button class="tool-button" type="submit">Сохранить статистику</button>'
        . '</form>';
}

function renderFeedbackManagement(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAdmin();
    $entries = feedbackEntries(1000);
    $archivedEntries = feedbackArchiveEntries(200);
    $archiveTotal = count(readJsonLines(FEEDBACK_ARCHIVE_FILE));
    $users = readUsers();
    $statusMap = readFeedbackStatuses();
    $storedStats = readFeedbackStats();
    $allCounts = feedbackCountsBySlug(true);

    $titles = [];
    foreach ($pages as $page) {
        $titles[(string) $page['slug']] = (string) $page['title'];
    }

    $stats = [];
    foreach ($entries as $entry) {
        $slug = (string) ($entry['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        $stats[$slug] ??= ['helpful' => 0, 'unhelpful' => 0, 'comments' => [], 'latest' => 0];
        if (!empty($entry['helpful'])) {
            $stats[$slug]['helpful']++;
        } else {
            $stats[$slug]['unhelpful']++;
        }
        $stats[$slug]['latest'] = max($stats[$slug]['latest'], (int) strtotime((string) ($entry['at'] ?? '')));
        if (trim((string) ($entry['comment'] ?? '')) !== '') {
            $stats[$slug]['comments'][] = $entry;
        }
    }

    $managed = [];
    foreach ([$stats, $statusMap, $storedStats, $allCounts] as $slugMap) {
        foreach ($slugMap as $slug => $_) {
            $slug = (string) $slug;
            if (isset($titles[$slug])) {
                $managed[$slug] = true;
            }
        }
    }
    uksort($managed, static function (string $a, string $b) use ($stats, $titles): int {
        $aActive = isset($stats[$a]);
        $bActive = isset($stats[$b]);
        if ($aActive !== $bActive) {
            return $aActive ? -1 : 1;
        }
        if ($aActive) {
            $order = ($stats[$b]['unhelpful'] <=> $stats[$a]['unhelpful']) ?: ($stats[$b]['helpful'] <=> $stats[$a]['helpful']);
            if ($order !== 0) {
                return $order;
            }
        }
        return strcasecmp($titles[$a], $titles[$b]);
    });

    $statusLabels = ['new' => 'Новый', 'progress' => 'В работе', 'resolved' => 'Завершён'];
    $assigneeNames = [];
    foreach ($users as $candidate) {
        if (is_array($candidate) && isset($candidate['username'])) {
            $assigneeNames[] = (string) $candidate['username'];
        }
    }

    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Обратная связь</h1>'
        . '<p>Отзывы читателей, архив и статистика оценок. Статус «Завершён» переносит отзывы статьи в архив, а плюсы и минусы можно поправить вручную.</p></div>';
    if ($managed === []) {
        $content .= '<p class="empty-note">Отзывов пока нет. Блок оценки появится в конце каждой статьи.</p>';
    } else {
        $content .= '<ul class="feedback-stats">';
        foreach (array_keys($managed) as $slug) {
            $slug = (string) $slug;
            $title = $titles[$slug] ?? $slug;
            $stat = $stats[$slug] ?? ['helpful' => 0, 'unhelpful' => 0, 'comments' => [], 'latest' => 0];
            $status = feedbackStatusFor($slug);
            $hasNew = $status['status'] === 'resolved'
                ? isset($stats[$slug])
                : ($stat['latest'] > (int) $status['updated_at'] && $status['status'] !== 'new');
            $totals = feedbackStatsFor($slug, $storedStats, $allCounts);
            $assigneeOptions = '<option value="">Не назначен</option>';
            foreach ($assigneeNames as $name) {
                $assigneeOptions .= '<option value="' . h($name) . '"' . ($status['assignee'] === $name ? ' selected' : '') . '>' . h($name) . '</option>';
            }
            $statusOptions = '';
            foreach ($statusLabels as $value => $label) {
                $statusOptions .= '<option value="' . h($value) . '"' . ($status['status'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
            }
            $content .= '<li class="feedback-stat feedback-card" id="feedback-' . h($slug) . '" data-feedback-slug="' . h($slug) . '">'
                . '<div class="feedback-stat-head"><div><a href="?page=' . rawurlencode($slug) . '">' . h($title) . '</a>'
                . '<span class="feedback-badges"><span class="feedback-status status-' . h($status['status']) . '">' . h($statusLabels[$status['status']] ?? 'Новый') . '</span>'
                . ($hasNew ? '<span class="feedback-new">Есть новый отзыв</span>' : '')
                . '</span></div>'
                . '<span class="feedback-stat-counts"><span class="feedback-positive">Плюсы: <strong data-feedback-helpful>' . (int) $totals['helpful'] . '</strong></span>'
                . '<span class="feedback-negative">Минусы: <strong data-feedback-unhelpful>' . (int) $totals['unhelpful'] . '</strong></span></span></div>';
            foreach ($stat['comments'] as $comment) {
                $content .= '<blockquote class="feedback-comment">' . h((string) ($comment['comment'] ?? ''))
                    . '<cite>' . h(formatDateTime((int) strtotime((string) ($comment['at'] ?? ''))))
                    . (!empty($comment['helpful']) ? ' · отметил «помогла»' : ' · отметил «нужна доработка»') . '</cite></blockquote>';
            }
            if (isset($stats[$slug]) && $stat['comments'] === []) {
                $content .= '<p class="feedback-archived-note">Комментариев нет — есть только оценки.</p>';
            } elseif (!isset($stats[$slug])) {
                $content .= '<p class="feedback-archived-note">' . ($status['status'] === 'resolved'
                    ? 'Активных отзывов нет: отзывы перенесены в архив.'
                    : 'Активных отзывов пока нет.') . '</p>';
            }
            $content .= feedbackStatsForm($slug, $totals);
            $content .= '<form method="post" action="?action=save-feedback-status" class="feedback-workflow">' . csrfField()
                . '<input type="hidden" name="slug" value="' . h($slug) . '">'
                . '<div class="feedback-workflow-row">'
                . '<label>Статус<select name="status">' . $statusOptions . '</select></label>'
                . '<label>Ответственный<select name="assignee">' . $assigneeOptions . '</select></label>'
                . '</div>'
                . '<label>Ответ или комментарий редактора<textarea name="response" rows="2" maxlength="1000" placeholder="Что сделано или что планируется исправить">' . h((string) $status['response']) . '</textarea></label>'
                . '<div class="feedback-workflow-actions"><span class="field-help">' . ($status['updated_at'] > 0 ? 'Обновлено ' . h(formatDateTime((int) $status['updated_at'])) . (!empty($status['updated_by']) ? ', ' . h((string) $status['updated_by']) : '') : 'Статус ещё не менялся') . '</span>'
                . '<a class="tool-button" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Редактировать статью</a>'
                . '<button class="primary-button" type="submit">Сохранить</button></div></form></li>';
        }
        $content .= '</ul>';
    }

    $content .= '<section class="feedback-archive" aria-labelledby="feedback-archive-title"><h2 id="feedback-archive-title">Архив отзывов</h2>';
    if ($archivedEntries === []) {
        $content .= '<p class="empty-note">Архив пока пуст. Сюда переносятся отзывы после перевода статьи в статус «Завершён».</p>';
    } else {
        $content .= '<p class="field-help">Показаны последние ' . count($archivedEntries) . ' из ' . $archiveTotal . ' отзывов архива.</p><ul class="feedback-archive-list">';
        foreach ($archivedEntries as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            $title = $titles[$slug] ?? $slug;
            $archivedTimestamp = (int) strtotime((string) ($entry['archived_at'] ?? ''));
            $content .= '<li class="feedback-archive-item">'
                . '<div class="feedback-archive-head"><a href="?page=' . rawurlencode($slug) . '">' . h($title) . '</a>'
                . '<span class="' . (!empty($entry['helpful']) ? 'feedback-positive' : 'feedback-negative') . '">'
                . (!empty($entry['helpful']) ? 'Помогла' : 'Нужна доработка') . '</span></div>';
            $comment = trim((string) ($entry['comment'] ?? ''));
            if ($comment !== '') {
                $content .= '<blockquote class="feedback-comment">' . h($comment) . '</blockquote>';
            }
            $content .= '<p class="feedback-archive-meta">Отзыв: ' . h(formatDateTime((int) strtotime((string) ($entry['at'] ?? ''))))
                . ($archivedTimestamp > 0 ? ' · в архиве: ' . h(formatDateTime($archivedTimestamp)) : '')
                . (!empty($entry['archived_by']) ? ', ' . h((string) $entry['archived_by']) : '') . '</p></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';

    $otherPages = [];
    foreach ($titles as $slug => $title) {
        if (!isset($managed[$slug])) {
            $otherPages[$slug] = $title;
        }
    }
    if ($otherPages !== []) {
        $content .= '<details class="feedback-all-stats"><summary>Статистика остальных статей (' . count($otherPages) . ')</summary>'
            . '<p class="field-help">Плюсы и минусы можно задать вручную для любой статьи, даже если отзывов ещё нет.</p>'
            . '<ul class="feedback-other-list">';
        foreach ($otherPages as $slug => $title) {
            $totals = feedbackStatsFor((string) $slug, $storedStats, $allCounts);
            $content .= '<li class="feedback-other-item"><div class="feedback-other-title"><a href="?page=' . rawurlencode((string) $slug) . '">' . h($title) . '</a>'
                . '<span class="feedback-stat-counts"><span class="feedback-positive">Плюсы: ' . (int) $totals['helpful'] . '</span>'
                . '<span class="feedback-negative">Минусы: ' . (int) $totals['unhelpful'] . '</span></span></div>'
                . feedbackStatsForm((string) $slug, $totals) . '</li>';
        }
        $content .= '</ul></details>';
    }
    renderPageShell('Обратная связь', $pages, $user, $content);
}

function renderAuditPage(array $pages): void
{
    $user = requireAdmin();
    $entries = auditEntries(300);
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Журнал действий</h1><p>Кто создавал, изменял и удалял статьи, вложения и учётные записи.</p></div>';
    if ($entries === []) {
        $content .= '<p class="empty-note">Журнал пока пуст.</p>';
    } else {
        $content .= '<ul class="audit-list">';
        foreach ($entries as $entry) {
            $clientLabel = (string) ($entry['ua'] ?? '');
            $content .= '<li class="audit-item"><span class="audit-time">' . h(formatDateTime((int) strtotime((string) ($entry['at'] ?? '')))) . '</span>'
                . '<span class="audit-actor">' . h((string) ($entry['actor'] ?? '—')) . '</span>'
                . '<span class="audit-action">' . h((string) ($entry['action'] ?? '')) . '</span>'
                . '<span class="audit-details">' . h((string) ($entry['details'] ?? '')) . '</span>'
                . '<span class="audit-client">' . h($clientLabel !== '' ? $clientLabel : '—') . '</span></li>';
        }
        $content .= '</ul>';
    }
    renderPageShell('Журнал действий', $pages, $user, $content);
}

function renderStatusPage(array $pages): void
{
    $user = requireAdmin();
    $checks = [];
    foreach (['data' => DATA_DIR, 'статьи' => ARTICLES_DIR, 'временные вложения' => STAGING_DIR, 'значки' => ICONS_DIR, 'история' => HISTORY_DIR, 'черновики' => DRAFTS_DIR] as $label => $directory) {
        $checks[] = [
            'label' => 'Запись: ' . $label,
            'ok' => is_dir($directory) && is_writable($directory),
            'details' => is_dir($directory) ? $directory : 'каталог не найден',
        ];
    }
    $uploadLimit = effectiveUploadLimit();
    $checks[] = [
        'label' => 'Лимит загрузки',
        'ok' => $uploadLimit >= 100 * 1024 * 1024,
        'details' => formatByteSize($uploadLimit) . ' (upload_max_filesize=' . (string) ini_get('upload_max_filesize') . ', post_max_size=' . (string) ini_get('post_max_size') . ')',
    ];
    $checks[] = [
        'label' => 'PHP',
        'ok' => version_compare(PHP_VERSION, '8.2', '>='),
        'details' => PHP_VERSION,
    ];
    $libre = getenv('HELP_LIBREOFFICE_BIN');
    $libre = is_string($libre) ? trim($libre) : '';
    $libreFound = $libre !== '' && is_executable($libre);
    if (!$libreFound) {
        foreach (['/usr/bin/libreoffice', '/usr/bin/soffice', '/usr/local/bin/libreoffice'] as $candidate) {
            if (is_executable($candidate)) {
                $libreFound = true;
                $libre = $candidate;
                break;
            }
        }
    }
    $checks[] = [
        'label' => 'Конвертация презентаций',
        'ok' => $libreFound,
        'details' => $libreFound ? $libre : 'LibreOffice не найден — загрузка PPT/PPTX вернёт ошибку',
    ];
    $storage = 0;
    foreach ([ARTICLES_DIR, ICONS_DIR, HISTORY_DIR, DRAFTS_DIR] as $directory) {
        if (!is_dir($directory)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile()) {
                $storage += (int) $entry->getSize();
            }
        }
    }
    $attachmentCount = 0;
    foreach ($pages as $page) {
        $attachmentCount += count(listUploads((string) $page['slug']));
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Состояние системы</h1><p>Быстрая проверка окружения после развёртывания или переноса сайта.</p></div>'
        . '<ul class="status-list">';
    foreach ($checks as $check) {
        $content .= '<li class="status-item ' . ($check['ok'] ? 'is-ok' : 'is-bad') . '"><span class="status-mark" aria-hidden="true">' . ($check['ok'] ? '✓' : '!') . '</span>'
            . '<div><strong>' . h($check['label']) . '</strong><span>' . h($check['details']) . '</span></div></li>';
    }
    $zipAvailable = class_exists('ZipArchive');
    $content .= '</ul>'
        . '<div class="status-summary"><span>Статей: ' . count($pages) . '</span><span>Вложений: ' . $attachmentCount . '</span><span>Занято: ' . h(formatByteSize($storage)) . '</span></div>'
        . '<section class="backup-section"><h2>Резервная копия</h2>'
        . ($zipAvailable
            ? '<p>Скачайте ZIP-архив со статьями, вложениями, историей, настройками и учётными записями.</p>'
            : '<p>Модуль ZIP в PHP не включён, поэтому будет скачан JSON со статьями, настройками, историей отзывов и списком вложений. Сами файлы вложений нужно копировать с сервера отдельно.</p>')
        . '<a class="primary-button" href="?action=backup">Скачать ' . ($zipAvailable ? 'ZIP-архив' : 'JSON-копию') . '</a></section>';
    renderPageShell('Состояние системы', $pages, $user, $content);
}

function renderSearchInsights(array $pages): void
{
    $user = requireAdmin();
    $entries = searchLogEntries();
    $queries = [];
    $zero = [];
    foreach ($entries as $entry) {
        $query = trim(lowerText((string) ($entry['query'] ?? '')));
        if ($query === '') {
            continue;
        }
        $queries[$query] = ($queries[$query] ?? 0) + 1;
        if ((int) ($entry['results'] ?? 0) === 0) {
            $zero[$query] = ($zero[$query] ?? 0) + 1;
        }
    }
    arsort($queries);
    arsort($zero);
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Поисковые запросы</h1><p>Что ищут сотрудники и по каким темам ничего не находится.</p></div>';
    $content .= '<div class="insight-columns"><section><h2>Без результатов</h2>';
    if ($zero === []) {
        $content .= '<p class="empty-note">Запросов без результатов пока нет.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($zero, 0, 30, true) as $query => $count) {
            $content .= '<li><span>' . h($query) . '</span><strong>' . $count . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section><section><h2>Частые запросы</h2>';
    if ($queries === []) {
        $content .= '<p class="empty-note">Статистика появится после первых поисков.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($queries, 0, 30, true) as $query => $count) {
            $content .= '<li><span>' . h($query) . '</span><strong>' . $count . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section></div>'
        . '<section class="management-section synonyms-section"><h2>Синонимы для поиска</h2>'
        . '<p class="fine-print">Укажите группы слов через запятую: запрос по любому слову группы найдёт статьи с остальными. Например: принтер, печать, мфу.</p>'
        . '<form method="post" action="?action=save-synonyms" class="stack-form">' . csrfField()
        . '<label>Группы синонимов<textarea name="synonyms" rows="6" spellcheck="false">' . h(implode("\n", array_map(static fn(array $group): string => implode(', ', $group), readSynonyms()))) . '</textarea></label>'
        . '<button class="primary-button" type="submit">Сохранить синонимы</button></form></section>';
    renderPageShell('Поисковые запросы', $pages, $user, $content);
}

function renderAccountPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $client = describeUserAgent();
    $loginInfo = $_SESSION['login_info'] ?? null;
    $currentUa = is_array($loginInfo) && isset($loginInfo['ua']) ? (string) $loginInfo['ua'] : $client['label'];
    $loginAt = is_array($loginInfo) ? (int) ($loginInfo['at'] ?? 0) : 0;
    $prevAt = is_array($loginInfo) ? (int) ($loginInfo['prev_at'] ?? 0) : 0;
    $prevUa = is_array($loginInfo) ? (string) ($loginInfo['prev_ua'] ?? '') : '';
    $uaChanged = is_array($loginInfo) && !empty($loginInfo['ua_changed']);
    $sessionSection = '<section class="management-section account-section account-session"><h2>Последний вход</h2>'
        . '<dl class="session-facts">'
        . '<div><dt>Текущий сеанс</dt><dd>' . h($currentUa) . ($loginAt > 0 ? ' · ' . h(formatDateTime($loginAt)) : '') . '</dd></div>'
        . '<div><dt>Предыдущий вход</dt><dd>' . ($prevAt > 0 ? h(formatDateTime($prevAt)) . ($prevUa !== '' ? ' · ' . h($prevUa) : '') : 'Данных пока нет') . '</dd></div>'
        . '</dl>';
    if ($uaChanged) {
        $sessionSection .= '<p class="session-warning" role="status">Вход выполнен с другого браузера или устройства. Если это были не вы, смените пароль.</p>';
    }
    $sessionSection .= '<p class="fine-print">Браузер, ОС и тип устройства определяются приблизительно по заголовку User-Agent. IP-адрес в учётной записи не хранится; для сравнения используется короткий хеш браузера.</p></section>';
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="./">← К статьям</a><h1>Учётная запись</h1>'
        . '<p>Вы вошли как <strong>' . h((string) $user['username']) . '</strong>. Здесь можно сменить пароль и завершить сеансы на других устройствах.</p></div>'
        . $sessionSection
        . '<section class="management-section account-section"><h2>Смена пароля</h2>'
        . '<form method="post" action="?action=change-password" class="stack-form">' . csrfField()
        . '<label>Текущий пароль<input type="password" name="current_password" required autocomplete="current-password"></label>'
        . '<label>Новый пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Повторите новый пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
        . '<button class="primary-button" type="submit">Сменить пароль</button>'
        . '</form><p class="fine-print">После смены пароля все другие сеансы этой учётной записи завершатся.</p></section>'
        . '<section class="management-section account-section"><h2>Завершить другие сеансы</h2>'
        . '<p class="fine-print">Текущий сеанс останется активным. Остальные устройства потребуют повторного входа.</p>'
        . '<form method="post" action="?action=logout-all" data-confirm="Завершить все другие сеансы этой учётной записи?">' . csrfField()
        . '<button class="secondary-button" type="submit">Выйти на всех устройствах</button></form></section>';
    renderPageShell('Учётная запись', $pages, $user, $content);
}

function renderLinkCheckPage(array $pages): void
{
    $user = requireAdmin();
    $broken = brokenInternalLinks($pages);
    $titles = [];
    foreach ($pages as $page) {
        $titles[$page['slug']] = $page['title'];
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Битые ссылки</h1>'
        . '<p>Внутренние ссылки вида <code>[[адрес]]</code>, которые ведут на несуществующие статьи.</p></div>';
    if ($broken === []) {
        $content .= '<p class="empty-note">Битых внутренних ссылок нет. Все переходы между статьями работают.</p>';
    } else {
        $content .= '<ul class="link-check-list">';
        foreach ($broken as $slug => $missing) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($slug) . '">' . h($titles[$slug] ?? $slug) . '</a>'
                . '<span class="link-check-slug">' . h($slug) . '</span></div><ul>';
            foreach ($missing as $target) {
                $content .= '<li><code>[[' . h($target) . ']]</code><span>статья не найдена</span></li>';
            }
            $content .= '</ul><a class="tool-button" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Исправить</a></li>';
        }
        $content .= '</ul>';
    }
    renderPageShell('Битые ссылки', $pages, $user, $content);
}

function renderReadingInsights(array $pages): void
{
    $user = requireAdmin();
    $views = readPageViews();
    $deviceTotals = [];
    $browserTotals = [];
    foreach ($views as $viewEntry) {
        if (!is_array($viewEntry)) {
            continue;
        }
        foreach ((is_array($viewEntry['devices'] ?? null) ? $viewEntry['devices'] : []) as $name => $count) {
            if (is_string($name) && $name !== '') {
                $deviceTotals[$name] = ($deviceTotals[$name] ?? 0) + (int) $count;
            }
        }
        foreach ((is_array($viewEntry['browsers'] ?? null) ? $viewEntry['browsers'] : []) as $name => $count) {
            if (is_string($name) && $name !== '') {
                $browserTotals[$name] = ($browserTotals[$name] ?? 0) + (int) $count;
            }
        }
    }
    arsort($deviceTotals);
    arsort($browserTotals);
    $rows = [];
    foreach ($pages as $page) {
        $entry = $views[$page['slug']] ?? [];
        $rows[] = $page + [
            'views' => (int) ($entry['views'] ?? 0),
            'last_viewed' => (int) ($entry['last_viewed'] ?? 0),
        ];
    }
    $popular = $rows;
    usort($popular, static fn(array $a, array $b): int => $b['views'] <=> $a['views']);
    $forgotten = array_values(array_filter($rows, static fn(array $row): bool => $row['views'] === 0));
    usort($forgotten, static fn(array $a, array $b): int => strcasecmp($a['title'], $b['title']));
    $recent = array_values(array_filter($rows, static fn(array $row): bool => $row['last_viewed'] > 0));
    usort($recent, static fn(array $a, array $b): int => $b['last_viewed'] <=> $a['last_viewed']);
    $total = 0;
    foreach ($rows as $row) {
        $total += $row['views'];
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Статистика чтения</h1>'
        . '<p>Просмотры статей считаются локально, без внешних сервисов. Повторное открытие одной статьи в течение 30 минут и заходы ботов не учитываются.</p></div>'
        . '<div class="status-summary"><span>Всего просмотров: ' . $total . '</span><span>Статей: ' . count($rows) . '</span>'
        . '<span>Без просмотров: ' . count($forgotten) . '</span></div>'
        . '<div class="insight-columns"><section><h2>Популярные статьи</h2>';
    if ($popular === [] || $total === 0) {
        $content .= '<p class="empty-note">Статистика появится после первых просмотров.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($popular, 0, 20) as $row) {
            $content .= '<li><span><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a></span><strong>' . $row['views'] . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section><section><h2>Недавно открывали</h2>';
    if ($recent === []) {
        $content .= '<p class="empty-note">Пока нет данных о просмотрах.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($recent, 0, 20) as $row) {
            $content .= '<li><span><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a></span><strong>' . h(formatDateTime($row['last_viewed'])) . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section></div><section class="management-section forgotten-section"><h2>Статьи без просмотров</h2>';
    if ($forgotten === []) {
        $content .= '<p class="empty-note">У всех статей уже есть просмотры.</p>';
    } else {
        $content .= '<ul class="link-check-list compact">';
        foreach ($forgotten as $row) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a>'
                . '<span class="link-check-slug">' . h((string) $row['category']) . '</span></div></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';
    $deviceNames = ['компьютер' => 'Компьютер', 'смартфон' => 'Смартфон', 'планшет' => 'Планшет', 'бот' => 'Бот'];
    $renderBreakdown = static function (array $totals, array $labels = []): string {
        $sum = array_sum($totals);
        if ($sum <= 0) {
            return '<p class="empty-note">Данных пока нет — они появятся после первых просмотров.</p>';
        }
        $html = '<ol class="insight-list">';
        foreach ($totals as $name => $count) {
            $label = $labels[(string) $name] ?? (string) $name;
            $percent = (int) round(((int) $count / $sum) * 100);
            $html .= '<li><span>' . h($label) . '</span><strong>' . (int) $count . ' · ' . $percent . '%</strong></li>';
        }
        return $html . '</ol>';
    };
    $content .= '<section class="management-section reader-clients"><h2>Устройства и браузеры читателей</h2>'
        . '<p class="fine-print">Определяются приблизительно по заголовку User-Agent. Учитываются только просмотры, записанные после появления разбора; боты и краулеры в статистику не попадают.</p>'
        . '<div class="insight-columns"><section><h2>Устройства</h2>' . $renderBreakdown($deviceTotals, $deviceNames) . '</section>'
        . '<section><h2>Браузеры</h2>' . $renderBreakdown($browserTotals) . '</section></div></section>';
    renderPageShell('Статистика чтения', $pages, $user, $content);
}

function renderArticleFeedback(string $slug): string
{
    $stats = feedbackStatsFor($slug);
    $myVote = feedbackVoteFor($slug, feedbackVoterId(true));
    $myHelpful = $myVote !== null ? !empty($myVote['helpful']) : null;
    $myComment = $myVote !== null ? (string) ($myVote['comment'] ?? '') : '';
    $voteNote = '';
    if ($myVote !== null) {
        $voteNote = '<p class="feedback-your-vote" data-feedback-your-vote>Ваш голос: <strong>'
            . ($myHelpful ? '«Да, помогла»' : '«Нет, нужна доработка»')
            . '</strong>. Можно выбрать другой вариант — прежний голос заменится, а счётчики обновятся.</p>';
    }
    $choice = static function (bool $value) use ($myHelpful): string {
        $selected = $myHelpful === $value;
        return '<button class="feedback-choice' . ($selected ? ' is-selected' : '') . '" type="submit" name="helpful" value="' . ($value ? '1' : '0') . '">'
            . ($value ? 'Да, помогла' : 'Нет, нужна доработка')
            . ($selected ? '<span class="visually-hidden"> — ваш выбор</span>' : '')
            . '</button>';
    };
    $html = '<section class="article-feedback" aria-labelledby="feedback-title" data-feedback-slug="' . h($slug) . '">'
        . '<div class="article-feedback-head"><h2 id="feedback-title">Статья помогла?</h2>'
        . '<p class="feedback-totals" aria-label="Статистика отзывов">'
        . '<span class="feedback-total feedback-total-positive" title="Отметили «помогла»"><span aria-hidden="true">👍</span> Плюсы: <strong data-feedback-helpful>' . (int) $stats['helpful'] . '</strong></span>'
        . '<span class="feedback-total feedback-total-negative" title="Отметили «нужна доработка»"><span aria-hidden="true">👎</span> Минусы: <strong data-feedback-unhelpful>' . (int) $stats['unhelpful'] . '</strong></span>'
        . '</p></div>'
        . $voteNote
        . '<form method="post" action="?action=feedback" class="feedback-form" data-feedback-form>' . csrfField()
        . '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<div class="feedback-choices">'
        . $choice(true)
        . $choice(false)
        . '</div>'
        . '<label class="feedback-comment-field">Комментарий (необязательно)<textarea name="comment" rows="2" maxlength="800" placeholder="Что оказалось непонятным или устарело?">' . h($myComment) . '</textarea></label>'
        . '</form>';
    $user = currentUser();
    if ($user !== null && ($user['role'] ?? '') === 'admin') {
        $html .= '<details class="feedback-manual"><summary>Изменить статистику вручную</summary>'
            . feedbackStatsForm($slug, $stats, 'page')
            . '</details>';
    }
    return $html . '</section>';
}

function savePage(string $slug, string $markdown): void
{
    ensureArticleDirectory($slug);
    try {
        writeTextAtomic(pagePath($slug), rtrim($markdown) . PHP_EOL);
    } catch (RuntimeException $error) {
        throw new RuntimeException('Не удалось сохранить статью. Проверьте права на каталог data/articles.');
    }
}

function removeConversionDirectory(string $directory): void
{
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'help-convert-';
    if (!str_starts_with($directory, $prefix)) {
        throw new RuntimeException('Отказано в очистке неизвестного временного каталога.');
    }
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($path) && !is_link($path)) {
            removeConversionDirectory($path);
        } elseif (!unlink($path)) {
            error_log('Unable to remove temporary presentation file: ' . $path);
        }
    }
    if (!rmdir($directory)) {
        error_log('Unable to remove temporary presentation directory: ' . $directory);
    }
}

function convertPresentationToPdf(string $source, string $targetDirectory): string
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('Для конвертации презентаций PHP должен разрешать proc_open.');
    }
    $configuredBinary = getenv('HELP_LIBREOFFICE_BIN');
    $binary = is_string($configuredBinary) && trim($configuredBinary) !== '' ? trim($configuredBinary) : '';
    if ($binary === '') {
        foreach (['/usr/bin/libreoffice', '/usr/bin/soffice', '/usr/local/bin/libreoffice'] as $candidate) {
            if (is_executable($candidate)) {
                $binary = $candidate;
                break;
            }
        }
    }
    if ($binary === '' || (str_contains($binary, DIRECTORY_SEPARATOR) && !is_executable($binary))) {
        throw new RuntimeException('Не найден LibreOffice. Установите его на сервер или задайте HELP_LIBREOFFICE_BIN в PHP-FPM.');
    }

    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'help-convert-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Не удалось подготовить временный каталог для конвертации презентации.');
    }
    if (!mkdir($directory . DIRECTORY_SEPARATOR . 'profile', 0700)) {
        removeConversionDirectory($directory);
        throw new RuntimeException('Не удалось подготовить временный каталог для конвертации презентации.');
    }
    try {
        $logPath = $directory . DIRECTORY_SEPARATOR . 'conversion.log';
        $profile = 'file://' . str_replace(DIRECTORY_SEPARATOR, '/', $directory . DIRECTORY_SEPARATOR . 'profile');
        $command = [
            $binary,
            '-env:UserInstallation=' . $profile,
            '--headless',
            '--convert-to',
            'pdf',
            '--outdir',
            $directory,
            $source,
        ];
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ], $pipes, $directory);
        if (!is_resource($process)) {
            throw new RuntimeException('Не удалось запустить LibreOffice для конвертации презентации.');
        }

        $deadline = microtime(true) + 600;
        $exitCode = null;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('Конвертация презентации превысила 10 минут. Попробуйте файл меньшего размера.');
            }
            usleep(100_000);
        } while (true);

        $closeCode = proc_close($process);
        if ($exitCode === null || $exitCode < 0) {
            $exitCode = $closeCode;
        }
        $pdf = $directory . DIRECTORY_SEPARATOR . pathinfo($source, PATHINFO_FILENAME) . '.pdf';
        $pdfSize = is_file($pdf) ? filesize($pdf) : false;
        if ($exitCode !== 0 || $pdfSize === false || $pdfSize < 1 || $pdfSize > MAX_UPLOAD_BYTES) {
            $details = is_file($logPath) ? trim((string) file_get_contents($logPath)) : '';
            $details = $details !== '' ? ' ' . substr($details, 0, 400) : '';
            throw new RuntimeException('LibreOffice не смог подготовить PDF-презентацию.' . $details);
        }

        $destination = rtrim($targetDirectory, '/\\') . '/' . bin2hex(random_bytes(8)) . '.pdf';
        if (!rename($pdf, $destination)) {
            throw new RuntimeException('Не удалось сохранить PDF-версию презентации.');
        }
        chmod($destination, 0640);
        return basename($destination);
    } finally {
        removeConversionDirectory($directory);
    }
}

function storeUpload(array $file, string $slug = '', bool $isNew = false): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Файл превышает допустимый размер. Сервер принимает файлы до '
                . formatByteSize(effectiveUploadLimit()) . ' (upload_max_filesize='
                . (string) ini_get('upload_max_filesize') . ', post_max_size='
                . (string) ini_get('post_max_size') . '). Увеличьте лимиты в php.ini или public/.user.ini.',
            UPLOAD_ERR_PARTIAL => 'Файл загрузился не полностью. Попробуйте ещё раз.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Сервер не смог сохранить временный файл.',
            default => 'Не удалось загрузить файл.',
        });
    }
    if (($file['size'] ?? 0) > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('Файл превышает лимит ' . formatByteSize(MAX_UPLOAD_BYTES) . '.');
    }
    if (!is_uploaded_file((string) $file['tmp_name'])) {
        throw new RuntimeException('Файл не прошёл проверку загрузки. Выберите его ещё раз.');
    }

    $original = basename(str_replace('\\', '/', (string) $file['name']));
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'mp4', 'webm', 'ogv', 'ppt', 'pptx'];
    if (!in_array($extension, $allowed, true)) {
        throw new RuntimeException('Этот тип файла нельзя прикрепить. Разрешены документы, презентации, видео, архивы, таблицы и изображения.');
    }

    $isStage = $slug === '' || $isNew || !validSlug($slug);
    if ($isStage) {
        $targetDirectory = stagingDirectory();
        $urlPrefix = '?action=file&stage=' . stagingToken() . '&name=';
    } else {
        $targetDirectory = ensureArticleDirectory($slug);
        $urlPrefix = '?action=file&page=' . $slug . '&name=';
    }

    $name = bin2hex(random_bytes(8)) . '.' . $extension;
    $destination = $targetDirectory . '/' . $name;
    if (!move_uploaded_file((string) $file['tmp_name'], $destination)) {
        throw new RuntimeException('Не удалось переместить файл в каталог вложений статьи.');
    }
    chmod($destination, 0640);

    $label = pathinfo($original, PATHINFO_FILENAME);
    $label = preg_replace('/[^\p{L}\p{N} _.-]+/u', '', $label) ?: 'Вложение';
    $label = trim($label) . '.' . $extension;
    $attachments = [['name' => $name, 'label' => $label]];
    $fileUrl = $urlPrefix . $name;

    if (in_array($extension, ['ppt', 'pptx'], true)) {
        try {
            $pdfName = convertPresentationToPdf($destination, $targetDirectory);
            $attachments[] = ['name' => $pdfName, 'label' => pathinfo($label, PATHINFO_FILENAME) . '.pdf'];
            $markdown = '[slides:' . pathinfo($label, PATHINFO_FILENAME) . '](' . $urlPrefix . $pdfName . ')'
                . "\n\n[Скачать исходную презентацию](" . $fileUrl . ')';
        } catch (Throwable $conversionError) {
            if (is_file($destination) && !unlink($destination)) {
                error_log('Help presentation upload cleanup failed: ' . $destination);
            }
            throw $conversionError;
        }
    } elseif (in_array($extension, ['mp4', 'webm', 'ogv'], true)) {
        $markdown = '[video:' . $label . '](' . $fileUrl . ')';
    } elseif ($extension === 'pdf') {
        $markdown = '[slides:' . $label . '](' . $fileUrl . ')';
    } elseif (in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
        $markdown = '![' . $label . '](' . $fileUrl . ')';
    } else {
        $markdown = '[' . $label . '](' . $fileUrl . ')';
    }
    recordAttachmentMeta($targetDirectory, $name, $label, $original);
    foreach ($attachments as $attachment) {
        if ($attachment['name'] !== $name) {
            recordAttachmentMeta($targetDirectory, (string) $attachment['name'], (string) $attachment['label'], (string) $attachment['label']);
        }
    }
    return [
        'markdown' => $markdown,
        'name' => $name,
        'label' => $label,
        'attachments' => $attachments,
        'scope' => $isStage ? 'stage' : 'page',
        'page' => $isStage ? '' : $slug,
        'stage' => $isStage ? stagingToken() : '',
    ];
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$user = currentUser();
$flash = is_string($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : '';
$flashKind = is_string($_SESSION['flash_kind'] ?? null) ? $_SESSION['flash_kind'] : 'success';
unset($_SESSION['flash'], $_SESSION['flash_kind']);

try {
    if (!is_file(USERS_FILE) && $action !== 'setup') {
        redirectTo('action=setup');
    }
    ensureAdminAccount();

    if ($action === 'file') {
        $name = is_string($_GET['name'] ?? null) ? $_GET['name'] : '';
        if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
            http_response_code(404);
            exit('Файл не найден.');
        }
        $pageParam = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $stageParam = is_string($_GET['stage'] ?? null) ? $_GET['stage'] : '';
        $path = '';
        if ($pageParam !== '' && validSlug($pageParam)) {
            $candidate = articleDirectory($pageParam) . '/' . $name;
            if (is_file($candidate)) {
                $path = $candidate;
            }
        } elseif ($stageParam !== '') {
            if (preg_match('/^[a-f0-9]{16}$/', $stageParam) === 1 && hash_equals(stagingToken(), $stageParam)) {
                $candidate = STAGING_DIR . '/' . $stageParam . '/' . $name;
                if (is_file($candidate)) {
                    $path = $candidate;
                }
            }
        } else {
            // Legacy links without page/stage: look through article folders first.
            foreach (glob(ARTICLES_DIR . '/*/' . $name) ?: [] as $candidate) {
                if (is_file($candidate)) {
                    $path = $candidate;
                    break;
                }
            }
            if ($path === '' && is_file(UPLOADS_DIR . '/' . $name)) {
                $path = UPLOADS_DIR . '/' . $name;
            }
        }
        if ($path === '') {
            http_response_code(404);
            exit('Файл не найден.');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'ogv' => 'video/ogg',
            'txt', 'csv' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };
        $inline = in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'mp4', 'webm', 'ogv'], true);
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('Не удалось определить размер вложения.');
        }
        $start = 0;
        $end = $size - 1;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range !== '') {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) !== 1 || $size === 0) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            if ($matches[1] === '') {
                $suffixLength = (int) $matches[2];
                if ($suffixLength <= 0) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $size);
                    exit;
                }
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($end, (int) $matches[2]);
                }
            }
            if ($start >= $size || $start > $end) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            $handle = fopen($path, 'rb');
            if ($handle === false || fseek($handle, $start) !== 0) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                throw new RuntimeException('Не удалось открыть вложение для чтения.');
            }
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($handle)) {
                $chunk = fread($handle, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($handle);
        }
        exit;
    }

    if ($action === 'icon') {
        $setId = is_string($_GET['set'] ?? null) ? strtolower($_GET['set']) : '';
        $name = is_string($_GET['name'] ?? null) ? strtolower($_GET['name']) : '';
        if (preg_match('/^[a-f0-9]{16}$/', $setId) !== 1
            || preg_match('/^[a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp)$/', $name) !== 1) {
            http_response_code(404);
            exit('Значок не найден.');
        }
        $path = ICONS_DIR . '/' . $setId . '/' . $name;
        if (!is_file($path)) {
            http_response_code(404);
            exit('Значок не найден.');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . (string) filesize($path));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            readfile($path);
        }
        exit;
    }

    if ($action === 'appearance-css') {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: no-store');
        echo ':root{' . appearanceStyle(readSettings()) . '}';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireCsrf();

        if ($action === 'setup') {
            if (is_file(USERS_FILE)) {
                redirectTo('action=login');
            }
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            if (preg_match('/^[\p{L}\p{N}._-]{3,32}$/u', $username) !== 1) {
                throw new RuntimeException('Логин должен содержать от 3 до 32 букв, цифр, точек, дефисов или подчёркиваний.');
            }
            if (unicodeLength($password) < 12) {
                throw new RuntimeException('Пароль должен содержать не менее 12 символов.');
            }
            if (!hash_equals($password, $confirmation)) {
                throw new RuntimeException('Пароли не совпадают.');
            }
            if (!writeUsers([[
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'admin',
            ]], true)) {
                redirectTo('action=login');
            }
            session_regenerate_id(true);
            $setupClient = describeUserAgent();
            $_SESSION['user'] = ['username' => $username, 'role' => 'admin', 'sv' => 0];
            $_SESSION['last_seen'] = time();
            $_SESSION['login_info'] = [
                'at' => time(),
                'ua' => $setupClient['label'],
                'prev_at' => 0,
                'prev_ua' => '',
                'ua_changed' => false,
            ];
            auditLog('Создан администратор', $username);
            $_SESSION['flash'] = 'Учётная запись администратора создана.';
            redirectTo();
        }

        if ($action === 'login') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $lockSeconds = loginLockSeconds($username);
            if ($lockSeconds > 0) {
                $minutes = max(1, (int) ceil($lockSeconds / 60));
                throw new RuntimeException('Слишком много неудачных попыток входа. Повторите через ' . $minutes . ' мин.');
            }
            if (is_file(USERS_FILE)) {
                foreach (readUsers() as $candidate) {
                    if (is_array($candidate)
                        && isset($candidate['username'], $candidate['password_hash'])
                        && hash_equals((string) $candidate['username'], $username)
                        && password_verify($password, (string) $candidate['password_hash'])) {
                        clearLoginFailures($username);
                        session_regenerate_id(true);
                        $version = (int) ($candidate['session_version'] ?? 0);
                        $client = describeUserAgent();
                        $previousAt = (int) ($candidate['last_login_at'] ?? 0);
                        $previousUa = (string) ($candidate['last_login_ua'] ?? '');
                        $previousKey = (string) ($candidate['last_login_key'] ?? '');
                        try {
                            updateUsers(static function (array $users) use ($username, $client): array {
                                foreach ($users as &$account) {
                                    if (is_array($account)
                                        && isset($account['username'])
                                        && hash_equals((string) $account['username'], $username)) {
                                        $account['last_login_at'] = time();
                                        $account['last_login_ua'] = $client['label'];
                                        $account['last_login_key'] = $client['key'];
                                        break;
                                    }
                                }
                                unset($account);
                                return $users;
                            });
                        } catch (Throwable $loginInfoError) {
                            error_log('Help last login update failed: ' . $loginInfoError->getMessage());
                        }
                        $_SESSION['user'] = ['username' => $username, 'role' => (string) ($candidate['role'] ?? 'editor'), 'sv' => $version];
                        $_SESSION['last_seen'] = time();
                        $_SESSION['login_info'] = [
                            'at' => time(),
                            'ua' => $client['label'],
                            'prev_at' => $previousAt,
                            'prev_ua' => $previousUa,
                            'ua_changed' => $previousKey !== '' && !hash_equals($previousKey, $client['key']),
                        ];
                        auditLog('Вход', $username);
                        $_SESSION['flash'] = 'Вы вошли как редактор.';
                        redirectTo();
                    }
                }
            }
            registerLoginFailure($username);
            auditLog('Неудачный вход', $username !== '' ? $username : 'без логина');
            throw new RuntimeException('Не удалось войти. Проверьте логин и пароль.');
        }

        if ($action === 'change-password') {
            $editor = requireEditor();
            $current = (string) ($_POST['current_password'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            try {
                if (unicodeLength($password) < 12) {
                    throw new RuntimeException('Новый пароль должен содержать не менее 12 символов.');
                }
                if (!hash_equals($password, $confirmation)) {
                    throw new RuntimeException('Новые пароли не совпадают.');
                }
                $newVersion = 0;
                updateUsers(static function (array $users) use ($editor, $current, $password, &$newVersion): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'], $candidate['password_hash'])
                            && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            if (!password_verify($current, (string) $candidate['password_hash'])) {
                                throw new RuntimeException('Текущий пароль указан неверно.');
                            }
                            $candidate['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                            $candidate['session_version'] = (int) ($candidate['session_version'] ?? 0) + 1;
                            $newVersion = (int) $candidate['session_version'];
                            break;
                        }
                    }
                    unset($candidate);
                    if ($newVersion === 0) {
                        throw new RuntimeException('Учётная запись не найдена. Войдите снова.');
                    }
                    return $users;
                });
                session_regenerate_id(true);
                $_SESSION['user']['sv'] = $newVersion;
                $_SESSION['last_seen'] = time();
                auditLog('Сменён пароль', (string) $editor['username']);
                $_SESSION['flash'] = 'Пароль изменён. Другие сеансы завершены.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $passwordError) {
                $_SESSION['flash'] = $passwordError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'logout-all') {
            $editor = requireEditor();
            $newVersion = 0;
            try {
                updateUsers(static function (array $users) use ($editor, &$newVersion): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            $candidate['session_version'] = (int) ($candidate['session_version'] ?? 0) + 1;
                            $newVersion = (int) $candidate['session_version'];
                            break;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                session_regenerate_id(true);
                $_SESSION['user']['sv'] = $newVersion;
                $_SESSION['last_seen'] = time();
                auditLog('Завершены другие сеансы', (string) $editor['username']);
                $_SESSION['flash'] = 'Другие сеансы завершены.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sessionError) {
                $_SESSION['flash'] = $sessionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'logout') {
            $logoutName = (string) ($_SESSION['user']['username'] ?? '');
            if ($logoutName !== '') {
                auditLog('Выход', $logoutName);
            }
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirectTo();
        }

        if ($action === 'upload') {
            requireEditor();
            try {
                $file = $_FILES['attachment'] ?? ['error' => UPLOAD_ERR_NO_FILE];
                if (!is_array($file)) {
                    throw new RuntimeException('Выберите файл для загрузки.');
                }
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
                $result = storeUpload($file, $scope['slug']);
                sendJson($result);
            } catch (RuntimeException $uploadError) {
                sendJson(['error' => $uploadError->getMessage()], 422);
            }
        }

        if ($action === 'delete-upload') {
            requireEditor();
            $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
            if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
                sendJson(['error' => 'Некорректный адрес вложения.'], 400);
            }
            try {
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
                $path = $scope['directory'] . '/' . $name;
                if (!is_file($path)) {
                    sendJson(['error' => 'Файл уже удалён или не найден.'], 404);
                }
                if ($scope['slug'] !== '' && uploadIsReferenced($name, $scope['slug'])) {
                    sendJson(['error' => 'Файл используется в сохранённой статье.'], 409);
                }
                if (!unlink($path)) {
                    sendJson(['error' => 'Не удалось удалить файл из папки статьи.'], 500);
                }
                removeAttachmentMeta($scope['directory'], $name);
                auditLog('Удалено вложение', $name);
                sendJson(['deleted' => true]);
            } catch (RuntimeException $scopeError) {
                sendJson(['error' => $scopeError->getMessage()], 400);
            }
        }

        if ($action === 'replace-upload') {
            requireEditor();
            $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
            if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
                sendJson(['error' => 'Некорректный адрес вложения.'], 400);
            }
            try {
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
            } catch (RuntimeException $scopeError) {
                sendJson(['error' => $scopeError->getMessage()], 400);
            }
            $path = $scope['directory'] . '/' . $name;
            if (!is_file($path)) {
                sendJson(['error' => 'Файл не найден. Обновите страницу.'], 404);
            }
            $currentExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($currentExtension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'mp4', 'webm', 'ogv', 'pdf'], true)) {
                sendJson(['error' => 'Этот файл нельзя заменить. Загрузите новую версию как отдельное вложение.'], 422);
            }
            $file = $_FILES['replacement'] ?? ['error' => UPLOAD_ERR_NO_FILE];
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                sendJson(['error' => 'Выберите файл для замены.'], 422);
            }
            if ((int) ($file['size'] ?? 0) > MAX_UPLOAD_BYTES) {
                sendJson(['error' => 'Файл превышает лимит ' . formatByteSize(MAX_UPLOAD_BYTES) . '.'], 422);
            }
            if (!is_uploaded_file((string) $file['tmp_name'])) {
                sendJson(['error' => 'Файл не прошёл проверку загрузки.'], 422);
            }
            $original = basename(str_replace('\\', '/', (string) $file['name']));
            $newExtension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
            if ($newExtension !== $currentExtension) {
                sendJson(['error' => 'Расширение нового файла должно совпадать: .' . $currentExtension . '.'], 422);
            }
            if (!move_uploaded_file((string) $file['tmp_name'], $path)) {
                sendJson(['error' => 'Не удалось заменить файл в папке статьи.'], 500);
            }
            chmod($path, 0640);
            $meta = readAttachmentMeta($scope['directory']);
            $label = (string) ($meta[$name]['label'] ?? $name);
            if ($scope['slug'] !== '') {
                $articleLabels = attachmentReferences((string) @file_get_contents(pagePath($scope['slug'])));
                $label = (string) ($meta[$name]['label'] ?? $articleLabels[$name] ?? $name);
            } else {
                $label = (string) ($meta[$name]['label'] ?? $name);
            }
            recordAttachmentMeta($scope['directory'], $name, $label, $original);
            auditLog('Заменено вложение', $name . ' · ' . $original);
            sendJson([
                'replaced' => true,
                'size' => (int) filesize($path),
                'sizeLabel' => formatByteSize((int) filesize($path)),
                'original' => $original,
            ]);
        }

        if ($action === 'add-editor') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            $role = ($_POST['role'] ?? 'editor') === 'admin' ? 'admin' : 'editor';
            try {
                if (preg_match('/^[\p{L}\p{N}._-]{3,32}$/u', $username) !== 1) {
                    throw new RuntimeException('Логин должен содержать от 3 до 32 букв, цифр, точек, дефисов или подчёркиваний.');
                }
                if (unicodeLength($password) < 12) {
                    throw new RuntimeException('Пароль должен содержать не менее 12 символов.');
                }
                if (!hash_equals($password, $confirmation)) {
                    throw new RuntimeException('Пароли не совпадают.');
                }
                updateUsers(static function (array $users) use ($username, $password, $role): array {
                    foreach ($users as $candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && is_string($candidate['username'])
                            && strcasecmp($candidate['username'], $username) === 0) {
                            throw new RuntimeException('Редактор с таким логином уже существует.');
                        }
                    }
                    $users[] = [
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'role' => $role,
                    ];
                    return $users;
                });
                auditLog('Добавлен редактор', $username . ' (' . $role . ')');
                $_SESSION['flash'] = 'Редактор добавлен.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $editorError) {
                $_SESSION['flash'] = $editorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'set-role') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            $role = ($_POST['role'] ?? 'editor') === 'admin' ? 'admin' : 'editor';
            try {
                updateUsers(static function (array $users) use ($username, $role, $editor): array {
                    $adminCount = 0;
                    $target = null;
                    foreach ($users as $candidate) {
                        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
                            $adminCount++;
                        }
                        if (is_array($candidate) && isset($candidate['username']) && strcasecmp((string) $candidate['username'], $username) === 0) {
                            $target = $candidate['username'];
                        }
                    }
                    if ($target === null) {
                        throw new RuntimeException('Редактор не найден. Обновите список.');
                    }
                    if ($role !== 'admin' && $adminCount <= 1 && strcasecmp((string) $editor['username'], $target) !== 0) {
                        throw new RuntimeException('Нельзя оставить систему без администратора.');
                    }
                    if ($role !== 'admin' && strcasecmp((string) $editor['username'], $target) === 0) {
                        throw new RuntimeException('Нельзя снять роль администратора с себя.');
                    }
                    foreach ($users as &$candidate) {
                        if (is_array($candidate) && isset($candidate['username']) && strcasecmp((string) $candidate['username'], $username) === 0) {
                            $candidate['role'] = $role;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                auditLog('Изменена роль', $username . ' → ' . $role);
                $_SESSION['flash'] = 'Роль обновлена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $roleError) {
                $_SESSION['flash'] = $roleError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'delete-editor') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            try {
                updateUsers(static function (array $users) use ($username, $editor): array {
                    if ($username === '' || strcasecmp($username, (string) $editor['username']) === 0) {
                        throw new RuntimeException('Нельзя удалить собственную учётную запись.');
                    }
                    if (count($users) <= 1) {
                        throw new RuntimeException('Нельзя удалить последнего редактора.');
                    }
                    $found = false;
                    $remaining = [];
                    foreach ($users as $candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && is_string($candidate['username'])
                            && strcasecmp($candidate['username'], $username) === 0) {
                            $found = true;
                            continue;
                        }
                        $remaining[] = $candidate;
                    }
                    if (!$found) {
                        throw new RuntimeException('Такой редактор не найден. Обновите список.');
                    }
                    return $remaining;
                });
                auditLog('Удалён редактор', $username);
                $_SESSION['flash'] = 'Редактор удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $editorError) {
                $_SESSION['flash'] = $editorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'add-site-link') {
            requireAdmin();
            try {
                $link = validateSiteLink(
                    is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
                    is_string($_POST['url'] ?? null) ? $_POST['url'] : ''
                );
                updateSiteLinks(static function (array $links) use ($link): array {
                    if (count($links) >= 12) {
                        throw new RuntimeException('Достигнут лимит в 12 полезных ссылок. Уберите одну, чтобы добавить новую.');
                    }
                    $links[] = ['id' => bin2hex(random_bytes(8))] + $link;
                    return $links;
                });
                $_SESSION['flash'] = 'Ссылка добавлена в верхнюю панель.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'update-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $link = validateSiteLink(
                    is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
                    is_string($_POST['url'] ?? null) ? $_POST['url'] : ''
                );
                updateSiteLinks(static function (array $links) use ($id, $link): array {
                    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                        throw new RuntimeException('Некорректная ссылка. Обновите список.');
                    }
                    $found = false;
                    foreach ($links as &$item) {
                        if (hash_equals((string) $item['id'], $id)) {
                            $item = ['id' => (string) $item['id']] + $link;
                            $found = true;
                            break;
                        }
                    }
                    unset($item);
                    if (!$found) {
                        throw new RuntimeException('Ссылка не найдена. Обновите список.');
                    }
                    return $links;
                });
                $_SESSION['flash'] = 'Ссылка обновлена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'move-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            $direction = ($_POST['direction'] ?? '') === 'up' ? -1 : 1;
            try {
                updateSiteLinks(static function (array $links) use ($id, $direction): array {
                    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                        throw new RuntimeException('Некорректная ссылка. Обновите список.');
                    }
                    $index = null;
                    foreach ($links as $position => $item) {
                        if (hash_equals((string) $item['id'], $id)) {
                            $index = $position;
                            break;
                        }
                    }
                    if ($index === null) {
                        throw new RuntimeException('Ссылка не найдена. Обновите список.');
                    }
                    $target = $index + $direction;
                    if ($target < 0 || $target >= count($links)) {
                        return $links;
                    }
                    $moved = $links[$index];
                    array_splice($links, $index, 1);
                    array_splice($links, $target, 0, [$moved]);
                    return $links;
                });
                $_SESSION['flash'] = 'Порядок ссылок сохранён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'reorder-site-links') {
            requireAdmin();
            $order = $_POST['order'] ?? null;
            if (!is_array($order)) {
                sendJson(['error' => 'Не передан новый порядок ссылок.'], 422);
            }
            $ids = [];
            foreach ($order as $value) {
                if (!is_string($value) || preg_match('/^[a-f0-9]{16}$/', $value) !== 1) {
                    sendJson(['error' => 'Некорректный порядок ссылок.'], 422);
                }
                $ids[] = $value;
            }
            try {
                updateSiteLinks(static function (array $links) use ($ids): array {
                    if (count($ids) !== count($links) || count(array_unique($ids)) !== count($ids)) {
                        throw new RuntimeException('Список ссылок изменился. Обновите страницу.');
                    }
                    $byId = [];
                    foreach ($links as $item) {
                        $byId[(string) $item['id']] = $item;
                    }
                    $ordered = [];
                    foreach ($ids as $id) {
                        if (!isset($byId[$id])) {
                            throw new RuntimeException('Список ссылок изменился. Обновите страницу.');
                        }
                        $ordered[] = $byId[$id];
                    }
                    return $ordered;
                });
                auditLog('Изменён порядок ссылок', implode(', ', $ids));
                $_SESSION['flash'] = 'Порядок ссылок сохранён.';
                $_SESSION['flash_kind'] = 'success';
                sendJson(['ok' => true]);
            } catch (RuntimeException $linkError) {
                sendJson(['error' => $linkError->getMessage()], 422);
            }
        }

        if ($action === 'save-site-settings') {
            requireAdmin();
            $defaultPage = trim(is_string($_POST['default_page'] ?? null) ? $_POST['default_page'] : '');
            try {
                if ($defaultPage !== '' && (!validSlug($defaultPage) || !is_file(pagePath($defaultPage)))) {
                    throw new RuntimeException('Выберите существующую статью.');
                }
                updateSettings(static fn(array $settings): array => ['default_page' => $defaultPage]);
                auditLog(
                    'Изменена статья по умолчанию',
                    $defaultPage !== '' ? $defaultPage : 'первая статья в списке'
                );
                $_SESSION['flash'] = $defaultPage !== ''
                    ? 'Статья по умолчанию сохранена.'
                    : 'Главная страница будет открывать первую статью в списке.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $settingsError) {
                $_SESSION['flash'] = $settingsError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'delete-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                    throw new RuntimeException('Некорректная ссылка. Обновите список.');
                }
                updateSiteLinks(static function (array $links) use ($id): array {
                    $remaining = array_values(array_filter(
                        $links,
                        static fn(array $link): bool => !hash_equals($link['id'], $id)
                    ));
                    if (count($remaining) === count($links)) {
                        throw new RuntimeException('Ссылка уже удалена. Обновите список.');
                    }
                    return $remaining;
                });
                $_SESSION['flash'] = 'Ссылка удалена из верхней панели.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'save-appearance') {
            requireAdmin();
            try {
                $width = is_string($_POST['article_width'] ?? null) ? $_POST['article_width'] : 'wide';
                if (!isset(articleWidthChoices()[$width])) {
                    throw new RuntimeException('Выберите ширину статьи из списка.');
                }
                $postedFonts = is_array($_POST['fonts'] ?? null) ? $_POST['fonts'] : [];
                $fonts = [];
                foreach (fontGroups() as $key => $group) {
                    $entry = is_array($postedFonts[$key] ?? null) ? $postedFonts[$key] : [];
                    $family = is_string($entry['family'] ?? null) ? $entry['family'] : $group['font'];
                    if (!isset(fontChoices()[$family])) {
                        $family = $group['font'];
                    }
                    $size = (int) ($entry['size'] ?? $group['size']);
                    if ($size < (int) $group['min'] || $size > (int) $group['max']) {
                        throw new RuntimeException('Размер для группы «' . $group['label'] . '» должен быть от ' . $group['min'] . ' до ' . $group['max'] . ' px.');
                    }
                    $fonts[$key] = ['family' => $family, 'size' => $size];
                }
                updateSettings(static fn(array $settings): array => ['article_width' => $width, 'fonts' => $fonts]);
                auditLog('Изменено оформление', 'ширина: ' . $width . ', шрифты: ' . count($fonts) . ' групп');
                $_SESSION['flash'] = 'Оформление сохранено. Новые ширина и шрифты уже действуют на сайте.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $appearanceError) {
                $_SESSION['flash'] = $appearanceError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=appearance');
        }

        if ($action === 'add-section') {
            requireAdmin();
            try {
                $name = validSectionName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateSettings(static function (array $settings) use ($name): array {
                    foreach (allSectionNames($settings, getPages()) as $existing) {
                        if (lowerText($existing) === lowerText($name)) {
                            throw new RuntimeException('Раздел с названием «' . $existing . '» уже существует.');
                        }
                    }
                    $settings['category_order'][] = $name;
                    return $settings;
                });
                auditLog('Добавлен раздел', $name);
                $_SESSION['flash'] = 'Раздел «' . $name . '» добавлен.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'rename-section') {
            requireAdmin();
            $old = trim(is_string($_POST['old_name'] ?? null) ? $_POST['old_name'] : '');
            try {
                $new = validSectionName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                $settings = readSettings();
                $pages = getPages();
                $all = allSectionNames($settings, $pages);
                if (!in_array($old, $all, true)) {
                    throw new RuntimeException('Раздел не найден. Обновите страницу.');
                }
                if ($old !== $new) {
                    foreach ($all as $existing) {
                        if ($existing !== $old && lowerText($existing) === lowerText($new)) {
                            throw new RuntimeException('Раздел с названием «' . $existing . '» уже существует.');
                        }
                    }
                    $lock = fopen(PAGE_META_FILE . '.lock', 'c');
                    if ($lock === false || !flock($lock, LOCK_EX)) {
                        throw new RuntimeException('Не удалось заблокировать данные статей.');
                    }
                    try {
                        $map = readPageMetaMap();
                        $moved = 0;
                        foreach ($pages as $page) {
                            $category = trim((string) ($page['category'] ?? ''));
                            if (($category !== '' ? $category : 'Общее') === $old) {
                                $map[$page['slug']] = array_replace(defaultPageMeta(), $map[$page['slug']] ?? [], ['category' => $new]);
                                $moved++;
                            }
                        }
                        writePageMetaMap($map);
                    } finally {
                        flock($lock, LOCK_UN);
                        fclose($lock);
                    }
                    updateSettings(static function (array $settings) use ($old, $new): array {
                        $replaced = false;
                        foreach ($settings['category_order'] as &$category) {
                            if ($category === $old) {
                                $category = $new;
                                $replaced = true;
                            }
                        }
                        unset($category);
                        if (!$replaced) {
                            $settings['category_order'][] = $new;
                        }
                        return $settings;
                    });
                    auditLog('Переименован раздел', $old . ' → ' . $new . ' (' . $moved . ' статей)');
                    $_SESSION['flash'] = 'Раздел переименован. Статей перенесено: ' . $moved . '.';
                } else {
                    $_SESSION['flash'] = 'Название раздела не изменилось.';
                }
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'delete-section') {
            requireAdmin();
            $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            try {
                $settings = readSettings();
                $pages = getPages();
                $all = allSectionNames($settings, $pages);
                if (!in_array($name, $all, true) || $name === '') {
                    throw new RuntimeException('Раздел не найден. Обновите страницу.');
                }
                foreach ($pages as $page) {
                    $category = trim((string) ($page['category'] ?? ''));
                    if (($category !== '' ? $category : 'Общее') === $name) {
                        throw new RuntimeException('В разделе «' . $name . '» ещё есть статьи. Перенесите их в другой раздел через редактор статьи.');
                    }
                }
                updateSettings(static function (array $settings) use ($name): array {
                    $settings['category_order'] = array_values(array_filter(
                        $settings['category_order'],
                        static fn(string $category): bool => $category !== $name
                    ));
                    return $settings;
                });
                auditLog('Удалён пустой раздел', $name);
                $_SESSION['flash'] = 'Пустой раздел «' . $name . '» удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'move-section') {
            requireAdmin();
            $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            $direction = ($_POST['direction'] ?? '') === 'up' ? -1 : 1;
            try {
                updateSettings(static function (array $settings) use ($name, $direction): array {
                    $list = allSectionNames($settings, getPages());
                    $index = array_search($name, $list, true);
                    if ($index === false) {
                        throw new RuntimeException('Раздел не найден. Обновите страницу.');
                    }
                    $target = $index + $direction;
                    if ($target < 0 || $target >= count($list)) {
                        $settings['category_order'] = $list;
                        return $settings;
                    }
                    $moved = $list[$index];
                    array_splice($list, $index, 1);
                    array_splice($list, $target, 0, [$moved]);
                    $settings['category_order'] = $list;
                    return $settings;
                });
                $_SESSION['flash'] = 'Порядок разделов сохранён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'reorder-sections') {
            requireAdmin();
            $order = $_POST['order'] ?? null;
            if (!is_array($order)) {
                sendJson(['error' => 'Не передан новый порядок разделов.'], 422);
            }
            $names = [];
            foreach ($order as $value) {
                if (!is_string($value)) {
                    sendJson(['error' => 'Некорректный список разделов.'], 422);
                }
                $value = trim($value);
                if ($value === '' || in_array($value, $names, true)) {
                    sendJson(['error' => 'Некорректный список разделов.'], 422);
                }
                $names[] = $value;
            }
            try {
                updateSettings(static function (array $settings) use ($names): array {
                    $current = allSectionNames($settings, getPages());
                    $left = $current;
                    $right = $names;
                    sort($left);
                    sort($right);
                    if ($left !== $right) {
                        throw new RuntimeException('Список разделов изменился. Обновите страницу.');
                    }
                    $settings['category_order'] = $names;
                    return $settings;
                });
                auditLog('Изменён порядок разделов', implode(', ', $names));
                sendJson(['ok' => true]);
            } catch (RuntimeException $sectionError) {
                sendJson(['error' => $sectionError->getMessage()], 422);
            }
        }

        if ($action === 'add-icon-set') {
            requireAdmin();
            try {
                $name = validIconSetName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateIconSets(static function (array $sets) use ($name): array {
                    foreach ($sets as $set) {
                        if (lowerText($set['name']) === lowerText($name)) {
                            throw new RuntimeException('Набор с названием «' . $set['name'] . '» уже существует.');
                        }
                    }
                    $sets[] = ['id' => bin2hex(random_bytes(8)), 'name' => $name, 'icons' => []];
                    return $sets;
                });
                auditLog('Создан набор значков', $name);
                $_SESSION['flash'] = 'Набор значков «' . $name . '» создан. Загрузите в него изображения.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'rename-icon-set') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $name = validIconSetName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateIconSets(static function (array $sets) use ($id, $name): array {
                    $found = false;
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $found = true;
                            $set['name'] = $name;
                        } elseif (lowerText($set['name']) === lowerText($name)) {
                            throw new RuntimeException('Набор с названием «' . $set['name'] . '» уже существует.');
                        }
                    }
                    unset($set);
                    if (!$found) {
                        throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                    }
                    return $sets;
                });
                $_SESSION['flash'] = 'Название набора сохранено.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'delete-icon-set') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $removed = null;
                updateIconSets(static function (array $sets) use ($id, &$removed): array {
                    $remaining = [];
                    foreach ($sets as $set) {
                        if (hash_equals($set['id'], $id)) {
                            $removed = $set;
                            continue;
                        }
                        $remaining[] = $set;
                    }
                    if ($removed === null) {
                        throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                    }
                    return $remaining;
                });
                if (is_array($removed) && preg_match('/^[a-f0-9]{16}$/', (string) $removed['id']) === 1) {
                    removeDirectoryTree(iconSetDirectory((string) $removed['id']));
                }
                auditLog('Удалён набор значков', (string) ($removed['name'] ?? $id));
                $_SESSION['flash'] = 'Набор значков удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'upload-icon') {
            requireAdmin();
            $id = is_string($_POST['set'] ?? null) ? $_POST['set'] : '';
            try {
                $sets = readIconSets();
                $set = findIconSet($sets, $id);
                if ($set === null) {
                    throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                }
                $label = trim(preg_replace('/\s+/u', ' ', is_string($_POST['label'] ?? null) ? $_POST['label'] : '') ?? '');
                if ($label === '' || unicodeLength($label) > 80 || preg_match('/[\p{C}]/u', $label) === 1) {
                    throw new RuntimeException('Подпись значка должна содержать от 1 до 80 печатных символов.');
                }
                $file = $_FILES['icon'] ?? ['error' => UPLOAD_ERR_NO_FILE];
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Выберите файл значка для загрузки.');
                }
                if ((int) ($file['size'] ?? 0) > 2_097_152) {
                    throw new RuntimeException('Файл значка превышает 2 МБ.');
                }
                if (!is_uploaded_file((string) $file['tmp_name'])) {
                    throw new RuntimeException('Файл значка не прошёл проверку загрузки.');
                }
                $original = basename(str_replace('\\', '/', (string) $file['name']));
                $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
                if (!in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                    throw new RuntimeException('Для значков подходят только PNG, JPEG, GIF и WebP.');
                }
                $info = function_exists('getimagesize') ? @getimagesize((string) $file['tmp_name']) : null;
                if ($info === false || !isset($info[2])) {
                    throw new RuntimeException('Файл не похож на изображение.');
                }
                $expectedTypes = ['png' => [IMAGETYPE_PNG], 'jpg' => [IMAGETYPE_JPEG], 'jpeg' => [IMAGETYPE_JPEG], 'gif' => [IMAGETYPE_GIF], 'webp' => defined('IMAGETYPE_WEBP') ? [IMAGETYPE_WEBP] : []];
                if (!in_array((int) $info[2], $expectedTypes[$extension] ?? [], true)) {
                    throw new RuntimeException('Расширение файла не совпадает с форматом изображения.');
                }
                $directory = iconSetDirectory($id);
                if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                    throw new RuntimeException('Не удалось создать каталог набора значков.');
                }
                $name = bin2hex(random_bytes(8)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
                if (!move_uploaded_file((string) $file['tmp_name'], $directory . '/' . $name)) {
                    throw new RuntimeException('Не удалось сохранить файл значка.');
                }
                chmod($directory . '/' . $name, 0640);
                updateIconSets(static function (array $sets) use ($id, $name, $label): array {
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $set['icons'][] = ['name' => $name, 'label' => $label, 'added_at' => time()];
                        }
                    }
                    unset($set);
                    return $sets;
                });
                auditLog('Загружен значок', $set['name'] . ' · ' . $label);
                $_SESSION['flash'] = 'Значок «' . $label . '» загружен в набор «' . $set['name'] . '».';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'delete-icon') {
            requireAdmin();
            $id = is_string($_POST['set'] ?? null) ? $_POST['set'] : '';
            $name = is_string($_POST['name'] ?? null) ? strtolower($_POST['name']) : '';
            try {
                if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || preg_match('/^[a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp)$/', $name) !== 1) {
                    throw new RuntimeException('Некорректный значок.');
                }
                $removed = false;
                updateIconSets(static function (array $sets) use ($id, $name, &$removed): array {
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $before = count($set['icons']);
                            $set['icons'] = array_values(array_filter(
                                $set['icons'],
                                static fn(array $icon): bool => $icon['name'] !== $name
                            ));
                            $removed = count($set['icons']) !== $before;
                        }
                    }
                    unset($set);
                    if (!$removed) {
                        throw new RuntimeException('Значок не найден. Обновите страницу.');
                    }
                    return $sets;
                });
                $path = iconSetDirectory($id) . '/' . $name;
                if (is_file($path)) {
                    @unlink($path);
                }
                auditLog('Удалён значок', $name);
                $_SESSION['flash'] = 'Значок удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'import-page') {
            $editor = requireEditor();
            $url = trim(is_string($_POST['url'] ?? null) ? $_POST['url'] : '');
            if ($url !== '' && preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) !== 1) {
                $url = 'https://' . $url;
            }
            try {
                if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    throw new RuntimeException('Укажите корректный адрес страницы, например https://example.ru/instrukciya.');
                }
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if (!in_array($scheme, ['http', 'https'], true)) {
                    throw new RuntimeException('Поддерживаются только адреса http и https.');
                }
                maybeCleanupStaging();
                $stageDirectory = stagingDirectory();
                $imported = importPageFromUrl($url, $stageDirectory);
                $pages = getPages();
                $externalImages = (int) ($imported['external_images'] ?? 0);
                $summary = 'Страница импортирована. Изображений сохранено: ' . (int) $imported['images'] . '.';
                if ((int) $imported['failed_images'] > 0) {
                    $summary .= ' Не удалось скачать изображений: ' . (int) $imported['failed_images'] . '.';
                }
                if ($externalImages > 0) {
                    $summary .= ' Осталось внешними ссылками: ' . $externalImages . ' — их можно догрузить кнопкой «Догрузить внешние изображения» в редакторе ниже.';
                }
                $summary .= ' Проверьте текст и нажмите «Сохранить статью»: только тогда статья появится в справочнике.';
                $content = renderMessage($summary, 'success');
                $content .= editorForm(
                    '',
                    (string) $imported['title'],
                    (string) $imported['markdown'],
                    '',
                    true,
                    $pages,
                    ['title' => '', 'slug' => '', 'content' => ''],
                    defaultPageMeta(),
                    (string) $imported['slug']
                );
                renderPageShell('Новая статья из импорта', $pages, $editor, $content);
                exit;
            } catch (Throwable $importError) {
                http_response_code(422);
                renderImportPage(getPages(), $importError->getMessage(), 'error', $url);
                exit;
            }
        }

        if ($action === 'delete-page') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['origin_slug'] ?? ''));
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья уже удалена или не найдена.');
                }
                $path = pagePath($slug);
                $markdown = file_get_contents($path);
                if ($markdown === false) {
                    throw new RuntimeException('Не удалось прочитать статью перед удалением.');
                }
                snapshotPage($slug, $markdown, (string) $editor['username']);
                removeArticleDirectory($slug);
                removePageMeta($slug);
                deleteServerDraft((string) $editor['username'], false, $slug);
                try {
                    if ((string) (readSettings()['default_page'] ?? '') === $slug) {
                        updateSettings(static fn(array $settings): array => ['default_page' => '']);
                    }
                } catch (Throwable $settingsError) {
                    error_log('Help default page reset failed: ' . $settingsError->getMessage());
                }
                auditLog('Удалена статья', $slug);
            } catch (Throwable $deleteError) {
                $_SESSION['flash'] = $deleteError->getMessage();
                $_SESSION['flash_kind'] = 'error';
                redirectTo();
            }
            $_SESSION['flash'] = 'Статья и её папка с вложениями удалены. Восстановить текст можно из истории версий.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo();
        }

        if ($action === 'save-draft') {
            $editor = requireEditor();
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $title = trim((string) ($_POST['title'] ?? ''));
            $content = (string) ($_POST['content'] ?? '');
            if (!$isNew && (!validSlug($slug) || !is_file(pagePath($slug)))) {
                sendJson(['error' => 'Статья для черновика не найдена.'], 404);
            }
            if (strlen($content) > 500_000) {
                sendJson(['error' => 'Черновик слишком большой.'], 413);
            }
            if (unicodeLength($slug) > 63) {
                $slug = firstCharacters($slug, 63);
            }
            saveServerDraft((string) $editor['username'], $isNew, $isNew ? '' : $slug, [
                'title' => $title,
                'slug' => $slug,
                'content' => $content,
                'is_new' => $isNew,
            ]);
            sendJson(['saved' => true, 'updated_at' => time()]);
        }

        if ($action === 'delete-draft') {
            $editor = requireEditor();
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!$isNew && validSlug($slug)) {
                deleteServerDraft((string) $editor['username'], false, $slug);
            } else {
                deleteServerDraft((string) $editor['username'], true, '');
            }
            if (($_POST['ajax'] ?? '') === '1') {
                sendJson(['deleted' => true]);
            }
            $_SESSION['flash'] = 'Серверный черновик удалён.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=drafts');
        }

        if ($action === 'preview') {
            requireEditor();
            $content = (string) ($_POST['content'] ?? '');
            if (strlen($content) > 500_000) {
                sendJson(['error' => 'Текст слишком большой для предпросмотра.'], 413);
            }
            $headings = [];
            $html = renderMarkdown(trim($content), $headings);
            sendJson(['html' => $html]);
        }

        if ($action === 'feedback') {
            $slug = trim((string) ($_POST['slug'] ?? ''));
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья не найдена.');
                }
                $voterId = feedbackVoterId(true);
                $voterHash = hash('sha256', $voterId);
                $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                feedbackThrottle($ip, $voterId);
                $helpful = ($_POST['helpful'] ?? '') === '1';
                $comment = trim((string) ($_POST['comment'] ?? ''));
                $comment = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $comment) ?? $comment;
                if (unicodeLength($comment) > 800) {
                    throw new RuntimeException('Комментарий слишком длинный — максимум 800 символов.');
                }
                $actor = (string) (currentUser()['username'] ?? '');
                // Capture totals before changing the vote: for an article without
                // stored counters the totals are derived from the feedback files.
                $baseStats = feedbackStatsFor($slug);
                $vote = recordFeedbackVote($slug, $voterHash, $helpful, $comment, $actor, $ip);
                if ($vote['status'] !== 'same') {
                    $oldHelpful = $vote['old_helpful'];
                    try {
                        writeFeedbackStats(
                            $slug,
                            static fn(int $helpfulCount, int $unhelpfulCount): array => [
                                max(0, (int) $baseStats['helpful'] + ($helpful ? 1 : 0) - ($oldHelpful === true ? 1 : 0)),
                                max(0, (int) $baseStats['unhelpful'] + ($helpful ? 0 : 1) - ($oldHelpful === false ? 1 : 0)),
                            ],
                            $actor !== '' ? $actor : 'читатель'
                        );
                    } catch (RuntimeException $statsError) {
                        error_log('Feedback stats update failed: ' . $statsError->getMessage());
                    }
                }
                if ($vote['status'] === 'same') {
                    $_SESSION['flash'] = 'Ваш отзыв уже учтён — повторно голос не засчитан. Спасибо!';
                } elseif ($vote['status'] === 'updated') {
                    $_SESSION['flash'] = 'Ваш отзыв обновлён: прежний голос заменён новым. Спасибо!';
                } else {
                    $_SESSION['flash'] = $helpful ? 'Спасибо! Рады, что статья помогла.' : 'Спасибо за отзыв. Мы посмотрим, что улучшить.';
                }
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $feedbackError) {
                $_SESSION['flash'] = $feedbackError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('page=' . rawurlencode($slug !== '' ? $slug : (string) (readSettings()['default_page'] ?? '')));
        }

        if ($action === 'fetch-external-images') {
            requireEditor();
            try {
                $slug = trim((string) ($_POST['slug'] ?? ''));
                $stage = trim((string) ($_POST['stage'] ?? ''));
                $isNew = ($_POST['is_new'] ?? '') === '1';
                $content = (string) ($_POST['content'] ?? '');
                if (strlen($content) > 600_000) {
                    sendJson(['error' => 'Текст слишком большой для обработки.'], 413);
                }
                $scope = uploadScope($isNew ? '' : $slug, $stage);
                $result = fetchExternalMarkdownImages($content, $scope);
                sendJson($result);
            } catch (Throwable $imagesError) {
                sendJson(['error' => $imagesError->getMessage()], 422);
            }
        }

        if ($action === 'save-feedback-stats') {
            $editor = requireAdmin();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $returnTo = ($_POST['return'] ?? '') === 'page' ? 'page' : 'admin';
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья не найдена.');
                }
                $options = ['options' => ['min_range' => 0, 'max_range' => 1000000]];
                $helpful = filter_var(trim((string) ($_POST['helpful'] ?? '')), FILTER_VALIDATE_INT, $options);
                $unhelpful = filter_var(trim((string) ($_POST['unhelpful'] ?? '')), FILTER_VALIDATE_INT, $options);
                if ($helpful === false || $unhelpful === false) {
                    throw new RuntimeException('Плюсы и минусы должны быть целыми числами от 0 до 1 000 000.');
                }
                writeFeedbackStats(
                    $slug,
                    static fn(int $currentHelpful, int $currentUnhelpful): array => [(int) $helpful, (int) $unhelpful],
                    (string) $editor['username']
                );
                auditLog('Изменена статистика отзывов', $slug . ': плюсы ' . $helpful . ', минусы ' . $unhelpful);
                $_SESSION['flash'] = 'Статистика отзывов сохранена: плюсы ' . $helpful . ', минусы ' . $unhelpful . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $statsError) {
                $_SESSION['flash'] = $statsError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo($returnTo === 'page' && validSlug($slug) ? 'page=' . rawurlencode($slug) : 'action=feedback');
        }

        if ($action === 'save-feedback-status') {
            $editor = requireAdmin();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена.');
            }
            $status = (string) ($_POST['status'] ?? 'new');
            if (!in_array($status, ['new', 'progress', 'resolved'], true)) {
                $status = 'new';
            }
            $assignee = trim((string) ($_POST['assignee'] ?? ''));
            if ($assignee !== '') {
                $validAssignee = false;
                foreach (readUsers() as $candidate) {
                    if (is_array($candidate) && isset($candidate['username']) && $candidate['username'] === $assignee) {
                        $validAssignee = true;
                        break;
                    }
                }
                if (!$validAssignee) {
                    $assignee = '';
                }
            }
            $response = trim((string) ($_POST['response'] ?? ''));
            if (unicodeLength($response) > 1000) {
                throw new RuntimeException('Ответ слишком длинный — максимум 1000 символов.');
            }
            updateFeedbackStatus($slug, [
                'status' => $status,
                'assignee' => $assignee,
                'response' => $response,
                'updated_at' => time(),
                'updated_by' => (string) $editor['username'],
            ]);
            $archivedCount = 0;
            $archiveError = '';
            if ($status === 'resolved') {
                try {
                    $archivedCount = archiveFeedbackForSlug($slug, (string) $editor['username']);
                } catch (RuntimeException $archiveFailure) {
                    $archiveError = $archiveFailure->getMessage();
                }
            }
            auditLog('Обновлён статус отзыва', $slug . ' → ' . $status . ($archivedCount > 0 ? ', в архив: ' . $archivedCount : ''));
            if ($archiveError !== '') {
                $_SESSION['flash'] = 'Статус сохранён, но отзывы не удалось перенести в архив: ' . $archiveError;
                $_SESSION['flash_kind'] = 'error';
            } else {
                $_SESSION['flash'] = $status === 'resolved'
                    ? ($archivedCount > 0
                        ? 'Статус «Завершён» сохранён. Отзывы перенесены в архив: ' . $archivedCount . '.'
                        : 'Статус «Завершён» сохранён. Новых отзывов для архива нет.')
                    : 'Статус отзыва сохранён.';
                $_SESSION['flash_kind'] = 'success';
            }
            redirectTo('action=feedback');
        }

        if ($action === 'restore') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $revisionId = trim((string) ($_POST['revision'] ?? ''));
            $revision = validSlug($slug) ? readPageHistory($slug, $revisionId) : null;
            if ($revision === null) {
                throw new RuntimeException('Версия не найдена. Обновите историю и попробуйте снова.');
            }
            if (is_file(pagePath($slug))) {
                $current = file_get_contents(pagePath($slug));
                if (is_string($current)) {
                    snapshotPage($slug, $current, (string) $editor['username']);
                }
            }
            savePage($slug, (string) $revision['markdown']);
            updatePageMeta($slug, ['updated_at' => time(), 'updated_by' => (string) $editor['username']]);
            deleteServerDraft((string) $editor['username'], false, $slug);
            auditLog('Восстановлена версия', $slug . ' · ' . $revisionId);
            $_SESSION['flash'] = 'Версия восстановлена.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('page=' . rawurlencode($slug));
        }

        if ($action === 'save-synonyms') {
            requireAdmin();
            $groups = parseSynonymText((string) ($_POST['synonyms'] ?? ''));
            saveSynonyms($groups);
            auditLog('Обновлены синонимы поиска', count($groups) . ' групп');
            $_SESSION['flash'] = 'Синонимы поиска сохранены.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=search-insights');
        }

        if ($action === 'mark-search') {
            $query = trim((string) ($_POST['query'] ?? ''));
            $results = max(0, (int) ($_POST['results'] ?? 0));
            if ($query !== '' && unicodeLength($query) <= 120) {
                appendJsonLine(SEARCH_LOG_FILE, [
                    'at' => date('c'),
                    'query' => $query,
                    'results' => $results,
                ]);
            }
            sendJson(['ok' => true]);
        }

        if ($action === 'merge-preview') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $originSlug = trim((string) ($_POST['origin_slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена. Возможно, её уже удалили — откройте редактор заново.');
            }
            if ($originSlug === '') {
                $originSlug = $slug;
            }
            $fields = postedEditorFields();
            $currentMarkdown = file_get_contents(pagePath($slug));
            if ($currentMarkdown === false) {
                throw new RuntimeException('Не удалось прочитать текущую версию статьи.');
            }
            $currentTitle = pageTitle($currentMarkdown, $slug);
            $currentBody = pageBodyFromMarkdown($currentMarkdown);
            $currentHash = pageContentHash($currentMarkdown);
            $yours = str_replace(["\r\n", "\r"], "\n", $fields['content']);
            $merged = mergeTextThreeWay($fields['base_content'], $currentBody, $yours);
            $conflicts = (int) $merged['conflicts'];
            if ($conflicts > 0) {
                $notice = 'Автоматически объединить удалось не всё: в тексте ' . $conflicts . ' '
                    . pluralRu($conflicts, 'место', 'места', 'мест')
                    . ' с маркерами конфликта (строки <<<<<<<, ======= и >>>>>>>). Оставьте нужный вариант в каждом месте, удалите строки-маркеры и сохраните статью.';
                $noticeKind = 'error';
            } else {
                $notice = 'Правки объединены автоматически: сохранены и изменения на сайте, и ваши. Проверьте текст и нажмите «Сохранить статью».';
                $noticeKind = 'success';
            }
            $meta = pageMetaFor($slug);
            $meta['category'] = $fields['category'];
            $meta['pinned'] = $fields['pinned'] === '1';
            $meta['width'] = $fields['width'];
            $meta['review_due'] = $fields['review_due'];
            $meta['mark_reviewed'] = $fields['mark_reviewed'] === '1' ? 1 : 0;
            $title = $fields['title'] !== '' ? $fields['title'] : $currentTitle;
            $pages = getPages();
            $content = editorForm(
                $slug,
                $title,
                (string) $merged['text'],
                $notice,
                false,
                $pages,
                ['title' => $currentTitle, 'slug' => $slug, 'content' => $currentBody],
                $meta,
                null,
                $currentHash,
                $noticeKind,
                true
            );
            renderPageShell('Объединение версий', $pages, $editor, $content, $slug);
            exit;
        }

        if ($action === 'review-page') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена. Обновите список и попробуйте снова.');
            }
            $meta = pageMetaFor($slug);
            $reviewDue = (string) ($meta['review_due'] ?? '');
            $clearedDue = false;
            if ($reviewDue !== '' && (reviewDaysLeft($reviewDue) ?? 0) < 0) {
                $reviewDue = '';
                $clearedDue = true;
            }
            updatePageMeta($slug, [
                'reviewed_at' => time(),
                'reviewed_by' => (string) $editor['username'],
                'review_due' => $reviewDue,
            ]);
            auditLog('Отмечена проверка актуальности', $slug . ($clearedDue ? ' · просроченный срок сброшен' : ($reviewDue !== '' ? ' · следующий срок ' . $reviewDue : '')));
            $_SESSION['flash'] = 'Статья отмечена проверенной.' . ($clearedDue ? ' Просроченный срок проверки сброшен — при необходимости назначьте новый в редакторе.' : '');
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=review');
        }

        if ($action === 'save') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $originSlug = trim((string) ($_POST['origin_slug'] ?? ''));
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $title = trim((string) ($_POST['title'] ?? ''));
            $rawContent = (string) ($_POST['content'] ?? '');
            $category = trim((string) ($_POST['category'] ?? ''));
            if ($category === '') {
                $category = 'Общее';
            }
            if (unicodeLength($category) > 60 || preg_match('/[\p{C}]/u', $category) === 1) {
                $category = 'Общее';
            }
            $pinned = ($_POST['pinned'] ?? '') === '1';
            $fields = postedEditorFields();
            $width = $fields['width'];
            $baseVersion = trim((string) ($_POST['base_version'] ?? ''));
            $overwrite = ($_POST['overwrite'] ?? '') === '1';
            $reviewDue = $fields['review_due'];
            $markReviewed = $fields['mark_reviewed'] === '1';
            $cleanupFailures = [];
            try {
                if (!validSlug($slug)) {
                    throw new RuntimeException('Адрес статьи: латинские буквы, цифры и дефисы, до 63 символов.');
                }
                if ($isNew && is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья с таким адресом уже существует. Откройте её для редактирования.');
                }
                if (!$isNew && (!validSlug($originSlug) || $originSlug !== $slug || !is_file(pagePath($originSlug)))) {
                    throw new RuntimeException('Адрес статьи изменился или статья больше не существует. Обновите редактор.');
                }
                if ($title === '' || unicodeLength($title) > 120) {
                    throw new RuntimeException('Укажите заголовок длиной до 120 символов.');
                }
                if (strlen($rawContent) > 500_000) {
                    throw new RuntimeException('Текст статьи слишком большой (максимум 500 КБ).');
                }
                if (preg_match('/^(?:<{7}|>{7}) /m', $rawContent) === 1) {
                    throw new RuntimeException('В тексте остались маркеры конфликта (строки <<<<<<< … и >>>>>>> …). Удалите маркеры и оставьте нужный вариант текста, затем сохраните статью снова.');
                }
                $previousAttachments = [];
                if (!$isNew) {
                    $previousMarkdown = file_get_contents(pagePath($originSlug));
                    if ($previousMarkdown === false) {
                        throw new RuntimeException('Не удалось прочитать текущую версию статьи.');
                    }
                    if (!$overwrite && $baseVersion !== '' && !hash_equals($baseVersion, pageContentHash($previousMarkdown))) {
                        renderSaveConflict($editor, $originSlug, $originSlug, $fields, $baseVersion, $previousMarkdown, getPages());
                    }
                    $previousAttachments = array_keys(attachmentReferences($previousMarkdown));
                }
                $markdown = $rawContent;
                $markdown = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown;
                $markdown = '# ' . $title . "\n\n" . ltrim($markdown);

                if (isset($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $attachment = storeUpload($_FILES['attachment'], $isNew ? '' : $slug);
                    $markdown .= "\n\n" . $attachment['markdown'];
                }
                if ($isNew) {
                    $markdown = promoteStagedUploads($slug, $markdown);
                }
                if (!$isNew && isset($previousMarkdown) && is_string($previousMarkdown)) {
                    snapshotPage($slug, $previousMarkdown, (string) $editor['username']);
                }
                savePage($slug, $markdown);
                $metaUpdate = [
                    'category' => $category,
                    'pinned' => $pinned,
                    'width' => $width,
                    'updated_at' => time(),
                    'updated_by' => (string) $editor['username'],
                ];
                if ($markReviewed) {
                    $metaUpdate['reviewed_at'] = time();
                    $metaUpdate['reviewed_by'] = (string) $editor['username'];
                    // An overdue deadline refers to the check being done right now:
                    // drop it instead of leaving the freshly checked article "overdue".
                    $metaUpdate['review_due'] = ($reviewDue !== '' && (reviewDaysLeft($reviewDue) ?? 0) < 0) ? '' : $reviewDue;
                } else {
                    $metaUpdate['review_due'] = $reviewDue;
                }
                updatePageMeta($slug, $metaUpdate);
                try {
                    updateSettings(static function (array $settings) use ($category): array {
                        $order = is_array($settings['category_order'] ?? null) ? $settings['category_order'] : [];
                        foreach ($order as $existing) {
                            if (is_string($existing) && lowerText($existing) === lowerText($category)) {
                                return $settings;
                            }
                        }
                        $order[] = $category;
                        $settings['category_order'] = array_values($order);
                        return $settings;
                    });
                } catch (Throwable $sectionError) {
                    error_log('Help section order update failed: ' . $sectionError->getMessage());
                }
                deleteServerDraft((string) $editor['username'], true, '');
                if (!$isNew) {
                    deleteServerDraft((string) $editor['username'], false, $slug);
                }
                auditLog($isNew ? 'Создана статья' : 'Изменена статья', $slug . ($width !== '' ? ' · ширина ' . $width : ''));
                try {
                    if ($isNew) {
                        cleanStagingUploads();
                        $cleanupFailures = [];
                    } else {
                        $cleanupFailures = cleanupArticleUploads($slug, $previousAttachments);
                    }
                } catch (Throwable $cleanupError) {
                    error_log('Help page attachment cleanup failed: ' . $cleanupError->getMessage());
                    $cleanupFailures = $previousAttachments;
                }
            } catch (Throwable $saveError) {
                http_response_code(422);
                $pageTitle = $title !== '' ? $title : 'Новая статья';
                $baseline = ['title' => '', 'slug' => '', 'content' => ''];
                $refreshBaseVersion = '';
                if (!$isNew && is_file(pagePath($originSlug))) {
                    $savedMarkdown = file_get_contents(pagePath($originSlug));
                    if ($savedMarkdown !== false) {
                        $refreshBaseVersion = pageContentHash($savedMarkdown);
                        $baseline = [
                            'title' => pageTitle($savedMarkdown, $originSlug),
                            'slug' => $originSlug,
                            'content' => pageBodyFromMarkdown($savedMarkdown),
                        ];
                    }
                }
                $formMeta = ($isNew || !validSlug($originSlug) || !is_file(pagePath($originSlug)))
                    ? defaultPageMeta()
                    : pageMetaFor($originSlug);
                $formMeta['category'] = $category;
                $formMeta['pinned'] = $pinned;
                $formMeta['width'] = $width;
                $formMeta['review_due'] = $reviewDue;
                $formMeta['mark_reviewed'] = $markReviewed ? 1 : 0;
                $pages = getPages();
                renderPageShell(
                    $pageTitle,
                    $pages,
                    $editor,
                    editorForm($slug, $title, $rawContent, $saveError->getMessage(), $isNew, $pages, $baseline, $formMeta, $isNew ? $slug : null, $refreshBaseVersion),
                    $slug
                );
                exit;
            }
            $savedPages = getPages();
            $missingLinks = missingInternalLinks($markdown, array_map(static fn(array $page): string => (string) $page['slug'], $savedPages));
            $message = 'Статья сохранена.';
            if ($cleanupFailures !== []) {
                $message = 'Статья сохранена, но не все неиспользуемые вложения удалось удалить.';
            }
            if ($missingLinks !== []) {
                $message .= ' Битые внутренние ссылки: ' . implode(', ', array_map(static fn(string $link): string => '[[' . $link . ']]', $missingLinks)) . '.';
            }
            $_SESSION['flash'] = $message;
            $_SESSION['flash_kind'] = ($cleanupFailures === [] && $missingLinks === []) ? 'success' : 'error';
            redirectTo('page=' . rawurlencode($slug));
        }
    }

    if ($action === 'setup' && is_file(USERS_FILE)) {
        redirectTo('action=login');
    }

    if ($action === 'setup' && !is_file(USERS_FILE)) {
        $form = $flash !== '' ? renderMessage($flash, 'success') : '';
        if (isset($pageError) && $pageError !== '') {
            $form .= renderMessage($pageError);
        }
        $form .= '<form method="post" action="?action=setup" class="stack-form">'
            . csrfField()
            . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="username"></label>'
            . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
            . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
            . '<button class="primary-button" type="submit">Создать редактора <span aria-hidden="true">→</span></button>'
            . '</form><p class="fine-print">Пароль сохранится в JSON только в виде криптографического хеша.</p>';
        renderFormPage('Создайте редактора', 'Первый редактор сможет вести справочник. Выберите уникальный логин и пароль от 12 символов.', $form);
        exit;
    }

    if ($action === 'login') {
        $form = $flash !== '' ? renderMessage($flash, 'success') : '';
        if (isset($pageError) && $pageError !== '') {
            $form .= renderMessage($pageError);
        }
        $form .= '<form method="post" action="?action=login" class="stack-form">'
            . csrfField()
            . '<label>Логин<input name="username" required autocomplete="username"></label>'
            . '<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<button class="primary-button" type="submit">Войти <span aria-hidden="true">→</span></button>'
            . '</form><p class="fine-print">Доступ редактора. Чтение справочника открыто сотрудникам.</p>';
        renderFormPage('Вход редактора', 'Авторизуйтесь, чтобы создавать и обновлять инструкции.', $form, getPages());
        exit;
    }

    if ($action === 'draft') {
        $editor = requireEditor();
        $isNew = ($_GET['is_new'] ?? '') === '1';
        $slug = is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '';
        if (!$isNew && !validSlug($slug)) {
            sendJson(['draft' => null]);
        }
        sendJson(['draft' => readServerDraft((string) $editor['username'], $isNew, $isNew ? '' : $slug)]);
    }

    if ($action === 'drafts') {
        renderDraftsPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'history') {
        requireEditor();
        $slug = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        if (!validSlug($slug) || !is_file(pagePath($slug))) {
            http_response_code(404);
            exit('Статья не найдена.');
        }
        renderHistoryPage($slug, getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'account') {
        renderAccountPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'link-check') {
        renderLinkCheckPage(getPages());
        exit;
    }

    if ($action === 'reading') {
        renderReadingInsights(getPages());
        exit;
    }

    if ($action === 'admin') {
        renderAdminDashboard(getPages());
        exit;
    }

    if ($action === 'review') {
        renderReviewQueue(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'feedback') {
        renderFeedbackManagement(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'audit') {
        renderAuditPage(getPages());
        exit;
    }

    if ($action === 'status') {
        renderStatusPage(getPages());
        exit;
    }

    if ($action === 'search-insights') {
        renderSearchInsights(getPages());
        exit;
    }

    if ($action === 'backup') {
        requireAdmin();
        $archive = tempnam(sys_get_temp_dir(), 'help-backup-');
        if ($archive === false) {
            throw new RuntimeException('Не удалось подготовить резервную копию.');
        }
        $downloadName = 'help-backup-' . date('Y-m-d-His');
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
                @unlink($archive);
                throw new RuntimeException('Не удалось создать ZIP-архив.');
            }
            $addDirectory = static function (string $directory, string $prefix) use ($zip, &$addDirectory): void {
                foreach (scandir($directory) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $path = $directory . DIRECTORY_SEPARATOR . $entry;
                    $local = $prefix . '/' . $entry;
                    if (is_dir($path)) {
                        $zip->addEmptyDir($local);
                        $addDirectory($path, $local);
                    } elseif (is_file($path)) {
                        $zip->addFile($path, $local);
                    }
                }
            };
            $addDirectory(DATA_DIR, 'data');
            $zip->close();
            auditLog('Скачана резервная копия', 'ZIP');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $downloadName . '.zip"');
            header('Content-Length: ' . (string) filesize($archive));
            header('Cache-Control: no-store');
            readfile($archive);
            @unlink($archive);
            exit;
        }
        $backup = [
            'created_at' => date('c'),
            'pages' => [],
            'page_meta' => readPageMetaMap(),
            'users' => readUsers(),
            'site_links' => readSiteLinks(),
            'settings' => readSettings(),
            'synonyms' => readSynonyms(),
            'feedback' => feedbackEntries(100000),
            'feedback_archive' => feedbackArchiveEntries(100000),
            'feedback_stats' => readFeedbackStats(),
            'feedback_status' => readFeedbackStatuses(),
            'page_views' => readPageViews(),
            'audit' => auditEntries(100000),
            'search_log' => searchLogEntries(100000),
            'articles' => [],
            'uploads' => [],
        ];
        foreach (getPages() as $backupPage) {
            $backupSlug = (string) $backupPage['slug'];
            $backup['articles'][$backupSlug] = (string) file_get_contents(pagePath($backupSlug));
            $backup['uploads'][$backupSlug] = listUploads($backupSlug);
        }
        $backup['icon_sets'] = readIconSets();
        auditLog('Скачана резервная копия', 'JSON (ZipArchive недоступен)');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $downloadName . '.json"');
        header('Cache-Control: no-store');
        echo json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        @unlink($archive);
        exit;
    }

    if ($action === 'editors') {
        $editor = requireEditor();
        renderEditorManagement(readUsers(), $editor, $flash, $flashKind);
        exit;
    }

    if ($action === 'links') {
        requireAdmin();
        renderSiteLinksManagement(readSiteLinks(), getPages(), readSettings(), $flash, $flashKind);
        exit;
    }

    if ($action === 'appearance') {
        requireAdmin();
        renderAppearanceSettings(readSettings(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'sections') {
        requireAdmin();
        renderSectionManagement(readSettings(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'icons') {
        requireAdmin();
        renderIconManagement(readIconSets(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'import') {
        requireEditor();
        maybeCleanupStaging();
        renderImportPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'new' || $action === 'edit') {
        requireEditor();
        maybeCleanupStaging();
        $slug = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $baseVersion = '';
        if ($action === 'new') {
            $slug = '';
            $title = '';
            $body = '';
        } else {
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                http_response_code(404);
                exit('Статья не найдена.');
            }
            $source = file_get_contents(pagePath($slug));
            if ($source === false) {
                throw new RuntimeException('Не удалось прочитать статью.');
            }
            $baseVersion = pageContentHash($source);
            $title = pageTitle($source, $slug);
            $body = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $source, 1) ?? $source;
            $body = ltrim($body);
        }
        $content = ($flash !== '' ? renderMessage($flash, $flashKind) : '');
        $pages = getPages();
        $content .= editorForm($slug, $title, $body, '', $action === 'new', $pages, null, null, null, $baseVersion);
        renderPageShell($slug !== '' ? 'Редактирование статьи' : 'Новая статья', $pages, currentUser(), $content, $slug);
        exit;
    }

    $pages = getPages();
    $requestedPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '';
    if ($requestedPage !== '') {
        $slug = $requestedPage;
    } else {
        $slug = (string) (readSettings()['default_page'] ?? '');
        if ($slug === '' || !validSlug($slug) || !is_file(pagePath($slug))) {
            $slug = $pages[0]['slug'] ?? '';
        }
    }
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    if (!validSlug($slug) || !is_file(pagePath($slug))) {
        http_response_code(404);
        $content .= '<section class="not-found"><p class="overline">404 · СТРАНИЦА НЕ НАЙДЕНА</p><h1>Такой инструкции пока нет</h1><p>Проверьте адрес или выберите статью из справочника.</p><a class="secondary-button" href="./">К главной</a></section>';
        renderPageShell('Страница не найдена', $pages, currentUser(), $content);
        exit;
    }

    $markdown = file_get_contents(pagePath($slug));
    if ($markdown === false) {
        throw new RuntimeException('Не удалось прочитать статью.');
    }
    $title = pageTitle($markdown, $slug);
    $meta = pageMetaFor($slug);
    $headings = [];
    $bodyMarkdown = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown;
    $articleHtml = renderMarkdown(ltrim($bodyMarkdown), $headings);
    $articleLayoutClass = $headings === [] ? 'without-toc' : 'has-toc';
    $siteSettings = readSettings();
    $articleWidth = (string) ($meta['width'] ?? '');
    if ($articleWidth === '' || !isset(articleWidthChoices()[$articleWidth])) {
        $articleWidth = (string) $siteSettings['article_width'];
    }
    if (!isset(articleWidthChoices()[$articleWidth])) {
        $articleWidth = 'wide';
    }
    $updatedLine = 'Инструкция · база знаний';
    if ((int) $meta['updated_at'] > 0) {
        $updatedLine .= ' · обновлено ' . h(formatDateTime((int) $meta['updated_at']));
        if ((string) $meta['updated_by'] !== '') {
            $updatedLine .= ', ' . h((string) $meta['updated_by']);
        }
    }
    $freshness = freshnessBadge($meta);
    $viewKey = 'page-view:' . $slug;
    if (time() - (int) ($_SESSION[$viewKey] ?? 0) > 1800) {
        recordPageView($slug);
        $_SESSION[$viewKey] = time();
    }
    $related = relatedPages($slug, $pages);
    $backlinks = backlinkPages($slug, $pages);
    $backlinksHtml = '';
    if ($backlinks !== []) {
        $backlinksHtml = '<section class="backlinks" aria-labelledby="backlinks-title"><h2 id="backlinks-title">На эту статью ссылаются</h2><ul>';
        foreach ($backlinks as $backlink) {
            $backlinksHtml .= '<li><a href="?page=' . rawurlencode($backlink['slug']) . '">' . h($backlink['title']) . '</a></li>';
        }
        $backlinksHtml .= '</ul></section>';
    }
    $pageIndex = 0;
    foreach ($pages as $index => $candidatePage) {
        if ($candidatePage['slug'] === $slug) {
            $pageIndex = $index;
            break;
        }
    }
    $previousPage = $pages[$pageIndex - 1] ?? null;
    $nextPage = $pages[$pageIndex + 1] ?? null;
    $pagerHtml = '';
    if ($previousPage !== null || $nextPage !== null) {
        $pagerHtml = '<nav class="article-pager" aria-label="Другие статьи">';
        $pagerHtml .= $previousPage !== null
            ? '<a class="pager-link pager-prev" href="?page=' . rawurlencode($previousPage['slug']) . '"><span>← Предыдущая</span><strong>' . h($previousPage['title']) . '</strong></a>'
            : '<span></span>';
        $pagerHtml .= $nextPage !== null
            ? '<a class="pager-link pager-next" href="?page=' . rawurlencode($nextPage['slug']) . '"><span>Следующая →</span><strong>' . h($nextPage['title']) . '</strong></a>'
            : '<span></span>';
        $pagerHtml .= '</nav>';
    }
    $relatedHtml = '';
    if ($related !== []) {
        $relatedHtml = '<section class="related-pages" aria-labelledby="related-title"><h2 id="related-title">Читайте также</h2><ul>';
        foreach ($related as $relatedPage) {
            $relatedHtml .= '<li><a href="?page=' . rawurlencode($relatedPage['slug']) . '"><span>' . h($relatedPage['title']) . '</span><small>' . h((string) $relatedPage['category']) . '</small></a></li>';
        }
        $relatedHtml .= '</ul></section>';
    }
    $content .= '<div class="article-topline"><span class="route-label"><span class="route-dot"></span> МАРШРУТ ПОМОЩИ</span>'
        . '<div class="article-tools">'
        . '<button class="tool-button" type="button" data-copy-link>Скопировать ссылку</button>'
        . '<button class="tool-button" type="button" data-width-toggle aria-pressed="false">Комфортная ширина</button>'
        . '<button class="tool-button" type="button" data-print-page>Печать</button>'
        . ($user !== null ? '<a class="edit-link" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Редактировать <span aria-hidden="true">↗</span></a>' : '')
        . '</div></div>'
        . '<div class="article-layout ' . $articleLayoutClass . ' width-' . h($articleWidth) . '"><article class="article">'
        . '<header class="article-header"><p class="breadcrumb"><a href="./">Главная</a><span aria-hidden="true">/</span> ' . h((string) $meta['category']) . '</p>'
        . '<h1>' . h($title) . '</h1><p class="article-meta">' . $updatedLine . '</p>'
        . ($freshness !== '' ? '<p class="article-freshness">' . $freshness . '</p>' : '')
        . '</header>'
        . '<div class="article-body">' . $articleHtml . '</div>'
        . '<div class="article-end"><span class="end-mark" aria-hidden="true">✓</span><p>Это всё по этой теме</p></div>'
        . $pagerHtml
        . renderArticleFeedback($slug)
        . $relatedHtml
        . $backlinksHtml
        . '</article>';
    if ($headings !== []) {
        $content .= '<aside class="toc" aria-label="На этой странице"><p>НА ЭТОЙ СТРАНИЦЕ</p><nav>';
        foreach ($headings as $heading) {
            $content .= '<a class="toc-level-' . $heading['level'] . '" href="#' . h($heading['id']) . '">' . h($heading['title']) . '</a>';
        }
        $content .= '</nav></aside>';
    }
    $content .= '</div>';
    renderPageShell($title, $pages, currentUser(), $content, $slug);
} catch (Throwable $exception) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['setup', 'login'], true)) {
        $pageError = $exception->getMessage();
        $action = $action === 'setup' && !is_file(USERS_FILE) ? 'setup' : 'login';
        if ($action === 'setup') {
            $form = renderMessage($pageError);
            $form .= '<form method="post" action="?action=setup" class="stack-form">'
                . csrfField()
                . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="username"></label>'
                . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
                . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
                . '<button class="primary-button" type="submit">Создать редактора <span aria-hidden="true">→</span></button>'
                . '</form>';
            renderFormPage('Создайте редактора', 'Первый редактор сможет вести справочник. Выберите уникальный логин и пароль от 12 символов.', $form);
        } else {
            $form = renderMessage($pageError)
                . '<form method="post" action="?action=login" class="stack-form">'
                . csrfField()
                . '<label>Логин<input name="username" required autocomplete="username"></label>'
                . '<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>'
                . '<button class="primary-button" type="submit">Войти <span aria-hidden="true">→</span></button>'
                . '</form>';
            renderFormPage('Вход редактора', 'Авторизуйтесь, чтобы создавать и обновлять инструкции.', $form, getPages());
        }
        exit;
    }

    http_response_code(500);
    $errorId = bin2hex(random_bytes(4));
    $errorClient = describeUserAgent();
    error_log('Help page error ' . $errorId . ': ' . $exception->getMessage() . ' | action=' . $action . ' | client=' . $errorClient['label']);
    $errorContent = '<section class="not-found"><p class="overline">НЕ УДАЛОСЬ ОТКРЫТЬ СТРАНИЦУ</p><h1>Возникла ошибка</h1>'
        . '<p>Обновите страницу. Если проблема повторится, передайте администратору код <code>' . h($errorId) . '</code>.</p></section>';
    renderPageShell('Ошибка', [], currentUser(), $errorContent);
}

<?php
declare(strict_types=1);

// Article metadata, reading stats, internal links, redirects and legacy storage migration.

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
        'type' => 'article',
        'tags' => [],
        'publish_at' => '',
        'expire_at' => '',
    ];
}

function normalizePublicationDate(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i'] as $format) {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date !== false && ($errors === false || ((int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0))) {
            return $date->format('Y-m-d\TH:i');
        }
    }
    return '';
}

function publicationTimestamp(string $value): int
{
    $normalized = normalizePublicationDate($value);
    if ($normalized === '') {
        return 0;
    }
    $timestamp = strtotime(str_replace('T', ' ', $normalized) . ':00');
    return $timestamp === false ? 0 : $timestamp;
}

/**
 * Publication state: published, scheduled (publish_at is in the future) or
 * expired (expire_at has passed).
 */
function pagePublicationState(array $meta, ?int $now = null): string
{
    $now ??= time();
    $publishAt = publicationTimestamp((string) ($meta['publish_at'] ?? ''));
    $expireAt = publicationTimestamp((string) ($meta['expire_at'] ?? ''));
    if ($publishAt > 0 && $publishAt > $now) {
        return 'scheduled';
    }
    if ($expireAt > 0 && $expireAt <= $now) {
        return 'expired';
    }
    return 'published';
}

function pagePublicationBadge(array $meta): string
{
    $state = pagePublicationState($meta);
    if ($state === 'scheduled') {
        return '<span class="freshness-badge freshness-planned" data-publication-state="scheduled">Запланирована публикация на '
            . h(date('d.m.Y, H:i', publicationTimestamp((string) $meta['publish_at']))) . '</span>';
    }
    if ($state === 'expired') {
        return '<span class="freshness-badge freshness-overdue" data-publication-state="expired">Снята с публикации '
            . h(date('d.m.Y, H:i', publicationTimestamp((string) $meta['expire_at']))) . '</span>';
    }
    $expireAt = publicationTimestamp((string) ($meta['expire_at'] ?? ''));
    if ($expireAt > 0) {
        return '<span class="freshness-badge freshness-ok" data-publication-state="published">Опубликовано до '
            . h(date('d.m.Y, H:i', $expireAt)) . '</span>';
    }
    return '';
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

function readRedirects(): array
{
    if (!is_file(REDIRECTS_FILE)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents(REDIRECTS_FILE), true);
    return is_array($decoded) && isset($decoded['redirects']) && is_array($decoded['redirects'])
        ? $decoded['redirects']
        : [];
}

function writeRedirects(array $redirects): void
{
    $clean = [];
    foreach ($redirects as $from => $to) {
        if (is_string($from) && is_string($to) && validSlug($from) && validSlug($to) && $from !== $to) {
            $clean[$from] = $to;
        }
    }
    writeJsonAtomic(REDIRECTS_FILE, ['redirects' => $clean]);
}

function resolveRedirect(string $slug): ?string
{
    $redirects = readRedirects();
    $seen = [];
    while (isset($redirects[$slug]) && is_string($redirects[$slug]) && !isset($seen[$slug])) {
        $seen[$slug] = true;
        $slug = $redirects[$slug];
        if (is_file(pagePath($slug))) {
            return $slug;
        }
    }
    return null;
}

function updateRedirectsForRename(string $oldSlug, string $newSlug): void
{
    $lock = fopen(REDIRECTS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось обновить карту перенаправлений.');
    }
    try {
        $redirects = readRedirects();
        foreach ($redirects as $from => $to) {
            if ($to === $oldSlug) {
                $redirects[$from] = $newSlug;
            }
        }
        $redirects[$oldSlug] = $newSlug;
        unset($redirects[$newSlug]);
        writeRedirects($redirects);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function articleDirectory(string $slug): string
{
    if (!validSlug($slug)) {
        throw new InvalidArgumentException('Укажите адрес статьи латинскими буквами, цифрами и дефисами.');
    }
    return ARTICLES_DIR . '/' . $slug;
}

function rewriteSlugInMarkdown(string $markdown, string $oldSlug, string $newSlug): string
{
    $updated = preg_replace_callback(
        '/\[\[(' . preg_quote($oldSlug, '/') . ')(\||\]\])/u',
        static fn(array $match): string => '[[' . $newSlug . $match[2],
        $markdown
    ) ?? $markdown;
    $updated = str_replace(
        ['?action=file&page=' . $oldSlug . '&', '?action=file&amp;page=' . $oldSlug . '&amp;'],
        ['?action=file&page=' . $newSlug . '&', '?action=file&amp;page=' . $newSlug . '&amp;'],
        $updated
    );
    return $updated;
}

/**
 * Move an article to a new slug and update internal links, history, metadata,
 * default page, and the permanent redirect map. Returns the number of other
 * articles whose links were rewritten.
 */
function moveArticleToSlug(string $oldSlug, string $newSlug, string $editorUsername): int
{
    $oldDirectory = articleDirectory($oldSlug);
    $newDirectory = articleDirectory($newSlug);
    if (!is_file($oldDirectory . '/article.md')) {
        throw new RuntimeException('Статья для переименования не найдена.');
    }
    if (is_dir($newDirectory) || is_file($newDirectory . '/article.md')) {
        throw new RuntimeException('Статья с адресом «' . $newSlug . '» уже существует.');
    }
    if (!@rename($oldDirectory, $newDirectory)) {
        throw new RuntimeException('Не удалось перенести папку статьи. Проверьте права на каталог data/articles.');
    }
    $oldHistory = HISTORY_DIR . '/' . $oldSlug;
    if (is_dir($oldHistory)) {
        $newHistory = HISTORY_DIR . '/' . $newSlug;
        if (is_dir($newHistory)) {
            removeDirectoryTree($newHistory);
        }
        @rename($oldHistory, $newHistory);
    }
    $map = readPageMetaMap();
    $meta = is_array($map[$oldSlug] ?? null) ? $map[$oldSlug] : defaultPageMeta();
    unset($map[$oldSlug]);
    $map[$newSlug] = array_replace(defaultPageMeta(), $meta, [
        'updated_at' => time(),
        'updated_by' => $editorUsername,
    ]);
    writePageMetaMap($map);
    updateRedirectsForRename($oldSlug, $newSlug);
    try {
        updateSettings(static function (array $settings) use ($oldSlug, $newSlug): array {
            if (($settings['default_page'] ?? '') === $oldSlug) {
                $settings['default_page'] = $newSlug;
            }
            return $settings;
        });
    } catch (Throwable $settingsError) {
        error_log('Help default page rename update failed: ' . $settingsError->getMessage());
    }
    $rewritten = 0;
    foreach (glob(ARTICLES_DIR . '/*/article.md') ?: [] as $path) {
        $slug = basename(dirname($path));
        if ($slug === $newSlug || !validSlug($slug)) {
            continue;
        }
        $source = file_get_contents($path);
        if ($source === false) {
            continue;
        }
        $updated = rewriteSlugInMarkdown($source, $oldSlug, $newSlug);
        if ($updated === $source) {
            continue;
        }
        snapshotPage($slug, $source, $editorUsername);
        writeTextAtomic($path, $updated);
        updatePageMeta($slug, ['updated_at' => time(), 'updated_by' => $editorUsername]);
        $rewritten++;
    }
    return $rewritten;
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


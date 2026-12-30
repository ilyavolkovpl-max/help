<?php
declare(strict_types=1);

// Content extensions: trash, reusable snippets, tags/types, bulk operations,
// directory ZIP exchange and external link checking.

function withFileLock(string $lockPath, callable $callback): mixed
{
    $directory = dirname($lockPath);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог блокировки.');
    }
    $lock = fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать файл данных.');
    }
    try {
        return $callback();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function pageTypes(): array
{
    return [
        'article' => 'Статья',
        'instruction' => 'Инструкция',
        'faq' => 'Вопрос и ответ',
        'checklist' => 'Чек-лист',
        'policy' => 'Правила',
    ];
}

function normalizePageType(string $type): string
{
    return isset(pageTypes()[$type]) ? $type : 'article';
}

function normalizeTagList(array|string $tags): array
{
    if (is_string($tags)) {
        $tags = preg_split('/[,;\n]+/u', $tags) ?: [];
    }
    $result = [];
    foreach ($tags as $tag) {
        if (!is_string($tag)) {
            continue;
        }
        $tag = trim(preg_replace('/\s+/u', ' ', $tag) ?? $tag);
        $tag = ltrim($tag, '#');
        if ($tag === '' || unicodeLength($tag) > 32 || preg_match('/[\p{C}]/u', $tag) === 1) {
            continue;
        }
        $tag = lowerText($tag);
        if (!in_array($tag, $result, true)) {
            $result[] = $tag;
        }
        if (count($result) >= 12) {
            break;
        }
    }
    return $result;
}

/* ---------------------------------------------------------------- Trash */

function trashIdValid(string $id): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]{2,100}$/', $id) === 1;
}

function moveArticleToTrash(string $slug, string $username): array
{
    if (!validSlug($slug) || !is_file(pagePath($slug))) {
        throw new RuntimeException('Статья уже удалена или не найдена.');
    }
    $markdown = file_get_contents(pagePath($slug));
    if ($markdown === false) {
        throw new RuntimeException('Не удалось прочитать статью перед удалением.');
    }
    $title = pageTitle($markdown, $slug);
    $meta = pageMetaFor($slug);
    $id = substr($slug, 0, 40) . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    $directory = TRASH_DIR . '/' . $id;
    if (!mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать элемент корзины.');
    }
    $source = articleDirectory($slug);
    $target = $directory . '/article';
    $moved = @rename($source, $target);
    if (!$moved) {
        backupCopyTree($source, $target);
        removeArticleDirectory($slug);
    }
    $record = [
        'id' => $id,
        'slug' => $slug,
        'title' => $title,
        'category' => (string) ($meta['category'] ?? 'Общее'),
        'deleted_at' => time(),
        'deleted_by' => $username,
        'meta' => $meta,
    ];
    writeJsonAtomic($directory . '/item.json', $record);
    return $record;
}

function trashEntries(): array
{
    $items = [];
    foreach (glob(TRASH_DIR . '/*/item.json') ?: [] as $path) {
        $decoded = json_decode((string) @file_get_contents($path), true);
        if (is_array($decoded) && isset($decoded['id']) && is_string($decoded['id'])) {
            $items[] = $decoded;
        }
    }
    usort($items, static fn(array $a, array $b): int => (int) ($b['deleted_at'] ?? 0) <=> (int) ($a['deleted_at'] ?? 0));
    return $items;
}

function trashFind(string $id): ?array
{
    if (!trashIdValid($id)) {
        return null;
    }
    $path = TRASH_DIR . '/' . $id . '/item.json';
    if (!is_file($path)) {
        return null;
    }
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? $decoded : null;
}

function trashRestore(string $id, string $username): array
{
    $item = trashFind($id);
    if ($item === null) {
        throw new RuntimeException('Элемент корзины не найден.');
    }
    $source = TRASH_DIR . '/' . $id . '/article';
    if (!is_dir($source) || !is_file($source . '/article.md')) {
        throw new RuntimeException('Файлы статьи в корзине повреждены.');
    }
    $base = validSlug((string) ($item['slug'] ?? '')) ? (string) $item['slug'] : 'article';
    $slug = $base;
    $suffix = 1;
    while (is_file(pagePath($slug)) || is_dir(articleDirectory($slug))) {
        $suffix++;
        $slug = $base . '-restored' . ($suffix > 2 ? '-' . $suffix : '');
    }
    if (!@rename($source, articleDirectory($slug))) {
        backupCopyTree($source, articleDirectory($slug));
    }
    $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
    $meta = array_replace(defaultPageMeta(), $meta, [
        'updated_at' => time(),
        'updated_by' => $username,
    ]);
    withFileLock(PAGE_META_FILE . '.lock', static function () use ($slug, $meta): void {
        $map = readPageMetaMap();
        $map[$slug] = $meta;
        writePageMetaMap($map);
    });
    backupRemoveTree(TRASH_DIR . '/' . $id);
    rebuildSearchIndex();
    return ['slug' => $slug, 'title' => (string) ($item['title'] ?? $base)];
}

function trashDelete(string $id): void
{
    if (!trashIdValid($id) || !is_dir(TRASH_DIR . '/' . $id)) {
        throw new RuntimeException('Элемент корзины не найден.');
    }
    backupRemoveTree(TRASH_DIR . '/' . $id);
}

function trashEmpty(): int
{
    $count = 0;
    foreach (trashEntries() as $item) {
        trashDelete((string) $item['id']);
        $count++;
    }
    return $count;
}

function cleanupTrash(?int $keepDays = null): int
{
    $keepDays ??= (int) (readSettings()['trash_keep_days'] ?? 0);
    if ($keepDays <= 0) {
        return 0;
    }
    $cutoff = time() - $keepDays * 86400;
    $removed = 0;
    foreach (trashEntries() as $item) {
        if ((int) ($item['deleted_at'] ?? 0) > 0 && (int) $item['deleted_at'] < $cutoff) {
            try {
                trashDelete((string) $item['id']);
                $removed++;
            } catch (Throwable $cleanupError) {
                error_log('Help trash cleanup failed: ' . $cleanupError->getMessage());
            }
        }
    }
    return $removed;
}

function maybeCleanupTrash(): void
{
    $stampFile = DATA_DIR . '/trash-cleanup.json';
    $last = 0;
    if (is_file($stampFile)) {
        $decoded = json_decode((string) @file_get_contents($stampFile), true);
        $last = is_array($decoded) ? (int) ($decoded['at'] ?? 0) : 0;
    }
    if ($last > 0 && time() - $last < 21600) {
        return;
    }
    try {
        $removed = cleanupTrash();
        if ($removed > 0) {
            auditLog('Автоочистка корзины', 'удалено статей: ' . $removed);
        }
        writeJsonAtomic($stampFile, ['at' => time(), 'removed' => $removed]);
    } catch (Throwable $cleanupError) {
        error_log('Help trash cleanup check failed: ' . $cleanupError->getMessage());
    }
}

/* ------------------------------------------------------------------ Tags */

function tagUsage(array $pages): array
{
    $usage = [];
    foreach ($pages as $page) {
        foreach (normalizeTagList((array) ($page['tags'] ?? [])) as $tag) {
            $usage[$tag] = ($usage[$tag] ?? 0) + 1;
        }
    }
    uksort($usage, static fn(string $a, string $b): int => strcasecmp($a, $b));
    return $usage;
}

function tagNameValid(string $tag): string
{
    $tag = trim(preg_replace('/\s+/u', ' ', $tag) ?? $tag);
    if ($tag === '' || unicodeLength($tag) > 40 || preg_match('/[\p{C}]/u', $tag) === 1) {
        throw new RuntimeException('Тег должен содержать от 1 до 40 печатных символов.');
    }
    return $tag;
}

function replaceTagsAcrossPages(callable $transform): int
{
    $lock = fopen(PAGE_META_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать метаданные статей.');
    }
    $changed = 0;
    try {
        $map = readPageMetaMap();
        foreach ($map as $slug => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $old = normalizeTagList((array) ($meta['tags'] ?? []));
            $new = normalizeTagList($transform($old));
            if ($new !== $old) {
                $map[$slug] = array_replace(defaultPageMeta(), $meta, ['tags' => $new]);
                $changed++;
            }
        }
        if ($changed > 0) {
            writePageMetaMap($map);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($changed > 0) {
        rebuildSearchIndex();
    }
    return $changed;
}

function renameTag(string $old, string $new): int
{
    $old = tagNameValid($old);
    $new = tagNameValid($new);
    if (lowerText($old) === lowerText($new)) {
        return 0;
    }
    return replaceTagsAcrossPages(static function (array $tags) use ($old, $new): array {
        $result = [];
        foreach ($tags as $tag) {
            $result[] = lowerText($tag) === lowerText($old) ? $new : $tag;
        }
        return $result;
    });
}

function mergeTags(string $source, string $target): int
{
    $source = tagNameValid($source);
    $target = tagNameValid($target);
    if (lowerText($source) === lowerText($target)) {
        throw new RuntimeException('Нельзя объединить тег с самим собой.');
    }
    return replaceTagsAcrossPages(static function (array $tags) use ($source, $target): array {
        $result = [];
        foreach ($tags as $tag) {
            $result[] = lowerText($tag) === lowerText($source) ? $target : $tag;
        }
        return $result;
    });
}

function renderTagsPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $usage = tagUsage($pages);
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Теги</h1>'
        . '<p>Переименование меняет тег во всех статьях. Объединение переносит статьи с одного тега на другой и убирает исходный тег.</p></div>';
    if ($usage === []) {
        $content .= '<p class="empty-note">Тегов пока нет — добавьте их в редакторе статьи.</p>';
    } else {
        $content .= '<ul class="management-list tag-list">';
        foreach ($usage as $tag => $count) {
            $content .= '<li class="tag-row"><div><strong>#' . h($tag) . '</strong><span class="field-help">Статей: ' . $count . '</span></div>'
                . '<div class="trash-actions">'
                . '<form method="post" action="?action=rename-tag" class="inline-form">' . csrfField()
                . '<input type="hidden" name="old" value="' . h($tag) . '">'
                . '<label class="sr-only" for="rename-tag-' . h(md5($tag)) . '">Новое имя тега #' . h($tag) . '</label>'
                . '<input id="rename-tag-' . h(md5($tag)) . '" name="new" value="' . h($tag) . '" required maxlength="40">'
                . '<button class="tool-button" type="submit">Переименовать</button></form>'
                . '<form method="post" action="?action=merge-tag" class="inline-form" data-confirm="Объединить тег #' . h($tag) . ' с другим?">' . csrfField()
                . '<input type="hidden" name="source" value="' . h($tag) . '">'
                . '<label class="sr-only" for="merge-tag-' . h(md5($tag)) . '">Целевой тег для #' . h($tag) . '</label>'
                . '<input id="merge-tag-' . h(md5($tag)) . '" name="target" list="all-tags" placeholder="В тег…" required maxlength="40">'
                . '<button class="tool-button" type="submit">Объединить</button></form>'
                . '</div></li>';
        }
        $content .= '</ul>';
    }
    $options = '';
    foreach (array_keys($usage) as $tag) {
        $options .= '<option value="' . h($tag) . '"></option>';
    }
    $content .= '<datalist id="all-tags">' . $options . '</datalist>';
    renderPageShell('Теги', $pages, $user, $content);
}

function renderTrashPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $items = trashEntries();
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="./">← К статьям</a><h1>Корзина</h1>'
        . '<p>Удалённые статьи хранятся вместе с вложениями. Их можно восстановить или удалить навсегда.</p></div>';
    if ($items === []) {
        $content .= '<p class="empty-note">Корзина пуста.</p>';
    } else {
        $content .= '<ul class="management-list trash-list">';
        foreach ($items as $item) {
            $id = (string) $item['id'];
            $content .= '<li class="trash-item"><div><strong>' . h((string) ($item['title'] ?? $id)) . '</strong>'
                . '<span class="field-help">Бывший адрес: ' . h((string) ($item['slug'] ?? '')) . ' · удалено '
                . h(formatDateTime((int) ($item['deleted_at'] ?? 0))) . ($item['deleted_by'] ?? '' ? ' · ' . h((string) $item['deleted_by']) : '') . '</span></div>'
                . '<div class="trash-actions">'
                . '<form method="post" action="?action=restore-trash" class="inline-form">' . csrfField()
                . '<input type="hidden" name="id" value="' . h($id) . '"><button class="secondary-button" type="submit">Восстановить</button></form>'
                . '<form method="post" action="?action=delete-trash" class="inline-form" data-confirm="Удалить статью навсегда?">' . csrfField()
                . '<input type="hidden" name="id" value="' . h($id) . '"><button class="danger-button" type="submit">Удалить навсегда</button></form>'
                . '</div></li>';
        }
        $content .= '</ul><form method="post" action="?action=empty-trash" data-confirm="Очистить корзину без возможности восстановления?">'
            . csrfField() . '<button class="danger-button" type="submit">Очистить корзину</button></form>';
    }
    renderPageShell('Корзина', $pages, $user, $content);
}

/* ------------------------------------------------------------- Snippets */

function readSnippets(): array
{
    if (!is_file(SNIPPETS_FILE)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents(SNIPPETS_FILE), true);
    if (!is_array($decoded) || !is_array($decoded['snippets'] ?? null)) {
        return [];
    }
    $snippets = [];
    foreach ($decoded['snippets'] as $snippet) {
        if (is_array($snippet) && isset($snippet['slug']) && validSlug((string) $snippet['slug'])) {
            $snippets[(string) $snippet['slug']] = [
                'slug' => (string) $snippet['slug'],
                'title' => (string) ($snippet['title'] ?? $snippet['slug']),
                'content' => (string) ($snippet['content'] ?? ''),
                'updated_at' => (int) ($snippet['updated_at'] ?? 0),
                'updated_by' => (string) ($snippet['updated_by'] ?? ''),
            ];
        }
    }
    return $snippets;
}

function writeSnippets(array $snippets): void
{
    withFileLock(SNIPPETS_FILE . '.lock', static function () use ($snippets): void {
        writeJsonAtomic(SNIPPETS_FILE, ['snippets' => array_values($snippets)]);
    });
}

function expandSnippets(string $markdown, int $depth = 0): string
{
    if ($depth > 3 || !str_contains($markdown, '{{')) {
        return $markdown;
    }
    $snippets = readSnippets();
    if ($snippets === []) {
        return $markdown;
    }
    $changed = false;
    $result = preg_replace_callback('/\{\{\s*snippet:([a-z0-9][a-z0-9-]{0,62})\s*\}\}/u', static function (array $match) use ($snippets, &$changed): string {
        if (!isset($snippets[$match[1]])) {
            return $match[0];
        }
        $changed = true;
        return $snippets[$match[1]]['content'];
    }, $markdown) ?? $markdown;
    return $changed ? expandSnippets($result, $depth + 1) : $result;
}

function renderSnippetsPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAdmin();
    $snippets = readSnippets();
    $editSlug = isset($_GET['edit']) && is_string($_GET['edit']) ? $_GET['edit'] : '';
    $editing = $editSlug !== '' && isset($snippets[$editSlug]) ? $snippets[$editSlug] : null;
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Общие блоки</h1>'
        . '<p>Блок с текстом один раз вставляется в любые статьи конструкцией <code>{{snippet:адрес}}</code>.</p></div>';
    $content .= '<section class="management-section"><h2>' . ($editing ? 'Изменить блок' : 'Новый блок') . '</h2>'
        . '<form method="post" action="?action=save-snippet" class="stack-form">' . csrfField()
        . '<label>Адрес блока<input name="slug" required pattern="[a-z0-9][a-z0-9\-]{0,62}" maxlength="63" value="' . h($editing ? $editing['slug'] : '') . '" placeholder="naprimer-blok"></label>'
        . '<label>Название<input name="title" required maxlength="120" value="' . h($editing ? $editing['title'] : '') . '"></label>'
        . '<label>Текст (Markdown)<textarea name="content" rows="8" required>' . h($editing ? $editing['content'] : '') . '</textarea></label>'
        . '<div class="editor-actions"><button class="primary-button" type="submit">Сохранить блок</button>'
        . ($editing ? '<a class="secondary-button" href="?action=snippets">Отмена</a>' : '') . '</div></form></section>';
    if ($snippets === []) {
        $content .= '<p class="empty-note">Общих блоков пока нет.</p>';
    } else {
        $content .= '<section class="management-section"><h2>Сохранённые блоки</h2><ul class="management-list">';
        foreach ($snippets as $snippet) {
            $content .= '<li><div><strong>' . h($snippet['title']) . '</strong><span class="field-help"><code>{{snippet:' . h($snippet['slug']) . '}}</code>'
                . ((int) $snippet['updated_at'] > 0 ? ' · ' . h(formatDateTime((int) $snippet['updated_at'])) : '') . '</span></div>'
                . '<div class="trash-actions"><a class="tool-button" href="?action=snippets&amp;edit=' . rawurlencode($snippet['slug']) . '">Изменить</a>'
                . '<form method="post" action="?action=delete-snippet" class="inline-form" data-confirm="Удалить общий блок?">' . csrfField()
                . '<input type="hidden" name="slug" value="' . h($snippet['slug']) . '"><button class="danger-button" type="submit">Удалить</button></form></div></li>';
        }
        $content .= '</ul></section>';
    }
    renderPageShell('Общие блоки', $pages, $user, $content);
}

/* --------------------------------------------- Bulk operations & export */

function renderBulkPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $categories = pageCategories($pages);
    $categoryOptions = '';
    foreach ($categories as $category) {
        $categoryOptions .= '<option value="' . h($category) . '">' . h($category) . '</option>';
    }
    $typeOptions = '';
    foreach (pageTypes() as $value => $label) {
        $typeOptions .= '<option value="' . h($value) . '">' . h($label) . '</option>';
    }
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="./">← К статьям</a><h1>Массовые операции</h1>'
        . '<p>Отметьте статьи и измените раздел, тип, теги, закрепление или переместите их в корзину одним действием. Перед изменением сохраняется версия в истории.</p></div>';
    $content .= '<form method="post" action="?action=bulk-pages" class="stack-form bulk-form" data-confirm="Применить выбранное действие к отмеченным статьям?">' . csrfField()
        . '<div class="bulk-toolbar"><label>Действие<select name="operation">'
        . '<option value="category">Перенести в раздел</option><option value="type">Изменить тип</option>'
        . '<option value="add-tags">Добавить теги</option><option value="remove-tags">Убрать теги</option>'
        . '<option value="pin">Закрепить</option><option value="unpin">Открепить</option><option value="trash">В корзину</option></select></label>'
        . '<label>Раздел<select name="category">' . $categoryOptions . '</select></label>'
        . '<label>Тип<select name="type">' . $typeOptions . '</select></label>'
        . '<label>Теги<input name="tags" maxlength="400" placeholder="через запятую"></label>'
        . '<button class="primary-button" type="submit">Применить</button></div>'
        . '<div class="bulk-list">';
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $meta = pageMetaFor($slug);
        $content .= '<label class="bulk-item"><input type="checkbox" name="slugs[]" value="' . h($slug) . '">'
            . '<span><strong>' . h((string) $page['title']) . '</strong><small>' . h((string) $page['category']) . ' · '
            . h(pageTypes()[(string) ($meta['type'] ?? 'article')] ?? 'Статья')
            . (!empty($meta['tags']) ? ' · ' . h(implode(', ', (array) $meta['tags'])) : '') . '</small></span></label>';
    }
    $content .= '</div></form>';
    $content .= '<section class="management-section"><h2>Экспорт и импорт справочника</h2>'
        . '<p class="field-help">ZIP-архив содержит статьи с вложениями, метаданные, общие блоки и перенаправления. Учётные записи, журналы и настройки не включаются.</p>'
        . '<div class="backup-actions"><a class="primary-button" href="?action=export-content">Скачать ZIP справочника</a></div>'
        . '<form method="post" action="?action=import-content" enctype="multipart/form-data" class="stack-form" data-confirm="Импортировать статьи из архива или файлов Markdown? Совпадающие адреса будут заменены (старые версии сохранятся в истории).">' . csrfField()
        . '<label>ZIP-архив справочника или файлы Markdown<input type="file" name="files[]" accept=".zip,.md,.markdown,.txt,application/zip,text/markdown,text/plain" multiple required></label>'
        . '<p class="field-help">Поддерживаются ZIP-архив экспорта справочника, ZIP с файлами <code>.md</code> (папки становятся разделами) и отдельные файлы Markdown. В начале файла можно указать front matter: <code>title</code>, <code>slug</code>, <code>category</code>, <code>type</code>, <code>tags</code>, <code>publish_at</code>, <code>expire_at</code>.</p>'
        . '<button class="secondary-button" type="submit">Импортировать справочник</button></form></section>';
    renderPageShell('Массовые операции', $pages, $user, $content);
}

function exportContentArchive(): string
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Модуль ZIP в PHP не включён.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'help-content-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить архив.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temporary, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        @unlink($temporary);
        throw new RuntimeException('Не удалось создать ZIP-архив.');
    }
    $added = 0;
    try {
        foreach (glob(ARTICLES_DIR . '/*/article.md') ?: [] as $path) {
            $slug = basename(dirname($path));
            if (!validSlug($slug)) {
                continue;
            }
            $directory = dirname($path);
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
                $zip->addFile($file->getPathname(), 'content/articles/' . $slug . '/' . $relative);
                $added++;
            }
        }
        $map = readPageMetaMap();
        $snippets = readSnippets();
        $redirects = readRedirects();
        $zip->addFromString('content/page-meta.json', json_encode(['pages' => $map], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->addFromString('content/snippets.json', json_encode(['snippets' => array_values($snippets)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->addFromString('content/redirects.json', json_encode(['redirects' => $redirects], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->addFromString('content/manifest.json', json_encode(['format' => 'help-content', 'version' => 1, 'created_at' => date('c'), 'articles' => $added], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    } finally {
        $zip->close();
    }
    if ($added === 0) {
        @unlink($temporary);
        throw new RuntimeException('В справочнике нет статей для экспорта.');
    }
    return $temporary;
}

function importContentArchive(string $archive, string $username): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Модуль ZIP в PHP не включён.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Не удалось открыть ZIP-архив справочника.');
    }
    $temp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'help-content-' . bin2hex(random_bytes(6));
    $imported = [];
    $metaImported = [];
    $snippetsImported = [];
    $redirectsImported = [];
    $maxBytes = 500 * 1024 * 1024;
    $total = 0;
    try {
        if ($zip->numFiles > 50000) {
            throw new RuntimeException('В архиве слишком много файлов.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name'])) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (!str_starts_with($name, 'content/')) {
                throw new RuntimeException('Архив не похож на экспорт справочника: лишний путь «' . $name . '».');
            }
            $relative = substr($name, 8);
            if (!backupIsValidRelativePath($relative)) {
                throw new RuntimeException('Недопустимый путь в архиве: ' . $relative);
            }
            $total += (int) ($stat['size'] ?? 0);
            if ($total > $maxBytes) {
                throw new RuntimeException('Архив справочника слишком большой.');
            }
            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $relative);
            }
            $contents = stream_get_contents($stream);
            fclose($stream);
            if ($contents === false) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $relative);
            }
            if ($relative === 'page-meta.json') {
                $decoded = json_decode($contents, true);
                if (is_array($decoded) && is_array($decoded['pages'] ?? null)) {
                    foreach ($decoded['pages'] as $slug => $entry) {
                        if (is_string($slug) && validSlug($slug) && is_array($entry)) {
                            $metaImported[$slug] = $entry;
                        }
                    }
                }
                continue;
            }
            if ($relative === 'snippets.json') {
                $decoded = json_decode($contents, true);
                foreach ((array) ($decoded['snippets'] ?? []) as $snippet) {
                    if (is_array($snippet) && isset($snippet['slug']) && validSlug((string) $snippet['slug'])) {
                        $snippetsImported[(string) $snippet['slug']] = [
                            'slug' => (string) $snippet['slug'],
                            'title' => (string) ($snippet['title'] ?? $snippet['slug']),
                            'content' => (string) ($snippet['content'] ?? ''),
                            'updated_at' => (int) ($snippet['updated_at'] ?? time()),
                            'updated_by' => $username,
                        ];
                    }
                }
                continue;
            }
            if ($relative === 'redirects.json') {
                $decoded = json_decode($contents, true);
                foreach ((array) ($decoded['redirects'] ?? []) as $from => $to) {
                    if (is_string($from) && is_string($to) && validSlug($from) && validSlug($to) && $from !== $to) {
                        $redirectsImported[$from] = $to;
                    }
                }
                continue;
            }
            if (!str_starts_with($relative, 'articles/')) {
                continue;
            }
            $parts = explode('/', $relative);
            if (count($parts) < 3 || !validSlug($parts[1])) {
                throw new RuntimeException('Некорректный путь статьи в архиве: ' . $relative);
            }
            $target = $temp . '/' . $relative;
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                throw new RuntimeException('Не удалось распаковать архив справочника.');
            }
            if (file_put_contents($target, $contents) === false) {
                throw new RuntimeException('Не удалось распаковать архив справочника.');
            }
        }
        foreach (glob($temp . '/articles/*/article.md') ?: [] as $path) {
            $slug = basename(dirname($path));
            if (!validSlug($slug)) {
                continue;
            }
            $existing = is_file(pagePath($slug));
            if ($existing) {
                $old = file_get_contents(pagePath($slug));
                if (is_string($old)) {
                    snapshotPage($slug, $old, $username);
                }
                removeArticleDirectory($slug);
            }
            backupCopyTree(dirname($path), articleDirectory($slug));
            $meta = $metaImported[$slug] ?? [];
            $meta = array_replace(defaultPageMeta(), is_array($meta) ? $meta : [], [
                'type' => normalizePageType((string) ($meta['type'] ?? 'article')),
                'tags' => normalizeTagList((array) ($meta['tags'] ?? [])),
                'updated_at' => time(),
                'updated_by' => $username,
            ]);
            withFileLock(PAGE_META_FILE . '.lock', static function () use ($slug, $meta): void {
                $map = readPageMetaMap();
                $map[$slug] = $meta;
                writePageMetaMap($map);
            });
            $imported[] = $slug;
        }
        if ($imported === []) {
            throw new RuntimeException('В архиве не найдено ни одной статьи.');
        }
        if ($snippetsImported !== []) {
            $snippets = readSnippets();
            foreach ($snippetsImported as $slug => $snippet) {
                $snippets[$slug] = $snippet;
            }
            writeSnippets($snippets);
        }
        if ($redirectsImported !== []) {
            withFileLock(REDIRECTS_FILE . '.lock', static function () use ($redirectsImported): void {
                $redirects = readRedirects();
                foreach ($redirectsImported as $from => $to) {
                    $redirects[$from] = $to;
                }
                writeRedirects($redirects);
            });
        }
        rebuildSearchIndex();
        return ['articles' => $imported, 'meta' => count($metaImported), 'snippets' => count($snippetsImported)];
    } finally {
        $zip->close();
        if (is_dir($temp)) {
            backupRemoveTree($temp);
        }
    }
}

/* --------------------------------------------- Markdown / ZIP bulk import */

function slugFromArticleName(string $name): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    $slug = transliterateRu($base);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    $slug = substr($slug, 0, 60);
    return validSlug($slug) ? $slug : 'article';
}

function uniqueArticleSlug(string $base): string
{
    $slug = substr($base, 0, 56);
    $base = $slug;
    $suffix = 2;
    while (is_file(pagePath($slug))) {
        $slug = $base . '-' . $suffix;
        $suffix++;
    }
    return $slug;
}

/**
 * Parse optional YAML-like front matter (--- key: value ---) at the top of a
 * Markdown file. Returns [meta, markdownBody].
 */
function parseMarkdownFrontMatter(string $markdown, string $fallbackTitle): array
{
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $meta = [];
    if (preg_match('/^---\n(.*?)\n---\n?/s', $markdown, $match) === 1) {
        foreach (explode("\n", $match[1]) as $line) {
            if (preg_match('/^\s*([A-Za-z_]+)\s*:\s*(.*)$/', $line, $pair) !== 1) {
                continue;
            }
            $key = strtolower($pair[1]);
            $value = trim($pair[2]);
            if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }
            if ($key === 'tags') {
                $meta['tags'] = array_values(array_filter(array_map('trim', explode(',', trim($value, '[]')))));
            } elseif (in_array($key, ['title', 'slug', 'category', 'type', 'publish_at', 'expire_at'], true)) {
                $meta[$key] = $value;
            }
        }
        $markdown = ltrim(substr($markdown, strlen($match[0])));
    }
    if (trim($markdown) === '') {
        $markdown = '# ' . $fallbackTitle . "\n";
    }
    if (preg_match('/^\s*#\s+.+/m', $markdown) !== 1) {
        $markdown = '# ' . $fallbackTitle . "\n\n" . ltrim($markdown);
    }
    return [$meta, $markdown];
}

/**
 * Import a single .md file or a ZIP archive of Markdown files. ZIP archives
 * that look like a help-content export are delegated to importContentArchive().
 *
 * @return array{articles: string[], snippets: int, meta: int}
 */
function importMarkdownContent(string $archive, string $originalName, string $username): array
{
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (in_array($extension, ['md', 'markdown', 'txt'], true)) {
        $contents = file_get_contents($archive);
        if ($contents === false) {
            throw new RuntimeException('Не удалось прочитать файл Markdown.');
        }
        $slug = importMarkdownArticle($contents, $originalName, $username);
        rebuildSearchIndex();
        return ['articles' => [$slug], 'snippets' => 0, 'meta' => 0];
    }
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Модуль ZIP в PHP не включён.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Не удалось открыть ZIP-архив.');
    }
    try {
        $isContentArchive = $zip->locateName('content/manifest.json') !== false
            || $zip->locateName('content/articles') !== false;
        if ($isContentArchive) {
            return importContentArchive($archive, $username);
        }
        if ($zip->numFiles > 2000) {
            throw new RuntimeException('В архиве слишком много файлов.');
        }
        $files = [];
        $totalBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name']) || str_ends_with((string) $stat['name'], '/')) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
                throw new RuntimeException('Недопустимый путь в архиве: ' . $name);
            }
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'markdown', 'txt'], true)) {
                continue;
            }
            $totalBytes += (int) ($stat['size'] ?? 0);
            if ($totalBytes > 50 * 1024 * 1024) {
                throw new RuntimeException('Архив Markdown слишком большой (максимум 50 МБ текста).');
            }
            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $name);
            }
            $contents = stream_get_contents($stream);
            fclose($stream);
            if ($contents === false) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $name);
            }
            $files[$name] = $contents;
        }
        if ($files === []) {
            throw new RuntimeException('В архиве не найдено файлов Markdown (.md).');
        }
        $imported = [];
        foreach ($files as $name => $contents) {
            $folder = trim(dirname($name), './');
            $imported[] = importMarkdownArticle($contents, basename($name), $username, $folder !== '.' && $folder !== '' ? basename($folder) : '');
        }
        rebuildSearchIndex();
        return ['articles' => $imported, 'snippets' => 0, 'meta' => 0];
    } finally {
        $zip->close();
    }
}

function importMarkdownArticle(string $contents, string $filename, string $username, string $folderCategory = ''): string
{
    if (strlen($contents) > 1_000_000) {
        throw new RuntimeException('Файл Markdown больше 1 МБ: ' . $filename);
    }
    $fallbackTitle = trim(pathinfo($filename, PATHINFO_FILENAME));
    [$meta, $markdown] = parseMarkdownFrontMatter($contents, $fallbackTitle !== '' ? $fallbackTitle : 'Статья');
    $title = trim((string) ($meta['title'] ?? ''));
    if ($title === '') {
        $title = pageTitle($markdown, $fallbackTitle !== '' ? $fallbackTitle : 'Статья');
    }
    $title = unicodeLength($title) > 120 ? firstCharacters($title, 120) : $title;
    $markdown = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown;
    $markdown = '# ' . $title . "\n\n" . ltrim($markdown);
    $explicitSlug = isset($meta['slug']) && is_string($meta['slug']) && validSlug($meta['slug']) ? $meta['slug'] : '';
    $slug = $explicitSlug !== '' ? $explicitSlug : uniqueArticleSlug(slugFromArticleName($filename));
    if ($explicitSlug !== '' && is_file(pagePath($slug))) {
        $old = file_get_contents(pagePath($slug));
        if (is_string($old)) {
            snapshotPage($slug, $old, $username);
        }
    }
    savePage($slug, $markdown);
    $category = trim((string) ($meta['category'] ?? ''));
    if ($category === '') {
        $category = $folderCategory !== '' ? $folderCategory : 'Общее';
    }
    if (unicodeLength($category) > 60 || preg_match('/[\p{C}]/u', $category) === 1) {
        $category = 'Общее';
    }
    $fields = [
        'category' => $category,
        'type' => normalizePageType((string) ($meta['type'] ?? 'article')),
        'tags' => normalizeTagList((array) ($meta['tags'] ?? [])),
        'publish_at' => normalizePublicationDate((string) ($meta['publish_at'] ?? '')),
        'expire_at' => normalizePublicationDate((string) ($meta['expire_at'] ?? '')),
        'updated_at' => time(),
        'updated_by' => $username,
    ];
    updatePageMeta($slug, $fields);
    return $slug;
}

/* -------------------------------------------------------- External links */

function externalLinksInPages(array $pages): array
{
    $links = [];
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $markdown = (string) @file_get_contents(pagePath($slug));
        if (preg_match_all('~\[[^\]]*\]\((https?://[^)\s]+)\)~iu', $markdown, $matches) > 0) {
            foreach (array_unique($matches[1]) as $url) {
                $links[$url][] = ['slug' => $slug, 'title' => (string) $page['title']];
            }
        }
    }
    $result = [];
    foreach ($links as $url => $sources) {
        $result[] = ['url' => $url, 'sources' => $sources];
    }
    usort($result, static fn(array $a, array $b): int => strcmp($a['url'], $b['url']));
    return $result;
}

function httpProbeUrl(string $url): array
{
    if (!remoteUrlIsPublic($url)) {
        return ['ok' => false, 'status' => 0, 'note' => 'Локальный или служебный адрес не проверяется'];
    }
    $userAgent = 'HelpKnowledgeBaseLinkChecker/1.0';
    if (function_exists('curl_init')) {
        $run = static function (string $target, bool $head) use ($userAgent): array {
            $curl = curl_init($target);
            if ($curl === false) {
                return ['status' => 0, 'error' => 'curl', 'redirect' => ''];
            }
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 7,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_NOBODY => $head,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $redirect = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            $error = $ok === false ? curl_error($curl) : '';
            unset($curl);
            return ['status' => $status, 'error' => $error, 'redirect' => $redirect];
        };
        $target = $url;
        $probe = ['status' => 0, 'error' => '', 'redirect' => ''];
        for ($hop = 0; $hop <= 4; $hop++) {
            if (!remoteUrlIsPublic($target)) {
                return ['ok' => false, 'status' => 0, 'note' => 'Локальный или служебный адрес не проверяется'];
            }
            $probe = $run($target, true);
            if ($probe['status'] === 0 || in_array($probe['status'], [400, 403, 405, 501], true)) {
                $probe = $run($target, false);
            }
            if ($probe['status'] < 300 || $probe['status'] >= 400 || $probe['redirect'] === '') {
                break;
            }
            $target = $probe['redirect'];
        }
        $status = (int) $probe['status'];
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'note' => $status > 0 ? 'HTTP ' . $status : (string) $probe['error']];
    }
    $context = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 6, 'follow_location' => 0, 'user_agent' => $userAgent]]);
    $headers = @get_headers($url, true, $context);
    $status = 0;
    if (is_array($headers) && isset($headers[0]) && preg_match('/\s(\d{3})\s/', (string) $headers[0], $m) === 1) {
        $status = (int) $m[1];
    }
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'note' => $status > 0 ? 'HTTP ' . $status : 'Нет ответа'];
}

function checkExternalLinks(array $pages): array
{
    $results = [];
    foreach (externalLinksInPages($pages) as $link) {
        $probe = httpProbeUrl($link['url']);
        $results[] = [
            'url' => $link['url'],
            'sources' => $link['sources'],
            'status' => $probe['status'],
            'ok' => $probe['ok'],
            'note' => $probe['note'],
        ];
    }
    try {
        writeJsonAtomic(LINK_CHECK_FILE, ['checked_at' => time(), 'results' => $results]);
    } catch (Throwable $error) {
        error_log('Help external link check save failed: ' . $error->getMessage());
    }
    return $results;
}

function readExternalLinkResults(): array
{
    if (!is_file(LINK_CHECK_FILE)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents(LINK_CHECK_FILE), true);
    return is_array($decoded) && is_array($decoded['results'] ?? null) ? $decoded : [];
}

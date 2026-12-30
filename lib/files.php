<?php
declare(strict_types=1);

// Attachments, uploads, editor form, backups of history and presentation conversion.

function iconSetDirectory(string $id): string
{
    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
        throw new RuntimeException('Некорректный набор значков.');
    }
    return ICONS_DIR . '/' . $id;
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
            removeImageThumbnails($path);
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
    $typeValue = normalizePageType((string) ($meta['type'] ?? 'article'));
    $typeOptions = '';
    foreach (pageTypes() as $typeKey => $typeLabel) {
        $typeOptions .= '<option value="' . h($typeKey) . '"' . ($typeKey === $typeValue ? ' selected' : '') . '>' . h($typeLabel) . '</option>';
    }
    $tagsValue = implode(', ', array_map('strval', (array) ($meta['tags'] ?? [])));
    $snippetList = readSnippets();
    $snippetHelp = $snippetList !== []
        ? 'Общие блоки: ' . implode(', ', array_map(static fn(array $item): string => '{{snippet:' . $item['slug'] . '}}', array_slice(array_values($snippetList), 0, 8)))
        : 'Общие блоки создаются администратором в разделе «Общие блоки».';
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
        . '<script type="application/json" data-editor-baseline' . nonceAttribute() . '>' . $baselineJson . '</script>'
        . (string) '<input type="hidden" name="origin_slug" value="' . h($slug) . '"><input type="hidden" name="is_new" value="' . ($isNew ? '1' : '0') . '">'
        . '<input type="hidden" name="base_version" value="' . h($baseVersion) . '">'
        . '<input type="hidden" name="base_content" value="' . h((string) ($baseline['content'] ?? '')) . '">'
        . '<div class="editor-meta-row">'
        . '<label>Название статьи<input name="title" value="' . h($title) . '" required maxlength="120"></label>'
        . '<label>Раздел<input name="category" list="editor-categories" value="' . h((string) $meta['category']) . '" maxlength="60" placeholder="Например, Рабочее место"><datalist id="editor-categories">' . $categoryOptions . '</datalist></label>'
        . '</div>'
        . '<div class="editor-meta-row">'
        . '<label>Адрес статьи<input name="slug" value="' . h($slugValue) . '" required pattern="[a-z0-9][a-z0-9\-]{0,62}" maxlength="63" placeholder="naprimer-instruktsiya">'
        . '<span class="field-help">При изменении адреса внутренние ссылки обновятся автоматически, а старые адреса будут перенаправляться на новый.</span></label>'
        . '<label>Ширина статьи<select name="width">' . $widthOptions . '</select></label>'
        . '</div>'
        . '<div class="editor-meta-row">'
        . '<label>Тип материала<select name="type">' . $typeOptions . '</select></label>'
        . '<label>Теги<input name="tags" value="' . h($tagsValue) . '" maxlength="400" placeholder="например: почта, доступ, новичкам">'
        . '<span class="field-help">Через запятую, до 12 тегов. По тегам работают фильтры и связанные статьи.</span></label>'
        . '</div>'
        . '<div class="editor-meta-row publication-meta-row">'
        . '<label>Опубликовать с<input type="datetime-local" name="publish_at" value="' . h((string) ($meta['publish_at'] ?? '')) . '">'
        . '<span class="field-help">Необязательно. До указанного времени статья будет скрыта от читателей и видна только редакторам.</span></label>'
        . '<label>Снять с публикации<input type="datetime-local" name="expire_at" value="' . h((string) ($meta['expire_at'] ?? '')) . '">'
        . '<span class="field-help">Необязательно. После указанного времени статья автоматически скроется из публичного списка.</span></label>'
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
        . '<label>Текст статьи<textarea name="content" id="editor-content" rows="18" required spellcheck="false">' . h($body) . '</textarea>'
        . '<span class="field-help">' . h($snippetHelp) . '</span></label>'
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
            ? '<button class="danger-button delete-page-button" type="submit" formaction="?action=delete-page" formnovalidate data-confirm="Переместить статью «' . h($title) . '» в корзину? Её можно будет восстановить из корзины или истории версий.">В корзину</button>'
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
        'type' => normalizePageType(trim((string) ($_POST['type'] ?? 'article'))),
        'tags' => implode(', ', normalizeTagList((string) ($_POST['tags'] ?? ''))),
        'publish_at' => normalizePublicationDate((string) ($_POST['publish_at'] ?? '')),
        'expire_at' => normalizePublicationDate((string) ($_POST['expire_at'] ?? '')),
        'base_content' => (string) ($_POST['base_content'] ?? ''),
    ];
}

function conflictHiddenFields(string $slug, string $originSlug, array $fields): string
{
    $html = '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<input type="hidden" name="origin_slug" value="' . h($originSlug) . '">'
        . '<input type="hidden" name="is_new" value="0">';
    foreach (['title', 'content', 'category', 'pinned', 'width', 'review_due', 'mark_reviewed', 'type', 'tags', 'publish_at', 'expire_at', 'base_content'] as $name) {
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

function generateImageThumbnail(string $source, string $target, int $maxWidth = 640): bool
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp') || !function_exists('imagescale')) {
        return false;
    }
    if (is_file($target) && (int) @filemtime($target) >= (int) @filemtime($source)) {
        return true;
    }
    $binary = @file_get_contents($source);
    if ($binary === false || $binary === '') {
        return false;
    }
    $image = @imagecreatefromstring($binary);
    if ($image === false) {
        return false;
    }
    $width = imagesx($image);
    if ($width > $maxWidth) {
        $resized = @imagescale($image, $maxWidth, -1, IMG_BICUBIC);
        if ($resized !== false) {
            unset($image);
            $image = $resized;
        }
    }
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $temporary = $target . '.tmp-' . bin2hex(random_bytes(4));
    $ok = @imagewebp($image, $temporary, 78);
    unset($image);
    if (!$ok || !is_file($temporary) || !@rename($temporary, $target)) {
        @unlink($temporary);
        return false;
    }
    @chmod($target, 0640);
    return true;
}

function removeImageThumbnails(string $path): void
{
    foreach (glob($path . '.thumb.*') ?: [] as $thumb) {
        @unlink($thumb);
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


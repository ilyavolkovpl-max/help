<?php
declare(strict_types=1);

// Articles, search text and Markdown rendering.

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
            'searchText' => plainSearchText(expandSnippets($markdown)),
            'category' => (string) $meta['category'],
            'pinned' => (bool) $meta['pinned'],
            'width' => (string) ($meta['width'] ?? ''),
            'type' => normalizePageType((string) ($meta['type'] ?? 'article')),
            'tags' => normalizeTagList((array) ($meta['tags'] ?? [])),
            'updated_at' => (int) $meta['updated_at'],
            'updated_by' => (string) $meta['updated_by'],
            'publish_at' => (string) ($meta['publish_at'] ?? ''),
            'expire_at' => (string) ($meta['expire_at'] ?? ''),
            'publication' => pagePublicationState($meta),
        ];
    }
    usort($pages, static fn(array $a, array $b): int => strcasecmp($a['title'], $b['title']));
    return $pages;
}

/**
 * Pages visible to a reader. Scheduled and expired articles are hidden from
 * the public catalogue but remain available to signed-in editors.
 */
function getVisiblePages(?array $user = null): array
{
    $pages = getPages();
    if ($user !== null) {
        return $pages;
    }
    return array_values(array_filter($pages, static fn(array $page): bool => ($page['publication'] ?? 'published') === 'published'));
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
    $currentTags = array_map('lowerText', (array) ($bySlug[$slug]['tags'] ?? []));
    foreach ($pages as $page) {
        if ($page['slug'] === $slug) {
            continue;
        }
        $currentCategory = $bySlug[$slug]['category'] ?? 'Общее';
        if (($page['category'] ?? 'Общее') === $currentCategory) {
            $scores[$page['slug']] = ($scores[$page['slug']] ?? 0) + 1;
        }
        $sharedTags = array_intersect($currentTags, array_map('lowerText', (array) ($page['tags'] ?? [])));
        if ($sharedTags !== []) {
            $scores[$page['slug']] = ($scores[$page['slug']] ?? 0) + 4 * count($sharedTags);
        }
        if (($page['type'] ?? 'article') === ($bySlug[$slug]['type'] ?? 'article')) {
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
        $thumbUrl = str_starts_with($url, '?action=file&') ? $url . '&thumb=1' : $url;
        return $protect('<figure class="article-image-figure" data-scale="' . $scale . '">'
            . '<img class="article-image" src="' . h($thumbUrl) . '" data-full="' . h($url) . '" alt="' . $label . '" loading="lazy" decoding="async" tabindex="0" data-lightbox>'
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

function transliterateRu(string $text): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh',
        'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o',
        'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts',
        'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    return strtr(lowerText($text), $map);
}

function headingId(string $text, int $number, array $used = []): string
{
    $plain = strip_tags(inlineMarkdown($text));
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', transliterateRu($plain)) ?? '', '-');
    if ($slug === '') {
        $slug = 'section-' . $number;
    }
    $base = $slug;
    $suffix = 2;
    while (in_array($slug, $used, true)) {
        $slug = $base . '-' . $suffix;
        $suffix++;
    }
    return $slug;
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

function renderMarkdown(string $markdown, array &$headings): string
{
    if (function_exists('expandSnippets')) {
        $markdown = expandSnippets($markdown);
    }
    $lines = preg_split('/\R/u', $markdown) ?: [];
    $output = [];
    $paragraph = [];
    $listItems = [];
    $listType = '';
    $inCode = false;
    $codeLines = [];
    $headingNumber = 0;
    $usedHeadingIds = [];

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
            $id = headingId($matches[2], $headingNumber, $usedHeadingIds);
            $usedHeadingIds[] = $id;
            $output[] = '<h' . $level . ' id="' . h($id) . '">' . $label
                . '<a class="heading-anchor" href="#' . h($id) . '" aria-label="Ссылка на раздел «' . h(strip_tags($label)) . '»">#</a></h' . $level . '>';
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


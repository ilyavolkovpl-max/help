<?php
declare(strict_types=1);

/**
 * Check or synchronise the standalone demo page docs/index.html with the
 * demo articles stored in data/articles.
 *
 * Usage:
 *   php tools/sync-docs.php            # check only (exit 1 on mismatch)
 *   php tools/sync-docs.php --write    # regenerate the articles block
 */
date_default_timezone_set('Asia/Yekaterinburg');

$root = dirname(__DIR__);
$docsPath = $root . '/docs/index.html';
$articlesDir = $root . '/data/articles';
$metaPath = $root . '/data/page-meta.json';
$settingsPath = $root . '/data/settings.json';

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    fwrite(STDOUT, "Использование: php tools/sync-docs.php [--write]\n");
    exit(0);
}
$write = in_array('--write', $args, true) || in_array('--sync', $args, true);

if (!is_file($docsPath)) {
    fwrite(STDERR, "Не найден файл docs/index.html\n");
    exit(1);
}

$meta = [];
if (is_file($metaPath)) {
    $decodedMeta = json_decode((string) file_get_contents($metaPath), true);
    if (is_array($decodedMeta) && is_array($decodedMeta['pages'] ?? null)) {
        $meta = $decodedMeta['pages'];
    }
}

/**
 * Read all demo articles as an ordered list.
 */
function docsLoadArticles(string $articlesDir, array $meta): array
{
    $articles = [];
    foreach (scandir($articlesDir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $dir = $articlesDir . '/' . $entry;
        $file = $dir . '/article.md';
        if (!is_dir($dir) || !is_file($file) || preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $entry) !== 1) {
            continue;
        }
        $source = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($file));
        $title = $entry;
        $body = $source;
        if (preg_match('/^\s*#\s+(.+?)\s*$/m', $source, $match, PREG_OFFSET_CAPTURE) === 1) {
            $title = trim($match[1][0]);
            $body = ltrim(substr($source, $match[0][1] + strlen($match[0][0])));
        }
        $pageMeta = is_array($meta[$entry] ?? null) ? $meta[$entry] : [];
        $category = trim((string) ($pageMeta['category'] ?? ''));
        $updatedAt = (int) ($pageMeta['updated_at'] ?? filemtime($file) ?: time());
        $type = (string) ($pageMeta['type'] ?? 'article');
        if (!in_array($type, ['article', 'instruction', 'faq', 'checklist', 'policy'], true)) {
            $type = 'article';
        }
        $tags = [];
        foreach ((array) ($pageMeta['tags'] ?? []) as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $tag = docsLower(trim($tag));
            $tag = ltrim($tag, '#');
            if ($tag !== '' && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }
        $articles[] = [
            'slug' => $entry,
            'title' => $title,
            'category' => $category !== '' ? $category : 'Общее',
            'type' => $type,
            'tags' => $tags,
            'pinned' => !empty($pageMeta['pinned']),
            'updated' => date('d.m.Y', $updatedAt > 0 ? $updatedAt : time()),
            'html' => docsMarkdownToHtml($body),
        ];
    }
    usort($articles, static fn(array $a, array $b): int => strcmp($a['slug'], $b['slug']));
    return $articles;
}

function docsLower(string $text): string
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($text, 'UTF-8');
    }
    return strtr($text, [
        'А' => 'а', 'Б' => 'б', 'В' => 'в', 'Г' => 'г', 'Д' => 'д', 'Е' => 'е', 'Ё' => 'ё', 'Ж' => 'ж',
        'З' => 'з', 'И' => 'и', 'Й' => 'й', 'К' => 'к', 'Л' => 'л', 'М' => 'м', 'Н' => 'н', 'О' => 'о',
        'П' => 'п', 'Р' => 'р', 'С' => 'с', 'Т' => 'т', 'У' => 'у', 'Ф' => 'ф', 'Х' => 'х', 'Ц' => 'ц',
        'Ч' => 'ч', 'Ш' => 'ш', 'Щ' => 'щ', 'Ъ' => 'ъ', 'Ы' => 'ы', 'Ь' => 'ь', 'Э' => 'э', 'Ю' => 'ю', 'Я' => 'я',
        'A' => 'a', 'B' => 'b', 'C' => 'c', 'D' => 'd', 'E' => 'e', 'F' => 'f', 'G' => 'g', 'H' => 'h',
        'I' => 'i', 'J' => 'j', 'K' => 'k', 'L' => 'l', 'M' => 'm', 'N' => 'n', 'O' => 'o', 'P' => 'p',
        'Q' => 'q', 'R' => 'r', 'S' => 's', 'T' => 't', 'U' => 'u', 'V' => 'v', 'W' => 'w', 'X' => 'x',
        'Y' => 'y', 'Z' => 'z',
    ]);
}

function docsNormalizeText(string $html): string
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = docsLower($text);
    preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);
    return implode(' ', $matches[0] ?? []);
}

function docsInline(string $text): string
{
    $tokens = [];
    $store = static function (string $html) use (&$tokens): string {
        $key = "\x02" . count($tokens) . "\x03";
        $tokens[$key] = $html;
        return $key;
    };
    $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use ($store): string {
        return $store('<code>' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</code>');
    }, $text) ?? $text;
    $text = preg_replace_callback('/\[\[([a-z0-9-]+)(?:\|([^\]]+))?\]\]/', static function (array $m) use ($store): string {
        $label = $m[2] ?? $m[1];
        return $store('<a href="#" data-goto="' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>');
    }, $text) ?? $text;
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m) use ($store): string {
        $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $label = htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $target = in_array($scheme, ['http', 'https'], true) ? ' target="_blank" rel="noopener noreferrer"' : '';
        return $store('<a href="' . $safeUrl . '"' . $target . '>' . $label . '</a>');
    }, $text) ?? $text;
    $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $text = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $text) ?? $text;
    return strtr($text, $tokens);
}

function docsTransliterate(string $text): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh',
        'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o',
        'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts',
        'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    return strtr(docsLower($text), $map);
}

function docsHeadingId(string $text, array &$used): string
{
    $plain = strip_tags(docsInline($text));
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', docsTransliterate($plain)) ?? '', '-');
    if ($slug === '') {
        $slug = 'section';
    }
    $base = $slug;
    $suffix = 2;
    while (in_array($slug, $used, true)) {
        $slug = $base . '-' . $suffix;
        $suffix++;
    }
    $used[] = $slug;
    return $slug;
}

function docsMarkdownToHtml(string $markdown): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($markdown)));
    $html = '';
    $usedIds = [];
    $paragraph = [];
    $listType = '';
    $listItems = [];
    $tableRows = [];
    $inCode = false;
    $codeLines = [];

    $flushParagraph = static function () use (&$paragraph, &$html): void {
        if ($paragraph !== []) {
            $html .= '<p>' . docsInline(implode(' ', $paragraph)) . '</p>';
            $paragraph = [];
        }
    };
    $flushList = static function () use (&$listType, &$listItems, &$html): void {
        if ($listType !== '' && $listItems !== []) {
            $html .= '<' . $listType . '>';
            foreach ($listItems as $item) {
                $html .= '<li>' . docsInline($item) . '</li>';
            }
            $html .= '</' . $listType . '>';
        }
        $listType = '';
        $listItems = [];
    };
    $flushTable = static function () use (&$tableRows, &$html): void {
        if ($tableRows !== []) {
            $header = array_shift($tableRows);
            $html .= '<div class="table-wrap"><table><thead><tr>';
            foreach ($header as $cell) {
                $html .= '<th>' . docsInline($cell) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($tableRows as $row) {
                $html .= '<tr>';
                foreach ($row as $cell) {
                    $html .= '<td>' . docsInline($cell) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div>';
        }
        $tableRows = [];
    };

    $count = count($lines);
    for ($i = 0; $i < $count; $i++) {
        $line = rtrim($lines[$i]);
        if ($inCode) {
            if (str_starts_with(trim($line), '```')) {
                $html .= '<pre><code>' . htmlspecialchars(implode("\n", $codeLines), ENT_QUOTES, 'UTF-8') . '</code></pre>';
                $codeLines = [];
                $inCode = false;
            } else {
                $codeLines[] = $line;
            }
            continue;
        }
        if (str_starts_with(trim($line), '```')) {
            $flushParagraph();
            $flushList();
            $flushTable();
            $inCode = true;
            continue;
        }
        if (trim($line) === '') {
            $flushParagraph();
            $flushList();
            $flushTable();
            continue;
        }
        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/u', $line, $match) === 1) {
            $flushParagraph();
            $flushList();
            $flushTable();
            $level = max(2, strlen($match[1]));
            $id = docsHeadingId($match[2], $usedIds);
            $html .= '<h' . $level . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">'
                . docsInline($match[2]) . '</h' . $level . '>';
            continue;
        }
        if (preg_match('/^\s*[-*]\s+(.+)$/u', $line, $match) === 1) {
            $flushParagraph();
            $flushTable();
            if ($listType !== 'ul') {
                $flushList();
                $listType = 'ul';
            }
            $listItems[] = $match[1];
            continue;
        }
        if (preg_match('/^\s*\d+[.)]\s+(.+)$/u', $line, $match) === 1) {
            $flushParagraph();
            $flushTable();
            if ($listType !== 'ol') {
                $flushList();
                $listType = 'ol';
            }
            $listItems[] = $match[1];
            continue;
        }
        if (str_contains($line, '|') && isset($lines[$i + 1]) && preg_match('/^\s*\|?[\s:|-]+\|[\s:|-]*$/', $lines[$i + 1]) === 1) {
            $flushParagraph();
            $flushList();
            $flushTable();
            $parseRow = static function (string $row): array {
                $row = trim($row);
                $row = trim($row, '|');
                return array_map('trim', explode('|', $row));
            };
            $tableRows[] = $parseRow($line);
            $i++;
            continue;
        }
        if ($tableRows !== [] && str_contains($line, '|')) {
            $tableRows[] = array_map('trim', explode('|', trim(trim($line), '|')));
            continue;
        }
        if (preg_match('/^\s*>\s?(.*)$/u', $line, $match) === 1) {
            $flushParagraph();
            $flushList();
            $flushTable();
            $quote = [$match[1]];
            while (isset($lines[$i + 1]) && preg_match('/^\s*>\s?(.*)$/u', $lines[$i + 1], $next) === 1) {
                $quote[] = $next[1];
                $i++;
            }
            $html .= '<blockquote><p>' . docsInline(implode(' ', $quote)) . '</p></blockquote>';
            continue;
        }
        $flushList();
        $flushTable();
        $paragraph[] = trim($line);
    }
    if ($inCode) {
        $html .= '<pre><code>' . htmlspecialchars(implode("\n", $codeLines), ENT_QUOTES, 'UTF-8') . '</code></pre>';
    }
    $flushParagraph();
    $flushList();
    $flushTable();
    return $html;
}

/**
 * Parse the articles JavaScript block from docs/index.html.
 */
function docsParseExisting(string $block): array
{
    $articles = [];
    if (preg_match_all('/\{\s*slug:\s*\'([^\']+)\'[\s\S]*?\n    \}/', $block, $matches) > 0) {
        foreach ($matches[0] as $chunk) {
            if (preg_match('/slug:\s*\'([^\']+)\'/', $chunk, $m) !== 1) {
                continue;
            }
            $slug = $m[1];
            $field = static function (string $name) use ($chunk): string {
                if (preg_match('/' . $name . ':\s*\'((?:\\\\\'|[^\'])*)\'/', $chunk, $m) !== 1) {
                    return '';
                }
                return preg_replace('/\\\\(.)/', '$1', $m[1]) ?? $m[1];
            };
            $number = static function (string $name) use ($chunk): int {
                return preg_match('/' . $name . ':\s*(\d+)/', $chunk, $m) === 1 ? (int) $m[1] : 0;
            };
            $html = '';
            if (preg_match('/html:\s*\[([\s\S]*?)\]\.join\(\'\'\)/', $chunk, $htmlChunk) === 1) {
                preg_match_all('/^\s*\'((?:\\\\\'|[^\'])*)\',?\s*$/m', $htmlChunk[1], $htmlLines);
                foreach ($htmlLines[1] as $line) {
                    $html .= preg_replace('/\\\\(.)/', '$1', $line) ?? $line;
                }
            }
            $type = $field('type');
            $tags = [];
            if (preg_match('/tags:\s*\[([^\]]*)\]/', $chunk, $tagsMatch) === 1) {
                preg_match_all('/\'((?:\\\\\'|[^\'])*)\'/', $tagsMatch[1], $tagItems);
                foreach ($tagItems[1] as $tagItem) {
                    $tags[] = preg_replace('/\\\\(.)/', '$1', $tagItem) ?? $tagItem;
                }
            }
            $articles[$slug] = [
                'slug' => $slug,
                'title' => $field('title'),
                'category' => $field('category'),
                'type' => $type !== '' ? $type : 'article',
                'tags' => $tags,
                'pinned' => str_contains($chunk, 'pinned: true'),
                'updated' => $field('updated'),
                'helpful' => $number('helpful'),
                'unhelpful' => $number('unhelpful'),
                'html' => $html,
            ];
        }
    }
    return $articles;
}

function docsJsSingle(string $value): string
{
    return "'" . str_replace(['\\', "'", "\r", "\n"], ['\\\\', "\\'", '', ''], $value) . "'";
}

$articles = docsLoadArticles($articlesDir, $meta);
$docsHtml = (string) file_get_contents($docsPath);
$startMarker = '  var articles = [';
$endMarker = "\n  ];";
$start = strpos($docsHtml, $startMarker);
if ($start === false) {
    fwrite(STDERR, "В docs/index.html не найден блок var articles.\n");
    exit(1);
}
$end = strpos($docsHtml, $endMarker, $start);
if ($end === false) {
    fwrite(STDERR, "В docs/index.html не найден конец блока var articles.\n");
    exit(1);
}
$block = substr($docsHtml, $start, $end + strlen($endMarker) - $start);
$existing = docsParseExisting($block);
$current = [];
foreach ($articles as $article) {
    $current[$article['slug']] = $article;
}

if ($write) {
    $settings = [];
    if (is_file($settingsPath)) {
        $decodedSettings = json_decode((string) file_get_contents($settingsPath), true);
        if (is_array($decodedSettings)) {
            $settings = $decodedSettings;
        }
    }
    $order = [];
    foreach ((array) ($settings['category_order'] ?? []) as $category) {
        if (is_string($category) && !in_array($category, $order, true)) {
            $order[] = $category;
        }
    }
    foreach ($current as $article) {
        if (!in_array($article['category'], $order, true)) {
            $order[] = $article['category'];
        }
    }
    foreach (array_keys($existing) as $slug) {
        if (!isset($current[$slug])) {
            continue;
        }
    }
    $orderedSlugs = [];
    foreach (array_keys($existing) as $slug) {
        if (isset($current[$slug])) {
            $orderedSlugs[] = $slug;
        }
    }
    foreach (array_keys($current) as $slug) {
        if (!in_array($slug, $orderedSlugs, true)) {
            $orderedSlugs[] = $slug;
        }
    }
    $categoriesLine = '  var categories = [' . implode(', ', array_map('docsJsSingle', $order)) . '];';
    $docsHtml = preg_replace('/^  var categories = \[.*\];$/m', $categoriesLine, $docsHtml, 1) ?? $docsHtml;
    $lines = ['  var articles = ['];
    foreach ($orderedSlugs as $index => $slug) {
        $article = $current[$slug];
        $old = $existing[$slug] ?? [];
        $helpful = (int) ($old['helpful'] ?? 0);
        $unhelpful = (int) ($old['unhelpful'] ?? 0);
        $lines[] = '    {';
        $lines[] = '      slug: ' . docsJsSingle($article['slug']) . ',';
        $lines[] = '      title: ' . docsJsSingle($article['title']) . ',';
        $lines[] = '      category: ' . docsJsSingle($article['category']) . ',';
        $lines[] = '      type: ' . docsJsSingle($article['type']) . ',';
        $lines[] = '      tags: [' . implode(', ', array_map('docsJsSingle', $article['tags'])) . '],';
        $lines[] = '      pinned: ' . ($article['pinned'] ? 'true' : 'false') . ',';
        $lines[] = '      updated: ' . docsJsSingle($article['updated']) . ',';
        $lines[] = '      helpful: ' . $helpful . ',';
        $lines[] = '      unhelpful: ' . $unhelpful . ',';
        $lines[] = '      html: [';
        preg_match_all('/<(p|h[1-6]|ul|ol|blockquote|pre|div)\b[^>]*>.*?<\/\1>/us', $article['html'], $chunks);
        $htmlChunks = $chunks[0] ?? [];
        if ($htmlChunks === [] && $article['html'] !== '') {
            $htmlChunks = [$article['html']];
        }
        $htmlChunks[] = '';
        $totalChunks = count($htmlChunks);
        foreach ($htmlChunks as $chunkIndex => $chunk) {
            if ($chunkIndex === $totalChunks - 1) {
                $lines[] = "      ].join('')";
            } else {
                $comma = $chunkIndex < $totalChunks - 2 ? ',' : '';
                $lines[] = '        ' . docsJsSingle($chunk) . $comma;
            }
        }
        $lines[] = '    }' . ($index < count($orderedSlugs) - 1 ? ',' : '');
    }
    $lines[] = '  ];';
    $newBlock = implode("\n", $lines);
    $updated = substr($docsHtml, 0, $start) . $newBlock . substr($docsHtml, $end + strlen($endMarker));
    if ($updated !== (string) file_get_contents($docsPath)) {
        file_put_contents($docsPath, $updated);
        fwrite(STDOUT, "docs/index.html обновлён: статей " . count($orderedSlugs) . ".\n");
    } else {
        fwrite(STDOUT, "docs/index.html уже соответствует data/articles.\n");
    }
    exit(0);
}

$errors = [];
$currentSlugs = array_keys($current);
$existingSlugs = array_keys($existing);
foreach (array_diff($currentSlugs, $existingSlugs) as $slug) {
    $errors[] = "В docs/index.html нет статьи «{$slug}» из data/articles.";
}
foreach (array_diff($existingSlugs, $currentSlugs) as $slug) {
    $errors[] = "В docs/index.html есть лишняя статья «{$slug}», которой нет в data/articles.";
}
foreach (array_intersect($currentSlugs, $existingSlugs) as $slug) {
    $data = $current[$slug];
    $doc = $existing[$slug];
    foreach (['title', 'category', 'updated', 'type'] as $field) {
        if ($data[$field] !== $doc[$field]) {
            $errors[] = "Статья «{$slug}»: поле {$field} отличается (data: {$data[$field]}, docs: {$doc[$field]}).";
        }
    }
    if ($data['tags'] !== $doc['tags']) {
        $errors[] = "Статья «{$slug}»: теги отличаются (data: " . implode(', ', $data['tags']) . ', docs: ' . implode(', ', $doc['tags']) . ').';
    }
    if ($data['pinned'] !== $doc['pinned']) {
        $errors[] = "Статья «{$slug}»: флаг pinned отличается.";
    }
    if (docsNormalizeText($data['html']) !== docsNormalizeText($doc['html'])) {
        $errors[] = "Статья «{$slug}»: текст статьи в docs/index.html отличается от data/articles.";
    }
}
if ($errors === []) {
    fwrite(STDOUT, 'Соответствие проверено: статей ' . count($currentSlugs) . ", расхождений нет.\n");
    exit(0);
}
foreach ($errors as $error) {
    fwrite(STDOUT, '- ' . $error . "\n");
}
fwrite(STDOUT, "Найдено расхождений: " . count($errors) . ". Запустите php tools/sync-docs.php --write\n");
exit(1);

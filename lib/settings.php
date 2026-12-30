<?php
declare(strict_types=1);

// Site links, appearance, sections and settings storage.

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
        'default_theme' => 'auto',
        'fonts' => defaultFontSettings(),
        'category_order' => [],
        'audit_store_ip' => false,
        'audit_retention_days' => 180,
        'backup_keep' => 5,
        'backup_encrypt' => false,
        'trash_keep_days' => 30,
        'webhook_url' => '',
        'webhook_secret' => '',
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
    if (isset($stored['default_theme']) && is_string($stored['default_theme']) && in_array($stored['default_theme'], ['light', 'dark', 'auto'], true)) {
        $settings['default_theme'] = $stored['default_theme'];
    }
    if (array_key_exists('audit_store_ip', $stored)) {
        $settings['audit_store_ip'] = (bool) $stored['audit_store_ip'];
    }
    if (isset($stored['audit_retention_days']) && is_numeric($stored['audit_retention_days'])) {
        $settings['audit_retention_days'] = max(0, min(3650, (int) $stored['audit_retention_days']));
    }
    if (isset($stored['backup_keep']) && is_numeric($stored['backup_keep'])) {
        $settings['backup_keep'] = max(1, min(50, (int) $stored['backup_keep']));
    }
    if (array_key_exists('backup_encrypt', $stored)) {
        $settings['backup_encrypt'] = (bool) $stored['backup_encrypt'];
    }
    if (isset($stored['trash_keep_days']) && is_numeric($stored['trash_keep_days'])) {
        $settings['trash_keep_days'] = max(0, min(3650, (int) $stored['trash_keep_days']));
    }
    if (isset($stored['webhook_url']) && is_string($stored['webhook_url'])) {
        $url = trim($stored['webhook_url']);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $settings['webhook_url'] = $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true)
            ? $url : '';
    }
    if (isset($stored['webhook_secret']) && is_string($stored['webhook_secret'])) {
        $settings['webhook_secret'] = unicodeLength($stored['webhook_secret']) <= 200 ? $stored['webhook_secret'] : '';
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


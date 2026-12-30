<?php
declare(strict_types=1);

// Search index, reports, webhooks, backup policy helpers, schema migrations and integrity checks.

/* --------------------------------------------------------- Search index */

function searchChars(string $value): array
{
    if (function_exists('mb_str_split')) {
        return mb_str_split($value, 1, 'UTF-8');
    }
    preg_match_all('/./us', $value, $matches);
    return $matches[0] ?? [];
}

function searchLevenshtein(string $left, string $right, int $max = 2): int
{
    $a = searchChars($left);
    $b = searchChars($right);
    $n = count($a);
    $m = count($b);
    if (abs($n - $m) > $max) {
        return $max + 1;
    }
    $previous = range(0, $m);
    for ($i = 1; $i <= $n; $i++) {
        $current = [$i];
        $rowMin = $i;
        for ($j = 1; $j <= $m; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $value = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);
            $current[$j] = $value;
            if ($value < $rowMin) {
                $rowMin = $value;
            }
        }
        if ($rowMin > $max) {
            return $max + 1;
        }
        $previous = $current;
    }
    return $previous[$m];
}

function rebuildSearchIndex(?array $pages = null): void
{
    $pages ??= getPages();
    $entries = [];
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $markdown = (string) @file_get_contents(pagePath($slug));
        $body = plainSearchText(expandSnippets(pageBodyFromMarkdown($markdown)));
        $meta = pageMetaFor($slug);
        $entry = [
            'slug' => $slug,
            'title' => (string) $page['title'],
            'category' => (string) $page['category'],
            'type' => normalizePageType((string) ($meta['type'] ?? 'article')),
            'tags' => normalizeTagList((array) ($meta['tags'] ?? [])),
            'updated_at' => (int) ($page['updated_at'] ?? 0),
            'body' => $body,
            'stems' => searchStems($page['title'] . ' ' . $body . ' ' . $page['category'] . ' ' . implode(' ', (array) ($meta['tags'] ?? []))),
        ];
        $entries[] = $entry;
    }
    try {
        withFileLock(SEARCH_INDEX_FILE . '.lock', static function () use ($entries): void {
            writeJsonAtomic(SEARCH_INDEX_FILE, ['version' => 1, 'built_at' => time(), 'pages' => $entries]);
        });
    } catch (Throwable $error) {
        error_log('Help search index rebuild failed: ' . $error->getMessage());
    }
}

function readSearchIndex(): array
{
    if (is_file(SEARCH_INDEX_FILE)) {
        $decoded = json_decode((string) @file_get_contents(SEARCH_INDEX_FILE), true);
        if (is_array($decoded) && is_array($decoded['pages'] ?? null)) {
            return $decoded['pages'];
        }
    }
    rebuildSearchIndex();
    $decoded = is_file(SEARCH_INDEX_FILE) ? json_decode((string) @file_get_contents(SEARCH_INDEX_FILE), true) : null;
    return is_array($decoded) && is_array($decoded['pages'] ?? null) ? $decoded['pages'] : [];
}

function searchSynonymVariants(string $token): array
{
    $variants = [$token => true];
    $stem = ruStem($token);
    foreach (readSynonyms() as $group) {
        $hit = false;
        foreach ($group as $word) {
            if ($word === $token || ruStem($word) === $stem || str_contains($word, $token) || str_contains($token, $word)) {
                $hit = true;
                break;
            }
        }
        if ($hit) {
            foreach ($group as $word) {
                $variants[$word] = true;
            }
        }
    }
    return array_keys($variants);
}

function searchHighlight(string $text, array $tokens): string
{
    $variants = [];
    foreach ($tokens as $token) {
        foreach (searchSynonymVariants($token) as $variant) {
            if (searchLength($variant) >= 2) {
                $variants[$variant] = true;
                $stem = ruStem($variant);
                if (searchLength($stem) >= 3) {
                    $variants[$stem] = true;
                }
            }
        }
    }
    if ($variants === []) {
        return h($text);
    }
    $words = array_keys($variants);
    usort($words, static fn(string $a, string $b): int => searchLength($b) <=> searchLength($a));
    $pattern = '/(' . implode('|', array_map(static fn(string $word): string => preg_quote($word, '/'), $words)) . ')/iu';
    $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return h($text);
    }
    $html = '';
    foreach ($parts as $index => $part) {
        $html .= $index % 2 === 1 ? '<mark>' . h($part) . '</mark>' : h($part);
    }
    return $html;
}

function searchSnippetText(string $body, array $tokens): string
{
    $haystack = searchLower($body);
    $best = -1;
    foreach ($tokens as $token) {
        $position = mb_strpos($haystack, $token, 0, 'UTF-8');
        if ($position !== false && ($best < 0 || $position < $best)) {
            $best = $position;
        }
    }
    $length = searchLength($body);
    if ($best < 0) {
        $best = 0;
    }
    $start = max(0, $best - 55);
    $snippet = searchSubstr($body, $start, 190);
    return ($start > 0 ? '… ' : '') . $snippet . ($start + 190 < $length ? ' …' : '');
}

function searchQuery(string $query, array $filters = []): array
{
    $tokens = [];
    foreach (preg_split('/\s+/u', searchLower(trim($query))) ?: [] as $token) {
        $token = trim($token);
        if ($token !== '') {
            $tokens[] = $token;
        }
    }
    $tokens = array_values(array_unique(array_slice($tokens, 0, 12)));
    $category = searchLower(trim((string) ($filters['category'] ?? '')));
    $type = trim((string) ($filters['type'] ?? ''));
    $tag = searchLower(trim((string) ($filters['tag'] ?? '')));
    $results = [];
    $includeHidden = !empty($filters['include_hidden']);
    foreach (readSearchIndex() as $entry) {
        if (!is_array($entry) || !isset($entry['slug'])) {
            continue;
        }
        if (!$includeHidden && pagePublicationState(pageMetaFor((string) $entry['slug'])) !== 'published') {
            continue;
        }
        if ($category !== '' && searchLower((string) ($entry['category'] ?? '')) !== $category) {
            continue;
        }
        if ($type !== '' && (string) ($entry['type'] ?? 'article') !== $type) {
            continue;
        }
        $entryTags = array_map('searchLower', array_map('strval', (array) ($entry['tags'] ?? [])));
        if ($tag !== '' && !in_array($tag, $entryTags, true)) {
            continue;
        }
        $title = (string) ($entry['title'] ?? '');
        $body = (string) ($entry['body'] ?? '');
        $entryCategory = (string) ($entry['category'] ?? '');
        $haystack = searchLower($title . ' ' . $body . ' ' . $entryCategory . ' ' . implode(' ', $entryTags));
        $stems = array_fill_keys(array_map('strval', (array) ($entry['stems'] ?? [])), true);
        $words = [];
        if ($tokens !== []) {
            preg_match_all('/[\p{L}\p{N}]+/u', $haystack, $matches);
            $words = array_values(array_unique($matches[0] ?? []));
        }
        $score = 0;
        $allMatched = true;
        foreach ($tokens as $token) {
            $tokenStem = ruStem($token);
            $matched = false;
            foreach (searchSynonymVariants($token) as $variant) {
                $variantStem = ruStem($variant);
                if (str_contains($haystack, $variant) || isset($stems[$variantStem])) {
                    $matched = true;
                    $score += 2;
                    if (str_contains(searchLower($title), $variant)) {
                        $score += 12;
                    }
                    if (in_array($variant, $entryTags, true)) {
                        $score += 6;
                    }
                    if (str_contains(searchLower($entryCategory), $variant)) {
                        $score += 4;
                    }
                }
            }
            if (!$matched && searchLength($token) >= 4) {
                $maxDistance = searchLength($token) >= 9 ? 2 : 1;
                foreach ($words as $word) {
                    if (abs(searchLength($word) - searchLength($token)) > $maxDistance) {
                        continue;
                    }
                    if (searchLevenshtein($token, $word, $maxDistance) <= $maxDistance) {
                        $matched = true;
                        $score += 1;
                        if (str_contains(searchLower($title), $word)) {
                            $score += 6;
                        }
                        break;
                    }
                }
            }
            if (!$matched) {
                $allMatched = false;
                break;
            }
        }
        if ($tokens !== [] && !$allMatched) {
            continue;
        }
        if ($tokens === [] && $category === '' && $type === '' && $tag === '') {
            continue;
        }
        $results[] = [
            'slug' => (string) $entry['slug'],
            'title' => $title,
            'category' => $entryCategory,
            'type' => (string) ($entry['type'] ?? 'article'),
            'typeLabel' => pageTypes()[(string) ($entry['type'] ?? 'article')] ?? 'Статья',
            'tags' => $entryTags,
            'score' => $score,
            'updated_at' => (int) ($entry['updated_at'] ?? 0),
            'titleHtml' => searchHighlight($title, $tokens),
            'snippetHtml' => searchHighlight(searchSnippetText($body, $tokens), $tokens),
        ];
    }
    if ($tokens === []) {
        usort($results, static fn(array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);
    } else {
        usort($results, static function (array $a, array $b): int {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            return strcasecmp($a['title'], $b['title']);
        });
    }
    return array_slice($results, 0, 40);
}

function renderSearchPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    $category = isset($_GET['category']) && is_string($_GET['category']) ? trim($_GET['category']) : '';
    $type = isset($_GET['type']) && is_string($_GET['type']) && trim($_GET['type']) !== '' ? normalizePageType($_GET['type']) : '';
    $tag = isset($_GET['tag']) && is_string($_GET['tag']) ? trim($_GET['tag']) : '';
    $results = searchQuery($query, ['category' => $category, 'type' => $type, 'tag' => $tag, 'include_hidden' => currentUser() !== null]);
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="./">← К статьям</a><h1>Поиск по справочнику</h1>'
        . '<p>Серверный поиск учитывает словоформы, синонимы, опечатки, разделы, типы и теги статей.</p></div>';
    $content .= '<form class="audit-filter search-page-form" method="get" action="./" role="search">'
        . '<input type="hidden" name="action" value="search">'
        . '<label class="sr-only" for="search-page-q">Запрос</label><input id="search-page-q" type="search" name="q" value="' . h($query) . '" placeholder="Например, доступ к почте">'
        . '<label class="sr-only" for="search-page-category">Раздел</label><select id="search-page-category" name="category"><option value="">Все разделы</option>';
    foreach (pageCategories($pages) as $name) {
        $content .= '<option value="' . h($name) . '"' . ($name === $category ? ' selected' : '') . '>' . h($name) . '</option>';
    }
    $content .= '</select><label class="sr-only" for="search-page-type">Тип</label><select id="search-page-type" name="type"><option value="">Все типы</option>';
    foreach (pageTypes() as $value => $label) {
        $content .= '<option value="' . h($value) . '"' . ($value === $type ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $content .= '</select><label class="sr-only" for="search-page-tag">Тег</label><input id="search-page-tag" type="text" name="tag" value="' . h($tag) . '" placeholder="тег">'
        . '<button class="primary-button" type="submit">Найти</button></form>';
    $content .= '<p class="field-help">Найдено статей: ' . count($results) . '</p>';
    if ($results === []) {
        $content .= '<p class="empty-note">По этому запросу ничего не найдено. Попробуйте изменить формулировку или сбросить фильтры.</p>';
    } else {
        $content .= '<div class="search-results search-page-results">';
        foreach ($results as $result) {
            $content .= '<a class="search-result" href="?page=' . rawurlencode($result['slug']) . '">'
                . '<strong>' . $result['titleHtml'] . '</strong>'
                . '<span class="search-result-meta">' . h($result['category']) . ' · ' . h($result['typeLabel'])
                . ($result['tags'] !== [] ? ' · ' . h(implode(', ', $result['tags'])) : '') . '</span>'
                . '<span class="search-result-snippet">' . $result['snippetHtml'] . '</span></a>';
        }
        $content .= '</div>';
    }
    renderPageShell('Поиск', $pages, currentUser(), $content);
}

/* -------------------------------------------------------------- Reports */

function svgBarChart(array $labels, array $values, string $title, string $ariaLabel): string
{
    $count = max(1, count($values));
    $max = max(1, max($values ?: [0]));
    $width = 720;
    $height = 230;
    $left = 34;
    $bottom = 34;
    $top = 18;
    $plotWidth = $width - $left - 14;
    $plotHeight = $height - $top - $bottom;
    $slot = $plotWidth / $count;
    $bars = '';
    foreach (array_values($values) as $index => $value) {
        $barHeight = (int) round(($value / $max) * $plotHeight);
        $x = $left + $index * $slot + $slot * 0.16;
        $barWidth = max(2, $slot * 0.68);
        $y = $top + $plotHeight - $barHeight;
        $bars .= '<rect x="' . round($x, 1) . '" y="' . $y . '" width="' . round($barWidth, 1) . '" height="' . $barHeight . '" rx="3" fill="currentColor" opacity="0.78"><title>' . h((string) ($labels[$index] ?? '')) . ': ' . (int) $value . '</title></rect>';
        if ($value > 0) {
            $bars .= '<text x="' . round($x + $barWidth / 2, 1) . '" y="' . max(10, $y - 4) . '" text-anchor="middle" font-size="10" fill="currentColor">' . (int) $value . '</text>';
        }
    }
    $shown = max(1, (int) ceil($count / 10));
    $axis = '';
    foreach (array_values($labels) as $index => $label) {
        if ($index % $shown !== 0) {
            continue;
        }
        $x = $left + $index * $slot + $slot / 2;
        $axis .= '<text x="' . round($x, 1) . '" y="' . ($height - 10) . '" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.75">' . h((string) $label) . '</text>';
    }
    return '<figure class="report-chart"><figcaption>' . h($title) . '</figcaption>'
        . '<svg viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . h($ariaLabel) . '" preserveAspectRatio="xMidYMid meet">'
        . '<line x1="' . $left . '" y1="' . ($top + $plotHeight) . '" x2="' . ($width - 10) . '" y2="' . ($top + $plotHeight) . '" stroke="currentColor" opacity="0.25"/>'
        . $bars . $axis . '</svg></figure>';
}

function renderReportsPage(array $pages): void
{
    $user = requireAdminRead();
    $today = new DateTimeImmutable('today');
    $from = isset($_GET['from']) && is_string($_GET['from']) && validReviewDate($_GET['from']) !== null
        ? $_GET['from'] : $today->modify('-13 days')->format('Y-m-d');
    $to = isset($_GET['to']) && is_string($_GET['to']) && validReviewDate($_GET['to']) !== null
        ? $_GET['to'] : $today->format('Y-m-d');
    if ($from > $to) {
        [$from, $to] = [$to, $from];
    }
    $startTs = (new DateTimeImmutable($from . ' 00:00:00'))->getTimestamp();
    $endTs = (new DateTimeImmutable($to . ' 23:59:59'))->getTimestamp();
    $days = [];
    $cursor = new DateTimeImmutable($from);
    $last = new DateTimeImmutable($to);
    while ($cursor <= $last && count($days) < 366) {
        $days[$cursor->format('Y-m-d')] = 0;
        $cursor = $cursor->modify('+1 day');
    }
    $actionCounts = [];
    $totalActions = 0;
    foreach (auditEntries(0) as $entry) {
        $timestamp = (int) strtotime((string) ($entry['at'] ?? ''));
        if ($timestamp < $startTs || $timestamp > $endTs) {
            continue;
        }
        $totalActions++;
        $day = date('Y-m-d', $timestamp);
        if (isset($days[$day])) {
            $days[$day]++;
        }
        $action = (string) ($entry['action'] ?? 'Действие');
        $actionCounts[$action] = ($actionCounts[$action] ?? 0) + 1;
    }
    arsort($actionCounts);
    $topActions = array_slice($actionCounts, 0, 8, true);
    $views = 0;
    $feedbackTotal = 0;
    $helpful = 0;
    foreach (readPageViews() as $view) {
        if (is_array($view)) {
            $views += (int) ($view['views'] ?? 0);
        }
    }
    foreach (feedbackEntries(100000) as $entry) {
        $timestamp = (int) strtotime((string) ($entry['at'] ?? ''));
        if ($timestamp >= $startTs && $timestamp <= $endTs) {
            $feedbackTotal++;
            if (!empty($entry['helpful'])) {
                $helpful++;
            }
        }
    }
    $dayLabels = array_map(static fn(string $day): string => date('d.m', (int) strtotime($day)), array_keys($days));
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Отчёты за период</h1>'
        . '<p>Активность редакторов по журналу действий, отзывы читателей и просмотры. Период включительно.</p></div>'
        . '<form class="audit-filter" method="get" action="./">'
        . '<input type="hidden" name="action" value="reports">'
        . '<label>С даты<input type="date" name="from" value="' . h($from) . '"></label>'
        . '<label>По дату<input type="date" name="to" value="' . h($to) . '"></label>'
        . '<button class="primary-button" type="submit">Показать</button></form>'
        . '<div class="status-summary"><span>Действий: ' . $totalActions . '</span><span>Отзывов: ' . $feedbackTotal . '</span>'
        . '<span>Положительных: ' . $helpful . '</span><span>Просмотров всего: ' . $views . '</span></div>';
    $content .= svgBarChart($dayLabels, array_values($days), 'Действия редакторов по дням', 'График действий редакторов по дням за выбранный период');
    if ($topActions !== []) {
        $content .= svgBarChart(array_keys($topActions), array_values($topActions), 'Самые частые действия', 'График самых частых действий за период');
    } else {
        $content .= '<p class="empty-note">За выбранный период в журнале нет действий.</p>';
    }
    $content .= '<section class="management-section"><h2>Сводка по действиям</h2><table class="report-table"><thead><tr><th>Действие</th><th>Количество</th></tr></thead><tbody>';
    foreach ($actionCounts as $action => $count) {
        $content .= '<tr><td>' . h((string) $action) . '</td><td>' . (int) $count . '</td></tr>';
    }
    if ($actionCounts === []) {
        $content .= '<tr><td colspan="2">Нет данных за период.</td></tr>';
    }
    $content .= '</tbody></table></section>';
    renderPageShell('Отчёты', $pages, $user, $content);
}

/* -------------------------------------------------------------- Webhooks */

function webhookTarget(): array
{
    $settings = readSettings();
    $url = trim((string) ($settings['webhook_url'] ?? ''));
    if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return ['', ''];
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $localAllowed = getenv('HELP_WEBHOOK_ALLOW_LOCAL') === '1' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if (!in_array($scheme, ['http', 'https'], true) || (!remoteUrlIsPublic($url) && !$localAllowed)) {
        return ['', ''];
    }
    return [$url, (string) ($settings['webhook_secret'] ?? '')];
}

/**
 * Perform one HTTP POST of a webhook event. Returns [status, error, payload].
 */
function webhookDeliver(string $url, string $secret, string $event, array $data): array
{
    $payload = json_encode([
        'event' => $event,
        'at' => date('c'),
        'site' => 'Самопомощь · База знаний',
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $signature = $secret !== '' ? hash_hmac('sha256', $payload, $secret) : '';
    $status = 0;
    $error = '';
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        if ($curl !== false) {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => array_filter([
                    'Content-Type: application/json',
                    'User-Agent: HelpWebhook/1.0',
                    $signature !== '' ? 'X-Help-Signature: sha256=' . $signature : null,
                ]),
            ]);
            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($response === false) {
                $error = curl_error($curl);
            }
            unset($curl);
        }
    } else {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nUser-Agent: HelpWebhook/1.0\r\n"
                . ($signature !== '' ? 'X-Help-Signature: sha256=' . $signature . "\r\n" : ''),
            'content' => $payload,
            'timeout' => 4,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents($url, false, $context);
        $status = $response === false ? 0 : 200;
        if ($response === false) {
            $error = 'request failed';
        }
    }
    return [$status, $error, $payload];
}

function readWebhookQueue(): array
{
    if (!is_file(WEBHOOK_QUEUE_FILE)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents(WEBHOOK_QUEUE_FILE), true);
    return is_array($decoded) && is_array($decoded['queue'] ?? null) ? array_values($decoded['queue']) : [];
}

function writeWebhookQueue(array $queue): void
{
    writeJsonAtomic(WEBHOOK_QUEUE_FILE, ['queue' => array_values($queue)]);
}

function enqueueWebhookRetry(string $event, array $data, int $attempt, string $lastError): void
{
    try {
        withFileLock(WEBHOOK_QUEUE_FILE . '.lock', static function () use ($event, $data, $attempt, $lastError): void {
            $queue = readWebhookQueue();
            $queue[] = [
                'id' => bin2hex(random_bytes(6)),
                'event' => $event,
                'data' => $data,
                'attempts' => $attempt,
                'next_at' => time() + min(3600, 60 * (2 ** max(0, $attempt - 1))),
                'created_at' => date('c'),
                'last_error' => $lastError,
            ];
            if (count($queue) > 200) {
                $queue = array_slice($queue, -200);
            }
            writeWebhookQueue($queue);
        });
    } catch (Throwable $queueError) {
        error_log('Help webhook queue write failed: ' . $queueError->getMessage());
    }
}

function dispatchWebhook(string $event, array $data = []): void
{
    try {
        [$url, $secret] = webhookTarget();
        if ($url === '') {
            return;
        }
        [$status, $error] = webhookDeliver($url, $secret, $event, $data);
        $ok = $status >= 200 && $status < 300;
        appendJsonLine(WEBHOOK_LOG_FILE, [
            'at' => date('c'),
            'event' => $event,
            'status' => $status,
            'ok' => $ok,
            'error' => $error,
            'attempt' => 1,
        ]);
        if (!$ok) {
            enqueueWebhookRetry($event, $data, 1, $error !== '' ? $error : 'HTTP ' . $status);
        }
    } catch (Throwable $error) {
        error_log('Help webhook failed: ' . $error->getMessage());
    }
}

/**
 * Retry due queued webhook deliveries with exponential back-off.
 *
 * @return array{processed: int, sent: int, failed: int, pending: int}
 */
function processWebhookQueue(int $limit = 10): array
{
    $result = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'pending' => count(readWebhookQueue())];
    if (!is_file(WEBHOOK_QUEUE_FILE)) {
        return $result;
    }
    [$url, $secret] = webhookTarget();
    withFileLock(WEBHOOK_QUEUE_FILE . '.lock', static function () use ($limit, $url, $secret, &$result): void {
        $queue = readWebhookQueue();
        $now = time();
        $keep = [];
        $processed = 0;
        $sent = 0;
        $failed = 0;
        foreach ($queue as $item) {
            if (!is_array($item) || !isset($item['event'])) {
                continue;
            }
            if ((int) ($item['next_at'] ?? 0) > $now || $processed >= $limit || $url === '') {
                $keep[] = $item;
                continue;
            }
            $processed++;
            $attempt = (int) ($item['attempts'] ?? 0) + 1;
            [$status, $error] = webhookDeliver($url, $secret, (string) $item['event'], is_array($item['data'] ?? null) ? $item['data'] : []);
            $ok = $status >= 200 && $status < 300;
            try {
                appendJsonLine(WEBHOOK_LOG_FILE, [
                    'at' => date('c'),
                    'event' => (string) $item['event'],
                    'status' => $status,
                    'ok' => $ok,
                    'error' => $error,
                    'attempt' => $attempt,
                    'retry' => true,
                ]);
            } catch (Throwable $logError) {
                error_log('Help webhook retry log failed: ' . $logError->getMessage());
            }
            if ($ok) {
                $sent++;
                continue;
            }
            $failed++;
            if ($attempt < 8) {
                $item['attempts'] = $attempt;
                $item['next_at'] = $now + min(3600, 60 * (2 ** max(0, $attempt - 1)));
                $item['last_error'] = $error !== '' ? $error : 'HTTP ' . $status;
                $keep[] = $item;
            }
        }
        writeWebhookQueue($keep);
        $result = ['processed' => $processed, 'sent' => $sent, 'failed' => $failed, 'pending' => count($keep)];
    });
    return $result;
}

function maybeProcessWebhookQueue(): void
{
    try {
        if (!is_file(WEBHOOK_QUEUE_FILE) || readWebhookQueue() === []) {
            return;
        }
        $stampFile = DATA_DIR . '/.webhook-queue-check';
        $last = is_file($stampFile) ? (int) @file_get_contents($stampFile) : 0;
        if ($last > 0 && time() - $last < 300) {
            return;
        }
        @file_put_contents($stampFile, (string) time(), LOCK_EX);
        processWebhookQueue(10);
    } catch (Throwable $queueError) {
        error_log('Help webhook queue check failed: ' . $queueError->getMessage());
    }
}

/* ------------------------------------------------------- Content digest */

/**
 * Digest of broken links and stale (review-overdue) articles. Also includes
 * external link failures from the last link check and expired publications.
 */
function contentDigest(?array $pages = null, ?int $now = null): array
{
    $now ??= time();
    $pages ??= getPages();
    $brokenInternal = brokenInternalLinks($pages);
    $brokenLinks = [];
    foreach ($brokenInternal as $slug => $missing) {
        $brokenLinks[] = ['slug' => (string) $slug, 'missing' => array_values((array) $missing)];
    }
    $externalBroken = [];
    $external = readExternalLinkResults();
    foreach ((array) ($external['results'] ?? []) as $item) {
        if (is_array($item) && empty($item['ok'])) {
            $sources = [];
            foreach ((array) ($item['sources'] ?? []) as $source) {
                if (is_array($source)) {
                    $sources[] = ['slug' => (string) ($source['slug'] ?? ''), 'title' => (string) ($source['title'] ?? '')];
                }
            }
            $externalBroken[] = ['url' => (string) ($item['url'] ?? ''), 'note' => (string) ($item['note'] ?? ''), 'sources' => $sources];
        }
    }
    $stale = [];
    $expired = [];
    $scheduled = 0;
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $meta = pageMetaFor($slug);
        if (pageReviewState($meta) === 'overdue') {
            $days = reviewDaysLeft((string) ($meta['review_due'] ?? '')) ?? 0;
            $stale[] = [
                'slug' => $slug,
                'title' => (string) $page['title'],
                'review_due' => (string) ($meta['review_due'] ?? ''),
                'days_overdue' => abs($days),
            ];
        }
        $publication = pagePublicationState($meta, $now);
        if ($publication === 'expired') {
            $expired[] = ['slug' => $slug, 'title' => (string) $page['title'], 'expire_at' => (string) ($meta['expire_at'] ?? '')];
        } elseif ($publication === 'scheduled') {
            $scheduled++;
        }
    }
    usort($stale, static fn(array $a, array $b): int => $b['days_overdue'] <=> $a['days_overdue']);
    return [
        'generated_at' => date('c', $now),
        'counts' => [
            'broken_internal' => count($brokenLinks),
            'broken_external' => count($externalBroken),
            'stale' => count($stale),
            'expired' => count($expired),
            'scheduled' => $scheduled,
        ],
        'broken_links' => $brokenLinks,
        'external_broken' => $externalBroken,
        'stale' => $stale,
        'expired' => $expired,
    ];
}

function contentDigestWebhookData(array $digest): array
{
    return [
        'generated_at' => $digest['generated_at'],
        'counts' => $digest['counts'],
        'broken_links' => $digest['broken_links'],
        'external_broken' => array_map(static fn(array $item): array => [
            'url' => $item['url'], 'note' => $item['note'],
            'sources' => array_column($item['sources'], 'slug'),
        ], $digest['external_broken']),
        'stale' => $digest['stale'],
        'expired' => $digest['expired'],
    ];
}

function renderDigestPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $digest = contentDigest($pages);
    $counts = $digest['counts'];
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Дайджест проблем</h1>'
        . '<p>Битые ссылки и устаревшие статьи одним списком. Дайджест можно отправить во внешнюю систему событием <code>content.digest</code>.</p></div>'
        . '<div class="status-summary"><span>Битых внутренних ссылок: ' . $counts['broken_internal'] . '</span>'
        . '<span>Недоступных внешних: ' . $counts['broken_external'] . '</span>'
        . '<span>Устаревших статей: ' . $counts['stale'] . '</span>'
        . '<span>Снято с публикации: ' . $counts['expired'] . '</span></div>';
    if (!$readOnly) {
        $content .= '<form method="post" action="?action=send-digest" class="inline-form">' . csrfField()
            . '<button class="primary-button" type="submit">Отправить дайджест в webhook</button></form>';
    }
    $content .= '<section class="management-section"><h2>Битые внутренние ссылки</h2>';
    if ($digest['broken_links'] === []) {
        $content .= '<p class="empty-note">Битых внутренних ссылок нет.</p>';
    } else {
        $titles = [];
        foreach ($pages as $page) {
            $titles[(string) $page['slug']] = (string) $page['title'];
        }
        $content .= '<ul class="link-check-list">';
        foreach ($digest['broken_links'] as $item) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($item['slug']) . '">' . h($titles[$item['slug']] ?? $item['slug']) . '</a>'
                . '<span class="link-check-slug">' . h($item['slug']) . '</span></div><ul>';
            foreach ($item['missing'] as $target) {
                $content .= '<li><code>[[' . h((string) $target) . ']]</code><span>статья не найдена</span></li>';
            }
            $content .= '</ul></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section><section class="management-section"><h2>Недоступные внешние ссылки</h2>';
    if ($digest['external_broken'] === []) {
        $content .= '<p class="empty-note">Недоступных внешних ссылок нет или проверка ещё не запускалась.</p>';
    } else {
        $content .= '<ul class="link-check-list">';
        foreach ($digest['external_broken'] as $item) {
            $sources = [];
            foreach ($item['sources'] as $source) {
                $sources[] = '<a href="?page=' . rawurlencode($source['slug']) . '">' . h($source['title'] !== '' ? $source['title'] : $source['slug']) . '</a>';
            }
            $content .= '<li class="link-check-item is-bad"><div><a href="' . h($item['url']) . '" target="_blank" rel="noopener noreferrer">' . h($item['url']) . '</a>'
                . '<span class="link-check-status">' . h($item['note'] !== '' ? $item['note'] : 'недоступна') . '</span></div>'
                . '<span class="field-help">В статьях: ' . implode(', ', $sources) . '</span></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section><section class="management-section"><h2>Устаревшие статьи</h2>';
    if ($digest['stale'] === []) {
        $content .= '<p class="empty-note">Просроченных статей нет.</p>';
    } else {
        $content .= '<ul class="review-list">';
        foreach ($digest['stale'] as $item) {
            $content .= '<li class="review-item"><div class="review-item-main"><a href="?page=' . rawurlencode($item['slug']) . '"><strong>' . h($item['title']) . '</strong></a>'
                . '<span class="review-item-meta">Проверить до ' . h(formatReviewDate((string) strtotime($item['review_due']))) . ' · просрочено на ' . (int) $item['days_overdue'] . ' дн.</span></div></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';
    if ($digest['expired'] !== []) {
        $content .= '<section class="management-section"><h2>Снятые с публикации</h2><ul class="link-check-list">';
        foreach ($digest['expired'] as $item) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a>'
                . '<span class="link-check-slug">до ' . h((string) $item['expire_at']) . '</span></div></li>';
        }
        $content .= '</ul></section>';
    }
    renderPageShell('Дайджест проблем', $pages, $user, $content);
}

/* -------------------------------------------------- Schema & integrity */

function migrateSchema(): void
{
    $current = 0;
    if (is_file(SCHEMA_FILE)) {
        $decoded = json_decode((string) @file_get_contents(SCHEMA_FILE), true);
        $current = is_array($decoded) ? (int) ($decoded['version'] ?? 0) : 0;
    }
    if ($current >= SCHEMA_VERSION) {
        return;
    }
    withFileLock(SCHEMA_FILE . '.lock', static function () use ($current): void {
        $map = readPageMetaMap();
        $changed = false;
        foreach (glob(ARTICLES_DIR . '/*/article.md') ?: [] as $path) {
            $slug = basename(dirname($path));
            if (!validSlug($slug)) {
                continue;
            }
            $meta = isset($map[$slug]) && is_array($map[$slug]) ? $map[$slug] : [];
            $next = array_replace(defaultPageMeta(), $meta);
            if (!isset($next['type']) || !isset(pageTypes()[(string) $next['type']])) {
                $next['type'] = 'article';
                $changed = true;
            }
            $next['tags'] = normalizeTagList((array) ($next['tags'] ?? []));
            if (($meta['tags'] ?? null) !== $next['tags'] || ($meta['type'] ?? null) !== $next['type']) {
                $changed = true;
            }
            $map[$slug] = $next;
        }
        if ($changed) {
            writePageMetaMap($map);
        }
        if (!is_file(SNIPPETS_FILE)) {
            writeJsonAtomic(SNIPPETS_FILE, ['snippets' => []]);
        }
        writeJsonAtomic(SCHEMA_FILE, [
            'version' => SCHEMA_VERSION,
            'updated_at' => date('c'),
            'previous_version' => $current,
        ]);
        rebuildSearchIndex();
    });
}

function integrityIssues(): array
{
    $issues = [];
    foreach ([
        'data' => DATA_DIR, 'articles' => ARTICLES_DIR, 'uploads' => UPLOADS_DIR, 'staging' => STAGING_DIR,
        'icons' => ICONS_DIR, 'history' => HISTORY_DIR, 'drafts' => DRAFTS_DIR, 'trash' => TRASH_DIR,
    ] as $label => $directory) {
        if (!is_dir($directory) || !is_writable($directory)) {
            $issues[] = 'Каталог недоступен для записи: ' . $label . ' (' . $directory . ')';
        }
    }
    foreach ([
        'settings.json' => SETTINGS_FILE, 'page-meta.json' => PAGE_META_FILE, 'redirects.json' => REDIRECTS_FILE,
        'snippets.json' => SNIPPETS_FILE, 'schema.json' => SCHEMA_FILE, 'site-links.json' => SITE_LINKS_FILE,
        'upload-meta.json' => UPLOAD_META_FILE,
    ] as $label => $path) {
        if (!is_file($path)) {
            // These files are created lazily (migration or first edit) and are
            // optional on a fresh copy of the repository.
            if (!in_array($label, ['schema.json', 'snippets.json', 'redirects.json', 'site-links.json', 'upload-meta.json'], true)) {
                $issues[] = 'Отсутствует файл данных: ' . $label;
            }
            continue;
        }
        $decoded = json_decode((string) @file_get_contents($path), true);
        if (!is_array($decoded)) {
            $issues[] = 'Повреждён JSON: ' . $label;
        }
    }
    if (is_file(USERS_FILE) && !is_array(json_decode((string) @file_get_contents(USERS_FILE), true))) {
        $issues[] = 'Повреждён JSON: users.json';
    }
    $metaMap = [];
    try {
        $metaMap = readPageMetaMap();
    } catch (Throwable $error) {
        $issues[] = 'Не удалось прочитать метаданные статей: ' . $error->getMessage();
    }
    $knownSlugs = [];
    foreach (glob(ARTICLES_DIR . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
        $slug = basename($directory);
        $knownSlugs[$slug] = true;
        if (!validSlug($slug)) {
            $issues[] = 'Недопустимый адрес папки статьи: ' . $slug;
        }
        if (!is_file($directory . '/article.md')) {
            $issues[] = 'В папке статьи нет article.md: ' . $slug;
        }
    }
    foreach (array_keys($metaMap) as $slug) {
        if (!is_string($slug) || !isset($knownSlugs[$slug])) {
            $issues[] = 'Метаданные ссылаются на несуществующую статью: ' . (string) $slug;
        }
    }
    if (!is_file(SEARCH_INDEX_FILE)) {
        $issues[] = 'Поисковый индекс ещё не построен: data/search-index.json';
    }
    if (is_file(AUDIT_FILE)) {
        $auditCheck = verifyAuditChain();
        if (empty($auditCheck['ok'])) {
            $issues[] = 'Повреждена цепочка подписей журнала действий: ' . (string) $auditCheck['reason']
                . (!empty($auditCheck['broken_at']) ? ' (запись ' . (int) $auditCheck['broken_at'] . ')' : '');
        }
    }
    return $issues;
}

function renderIntegrationsPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $settings = readSettings();
    $oidc = oidcConfig();
    $ldap = ldapConfig();
    $webhookLog = is_file(WEBHOOK_LOG_FILE) ? array_slice(readJsonLines(WEBHOOK_LOG_FILE, 20), -8) : [];
    $queue = readWebhookQueue();
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Интеграции</h1>'
        . '<p>Webhook для внешних систем, RSS-лента и необязательный вход через OIDC/LDAP.</p></div>';
    $content .= '<section class="management-section"><h2>Webhook</h2>'
        . '<p class="field-help">При изменении статей, входах, смене пароля и новых отзывах сайт отправит JSON-событие на указанный адрес. Если задан секрет, подпись передаётся в заголовке <code>X-Help-Signature: sha256=…</code>. Неудачные отправки ставятся в очередь повторных попыток.</p>';
    if (!$readOnly) {
        $content .= '<form method="post" action="?action=save-webhook" class="stack-form">' . csrfField()
            . '<label>Адрес webhook<input type="url" name="webhook_url" value="' . h((string) ($settings['webhook_url'] ?? '')) . '" placeholder="https://example.com/hooks/help"></label>'
            . '<label>Секрет подписи<input type="password" name="webhook_secret" value="' . h((string) ($settings['webhook_secret'] ?? '')) . '" autocomplete="off"></label>'
            . '<button class="primary-button" type="submit">Сохранить webhook</button></form>';
    }
    $content .= '<p class="field-help">В очереди повторных отправок: ' . count($queue) . '.</p>'
        . '<div class="backup-actions">'
        . ($readOnly ? '' : '<form method="post" action="?action=process-webhook-queue" class="inline-form">' . csrfField()
            . '<button class="secondary-button" type="submit">Повторить отправки из очереди</button></form>')
        . '<a class="secondary-button" href="?action=export-webhook-log">Экспорт журнала отправок (CSV)</a>'
        . '<a class="secondary-button" href="?action=export-webhook-log&amp;format=jsonl">JSONL</a></div>';
    if ($webhookLog !== []) {
        $content .= '<h3>Последние отправки</h3><ul class="management-list">';
        foreach ($webhookLog as $entry) {
            $content .= '<li><span>' . h((string) ($entry['event'] ?? '')) . ' · HTTP ' . (int) ($entry['status'] ?? 0)
                . (!empty($entry['attempt']) && (int) $entry['attempt'] > 1 ? ' · попытка ' . (int) $entry['attempt'] : '') . '</span><span class="field-help">'
                . h((string) ($entry['at'] ?? '')) . (!empty($entry['error']) ? ' · ' . h((string) $entry['error']) : '') . '</span></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';
    $content .= '<section class="management-section"><h2>RSS-лента</h2><p>Публичная лента последних обновлённых статей: <a href="?action=rss">?action=rss</a>.</p></section>';
    $content .= '<section class="management-section"><h2>OIDC и LDAP</h2>'
        . '<p>OIDC: <strong>' . ($oidc !== null ? 'включён (' . h((string) $oidc['issuer']) . ')' : 'не настроен') . '</strong>. '
        . 'LDAP: <strong>' . ($ldap !== null ? 'включён (' . h((string) $ldap['host']) . ')' : 'не настроен') . '</strong>.</p>'
        . '<p class="field-help">Параметры задаются в <code>data/oidc.json</code> и <code>data/ldap.json</code> (в репозиторий секреты не добавляются).</p></section>';
    renderPageShell('Интеграции', $pages, $user, $content);
}

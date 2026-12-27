<?php
declare(strict_types=1);

// Importing external pages and images with SSRF protection.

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


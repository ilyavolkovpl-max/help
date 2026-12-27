<?php
declare(strict_types=1);

// Small shared helpers: escaping-safe redirects, CSRF, JSON writes and client labels.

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

function redirectPermanentTo(string $query = ''): never
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $base = preg_replace('~/[^/]*$~', '', $script) ?? '';
    header('Location: ' . ($base === '' ? '/' : $base . '/') . ($query === '' ? '' : '?' . $query), true, 301);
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


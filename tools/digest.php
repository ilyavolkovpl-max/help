<?php
declare(strict_types=1);

/**
 * Build the digest of broken links and stale articles. With --send the digest
 * is delivered to the configured webhook as the "content.digest" event.
 *
 * Usage:
 *   php tools/digest.php [--send] [--json]
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$send = false;
$json = false;
foreach ($args as $arg) {
    if ($arg === '--send') {
        $send = true;
    } elseif ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Использование: php tools/digest.php [--send] [--json]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Неизвестный аргумент: {$arg}\n");
        exit(2);
    }
}

try {
    $digest = contentDigest(getPages());
    if ($send) {
        dispatchWebhook('content.digest', contentDigestWebhookData($digest));
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($json) {
    fwrite(STDOUT, json_encode($digest + ['sent' => $send], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
} else {
    fwrite(STDOUT, 'Дайджест от ' . $digest['generated_at'] . PHP_EOL);
    fwrite(STDOUT, 'Битых внутренних ссылок: ' . $digest['counts']['broken_internal'] . PHP_EOL);
    fwrite(STDOUT, 'Недоступных внешних ссылок: ' . $digest['counts']['broken_external'] . PHP_EOL);
    fwrite(STDOUT, 'Устаревших статей: ' . $digest['counts']['stale'] . PHP_EOL);
    fwrite(STDOUT, 'Снято с публикации: ' . $digest['counts']['expired'] . PHP_EOL);
    if ($send) {
        fwrite(STDOUT, 'Событие content.digest отправлено в webhook (если он настроен).' . PHP_EOL);
    }
}
exit(0);

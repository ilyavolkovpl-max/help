<?php
declare(strict_types=1);

/**
 * Process due webhook retries from data/webhook-queue.json.
 *
 * Usage:
 *   php tools/webhook-queue.php [--limit=N] [--json]
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$limit = 20;
$json = false;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(200, (int) substr($arg, 8)));
    } elseif ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Использование: php tools/webhook-queue.php [--limit=N] [--json]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Неизвестный аргумент: {$arg}\n");
        exit(2);
    }
}

try {
    $result = processWebhookQueue($limit);
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($json) {
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
} else {
    fwrite(STDOUT, 'Обработано: ' . $result['processed'] . ', отправлено: ' . $result['sent']
        . ', ошибок: ' . $result['failed'] . ', осталось в очереди: ' . $result['pending'] . '.' . PHP_EOL);
}
exit(0);

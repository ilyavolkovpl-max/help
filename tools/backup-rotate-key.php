<?php
declare(strict_types=1);

/**
 * Rotate the encryption key for server-side *.zip.enc backups. Every archive
 * is decrypted with the old key and re-encrypted with the new key atomically.
 *
 * Usage:
 *   php tools/backup-rotate-key.php --old=OLD_KEY --new=NEW_KEY [--json]
 *
 * Keys may also be passed through HELP_BACKUP_OLD_KEY / HELP_BACKUP_NEW_KEY.
 * After a successful rotation update HELP_BACKUP_KEY to the new value.
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$oldKey = (string) getenv('HELP_BACKUP_OLD_KEY');
$newKey = (string) getenv('HELP_BACKUP_NEW_KEY');
$json = false;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--old=')) {
        $oldKey = substr($arg, 6);
    } elseif (str_starts_with($arg, '--new=')) {
        $newKey = substr($arg, 6);
    } elseif ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Использование: php tools/backup-rotate-key.php --old=OLD_KEY --new=NEW_KEY [--json]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Неизвестный аргумент: {$arg}\n");
        exit(2);
    }
}

if ($oldKey === '' || $newKey === '') {
    fwrite(STDERR, "Укажите --old и --new (или HELP_BACKUP_OLD_KEY / HELP_BACKUP_NEW_KEY).\n");
    exit(2);
}
if (hash_equals($oldKey, $newKey)) {
    fwrite(STDERR, "Новый ключ совпадает со старым.\n");
    exit(2);
}

try {
    $result = backupRotateEncryptionKey($oldKey, $newKey, BACKUP_DIR);
    if (function_exists('auditLog')) {
        auditLog('Ротация ключа резервных копий', 'перешифровано: ' . count($result['rotated']) . ', ошибок: ' . count($result['failed']));
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($json) {
    fwrite(STDOUT, json_encode(['ok' => $result['failed'] === [], 'rotated' => $result['rotated'], 'failed' => $result['failed']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
} else {
    foreach ($result['rotated'] as $name) {
        fwrite(STDOUT, 'Перешифрован: ' . $name . PHP_EOL);
    }
    foreach ($result['failed'] as $name => $message) {
        fwrite(STDERR, 'Ошибка ' . $name . ': ' . $message . PHP_EOL);
    }
    fwrite(STDOUT, 'Готово. Перешифровано: ' . count($result['rotated']) . ', ошибок: ' . count($result['failed']) . '.' . PHP_EOL);
}
exit($result['failed'] === [] ? 0 : 1);

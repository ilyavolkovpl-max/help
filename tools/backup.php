<?php
declare(strict_types=1);

/**
 * Create a server-side backup copy from cron or a scheduler.
 *
 * Usage:
 *   php tools/backup.php [--keep=N] [--quiet]
 *
 * The number of stored copies defaults to the "backup_keep" site setting.
 * Encryption is controlled by the same setting and uses HELP_BACKUP_KEY.
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$keep = null;
$quiet = false;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--keep=')) {
        $keep = max(1, min(50, (int) substr($arg, 7)));
    } elseif ($arg === '--quiet' || $arg === '-q') {
        $quiet = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Использование: php tools/backup.php [--keep=N] [--quiet]\n");
        exit(0);
    } else {
        fwrite(STDERR, "Неизвестный аргумент: {$arg}\n");
        exit(2);
    }
}

try {
    $path = backupCreateServerCopy(DATA_DIR, BACKUP_DIR);
    if ($keep !== null) {
        backupRotateDirectory(BACKUP_DIR, $keep, 'backup-');
    }
    $checksum = is_file($path . '.sha256') ? trim((string) file_get_contents($path . '.sha256')) : '';
    if (!$quiet) {
        fwrite(STDOUT, 'Создана резервная копия: ' . $path . PHP_EOL);
        if ($checksum !== '') {
            fwrite(STDOUT, 'SHA-256: ' . $checksum . PHP_EOL);
        }
    }
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

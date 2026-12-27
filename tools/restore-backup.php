<?php
declare(strict_types=1);

/**
 * Restore application data from a ZIP backup created by the web UI.
 *
 * Usage:
 *   php tools/restore-backup.php <archive.zip> [--yes] [--no-safety-copy]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Скрипт запускается только из командной строки.\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/lib/backup.php';

$args = array_slice($argv, 1);
$archive = '';
$assumeYes = false;
$safety = true;
foreach ($args as $arg) {
    if ($arg === '--yes' || $arg === '-y') {
        $assumeYes = true;
    } elseif ($arg === '--no-safety-copy') {
        $safety = false;
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Использование: php tools/restore-backup.php <archive.zip> [--yes] [--no-safety-copy]\n");
        exit(0);
    } elseif ($archive === '') {
        $archive = $arg;
    } else {
        fwrite(STDERR, "Лишний аргумент: {$arg}\n");
        exit(2);
    }
}

if ($archive === '') {
    fwrite(STDERR, "Укажите путь к ZIP-архиву резервной копии.\n");
    exit(2);
}
if (!is_file($archive) || !is_readable($archive)) {
    fwrite(STDERR, "Архив не найден или недоступен для чтения: {$archive}\n");
    exit(1);
}

$dataDir = $root . '/data';
if (!is_dir($dataDir)) {
    fwrite(STDERR, "Каталог данных не найден: {$dataDir}\n");
    exit(1);
}

if (!$assumeYes) {
    fwrite(STDOUT, "Восстановление заменит данные в {$dataDir}.\n");
    fwrite(STDOUT, 'Продолжить? [y/N]: ');
    $answer = trim((string) fgets(STDIN));
    if (!in_array(strtolower($answer), ['y', 'yes', 'д', 'да'], true)) {
        fwrite(STDOUT, "Отменено.\n");
        exit(0);
    }
}

$tempDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'help-restore-' . bin2hex(random_bytes(8));

try {
    backupExtractZip($archive, $tempDirectory);
    $result = backupRestoreExtracted($tempDirectory, $dataDir, $safety);
    fwrite(STDOUT, "Восстановлено файлов: {$result['files']}.\n");
    if ($result['safety_backup'] !== '') {
        fwrite(STDOUT, "Копия данных до восстановления: {$result['safety_backup']}\n");
    }
    fwrite(STDOUT, "Готово. Если сайт был открыт, обновите страницу.\n");
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка восстановления: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    if (is_dir($tempDirectory)) {
        backupRemoveTree($tempDirectory);
    }
}

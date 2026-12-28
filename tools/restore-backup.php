<?php
declare(strict_types=1);

/**
 * Restore application data from a ZIP backup created by the web UI or CLI.
 * Encrypted copies (*.zip.enc) are decrypted when HELP_BACKUP_KEY is set.
 *
 * Usage:
 *   php tools/restore-backup.php <archive.zip[.enc]> [--yes] [--no-safety-copy]
 */

require __DIR__ . '/bootstrap.php';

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
        fwrite(STDOUT, "Использование: php tools/restore-backup.php <archive.zip[.enc]> [--yes] [--no-safety-copy]\n");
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
if (!is_dir(DATA_DIR)) {
    fwrite(STDERR, 'Каталог данных не найден: ' . DATA_DIR . "\n");
    exit(1);
}

if (is_file($archive . '.sha256') && !backupVerifyChecksum($archive)) {
    fwrite(STDERR, "Контрольная сумма архива не совпадает с файлом .sha256. Восстановление остановлено.\n");
    exit(1);
}

if (!$assumeYes) {
    fwrite(STDOUT, 'Восстановление заменит данные в ' . DATA_DIR . ".\n");
    fwrite(STDOUT, 'Продолжить? [y/N]: ');
    $answer = trim((string) fgets(STDIN));
    if (!in_array(strtolower($answer), ['y', 'yes', 'д', 'да'], true)) {
        fwrite(STDOUT, "Отменено.\n");
        exit(0);
    }
}

$tempDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'help-restore-' . bin2hex(random_bytes(8));
$prepared = null;
$exitCode = 0;
try {
    $prepared = backupPrepareArchive($archive);
    backupExtractZip($prepared['path'], $tempDirectory);
    $result = backupRestoreExtracted($tempDirectory, DATA_DIR, $safety);
    rebuildSearchIndex();
    fwrite(STDOUT, 'Восстановлено файлов: ' . $result['files'] . ".\n");
    if ($result['safety_backup'] !== '') {
        fwrite(STDOUT, 'Копия данных до восстановления: ' . $result['safety_backup'] . "\n");
    }
    fwrite(STDOUT, "Готово. Если сайт был открыт, обновите страницу.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка восстановления: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if (is_array($prepared) && !empty($prepared['temporary']) && is_file($prepared['path'])) {
        @unlink($prepared['path']);
    }
    if (is_dir($tempDirectory)) {
        backupRemoveTree($tempDirectory);
    }
}
exit($exitCode);

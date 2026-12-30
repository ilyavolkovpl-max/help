<?php
declare(strict_types=1);

/**
 * Backup archive validation and restore helpers. Works both for the web
 * restore form and tools/restore-backup.php.
 */

const BACKUP_ALLOWED_TOP_LEVEL = [
    'articles', 'pages', 'uploads', 'icons', 'staging', 'history', 'drafts', 'trash',
    'settings.json', 'page-meta.json', 'site-links.json', 'icon-sets.json',
    'upload-meta.json', 'users.json', 'search-synonyms.json', 'redirects.json',
    'snippets.json', 'schema.json',
    'feedback.jsonl', 'feedback-archive.jsonl', 'feedback-stats.json', 'feedback-status.json',
    'feedback-throttle.json', 'page-views.json', 'audit.jsonl', 'search-log.jsonl',
];
const BACKUP_MAX_ENTRIES = 50000;
const BACKUP_MAX_UNCOMPRESSED_BYTES = 2_000_000_000;
const BACKUP_KEEP_COUNT = 5;

function backupIsValidRelativePath(string $path): bool
{
    if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
        return false;
    }
    if (str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:/', $path) === 1) {
        return false;
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }
    }
    return true;
}

/**
 * Inspect a ZIP archive and return the list of normalised data-relative paths.
 * Throws RuntimeException when the archive is malformed or unsafe.
 */
function backupValidateZip(string $archive): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Модуль ZIP в PHP не включён — восстановление из ZIP недоступно.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Не удалось открыть архив. Убедитесь, что это корректный ZIP-файл.');
    }
    $entries = [];
    $totalBytes = 0;
    try {
        if ($zip->numFiles > BACKUP_MAX_ENTRIES) {
            throw new RuntimeException('В архиве слишком много файлов.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name'])) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (str_ends_with($name, '/')) {
                $name = rtrim($name, '/');
                if ($name === '') {
                    continue;
                }
            }
            if (!str_starts_with($name, 'data/')) {
                throw new RuntimeException('Архив не похож на резервную копию: лишний путь «' . $name . '».');
            }
            $relative = substr($name, 5);
            $top = explode('/', $relative)[0];
            if (!in_array($top, BACKUP_ALLOWED_TOP_LEVEL, true)) {
                continue;
            }
            if (!backupIsValidRelativePath($relative)) {
                throw new RuntimeException('В архиве найден недопустимый путь: ' . $relative);
            }
            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new RuntimeException('Зашифрованные архивы не поддерживаются.');
            }
            $totalBytes += (int) ($stat['size'] ?? 0);
            if ($totalBytes > BACKUP_MAX_UNCOMPRESSED_BYTES) {
                throw new RuntimeException('Архив слишком большой после распаковки.');
            }
            $entries[] = $relative;
        }
    } finally {
        $zip->close();
    }
    if ($entries === []) {
        throw new RuntimeException('В архиве не найдено данных приложения.');
    }
    return $entries;
}

/**
 * Extract a validated archive into a clean temporary directory. Returns the
 * directory containing the restored data files (without leading data/).
 */
function backupExtractZip(string $archive, string $targetDirectory): string
{
    $entries = backupValidateZip($archive);
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0750, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('Не удалось создать временный каталог для восстановления.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('Не удалось открыть архив.');
    }
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name'])) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (!str_starts_with($name, 'data/')) {
                continue;
            }
            $relative = substr(rtrim($name, '/'), 5);
            if ($relative === '') {
                continue;
            }
            $top = explode('/', $relative)[0];
            if (!in_array($top, BACKUP_ALLOWED_TOP_LEVEL, true)) {
                continue;
            }
            $target = $targetDirectory . '/' . $relative;
            if (str_ends_with($name, '/')) {
                if (!is_dir($target)) {
                    @mkdir($target, 0750, true);
                }
                continue;
            }
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                throw new RuntimeException('Не удалось создать каталог: ' . $relative);
            }
            $stream = $zip->getStream($name);
            if ($stream === false) {
                throw new RuntimeException('Не удалось прочитать файл из архива: ' . $relative);
            }
            $out = fopen($target, 'wb');
            if ($out === false) {
                fclose($stream);
                throw new RuntimeException('Не удалось записать файл: ' . $relative);
            }
            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);
            @chmod($target, 0640);
        }
    } finally {
        $zip->close();
    }
    return $targetDirectory;
}

function backupCopyTree(string $source, string $target): void
{
    if (!is_dir($source)) {
        return;
    }
    if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
        throw new RuntimeException('Не удалось создать каталог: ' . $target);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $destination = $target . '/' . $relative;
        if ($item->isDir()) {
            if (!is_dir($destination)) {
                @mkdir($destination, 0750, true);
            }
        } else {
            $parent = dirname($destination);
            if (!is_dir($parent)) {
                @mkdir($parent, 0750, true);
            }
            if (!copy($item->getPathname(), $destination)) {
                throw new RuntimeException('Не удалось скопировать файл: ' . $relative);
            }
            @chmod($destination, 0640);
        }
    }
}

/**
 * Restore allowed data entries from an extracted directory into DATA_DIR.
 * Creates a safety backup copy of the current data first when requested.
 *
 * @return array{files: int, safety_backup: string}
 */
function backupRestoreExtracted(string $extracted, string $dataDir, bool $safetyBackup = true): array
{
    $safety = '';
    if ($safetyBackup) {
        $backupDir = $dataDir . '/backup';
        if (!is_dir($backupDir) && !mkdir($backupDir, 0750, true) && !is_dir($backupDir)) {
            throw new RuntimeException('Не удалось создать каталог резервных копий.');
        }
        $safety = $backupDir . '/before-restore-' . date('Y-m-d-His');
        backupCopyTree($dataDir . '/articles', $safety . '/articles');
        backupCopyTree($dataDir . '/icons', $safety . '/icons');
        foreach (['settings.json', 'page-meta.json', 'site-links.json', 'users.json', 'search-synonyms.json', 'redirects.json'] as $file) {
            if (is_file($dataDir . '/' . $file)) {
                @mkdir($safety, 0750, true);
                @copy($dataDir . '/' . $file, $safety . '/' . $file);
            }
        }
        backupRotateDirectory($backupDir, BACKUP_KEEP_COUNT, 'before-restore-');
    }
    $files = 0;
    foreach (BACKUP_ALLOWED_TOP_LEVEL as $item) {
        $source = $extracted . '/' . $item;
        $target = $dataDir . '/' . $item;
        if (is_dir($source)) {
            if (is_dir($target)) {
                backupRemoveTree($target);
            }
            backupCopyTree($source, $target);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $files++;
                }
            }
        } elseif (is_file($source)) {
            if (!copy($source, $target)) {
                throw new RuntimeException('Не удалось восстановить файл: ' . $item);
            }
            @chmod($target, $item === 'users.json' ? 0600 : 0640);
            $files++;
        }
    }
    if ($files === 0) {
        throw new RuntimeException('В архиве не оказалось файлов для восстановления.');
    }
    return ['files' => $files, 'safety_backup' => $safety];
}

function backupRemoveTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($directory);
}

/**
 * Keep the newest $keep entries in $directory, optionally filtered by prefix,
 * removing older backup files/directories.
 */
/**
 * Build a ZIP archive containing only allowed data entries (without the
 * backup directory itself). Used by server-side backup copies.
 */
function backupBuildZip(string $dataDir, string $archive): void
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Модуль ZIP в PHP не включён — создание архива недоступно.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Не удалось создать ZIP-архив.');
    }
    $added = 0;
    try {
        foreach (BACKUP_ALLOWED_TOP_LEVEL as $item) {
            $path = $dataDir . '/' . $item;
            if (is_file($path)) {
                $zip->addFile($path, 'data/' . $item);
                $added++;
                continue;
            }
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($dataDir) + 1));
                $zip->addFile($entry->getPathname(), 'data/' . $relative);
                $added++;
            }
        }
    } finally {
        $zip->close();
    }
    if ($added === 0) {
        @unlink($archive);
        throw new RuntimeException('Нет данных для резервной копии.');
    }
}

function backupKeepCount(): int
{
    if (function_exists('readSettings')) {
        try {
            $settings = readSettings();
            return max(1, min(50, (int) ($settings['backup_keep'] ?? BACKUP_KEEP_COUNT)));
        } catch (Throwable $error) {
            error_log('Help backup settings read failed: ' . $error->getMessage());
        }
    }
    return BACKUP_KEEP_COUNT;
}

function backupEncryptFile(string $source, string $target, string $key): void
{
    $material = hash('sha256', $key, true);
    $iv = random_bytes(12);
    $tag = '';
    $plain = file_get_contents($source);
    if ($plain === false) {
        throw new RuntimeException('Не удалось прочитать архив для шифрования.');
    }
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $material, OPENSSL_RAW_DATA, $iv, $tag, 'help-backup-v1', 16);
    if ($cipher === false) {
        throw new RuntimeException('Не удалось зашифровать резервную копию.');
    }
    if (file_put_contents($target, 'HELPENC1' . $iv . $tag . $cipher, LOCK_EX) === false) {
        throw new RuntimeException('Не удалось сохранить зашифрованную резервную копию.');
    }
    @chmod($target, 0640);
}

function backupDecryptFile(string $source, string $target, string $key): void
{
    $data = file_get_contents($source);
    if ($data === false || !str_starts_with($data, 'HELPENC1') || strlen($data) < 8 + 12 + 16) {
        throw new RuntimeException('Файл не является зашифрованной резервной копией.');
    }
    $iv = substr($data, 8, 12);
    $tag = substr($data, 20, 16);
    $cipher = substr($data, 36);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag, 'help-backup-v1');
    if ($plain === false) {
        throw new RuntimeException('Не удалось расшифровать резервную копию: проверьте HELP_BACKUP_KEY.');
    }
    if (file_put_contents($target, $plain, LOCK_EX) === false) {
        throw new RuntimeException('Не удалось подготовить расшифрованный архив.');
    }
    @chmod($target, 0640);
}

/**
 * Return a readable ZIP path for a backup. Encrypted .enc archives are
 * decrypted into a temporary file when HELP_BACKUP_KEY is set.
 *
 * @return array{path: string, temporary: bool}
 */
function backupPrepareArchive(string $archive): array
{
    $magic = @file_get_contents($archive, false, null, 0, 8);
    if ($magic !== 'HELPENC1') {
        return ['path' => $archive, 'temporary' => false];
    }
    $key = getenv('HELP_BACKUP_KEY');
    if (!is_string($key) || $key === '') {
        throw new RuntimeException('Архив зашифрован. Задайте переменную окружения HELP_BACKUP_KEY.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'help-decrypt-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить временный файл.');
    }
    backupDecryptFile($archive, $temporary, $key);
    return ['path' => $temporary, 'temporary' => true];
}

function backupVerifyChecksum(string $path): bool
{
    $sidecar = $path . '.sha256';
    if (!is_file($sidecar)) {
        return false;
    }
    $expected = trim((string) @file_get_contents($sidecar));
    $actual = hash_file('sha256', $path);
    return is_string($actual) && $expected !== '' && hash_equals(strtolower($expected), strtolower($actual));
}

/**
 * Create a timestamped ZIP copy in the backup directory and rotate old ones.
 * When backup_encrypt is enabled the archive is encrypted with HELP_BACKUP_KEY.
 * Returns the full path of the created archive.
 */
function backupCreateServerCopy(string $dataDir, string $backupDir): string
{
    if (!is_dir($backupDir) && !mkdir($backupDir, 0750, true) && !is_dir($backupDir)) {
        throw new RuntimeException('Не удалось создать каталог резервных копий.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'help-backup-zip-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить временный файл архива.');
    }
    $encrypt = false;
    if (function_exists('readSettings')) {
        try {
            $settings = readSettings();
            $encrypt = !empty($settings['backup_encrypt']);
        } catch (Throwable $error) {
            error_log('Help backup policy read failed: ' . $error->getMessage());
        }
    }
    $target = $backupDir . '/backup-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
    try {
        backupBuildZip($dataDir, $temporary);
        if ($encrypt) {
            $key = getenv('HELP_BACKUP_KEY');
            if (!is_string($key) || $key === '') {
                throw new RuntimeException('Включено шифрование резервных копий, но не задана переменная окружения HELP_BACKUP_KEY.');
            }
            $target .= '.enc';
            $encryptedTemporary = $target . '.tmp-' . bin2hex(random_bytes(3));
            try {
                backupEncryptFile($temporary, $encryptedTemporary, $key);
                if (!@rename($encryptedTemporary, $target) && !copy($encryptedTemporary, $target)) {
                    throw new RuntimeException('Не удалось сохранить зашифрованную серверную копию.');
                }
            } finally {
                if (is_file($encryptedTemporary)) {
                    @unlink($encryptedTemporary);
                }
            }
        } elseif (!rename($temporary, $target) && !copy($temporary, $target)) {
            throw new RuntimeException('Не удалось сохранить серверную копию.');
        }
        @chmod($target, 0640);
        $checksum = hash_file('sha256', $target);
        if (is_string($checksum)) {
            writeTextAtomic($target . '.sha256', $checksum . PHP_EOL);
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
    backupRotateDirectory($backupDir, backupKeepCount(), 'backup-');
    return $target;
}

function backupListServerCopies(string $backupDir): array
{
    if (!is_dir($backupDir)) {
        return [];
    }
    $items = [];
    foreach (scandir($backupDir) ?: [] as $entry) {
        if (!preg_match('/^backup-.*\.zip(?:\.enc)?$/', $entry)) {
            continue;
        }
        $path = $backupDir . '/' . $entry;
        if (is_file($path)) {
            $items[] = [
                'name' => $entry,
                'size' => (int) filesize($path),
                'time' => (int) filemtime($path),
                'encrypted' => str_ends_with($entry, '.enc'),
                'checksum_ok' => backupVerifyChecksum($path),
            ];
        }
    }
    usort($items, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    return $items;
}

/**
 * Validate a backup archive (including encrypted .enc copies) by extracting
 * it into a temporary directory and checking the restored structure without
 * touching live data.
 *
 * @return array{ok: bool, details: string, articles: int, files: int}
 */
function backupVerifyArchive(string $archive): array
{
    $prepared = null;
    $tempDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        . 'help-verify-' . bin2hex(random_bytes(8));
    try {
        if (!is_file($archive)) {
            throw new RuntimeException('Архив не найден.');
        }
        if (is_file($archive . '.sha256') && !backupVerifyChecksum($archive)) {
            throw new RuntimeException('Контрольная сумма SHA-256 не совпадает.');
        }
        $prepared = backupPrepareArchive($archive);
        backupExtractZip($prepared['path'], $tempDirectory);
        $files = 0;
        $articles = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDirectory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile()) {
                $files++;
                if (str_ends_with(str_replace('\\', '/', $entry->getPathname()), '/articles/' . basename(dirname($entry->getPathname())) . '/article.md')) {
                    $articles++;
                }
            }
        }
        foreach (['settings.json', 'page-meta.json', 'users.json'] as $jsonFile) {
            $path = $tempDirectory . '/' . $jsonFile;
            if (is_file($path) && !is_array(json_decode((string) file_get_contents($path), true))) {
                throw new RuntimeException('Повреждён восстановленный JSON: ' . $jsonFile);
            }
        }
        if ($files === 0) {
            throw new RuntimeException('В архиве не оказалось файлов.');
        }
        return ['ok' => true, 'details' => 'файлов: ' . $files . ', статей: ' . $articles, 'articles' => $articles, 'files' => $files];
    } catch (Throwable $error) {
        return ['ok' => false, 'details' => $error->getMessage(), 'articles' => 0, 'files' => 0];
    } finally {
        if (is_array($prepared) && !empty($prepared['temporary']) && is_file($prepared['path'])) {
            @unlink($prepared['path']);
        }
        if (is_dir($tempDirectory)) {
            backupRemoveTree($tempDirectory);
        }
    }
}

function readBackupVerification(): ?array
{
    if (!is_file(BACKUP_VERIFY_FILE)) {
        return null;
    }
    $decoded = json_decode((string) @file_get_contents(BACKUP_VERIFY_FILE), true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Verify the newest server-side backup and persist the result in
 * data/backup-verify.json.
 */
function backupVerifyLatest(string $backupDir = BACKUP_DIR): array
{
    $copies = backupListServerCopies($backupDir);
    if ($copies === []) {
        $record = [
            'at' => date('c'),
            'timestamp' => time(),
            'name' => '',
            'ok' => false,
            'details' => 'Серверных копий пока нет.',
            'articles' => 0,
            'files' => 0,
        ];
        writeJsonAtomic(BACKUP_VERIFY_FILE, $record);
        return $record;
    }
    $latest = $copies[0];
    $result = backupVerifyArchive($backupDir . '/' . $latest['name']);
    $record = [
        'at' => date('c'),
        'timestamp' => time(),
        'name' => $latest['name'],
        'ok' => $result['ok'],
        'details' => $result['details'],
        'articles' => $result['articles'],
        'files' => $result['files'],
    ];
    writeJsonAtomic(BACKUP_VERIFY_FILE, $record);
    return $record;
}

/**
 * Scheduled restore check (at most once per day). Intended to be called on
 * regular web requests and by tools/backup-verify.php from cron.
 */
function maybeVerifyBackup(): void
{
    try {
        if (!is_dir(BACKUP_DIR) || backupListServerCopies(BACKUP_DIR) === []) {
            return;
        }
        $last = readBackupVerification();
        if (is_array($last) && (int) ($last['timestamp'] ?? 0) > time() - 86400) {
            return;
        }
        backupVerifyLatest(BACKUP_DIR);
    } catch (Throwable $error) {
        error_log('Help scheduled backup verification failed: ' . $error->getMessage());
    }
}

/**
 * Re-encrypt all server-side .zip.enc backups from $oldKey to $newKey and
 * update their SHA-256 sidecars. Files that fail stay untouched.
 *
 * @return array{rotated: string[], failed: array<string, string>}
 */
function backupRotateEncryptionKey(string $oldKey, string $newKey, string $backupDir = BACKUP_DIR): array
{
    if ($oldKey === '' || $newKey === '') {
        throw new RuntimeException('Укажите старый и новый ключ шифрования.');
    }
    $rotated = [];
    $failed = [];
    foreach (glob($backupDir . '/backup-*.zip.enc') ?: [] as $path) {
        $name = basename($path);
        $plain = '';
        $encrypted = '';
        try {
            if (is_file($path . '.sha256') && !backupVerifyChecksum($path)) {
                throw new RuntimeException('Контрольная сумма SHA-256 не совпадает.');
            }
            $plain = tempnam(sys_get_temp_dir(), 'help-rotate-plain-');
            $encrypted = tempnam(sys_get_temp_dir(), 'help-rotate-enc-');
            if ($plain === false || $encrypted === false) {
                throw new RuntimeException('Не удалось подготовить временные файлы.');
            }
            backupDecryptFile($path, $plain, $oldKey);
            backupEncryptFile($plain, $encrypted, $newKey);
            // Validate that the new archive decrypts with the new key before replacing.
            $check = tempnam(sys_get_temp_dir(), 'help-rotate-check-');
            if ($check === false) {
                throw new RuntimeException('Не удалось проверить новый ключ.');
            }
            try {
                backupDecryptFile($encrypted, $check, $newKey);
            } finally {
                @unlink($check);
            }
            if (!@rename($encrypted, $path)) {
                if (!@copy($encrypted, $path)) {
                    throw new RuntimeException('Не удалось сохранить перешифрованный архив.');
                }
                @unlink($encrypted);
            }
            $encrypted = '';
            @chmod($path, 0640);
            $checksum = hash_file('sha256', $path);
            if (is_string($checksum)) {
                writeTextAtomic($path . '.sha256', $checksum . PHP_EOL);
            }
            $rotated[] = $name;
        } catch (Throwable $error) {
            $failed[$name] = $error->getMessage();
        } finally {
            if ($plain !== '' && is_file($plain)) {
                @unlink($plain);
            }
            if ($encrypted !== '' && is_file($encrypted)) {
                @unlink($encrypted);
            }
        }
    }
    return ['rotated' => $rotated, 'failed' => $failed];
}

function backupRotateDirectory(string $directory, int $keep = BACKUP_KEEP_COUNT, string $prefix = ''): void
{
    $items = [];
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if ($prefix !== '' && !str_starts_with($entry, $prefix)) {
            continue;
        }
        if (str_ends_with($entry, '.sha256')) {
            continue;
        }
        $path = $directory . '/' . $entry;
        $items[] = ['name' => $entry, 'path' => $path, 'time' => (int) filemtime($path)];
    }
    usort($items, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    foreach (array_slice($items, max(1, $keep)) as $item) {
        if (is_dir($item['path'])) {
            backupRemoveTree($item['path']);
        } else {
            @unlink($item['path']);
            @unlink($item['path'] . '.sha256');
        }
    }
}

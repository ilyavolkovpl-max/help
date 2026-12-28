<?php
declare(strict_types=1);

/**
 * Verify data directory integrity, schema and search index.
 *
 * Usage:
 *   php tools/check-data.php [--json]
 *
 * Exits with code 1 when any problems are found.
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$json = in_array('--json', $args, true);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    fwrite(STDOUT, "Использование: php tools/check-data.php [--json]\n");
    exit(0);
}

try {
    migrateSchema();
    if (!is_file(SEARCH_INDEX_FILE)) {
        rebuildSearchIndex();
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка миграции: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

$issues = integrityIssues();
foreach (backupListServerCopies(BACKUP_DIR) as $copy) {
    if (is_file(BACKUP_DIR . '/' . $copy['name'] . '.sha256') && empty($copy['checksum_ok'])) {
        $issues[] = 'Не совпадает контрольная сумма резервной копии: ' . $copy['name'];
    }
}
$indexCount = count(readSearchIndex());
$pagesCount = count(getPages());
if ($indexCount !== $pagesCount) {
    $issues[] = 'Поисковый индекс устарел: статей ' . $pagesCount . ', в индексе ' . $indexCount;
}

if ($json) {
    fwrite(STDOUT, json_encode([
        'ok' => $issues === [],
        'issues' => $issues,
        'pages' => $pagesCount,
        'indexed' => $indexCount,
        'schema' => SCHEMA_VERSION,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
} else {
    if ($issues === []) {
        fwrite(STDOUT, 'Данные в порядке: статей ' . $pagesCount . ', поисковый индекс актуален, схема v' . SCHEMA_VERSION . '.' . PHP_EOL);
    } else {
        foreach ($issues as $issue) {
            fwrite(STDOUT, 'Проблема: ' . $issue . PHP_EOL);
        }
    }
}
exit($issues === [] ? 0 : 1);

<?php
declare(strict_types=1);

/**
 * Rebuild the server-side search index and schema metadata.
 *
 * Usage:
 *   php tools/search-reindex.php
 */

require __DIR__ . '/bootstrap.php';

try {
    migrateSchema();
    rebuildSearchIndex();
    $pages = getPages();
    fwrite(STDOUT, 'Поисковый индекс пересобран: статей ' . count($pages) . '.' . PHP_EOL);
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

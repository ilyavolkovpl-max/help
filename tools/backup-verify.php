<?php
declare(strict_types=1);

/**
 * Verify that the newest server-side backup can be restored (extract + JSON
 * checks) without touching live data. Intended for cron / Task Scheduler:
 *
 *   php tools/backup-verify.php [--json] [--all]
 *
 * Results are stored in data/backup-verify.json and shown on the status page.
 */

require __DIR__ . '/bootstrap.php';

$args = array_slice($argv, 1);
$json = in_array('--json', $args, true);
$all = in_array('--all', $args, true);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    fwrite(STDOUT, "Использование: php tools/backup-verify.php [--json] [--all]\n");
    exit(0);
}

try {
    if ($all) {
        $records = [];
        foreach (backupListServerCopies(BACKUP_DIR) as $copy) {
            $result = backupVerifyArchive(BACKUP_DIR . '/' . $copy['name']);
            $records[] = ['name' => $copy['name']] + $result;
        }
        $latest = backupVerifyLatest(BACKUP_DIR);
        $ok = $latest['ok'] && !in_array(false, array_column($records, 'ok'), true);
    } else {
        $latest = backupVerifyLatest(BACKUP_DIR);
        $records = [$latest];
        $ok = $latest['ok'];
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Ошибка проверки: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

if ($json) {
    fwrite(STDOUT, json_encode(['ok' => $ok, 'latest' => $latest, 'checked' => $records], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);
} else {
    foreach ($records as $record) {
        $status = !empty($record['ok']) ? 'OK' : 'ОШИБКА';
        fwrite(STDOUT, '[' . $status . '] ' . ((string) ($record['name'] ?? '') !== '' ? (string) $record['name'] : '—')
            . ' — ' . (string) ($record['details'] ?? '') . PHP_EOL);
    }
    fwrite(STDOUT, 'Результат сохранён в data/backup-verify.json.' . PHP_EOL);
}
exit($ok ? 0 : 1);

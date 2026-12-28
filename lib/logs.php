<?php
declare(strict_types=1);

// JSONL logs: reading, rotation, retention and filtering.

function readJsonLines(string $path, int $limit = 0): array
{
    if (!is_file($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }
    if ($limit > 0) {
        $lines = array_slice($lines, -$limit);
    }
    $entries = [];
    foreach ($lines as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }
    return $entries;
}

function rotateJsonLog(string $path, int $maxBytes = LOG_MAX_BYTES, int $maxFiles = LOG_MAX_FILES): void
{
    if (!is_file($path) || (int) @filesize($path) < $maxBytes) {
        return;
    }
    for ($index = $maxFiles - 1; $index >= 1; $index--) {
        $source = $path . '.' . $index;
        $target = $path . '.' . ($index + 1);
        if (is_file($source)) {
            if ($index === $maxFiles - 1) {
                @unlink($source);
            } else {
                @rename($source, $target);
            }
        }
    }
    @rename($path, $path . '.1');
}

function pruneJsonLog(string $path, int $retentionDays): void
{
    if ($retentionDays <= 0 || !is_file($path)) {
        return;
    }
    $cutoff = time() - $retentionDays * 86400;
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false || $lines === []) {
        return;
    }
    $kept = [];
    foreach ($lines as $line) {
        $entry = json_decode($line, true);
        $timestamp = is_array($entry) ? (int) strtotime((string) ($entry['at'] ?? '')) : 0;
        if ($timestamp <= 0 || $timestamp >= $cutoff) {
            $kept[] = $line;
        }
    }
    if (count($kept) !== count($lines)) {
        writeTextAtomic($path, $kept === [] ? '' : implode(PHP_EOL, $kept) . PHP_EOL);
    }
}

function appendJsonLine(string $path, array $entry): void
{
    rotateJsonLog($path);
    $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Не удалось записать журнал: ' . basename($path));
    }
}

function auditLog(string $action, string $details = ''): void
{
    try {
        $ua = describeUserAgent();
        $settings = readSettings();
        $entry = [
            'at' => date('c'),
            'actor' => (string) (currentUser()['username'] ?? 'система'),
            'action' => $action,
            'details' => $details,
            'ip' => !empty($settings['audit_store_ip']) ? (string) ($_SERVER['REMOTE_ADDR'] ?? '') : '',
            'ua' => $ua['label'],
            'browser' => $ua['browser'],
            'os' => $ua['os'],
            'device' => $ua['device'],
        ];
        appendJsonLine(AUDIT_FILE, $entry);
        pruneJsonLog(AUDIT_FILE, (int) ($settings['audit_retention_days'] ?? 0));
    } catch (Throwable $error) {
        error_log('Help audit log failed: ' . $error->getMessage());
    }
}

function searchLogEntries(int $limit = 5000): array
{
    return readJsonLines(SEARCH_LOG_FILE, $limit);
}

function auditEntries(int $limit = 200, int $offset = 0, string $query = '', array $filters = []): array
{
    $entries = array_reverse(readJsonLines(AUDIT_FILE));
    $needle = lowerText(trim($query));
    $actor = lowerText(trim((string) ($filters['actor'] ?? '')));
    $from = trim((string) ($filters['from'] ?? ''));
    $to = trim((string) ($filters['to'] ?? ''));
    $fromTs = validReviewDate($from) !== null ? (new DateTimeImmutable($from . ' 00:00:00'))->getTimestamp() : 0;
    $toTs = validReviewDate($to) !== null ? (new DateTimeImmutable($to . ' 23:59:59'))->getTimestamp() : 0;
    if ($needle !== '' || $actor !== '' || $fromTs > 0 || $toTs > 0) {
        $entries = array_values(array_filter($entries, static function (array $entry) use ($needle, $actor, $fromTs, $toTs): bool {
            if ($actor !== '' && lowerText((string) ($entry['actor'] ?? '')) !== $actor) {
                return false;
            }
            if ($fromTs > 0 || $toTs > 0) {
                $timestamp = (int) strtotime((string) ($entry['at'] ?? ''));
                if ($fromTs > 0 && $timestamp < $fromTs) {
                    return false;
                }
                if ($toTs > 0 && $timestamp > $toTs) {
                    return false;
                }
            }
            if ($needle !== '') {
                $haystack = lowerText(implode(' ', [
                    (string) ($entry['actor'] ?? ''),
                    (string) ($entry['action'] ?? ''),
                    (string) ($entry['details'] ?? ''),
                    (string) ($entry['ua'] ?? ''),
                    (string) ($entry['ip'] ?? ''),
                ]));
                return str_contains($haystack, $needle);
            }
            return true;
        }));
    }
    if ($limit > 0) {
        return array_slice($entries, max(0, $offset), $limit);
    }
    return $entries;
}

function auditCount(string $query = '', array $filters = []): int
{
    return count(auditEntries(0, 0, $query, $filters));
}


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

/**
 * HMAC key protecting the audit log chain. The key comes from HELP_AUDIT_KEY
 * or is generated once in data/audit.key (mode 0600).
 */
function auditIntegrityKey(bool $create = true): string
{
    $env = getenv('HELP_AUDIT_KEY');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    if (is_file(AUDIT_KEY_FILE)) {
        $stored = trim((string) @file_get_contents(AUDIT_KEY_FILE));
        if ($stored !== '') {
            return $stored;
        }
    }
    if (!$create) {
        return '';
    }
    $key = bin2hex(random_bytes(32));
    withFileLock(AUDIT_KEY_FILE . '.lock', static function () use ($key): void {
        if (is_file(AUDIT_KEY_FILE) && trim((string) @file_get_contents(AUDIT_KEY_FILE)) !== '') {
            return;
        }
        writeTextAtomic(AUDIT_KEY_FILE, $key . PHP_EOL, 0600);
    });
    return $key;
}

function auditMacPayload(array $entry): string
{
    unset($entry['mac']);
    return json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function auditEntryMac(array $entry, string $key): string
{
    return hash_hmac('sha256', auditMacPayload($entry), $key);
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
        $key = auditIntegrityKey();
        withFileLock(AUDIT_FILE . '.lock', static function () use ($entry, $key): void {
            rotateJsonLog(AUDIT_FILE);
            $previous = '';
            if (is_file(AUDIT_FILE)) {
                $lines = file(AUDIT_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines) && $lines !== []) {
                    $last = json_decode((string) end($lines), true);
                    if (is_array($last) && isset($last['mac']) && is_string($last['mac'])) {
                        $previous = $last['mac'];
                    }
                }
            }
            $entry['prev'] = $previous !== '' ? $previous : 'genesis';
            $entry['mac'] = auditEntryMac($entry, $key);
            $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (file_put_contents(AUDIT_FILE, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('Не удалось записать журнал действий.');
            }
        });
        pruneJsonLog(AUDIT_FILE, (int) ($settings['audit_retention_days'] ?? 0));
    } catch (Throwable $error) {
        error_log('Help audit log failed: ' . $error->getMessage());
    }
}

/**
 * Verify the HMAC chain of data/audit.jsonl. Legacy unsigned entries at the
 * beginning of a migrated log are skipped; every signed entry after them must
 * carry a valid signature and reference the previous MAC.
 *
 * @return array{ok: bool, checked: int, reason: string, broken_at: int}
 */
function verifyAuditChain(?array $entries = null, ?string $key = null): array
{
    $entries ??= readJsonLines(AUDIT_FILE);
    $key ??= auditIntegrityKey(false);
    $checked = 0;
    $previous = '';
    $started = false;
    foreach ($entries as $index => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $mac = isset($entry['mac']) && is_string($entry['mac']) ? $entry['mac'] : '';
        if ($mac === '') {
            if ($started) {
                return ['ok' => false, 'checked' => $checked, 'reason' => 'Запись без подписи после подписанных', 'broken_at' => (int) $index + 1];
            }
            continue;
        }
        if ($key === '') {
            return ['ok' => false, 'checked' => $checked, 'reason' => 'Ключ проверки журнала недоступен', 'broken_at' => (int) $index + 1];
        }
        if ($started) {
            $entryPrev = isset($entry['prev']) && is_string($entry['prev']) ? $entry['prev'] : '';
            if (!hash_equals($previous, $entryPrev)) {
                return ['ok' => false, 'checked' => $checked, 'reason' => 'Разорвана цепочка предыдущих подписей', 'broken_at' => (int) $index + 1];
            }
        }
        $expected = auditEntryMac($entry, $key);
        if (!hash_equals($expected, $mac)) {
            return ['ok' => false, 'checked' => $checked, 'reason' => 'Неверная HMAC-подпись записи', 'broken_at' => (int) $index + 1];
        }
        $previous = $mac;
        $started = true;
        $checked++;
    }
    return ['ok' => true, 'checked' => $checked, 'reason' => $checked === 0 ? 'Подписанных записей пока нет' : 'Цепочка подписей верна', 'broken_at' => 0];
}

function loginLog(string $username, string $event, string $details = '', string $status = 'success'): void
{
    try {
        $ua = describeUserAgent();
        appendJsonLine(LOGIN_LOG_FILE, [
            'at' => date('c'),
            'username' => $username !== '' ? $username : '—',
            'event' => $event,
            'status' => $status,
            'details' => $details,
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'ua' => $ua['label'],
            'browser' => $ua['browser'],
            'os' => $ua['os'],
            'device' => $ua['device'],
        ]);
    } catch (Throwable $error) {
        error_log('Help login log failed: ' . $error->getMessage());
    }
}

function loginLogEventLabel(string $event): string
{
    return match ($event) {
        'login' => 'Успешный вход',
        'login_failed' => 'Неудачная попытка входа',
        'logout' => 'Выход',
        'password_changed' => 'Смена пароля',
        'passkey_registered' => 'Passkey добавлен',
        'passkey_removed' => 'Passkey удалён',
        'passkey_login' => 'Вход по passkey',
        '2fa_enabled' => '2FA включена',
        '2fa_disabled' => '2FA отключена',
        default => $event,
    };
}

function loginLogEntries(int $limit = 0, string $query = ''): array
{
    $entries = array_reverse(readJsonLines(LOGIN_LOG_FILE));
    $needle = lowerText(trim($query));
    if ($needle !== '') {
        $entries = array_values(array_filter($entries, static function (array $entry) use ($needle): bool {
            $haystack = lowerText(implode(' ', [
                (string) ($entry['username'] ?? ''),
                (string) ($entry['event'] ?? ''),
                loginLogEventLabel((string) ($entry['event'] ?? '')),
                (string) ($entry['details'] ?? ''),
                (string) ($entry['ip'] ?? ''),
                (string) ($entry['ua'] ?? ''),
            ]));
            return str_contains($haystack, $needle);
        }));
    }
    return $limit > 0 ? array_slice($entries, 0, $limit) : $entries;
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


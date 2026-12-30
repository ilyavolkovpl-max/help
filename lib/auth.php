<?php
declare(strict_types=1);

// Accounts, sessions and login throttling.

function currentUser(): ?array
{
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user) || !isset($user['username']) || !is_string($user['username'])) {
        return null;
    }
    $lastSeen = (int) ($_SESSION['last_seen'] ?? 0);
    if ($lastSeen > 0 && time() - $lastSeen > SESSION_TIMEOUT_SECONDS) {
        unset($_SESSION['user'], $_SESSION['last_seen']);
        return null;
    }
    $_SESSION['last_seen'] = time();
    return $user;
}

function readActiveSessions(): array
{
    if (!is_file(SESSIONS_FILE)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents(SESSIONS_FILE), true);
    return is_array($decoded) && is_array($decoded['sessions'] ?? null) ? $decoded['sessions'] : [];
}

function updateActiveSessions(callable $update): array
{
    return withFileLock(SESSIONS_FILE . '.lock', static function () use ($update): array {
        $sessions = $update(readActiveSessions());
        $cutoff = time() - 30 * 86400;
        foreach ($sessions as $id => $entry) {
            if (!is_array($entry) || (int) ($entry['last_seen'] ?? $entry['created'] ?? 0) < $cutoff) {
                unset($sessions[$id]);
            }
        }
        writeJsonAtomic(SESSIONS_FILE, ['sessions' => $sessions]);
        return $sessions;
    });
}

function registerActiveSession(string $username): void
{
    if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['sid'])) {
        $_SESSION['sid'] = bin2hex(random_bytes(16));
    }
    $sid = (string) ($_SESSION['sid'] ?? '');
    if ($sid === '') {
        return;
    }
    $client = describeUserAgent();
    $settings = readSettings();
    updateActiveSessions(static function (array $sessions) use ($sid, $username, $client, $settings): array {
        $existing = is_array($sessions[$sid] ?? null) ? $sessions[$sid] : [];
        $sessions[$sid] = [
            'username' => $username,
            'ua' => $client['label'],
            'ip' => !empty($settings['audit_store_ip']) ? (string) ($_SERVER['REMOTE_ADDR'] ?? '') : '',
            'created' => (int) ($existing['created'] ?? time()),
            'last_seen' => time(),
        ];
        return $sessions;
    });
}

function touchActiveSession(string $username): bool
{
    $sid = (string) ($_SESSION['sid'] ?? '');
    if ($sid === '') {
        return false;
    }
    $valid = false;
    try {
        updateActiveSessions(static function (array $sessions) use ($sid, $username, &$valid): array {
            if (!isset($sessions[$sid]) || !is_array($sessions[$sid])
                || !hash_equals((string) ($sessions[$sid]['username'] ?? ''), $username)) {
                $valid = false;
                return $sessions;
            }
            $sessions[$sid]['last_seen'] = time();
            $valid = true;
            return $sessions;
        });
    } catch (Throwable $error) {
        error_log('Help session registry update failed: ' . $error->getMessage());
        return true;
    }
    return $valid;
}

function removeActiveSession(?string $sid = null): void
{
    $sid ??= (string) ($_SESSION['sid'] ?? '');
    if ($sid === '') {
        return;
    }
    try {
        updateActiveSessions(static function (array $sessions) use ($sid): array {
            unset($sessions[$sid]);
            return $sessions;
        });
    } catch (Throwable $error) {
        error_log('Help session registry cleanup failed: ' . $error->getMessage());
    }
}

function removeOtherActiveSessions(string $username): int
{
    $current = (string) ($_SESSION['sid'] ?? '');
    $removed = 0;
    try {
        updateActiveSessions(static function (array $sessions) use ($username, $current, &$removed): array {
            foreach ($sessions as $sid => $entry) {
                if ($sid !== $current && is_array($entry) && (string) ($entry['username'] ?? '') === $username) {
                    unset($sessions[$sid]);
                    $removed++;
                }
            }
            return $sessions;
        });
    } catch (Throwable $error) {
        error_log('Help session registry cleanup failed: ' . $error->getMessage());
    }
    return $removed;
}

function revokeActiveSession(string $username, string $sid): bool
{
    if ($sid === '' || $sid === (string) ($_SESSION['sid'] ?? '')) {
        return false;
    }
    $removed = false;
    updateActiveSessions(static function (array $sessions) use ($username, $sid, &$removed): array {
        if (isset($sessions[$sid]) && is_array($sessions[$sid]) && (string) ($sessions[$sid]['username'] ?? '') === $username) {
            unset($sessions[$sid]);
            $removed = true;
        }
        return $sessions;
    });
    return $removed;
}

function normalizeUserRole(string $role): string
{
    return in_array($role, ['admin', 'editor', 'observer'], true) ? $role : 'editor';
}

function userRoleLabel(string $role): string
{
    return match ($role) {
        'admin' => 'Администратор',
        'observer' => 'Наблюдатель',
        default => 'Редактор',
    };
}

/**
 * Verify the current session against users.json and return the account.
 * $allowedRoles restricts which roles may use the current endpoint.
 */
function requireAuthenticated(array $allowedRoles = ['admin', 'editor', 'observer']): array
{
    $user = currentUser();
    if ($user === null) {
        redirectTo('action=login');
    }
    foreach (readUsers() as $candidate) {
        if (is_array($candidate)
            && isset($candidate['username'])
            && is_string($candidate['username'])
            && hash_equals($candidate['username'], $user['username'])) {
            $version = (int) ($candidate['session_version'] ?? 0);
            $sessionVersion = (int) ($user['sv'] ?? 0);
            if ($version !== $sessionVersion) {
                unset($_SESSION['user'], $_SESSION['last_seen']);
                session_regenerate_id(true);
                redirectTo('action=login');
            }
            if (!touchActiveSession((string) $candidate['username'])) {
                unset($_SESSION['user'], $_SESSION['last_seen']);
                session_regenerate_id(true);
                redirectTo('action=login');
            }
            $role = normalizeUserRole((string) ($candidate['role'] ?? 'editor'));
            if (!in_array($role, $allowedRoles, true)) {
                http_response_code(403);
                $message = $role === 'observer'
                    ? 'Наблюдатель может только просматривать админку.'
                    : 'Эта страница доступна только администратору.';
                exit($message);
            }
            $_SESSION['user'] = ['username' => $candidate['username'], 'role' => $role, 'sv' => $version];
            $_SESSION['last_seen'] = time();
            return ['username' => $candidate['username'], 'role' => $role, 'sv' => $version];
        }
    }

    unset($_SESSION['user'], $_SESSION['last_seen']);
    session_regenerate_id(true);
    redirectTo('action=login');
}

/**
 * Editors and administrators may change content. Observers are read-only.
 */
function requireEditor(): array
{
    return requireAuthenticated(['admin', 'editor']);
}

function requireAdmin(): array
{
    return requireAuthenticated(['admin']);
}

/**
 * Read-only administrative screens are available to administrators and observers.
 */
function requireAdminRead(): array
{
    return requireAuthenticated(['admin', 'observer']);
}

function loginAttemptKey(string $username): string
{
    return hash('sha256', lowerText(trim($username)) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

function readLoginAttempts(): array
{
    if (!is_file(LOGIN_ATTEMPTS_FILE)) {
        return [];
    }
    $contents = file_get_contents(LOGIN_ATTEMPTS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['attempts']) && is_array($decoded['attempts'])
        ? $decoded['attempts']
        : [];
}

function updateLoginAttempts(callable $update): array
{
    $lock = fopen(LOGIN_ATTEMPTS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось проверить попытки входа.');
    }
    try {
        $attempts = $update(readLoginAttempts());
        $cutoff = time() - 86_400;
        foreach ($attempts as $key => $entry) {
            if (!is_array($entry) || (int) ($entry['last'] ?? 0) < $cutoff) {
                unset($attempts[$key]);
            }
        }
        writeJsonAtomic(LOGIN_ATTEMPTS_FILE, ['attempts' => $attempts]);
        return $attempts;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function loginLockSeconds(string $username): int
{
    $entry = readLoginAttempts()[loginAttemptKey($username)] ?? null;
    if (!is_array($entry)) {
        return 0;
    }
    return max(0, (int) ($entry['blocked_until'] ?? 0) - time());
}

function registerLoginFailure(string $username): void
{
    $key = loginAttemptKey($username);
    updateLoginAttempts(static function (array $attempts) use ($key): array {
        $now = time();
        $entry = is_array($attempts[$key] ?? null) ? $attempts[$key] : ['count' => 0, 'first' => $now];
        if ($now - (int) ($entry['first'] ?? 0) > LOGIN_WINDOW_SECONDS) {
            $entry = ['count' => 0, 'first' => $now];
        }
        $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
        $entry['last'] = $now;
        if ($entry['count'] >= LOGIN_MAX_ATTEMPTS) {
            $entry['blocked_until'] = $now + LOGIN_LOCK_SECONDS;
        }
        $attempts[$key] = $entry;
        return $attempts;
    });
}

function clearLoginFailures(string $username): void
{
    $key = loginAttemptKey($username);
    updateLoginAttempts(static function (array $attempts) use ($key): array {
        unset($attempts[$key]);
        return $attempts;
    });
}

function ensureAdminAccount(): void
{
    static $checked = false;
    if ($checked || !is_file(USERS_FILE)) {
        return;
    }
    $checked = true;
    $users = readUsers();
    foreach ($users as $candidate) {
        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
            return;
        }
    }
    if ($users === []) {
        return;
    }
    $promoted = '';
    updateUsers(static function (array $users) use (&$promoted): array {
        foreach ($users as &$candidate) {
            if (is_array($candidate) && isset($candidate['username'])) {
                $candidate['role'] = 'admin';
                $promoted = (string) $candidate['username'];
                break;
            }
        }
        unset($candidate);
        return $users;
    });
    if (isset($_SESSION['user']['username'])
        && $promoted !== ''
        && hash_equals((string) $_SESSION['user']['username'], $promoted)) {
        $_SESSION['user']['role'] = 'admin';
    }
}

/**
 * Establish an authenticated session for $candidate without redirecting.
 * Shared by password/TOTP, OIDC and passkey sign-in.
 */
function completeLogin(array $candidate, string $method = 'password'): void
{
    $username = (string) $candidate['username'];
    clearLoginFailures($username);
    session_regenerate_id(true);
    $version = (int) ($candidate['session_version'] ?? 0);
    $client = describeUserAgent();
    $previousAt = (int) ($candidate['last_login_at'] ?? 0);
    $previousUa = (string) ($candidate['last_login_ua'] ?? '');
    $previousKey = (string) ($candidate['last_login_key'] ?? '');
    try {
        updateUsers(static function (array $users) use ($username, $client): array {
            foreach ($users as &$account) {
                if (is_array($account)
                    && isset($account['username'])
                    && hash_equals((string) $account['username'], $username)) {
                    $account['last_login_at'] = time();
                    $account['last_login_ua'] = $client['label'];
                    $account['last_login_key'] = $client['key'];
                    break;
                }
            }
            unset($account);
            return $users;
        });
    } catch (Throwable $loginInfoError) {
        error_log('Help last login update failed: ' . $loginInfoError->getMessage());
    }
    $role = normalizeUserRole((string) ($candidate['role'] ?? 'editor'));
    $_SESSION['user'] = ['username' => $username, 'role' => $role, 'sv' => $version];
    $_SESSION['last_seen'] = time();
    $_SESSION['sid'] = bin2hex(random_bytes(16));
    registerActiveSession($username);
    $uaChanged = $previousKey !== '' && !hash_equals($previousKey, $client['key']);
    $_SESSION['login_info'] = [
        'at' => time(),
        'ua' => $client['label'],
        'prev_at' => $previousAt,
        'prev_ua' => $previousUa,
        'ua_changed' => $uaChanged,
        'method' => $method,
    ];
    unset($_SESSION['pending_2fa'], $_SESSION['totp_setup_secret'], $_SESSION['webauthn_challenge']);
    auditLog('Вход', $username . ' · ' . $method);
    loginLog($username, 'login', 'Успешный вход (' . $method . ')', 'success');
    dispatchWebhook('user.login', [
        'username' => $username,
        'role' => $role,
        'method' => $method,
        'client' => $client['label'],
        'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        'previous_login_at' => $previousAt,
        'client_changed' => $uaChanged,
    ]);
    $_SESSION['flash'] = 'Вы вошли как ' . mb_strtolower(userRoleLabel($role), 'UTF-8') . '.';
}

function finishLogin(array $candidate, string $method = 'password'): never
{
    completeLogin($candidate, $method);
    redirectTo();
}

function readUsers(): array
{
    if (!is_file(USERS_FILE)) {
        return [];
    }

    $contents = file_get_contents(USERS_FILE);
    $users = $contents === false ? null : json_decode($contents, true);
    if (!is_array($users) || !isset($users['users']) || !is_array($users['users'])) {
        throw new RuntimeException('Файл data/users.json повреждён или имеет неверный формат.');
    }
    return $users['users'];
}

function persistUsers(array $users): void
{
    $json = json_encode(['users' => $users], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $temporary = tempnam(DATA_DIR, 'users-');
    if ($temporary === false) {
        throw new RuntimeException('Не удалось подготовить файл пользователей.');
    }
    try {
        if (file_put_contents($temporary, $json . PHP_EOL, LOCK_EX) === false
            || !chmod($temporary, 0600)
            || !rename($temporary, USERS_FILE)) {
            throw new RuntimeException('Не удалось сохранить файл пользователей.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function writeUsers(array $users, bool $onlyIfMissing = false): bool
{
    $lock = fopen(DATA_DIR . '/users.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать файл пользователей.');
    }

    try {
        if ($onlyIfMissing && is_file(USERS_FILE)) {
            return false;
        }
        persistUsers($users);
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function updateUsers(callable $update): array
{
    $lock = fopen(DATA_DIR . '/users.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось заблокировать файл пользователей.');
    }

    try {
        $users = $update(readUsers());
        if (!is_array($users)) {
            throw new RuntimeException('Не удалось обновить список редакторов.');
        }
        persistUsers($users);
        return $users;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function generateBackupCodes(int $count = 8): array
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = '';
        for ($j = 0; $j < 8; $j++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}

function normalizeBackupCode(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
}

function backupCodeHash(string $code): string
{
    return hash('sha256', normalizeBackupCode($code));
}

/**
 * Consume a one-time backup code for 2FA login. Returns true when matched.
 */
function consumeBackupCode(string $username, string $code): bool
{
    $normalized = normalizeBackupCode($code);
    if (strlen($normalized) !== 8) {
        return false;
    }
    $matched = false;
    updateUsers(static function (array $users) use ($username, $normalized, &$matched): array {
        foreach ($users as &$candidate) {
            if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], $username)) {
                $codes = is_array($candidate['backup_codes'] ?? null) ? $candidate['backup_codes'] : [];
                $hash = backupCodeHash($normalized);
                foreach ($codes as $index => $stored) {
                    if (is_string($stored) && hash_equals($stored, $hash)) {
                        unset($codes[$index]);
                        $candidate['backup_codes'] = array_values($codes);
                        $matched = true;
                        break;
                    }
                }
                break;
            }
        }
        unset($candidate);
        return $users;
    });
    return $matched;
}

function rateLimitKey(string $key): string
{
    return hash('sha256', $key);
}

function rateLimitBlockedSeconds(string $key, int $max, int $window): int
{
    if (!is_file(RATE_LIMIT_FILE)) {
        return 0;
    }
    $key = rateLimitKey($key);
    $decoded = json_decode((string) @file_get_contents(RATE_LIMIT_FILE), true);
    $entry = is_array($decoded) ? ($decoded['buckets'][$key] ?? null) : null;
    if (!is_array($entry)) {
        return 0;
    }
    $blockedUntil = (int) ($entry['blocked_until'] ?? 0);
    if ($blockedUntil > time()) {
        return $blockedUntil - time();
    }
    $cutoff = time() - $window;
    $hits = array_filter((array) ($entry['hits'] ?? []), static fn($hit): bool => (int) $hit >= $cutoff);
    return count($hits) >= $max ? $window : 0;
}

function rateLimitRegister(string $key, int $max, int $window): int
{
    $key = rateLimitKey($key);
    $blocked = 0;
    try {
        withFileLock(RATE_LIMIT_FILE . '.lock', static function () use ($key, $max, $window, &$blocked): void {
            $decoded = is_file(RATE_LIMIT_FILE) ? json_decode((string) @file_get_contents(RATE_LIMIT_FILE), true) : [];
            $buckets = is_array($decoded) && is_array($decoded['buckets'] ?? null) ? $decoded['buckets'] : [];
            $now = time();
            $cutoff = $now - $window;
            $entry = is_array($buckets[$key] ?? null) ? $buckets[$key] : [];
            $hits = array_values(array_filter((array) ($entry['hits'] ?? []), static fn($hit): bool => (int) $hit >= $cutoff));
            $hits[] = $now;
            if (count($hits) >= $max) {
                $entry['blocked_until'] = $now + $window;
                $blocked = $window;
            }
            $entry['hits'] = array_slice($hits, -max($max * 2, 20));
            $buckets[$key] = $entry;
            foreach ($buckets as $bucketKey => $bucket) {
                if (!is_array($bucket) || (int) ($bucket['blocked_until'] ?? 0) < $now - 86400 && max(array_map('intval', (array) ($bucket['hits'] ?? [0]))) < $cutoff) {
                    unset($buckets[$bucketKey]);
                }
            }
            writeJsonAtomic(RATE_LIMIT_FILE, ['buckets' => $buckets]);
        });
    } catch (Throwable $error) {
        error_log('Help rate limit update failed: ' . $error->getMessage());
    }
    return $blocked;
}

function rateLimitClear(string $key): void
{
    if (!is_file(RATE_LIMIT_FILE)) {
        return;
    }
    $key = rateLimitKey($key);
    try {
        withFileLock(RATE_LIMIT_FILE . '.lock', static function () use ($key): void {
            $decoded = is_file(RATE_LIMIT_FILE) ? json_decode((string) @file_get_contents(RATE_LIMIT_FILE), true) : [];
            $buckets = is_array($decoded) && is_array($decoded['buckets'] ?? null) ? $decoded['buckets'] : [];
            unset($buckets[$key]);
            writeJsonAtomic(RATE_LIMIT_FILE, ['buckets' => $buckets]);
        });
    } catch (Throwable $error) {
        error_log('Help rate limit cleanup failed: ' . $error->getMessage());
    }
}


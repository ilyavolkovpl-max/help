<?php
declare(strict_types=1);

$timezone = getenv('HELP_TIMEZONE');
date_default_timezone_set(is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Yekaterinburg');

const ROOT = __DIR__ . '/..';
const DATA_DIR = ROOT . '/data';
const PAGES_DIR = DATA_DIR . '/pages';
const ARTICLES_DIR = DATA_DIR . '/articles';
const UPLOADS_DIR = DATA_DIR . '/uploads';
const STAGING_DIR = DATA_DIR . '/staging';
const ICONS_DIR = DATA_DIR . '/icons';
const ICON_SETS_FILE = DATA_DIR . '/icon-sets.json';
const USERS_FILE = DATA_DIR . '/users.json';
const SITE_LINKS_FILE = DATA_DIR . '/site-links.json';
const SETTINGS_FILE = DATA_DIR . '/settings.json';
const PAGE_META_FILE = DATA_DIR . '/page-meta.json';
const UPLOAD_META_FILE = DATA_DIR . '/upload-meta.json';
const FEEDBACK_FILE = DATA_DIR . '/feedback.jsonl';
const FEEDBACK_ARCHIVE_FILE = DATA_DIR . '/feedback-archive.jsonl';
const FEEDBACK_STATS_FILE = DATA_DIR . '/feedback-stats.json';
const FEEDBACK_THROTTLE_FILE = DATA_DIR . '/feedback-throttle.json';
const REVIEW_SOON_DAYS = 14;
const STAGING_TTL_SECONDS = 172800;
const STAGING_CLEANUP_INTERVAL = 3600;
const FEEDBACK_THROTTLE_WINDOW = 600;
const FEEDBACK_THROTTLE_MAX_VOTER = 10;
const FEEDBACK_THROTTLE_MAX_IP = 60;
const FEEDBACK_THROTTLE_MIN_INTERVAL = 1;
const AUDIT_FILE = DATA_DIR . '/audit.jsonl';
const SEARCH_LOG_FILE = DATA_DIR . '/search-log.jsonl';
const SYNONYMS_FILE = DATA_DIR . '/search-synonyms.json';
const HISTORY_DIR = DATA_DIR . '/history';
const DRAFTS_DIR = DATA_DIR . '/drafts';
const LOGIN_ATTEMPTS_FILE = DATA_DIR . '/login-attempts.json';
const FEEDBACK_STATUS_FILE = DATA_DIR . '/feedback-status.json';
const PAGE_VIEWS_FILE = DATA_DIR . '/page-views.json';
const REDIRECTS_FILE = DATA_DIR . '/redirects.json';
const BACKUP_DIR = DATA_DIR . '/backup';
const TRASH_DIR = DATA_DIR . '/trash';
const SNIPPETS_FILE = DATA_DIR . '/snippets.json';
const SEARCH_INDEX_FILE = DATA_DIR . '/search-index.json';
const SESSIONS_FILE = DATA_DIR . '/sessions.json';
const SCHEMA_FILE = DATA_DIR . '/schema.json';
const LINK_CHECK_FILE = DATA_DIR . '/link-check.json';
const RATE_LIMIT_FILE = DATA_DIR . '/rate-limit.json';
const WEBHOOK_LOG_FILE = DATA_DIR . '/webhook-log.jsonl';
const WEBHOOK_QUEUE_FILE = DATA_DIR . '/webhook-queue.json';
const LOGIN_LOG_FILE = DATA_DIR . '/login-log.jsonl';
const AUDIT_KEY_FILE = DATA_DIR . '/audit.key';
const BACKUP_VERIFY_FILE = DATA_DIR . '/backup-verify.json';
const OIDC_CONFIG_FILE = DATA_DIR . '/oidc.json';
const LDAP_CONFIG_FILE = DATA_DIR . '/ldap.json';
const OIDC_JWKS_FILE = DATA_DIR . '/oidc-jwks.json';
const SCHEMA_VERSION = 2;
const LOG_MAX_BYTES = 5_000_000;
const LOG_MAX_FILES = 3;
const MAX_UPLOAD_BYTES = 1_000_000_000;
const SESSION_TIMEOUT_SECONDS = 3600;
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_LOCK_SECONDS = 900;

require_once ROOT . '/lib/security.php';
require_once ROOT . '/lib/helpers.php';
require_once ROOT . '/lib/search.php';
require_once ROOT . '/lib/backup.php';
require_once ROOT . '/lib/auth.php';
require_once ROOT . '/lib/logs.php';
require_once ROOT . '/lib/settings.php';
require_once ROOT . '/lib/pages.php';
require_once ROOT . '/lib/history.php';
require_once ROOT . '/lib/feedback.php';
require_once ROOT . '/lib/files.php';
require_once ROOT . '/lib/import.php';
require_once ROOT . '/lib/content.php';
require_once ROOT . '/lib/render.php';
require_once ROOT . '/lib/admin.php';
require_once ROOT . '/lib/extensions.php';
require_once ROOT . '/lib/platform.php';
require_once ROOT . '/lib/oidc.php';
require_once ROOT . '/lib/webauthn.php';
sendSecurityHeaders();

foreach ([DATA_DIR, PAGES_DIR, ARTICLES_DIR, UPLOADS_DIR, STAGING_DIR, ICONS_DIR, HISTORY_DIR, DRAFTS_DIR, TRASH_DIR] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог данных: ' . $directory);
    }
}

$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('help_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// One-time move from data/pages/<slug>.md + data/uploads to data/articles/<slug>/.
try {
    migrateLegacyStorage();
    migrateSchema();
    maybeCleanupTrash();
    maybeProcessWebhookQueue();
    maybeVerifyBackup();
} catch (Throwable $migrationError) {
    error_log('Help storage migration failed: ' . $migrationError->getMessage());
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$user = currentUser();
$flash = is_string($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : '';
$flashKind = is_string($_SESSION['flash_kind'] ?? null) ? $_SESSION['flash_kind'] : 'success';
unset($_SESSION['flash'], $_SESSION['flash_kind']);

try {
    if (!is_file(USERS_FILE) && $action !== 'setup') {
        redirectTo('action=setup');
    }
    ensureAdminAccount();

    if ($action === 'file') {
        $name = is_string($_GET['name'] ?? null) ? $_GET['name'] : '';
        if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
            http_response_code(404);
            exit('Файл не найден.');
        }
        $pageParam = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $stageParam = is_string($_GET['stage'] ?? null) ? $_GET['stage'] : '';
        $path = '';
        if ($pageParam !== '' && validSlug($pageParam)) {
            $candidate = articleDirectory($pageParam) . '/' . $name;
            if (is_file($candidate)) {
                $path = $candidate;
            }
        } elseif ($stageParam !== '') {
            if (preg_match('/^[a-f0-9]{16}$/', $stageParam) === 1 && hash_equals(stagingToken(), $stageParam)) {
                $candidate = STAGING_DIR . '/' . $stageParam . '/' . $name;
                if (is_file($candidate)) {
                    $path = $candidate;
                }
            }
        } else {
            // Legacy links without page/stage: look through article folders first.
            foreach (glob(ARTICLES_DIR . '/*/' . $name) ?: [] as $candidate) {
                if (is_file($candidate)) {
                    $path = $candidate;
                    break;
                }
            }
            if ($path === '' && is_file(UPLOADS_DIR . '/' . $name)) {
                $path = UPLOADS_DIR . '/' . $name;
            }
        }
        if ($path === '') {
            http_response_code(404);
            exit('Файл не найден.');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (($_GET['thumb'] ?? '') === '1' && in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            $thumbPath = $path . '.thumb.webp';
            if (generateImageThumbnail($path, $thumbPath)) {
                $path = $thumbPath;
                $extension = 'webp';
            }
        }
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'ogv' => 'video/ogg',
            'txt', 'csv' => 'text/plain; charset=utf-8',
            default => 'application/octet-stream',
        };
        $inline = in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'mp4', 'webm', 'ogv'], true);
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('Не удалось определить размер вложения.');
        }
        $start = 0;
        $end = $size - 1;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range !== '') {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) !== 1 || $size === 0) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            if ($matches[1] === '') {
                $suffixLength = (int) $matches[2];
                if ($suffixLength <= 0) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $size);
                    exit;
                }
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($end, (int) $matches[2]);
                }
            }
            if ($start >= $size || $start > $end) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                exit;
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . ($end - $start + 1));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            $handle = fopen($path, 'rb');
            if ($handle === false || fseek($handle, $start) !== 0) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                throw new RuntimeException('Не удалось открыть вложение для чтения.');
            }
            $remaining = $end - $start + 1;
            while ($remaining > 0 && !feof($handle)) {
                $chunk = fread($handle, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($handle);
        }
        exit;
    }

    if ($action === 'icon') {
        $setId = is_string($_GET['set'] ?? null) ? strtolower($_GET['set']) : '';
        $name = is_string($_GET['name'] ?? null) ? strtolower($_GET['name']) : '';
        if (preg_match('/^[a-f0-9]{16}$/', $setId) !== 1
            || preg_match('/^[a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp)$/', $name) !== 1) {
            http_response_code(404);
            exit('Значок не найден.');
        }
        $path = ICONS_DIR . '/' . $setId . '/' . $name;
        if (!is_file($path)) {
            http_response_code(404);
            exit('Значок не найден.');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . (string) filesize($path));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            readfile($path);
        }
        exit;
    }

    if ($action === 'appearance-css') {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: no-store');
        echo ':root{' . appearanceStyle(readSettings()) . '}';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireCsrf();

        if ($action === 'setup') {
            if (is_file(USERS_FILE)) {
                redirectTo('action=login');
            }
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            if (preg_match('/^[\p{L}\p{N}._-]{3,32}$/u', $username) !== 1) {
                throw new RuntimeException('Логин должен содержать от 3 до 32 букв, цифр, точек, дефисов или подчёркиваний.');
            }
            if (unicodeLength($password) < 12) {
                throw new RuntimeException('Пароль должен содержать не менее 12 символов.');
            }
            if (!hash_equals($password, $confirmation)) {
                throw new RuntimeException('Пароли не совпадают.');
            }
            if (!writeUsers([[
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'admin',
            ]], true)) {
                redirectTo('action=login');
            }
            session_regenerate_id(true);
            $setupClient = describeUserAgent();
            $_SESSION['user'] = ['username' => $username, 'role' => 'admin', 'sv' => 0];
            $_SESSION['last_seen'] = time();
            $_SESSION['sid'] = bin2hex(random_bytes(16));
            registerActiveSession($username);
            $_SESSION['login_info'] = [
                'at' => time(),
                'ua' => $setupClient['label'],
                'prev_at' => 0,
                'prev_ua' => '',
                'ua_changed' => false,
            ];
            auditLog('Создан администратор', $username);
            $_SESSION['flash'] = 'Учётная запись администратора создана.';
            redirectTo();
        }

        if ($action === 'create-backup') {
            requireAdmin();
            try {
                $created = backupCreateServerCopy(DATA_DIR, BACKUP_DIR);
                auditLog('Создана серверная резервная копия', basename($created));
                $_SESSION['flash'] = 'Серверная резервная копия создана: ' . basename($created) . '. Хранятся последние копии: ' . backupKeepCount() . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $backupCreateError) {
                $_SESSION['flash'] = $backupCreateError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=status');
        }

        if ($action === 'restore-backup') {
            requireAdmin();
            $tempDirectory = '';
            try {
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new RuntimeException('Подтвердите восстановление: текущие данные будут заменены данными из архива.');
                }
                $file = $_FILES['archive'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    $uploadError = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                    throw new RuntimeException($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                        ? 'Архив превышает допустимый размер загрузки.'
                        : 'Выберите ZIP-архив резервной копии.');
                }
                if (!is_uploaded_file((string) $file['tmp_name'])) {
                    throw new RuntimeException('Не удалось получить загруженный архив.');
                }
                if ((int) ($file['size'] ?? 0) > 500 * 1024 * 1024) {
                    throw new RuntimeException('Архив больше 500 МБ — восстановите его через tools/restore-backup.php.');
                }
                $prepared = backupPrepareArchive((string) $file['tmp_name']);
                try {
                    $tempDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                        . 'help-restore-' . bin2hex(random_bytes(8));
                    backupExtractZip($prepared['path'], $tempDirectory);
                } finally {
                    if ($prepared['temporary'] && is_file($prepared['path'])) {
                        @unlink($prepared['path']);
                    }
                }
                $result = backupRestoreExtracted($tempDirectory, DATA_DIR, true);
                rebuildSearchIndex();
                auditLog('Восстановлена резервная копия', 'файлов: ' . $result['files']
                    . ($result['safety_backup'] !== '' ? ' · сохранена копия перед восстановлением' : ''));
                $_SESSION['flash'] = 'Данные восстановлены из архива. Файлов: ' . $result['files']
                    . '. Перед заменой создана копия в data/backup.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $restoreError) {
                $_SESSION['flash'] = $restoreError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            } finally {
                if ($tempDirectory !== '' && is_dir($tempDirectory)) {
                    backupRemoveTree($tempDirectory);
                }
            }
            redirectTo('action=status');
        }

        if ($action === 'login') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $rateKey = 'login|' . lowerText($username) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (rateLimitBlockedSeconds($rateKey, 20, 900) > 0) {
                throw new RuntimeException('Слишком много попыток входа. Повторите через несколько минут.');
            }
            $lockSeconds = loginLockSeconds($username);
            if ($lockSeconds > 0) {
                $minutes = max(1, (int) ceil($lockSeconds / 60));
                throw new RuntimeException('Слишком много неудачных попыток входа. Повторите через ' . $minutes . ' мин.');
            }
            $loginCandidate = null;
            if (is_file(USERS_FILE)) {
                foreach (readUsers() as $candidate) {
                    if (is_array($candidate)
                        && isset($candidate['username'], $candidate['password_hash'])
                        && hash_equals((string) $candidate['username'], $username)
                        && password_verify($password, (string) $candidate['password_hash'])) {
                        $loginCandidate = $candidate;
                        break;
                    }
                }
            }
            if ($loginCandidate === null && ldapConfig() !== null) {
                $ldapUser = ldapAuthenticate($username, $password);
                if ($ldapUser !== null) {
                    $config = ldapConfig() ?? [];
                    $loginCandidate = externalIdentityProvision(
                        $username,
                        (string) $ldapUser['email'],
                        (string) ($config['default_role'] ?? 'editor'),
                        (array) ($config['admin_users'] ?? []),
                        'ldap',
                        (string) $ldapUser['dn']
                    );
                }
            }
            if ($loginCandidate !== null) {
                rateLimitClear($rateKey);
                clearLoginFailures($username);
                if (!empty($loginCandidate['totp_enabled']) && trim((string) ($loginCandidate['totp_secret'] ?? '')) !== '') {
                    session_regenerate_id(true);
                    $_SESSION['pending_2fa'] = [
                        'username' => $username,
                        'expires' => time() + 600,
                    ];
                    $_SESSION['flash'] = 'Введите код из приложения-аутентификатора или резервный код.';
                    $_SESSION['flash_kind'] = 'success';
                    redirectTo('action=2fa');
                }
                finishLogin($loginCandidate, 'password');
            }
            registerLoginFailure($username);
            rateLimitRegister($rateKey, 20, 900);
            auditLog('Неудачный вход', $username !== '' ? $username : 'без логина');
            loginLog($username, 'login_failed', 'Неверный логин или пароль', 'failure');
            throw new RuntimeException('Не удалось войти. Проверьте логин и пароль.');
        }

        if ($action === 'webauthn-register-options') {
            $editor = requireAuthenticated();
            try {
                $username = (string) $editor['username'];
                sendJson(['ok' => true, 'publicKey' => webauthnRegistrationOptions($username, $username, webauthnUserCredentials($username))]);
            } catch (Throwable $webauthnError) {
                sendJson(['ok' => false, 'error' => $webauthnError->getMessage()], 400);
            }
        }

        if ($action === 'webauthn-register') {
            $editor = requireAuthenticated();
            try {
                $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
                if (!is_array($payload)) {
                    throw new RuntimeException('Некорректные данные passkey.');
                }
                $challenge = $_SESSION['webauthn_challenge'] ?? null;
                if (!is_array($challenge) || ($challenge['type'] ?? '') !== 'registration'
                    || (int) ($challenge['expires'] ?? 0) < time()
                    || !hash_equals((string) ($challenge['username'] ?? ''), (string) $editor['username'])) {
                    throw new RuntimeException('Время регистрации passkey истекло. Попробуйте снова.');
                }
                unset($_SESSION['webauthn_challenge']);
                $verified = webauthnVerifyRegistration(
                    base64UrlDecode((string) ($payload['clientDataJSON'] ?? '')),
                    (string) ($payload['attestationObject'] ?? ''),
                    (string) $challenge['value'],
                    webauthnOrigin(),
                    webauthnRpId()
                );
                webauthnAddCredential((string) $editor['username'], $verified, (string) ($payload['name'] ?? 'Passkey'));
                auditLog('Добавлен passkey', (string) $editor['username']);
                loginLog((string) $editor['username'], 'passkey_registered', 'Зарегистрирован passkey');
                sendJson(['ok' => true]);
            } catch (Throwable $webauthnError) {
                sendJson(['ok' => false, 'error' => $webauthnError->getMessage()], 400);
            }
        }

        if ($action === 'webauthn-remove') {
            $editor = requireAuthenticated();
            $credentialId = trim((string) ($_POST['credential'] ?? ''));
            $removed = $credentialId !== '' && webauthnRemoveCredential((string) $editor['username'], $credentialId);
            auditLog('Удалён passkey', $removed ? (string) $editor['username'] : 'не найден');
            loginLog((string) $editor['username'], 'passkey_removed', $removed ? 'Passkey удалён' : 'Passkey не найден', $removed ? 'success' : 'failure');
            $_SESSION['flash'] = $removed ? 'Passkey удалён.' : 'Passkey не найден.';
            $_SESSION['flash_kind'] = $removed ? 'success' : 'error';
            redirectTo('action=account');
        }

        if ($action === 'webauthn-login-options') {
            try {
                $username = trim((string) ($_POST['username'] ?? ''));
                $candidate = null;
                foreach (readUsers() as $account) {
                    if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
                        $candidate = $account;
                        break;
                    }
                }
                $credentials = $candidate !== null && is_array($candidate['webauthn'] ?? null) ? array_values($candidate['webauthn']) : [];
                if ($username === '' || $credentials === []) {
                    throw new RuntimeException('Для этого логина не зарегистрирован ни один passkey.');
                }
                sendJson(['ok' => true, 'publicKey' => webauthnLoginOptions($username, $credentials)]);
            } catch (Throwable $webauthnError) {
                sendJson(['ok' => false, 'error' => $webauthnError->getMessage()], 400);
            }
        }

        if ($action === 'webauthn-login') {
            $username = '';
            try {
                $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
                if (!is_array($payload)) {
                    throw new RuntimeException('Некорректные данные passkey.');
                }
                $username = trim((string) ($payload['username'] ?? ''));
                $rateKey = 'webauthn|' . lowerText($username) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                if (rateLimitBlockedSeconds($rateKey, 20, 900) > 0) {
                    throw new RuntimeException('Слишком много попыток входа. Повторите через несколько минут.');
                }
                $candidate = null;
                foreach (readUsers() as $account) {
                    if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $username)) {
                        $candidate = $account;
                        break;
                    }
                }
                if ($candidate === null) {
                    throw new RuntimeException('Не удалось войти по passkey.');
                }
                $credentialId = (string) ($payload['id'] ?? '');
                $credential = webauthnFindCredential($username, $credentialId);
                if ($credential === null) {
                    throw new RuntimeException('Passkey не найден в учётной записи.');
                }
                $challenge = $_SESSION['webauthn_challenge'] ?? null;
                if (!is_array($challenge) || ($challenge['type'] ?? '') !== 'authentication'
                    || (int) ($challenge['expires'] ?? 0) < time()
                    || !hash_equals((string) ($challenge['username'] ?? ''), $username)) {
                    throw new RuntimeException('Время входа по passkey истекло. Попробуйте снова.');
                }
                unset($_SESSION['webauthn_challenge']);
                $result = webauthnVerifyAssertion(
                    $credential,
                    base64UrlDecode((string) ($payload['clientDataJSON'] ?? '')),
                    (string) ($payload['authenticatorData'] ?? ''),
                    (string) ($payload['signature'] ?? ''),
                    (string) $challenge['value'],
                    webauthnOrigin(),
                    webauthnRpId()
                );
                rateLimitClear($rateKey);
                clearLoginFailures($username);
                webauthnTouchCredential($username, $credentialId, (int) $result['sign_count']);
                auditLog('Вход по passkey', $username);
                loginLog($username, 'passkey_login', 'Вход по passkey');
                finishLogin($candidate, 'passkey');
            } catch (Throwable $webauthnError) {
                if ($username !== '') {
                    rateLimitRegister('webauthn|' . lowerText($username) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 20, 900);
                    auditLog('Неудачный вход', ($username !== '' ? $username : 'без логина') . ' · passkey');
                    loginLog($username, 'login_failed', 'Неудачный вход по passkey: ' . $webauthnError->getMessage(), 'failure');
                }
                sendJson(['ok' => false, 'error' => $webauthnError->getMessage()], 400);
            }
        }

        if ($action === '2fa') {
            $pending = $_SESSION['pending_2fa'] ?? null;
            if (!is_array($pending) || !is_string($pending['username'] ?? null) || (int) ($pending['expires'] ?? 0) < time()) {
                unset($_SESSION['pending_2fa']);
                $_SESSION['flash'] = 'Время ожидания кода истекло. Войдите снова.';
                $_SESSION['flash_kind'] = 'error';
                redirectTo('action=login');
            }
            $pendingUser = trim((string) ($pending['username'] ?? ''));
            $rateKey = '2fa|' . lowerText($pendingUser) . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (rateLimitBlockedSeconds($rateKey, 10, 900) > 0) {
                $_SESSION['flash'] = 'Слишком много попыток подтверждения. Повторите позже.';
                $_SESSION['flash_kind'] = 'error';
                redirectTo('action=2fa');
            }
            $code = preg_replace('/\s+/', '', (string) ($_POST['code'] ?? '')) ?? '';
            $candidate = null;
            foreach (readUsers() as $account) {
                if (is_array($account) && isset($account['username']) && hash_equals((string) $account['username'], $pendingUser)) {
                    $candidate = $account;
                    break;
                }
            }
            $verifiedBy = '';
            if ($candidate !== null && verifyTotp((string) ($candidate['totp_secret'] ?? ''), $code)) {
                $verifiedBy = 'totp';
            } elseif ($candidate !== null && preg_match('/^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/', $code) === 1
                && consumeBackupCode($pendingUser, $code)) {
                $verifiedBy = 'backup';
                auditLog('Использован резервный код 2FA', $pendingUser);
            }
            if ($verifiedBy === '') {
                rateLimitRegister($rateKey, 10, 900);
                registerLoginFailure($pendingUser);
                auditLog('Неудачный вход', ($pendingUser !== '' ? $pendingUser : 'без логина') . ' · неверный код 2FA');
                loginLog($pendingUser, 'login_failed', 'Неверный код 2FA', 'failure');
                $_SESSION['flash'] = 'Неверный или устаревший код подтверждения.';
                $_SESSION['flash_kind'] = 'error';
                redirectTo('action=2fa');
            }
            rateLimitClear($rateKey);
            unset($_SESSION['pending_2fa']);
            finishLogin($candidate, '2fa');
        }

        if ($action === 'regenerate-backup-codes') {
            $editor = requireAuthenticated();
            $codes = generateBackupCodes(8);
            $hashes = array_map('backupCodeHash', $codes);
            updateUsers(static function (array $users) use ($editor, $hashes): array {
                foreach ($users as &$candidate) {
                    if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                        $candidate['backup_codes'] = $hashes;
                        break;
                    }
                }
                unset($candidate);
                return $users;
            });
            $_SESSION['new_backup_codes'] = $codes;
            auditLog('Созданы резервные коды 2FA', (string) $editor['username']);
            $_SESSION['flash'] = 'Новые резервные коды созданы. Сохраните их: повторно они не показываются.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=account');
        }

        if ($action === 'revoke-session') {
            $editor = requireAuthenticated();
            $sid = trim((string) ($_POST['sid'] ?? ''));
            $revoked = revokeActiveSession((string) $editor['username'], $sid);
            auditLog('Завершён сеанс', $revoked ? 'сеанс отозван' : 'сеанс не найден');
            $_SESSION['flash'] = $revoked ? 'Сеанс завершён.' : 'Сеанс уже неактивен.';
            $_SESSION['flash_kind'] = $revoked ? 'success' : 'error';
            redirectTo('action=account');
        }

        if ($action === 'enable-2fa') {
            $editor = requireAuthenticated();
            $secret = (string) ($_SESSION['totp_setup_secret'] ?? '');
            $code = preg_replace('/\s+/', '', (string) ($_POST['code'] ?? '')) ?? '';
            try {
                if ($secret === '' || !verifyTotp($secret, $code)) {
                    throw new RuntimeException('Неверный код. Проверьте время на устройстве и попробуйте снова.');
                }
                $backupCodes = generateBackupCodes(8);
                $backupHashes = array_map('backupCodeHash', $backupCodes);
                updateUsers(static function (array $users) use ($editor, $secret, $backupHashes): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            $candidate['totp_secret'] = $secret;
                            $candidate['totp_enabled'] = true;
                            $candidate['backup_codes'] = $backupHashes;
                            break;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                unset($_SESSION['totp_setup_secret']);
                $_SESSION['new_backup_codes'] = $backupCodes;
                auditLog('Включена двухфакторная аутентификация', (string) $editor['username']);
                loginLog((string) $editor['username'], '2fa_enabled', 'Включена двухфакторная аутентификация');
                $_SESSION['flash'] = 'Двухфакторная аутентификация включена. Сохраните резервные коды — они показываются один раз.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $twoFactorError) {
                $_SESSION['flash'] = $twoFactorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'disable-2fa') {
            $editor = requireAuthenticated();
            $current = (string) ($_POST['current_password'] ?? '');
            $code = preg_replace('/\s+/', '', (string) ($_POST['code'] ?? '')) ?? '';
            try {
                $valid = false;
                $secret = '';
                foreach (readUsers() as $candidate) {
                    if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                        $valid = password_verify($current, (string) ($candidate['password_hash'] ?? ''));
                        $secret = (string) ($candidate['totp_secret'] ?? '');
                        break;
                    }
                }
                if (!$valid) {
                    throw new RuntimeException('Текущий пароль указан неверно.');
                }
                if ($secret !== '' && !verifyTotp($secret, $code)) {
                    throw new RuntimeException('Неверный код подтверждения.');
                }
                updateUsers(static function (array $users) use ($editor): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            unset($candidate['totp_secret'], $candidate['totp_enabled'], $candidate['backup_codes']);
                            break;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                unset($_SESSION['totp_setup_secret']);
                auditLog('Отключена двухфакторная аутентификация', (string) $editor['username']);
                loginLog((string) $editor['username'], '2fa_disabled', 'Отключена двухфакторная аутентификация');
                $_SESSION['flash'] = 'Двухфакторная аутентификация отключена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $twoFactorError) {
                $_SESSION['flash'] = $twoFactorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'change-password') {
            $editor = requireAuthenticated();
            $current = (string) ($_POST['current_password'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            $rateKey = 'change-password|' . lowerText((string) $editor['username']);
            try {
                if (rateLimitBlockedSeconds($rateKey, 8, 900) > 0) {
                    throw new RuntimeException('Слишком много попыток смены пароля. Повторите через несколько минут.');
                }
                if (unicodeLength($password) < 12) {
                    throw new RuntimeException('Новый пароль должен содержать не менее 12 символов.');
                }
                if (!hash_equals($password, $confirmation)) {
                    throw new RuntimeException('Новые пароли не совпадают.');
                }
                $newVersion = 0;
                updateUsers(static function (array $users) use ($editor, $current, $password, &$newVersion): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'], $candidate['password_hash'])
                            && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            if (!password_verify($current, (string) $candidate['password_hash'])) {
                                throw new RuntimeException('Текущий пароль указан неверно.');
                            }
                            $candidate['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                            $candidate['session_version'] = (int) ($candidate['session_version'] ?? 0) + 1;
                            $newVersion = (int) $candidate['session_version'];
                            break;
                        }
                    }
                    unset($candidate);
                    if ($newVersion === 0) {
                        throw new RuntimeException('Учётная запись не найдена. Войдите снова.');
                    }
                    return $users;
                });
                rateLimitClear($rateKey);
                session_regenerate_id(true);
                $_SESSION['user']['sv'] = $newVersion;
                $_SESSION['last_seen'] = time();
                removeOtherActiveSessions((string) $editor['username']);
                auditLog('Сменён пароль', (string) $editor['username']);
                loginLog((string) $editor['username'], 'password_changed', 'Пароль изменён, другие сеансы завершены');
                dispatchWebhook('user.password_changed', [
                    'username' => (string) $editor['username'],
                    'client' => describeUserAgent()['label'],
                    'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                ]);
                $_SESSION['flash'] = 'Пароль изменён. Другие сеансы завершены.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $passwordError) {
                rateLimitRegister('change-password|' . lowerText((string) $editor['username']), 8, 900);
                $_SESSION['flash'] = $passwordError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'logout-all') {
            $editor = requireAuthenticated();
            $newVersion = 0;
            try {
                updateUsers(static function (array $users) use ($editor, &$newVersion): array {
                    foreach ($users as &$candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && hash_equals((string) $candidate['username'], (string) $editor['username'])) {
                            $candidate['session_version'] = (int) ($candidate['session_version'] ?? 0) + 1;
                            $newVersion = (int) $candidate['session_version'];
                            break;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                session_regenerate_id(true);
                $_SESSION['user']['sv'] = $newVersion;
                $_SESSION['last_seen'] = time();
                removeOtherActiveSessions((string) $editor['username']);
                auditLog('Завершены другие сеансы', (string) $editor['username']);
                $_SESSION['flash'] = 'Другие сеансы завершены.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sessionError) {
                $_SESSION['flash'] = $sessionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=account');
        }

        if ($action === 'logout') {
            $logoutName = (string) ($_SESSION['user']['username'] ?? '');
            if ($logoutName !== '') {
                auditLog('Выход', $logoutName);
                loginLog($logoutName, 'logout', 'Выход из учётной записи');
            }
            removeActiveSession();
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirectTo();
        }

        if ($action === 'upload') {
            requireEditor();
            try {
                $file = $_FILES['attachment'] ?? ['error' => UPLOAD_ERR_NO_FILE];
                if (!is_array($file)) {
                    throw new RuntimeException('Выберите файл для загрузки.');
                }
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
                $result = storeUpload($file, $scope['slug']);
                sendJson($result);
            } catch (RuntimeException $uploadError) {
                sendJson(['error' => $uploadError->getMessage()], 422);
            }
        }

        if ($action === 'delete-upload') {
            requireEditor();
            $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
            if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
                sendJson(['error' => 'Некорректный адрес вложения.'], 400);
            }
            try {
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
                $path = $scope['directory'] . '/' . $name;
                if (!is_file($path)) {
                    sendJson(['error' => 'Файл уже удалён или не найден.'], 404);
                }
                if ($scope['slug'] !== '' && uploadIsReferenced($name, $scope['slug'])) {
                    sendJson(['error' => 'Файл используется в сохранённой статье.'], 409);
                }
                if (!unlink($path)) {
                    sendJson(['error' => 'Не удалось удалить файл из папки статьи.'], 500);
                }
                removeImageThumbnails($path);
                removeAttachmentMeta($scope['directory'], $name);
                auditLog('Удалено вложение', $name);
                sendJson(['deleted' => true]);
            } catch (RuntimeException $scopeError) {
                sendJson(['error' => $scopeError->getMessage()], 400);
            }
        }

        if ($action === 'replace-upload') {
            requireEditor();
            $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
            if (preg_match('/^' . attachmentNamePattern() . '$/', $name) !== 1) {
                sendJson(['error' => 'Некорректный адрес вложения.'], 400);
            }
            try {
                $scope = uploadScope(
                    is_string($_POST['page'] ?? null) ? $_POST['page'] : '',
                    is_string($_POST['stage'] ?? null) ? $_POST['stage'] : ''
                );
            } catch (RuntimeException $scopeError) {
                sendJson(['error' => $scopeError->getMessage()], 400);
            }
            $path = $scope['directory'] . '/' . $name;
            if (!is_file($path)) {
                sendJson(['error' => 'Файл не найден. Обновите страницу.'], 404);
            }
            $currentExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($currentExtension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'mp4', 'webm', 'ogv', 'pdf'], true)) {
                sendJson(['error' => 'Этот файл нельзя заменить. Загрузите новую версию как отдельное вложение.'], 422);
            }
            $file = $_FILES['replacement'] ?? ['error' => UPLOAD_ERR_NO_FILE];
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                sendJson(['error' => 'Выберите файл для замены.'], 422);
            }
            if ((int) ($file['size'] ?? 0) > MAX_UPLOAD_BYTES) {
                sendJson(['error' => 'Файл превышает лимит ' . formatByteSize(MAX_UPLOAD_BYTES) . '.'], 422);
            }
            if (!is_uploaded_file((string) $file['tmp_name'])) {
                sendJson(['error' => 'Файл не прошёл проверку загрузки.'], 422);
            }
            $original = basename(str_replace('\\', '/', (string) $file['name']));
            $newExtension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
            if ($newExtension !== $currentExtension) {
                sendJson(['error' => 'Расширение нового файла должно совпадать: .' . $currentExtension . '.'], 422);
            }
            if (!move_uploaded_file((string) $file['tmp_name'], $path)) {
                sendJson(['error' => 'Не удалось заменить файл в папке статьи.'], 500);
            }
            chmod($path, 0640);
            removeImageThumbnails($path);
            $meta = readAttachmentMeta($scope['directory']);
            $label = (string) ($meta[$name]['label'] ?? $name);
            if ($scope['slug'] !== '') {
                $articleLabels = attachmentReferences((string) @file_get_contents(pagePath($scope['slug'])));
                $label = (string) ($meta[$name]['label'] ?? $articleLabels[$name] ?? $name);
            } else {
                $label = (string) ($meta[$name]['label'] ?? $name);
            }
            recordAttachmentMeta($scope['directory'], $name, $label, $original);
            auditLog('Заменено вложение', $name . ' · ' . $original);
            sendJson([
                'replaced' => true,
                'size' => (int) filesize($path),
                'sizeLabel' => formatByteSize((int) filesize($path)),
                'original' => $original,
            ]);
        }

        if ($action === 'add-editor') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            $role = normalizeUserRole((string) ($_POST['role'] ?? 'editor'));
            try {
                if (preg_match('/^[\p{L}\p{N}._-]{3,32}$/u', $username) !== 1) {
                    throw new RuntimeException('Логин должен содержать от 3 до 32 букв, цифр, точек, дефисов или подчёркиваний.');
                }
                if (unicodeLength($password) < 12) {
                    throw new RuntimeException('Пароль должен содержать не менее 12 символов.');
                }
                if (!hash_equals($password, $confirmation)) {
                    throw new RuntimeException('Пароли не совпадают.');
                }
                updateUsers(static function (array $users) use ($username, $password, $role): array {
                    foreach ($users as $candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && is_string($candidate['username'])
                            && strcasecmp($candidate['username'], $username) === 0) {
                            throw new RuntimeException('Редактор с таким логином уже существует.');
                        }
                    }
                    $users[] = [
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'role' => $role,
                    ];
                    return $users;
                });
                auditLog('Добавлен редактор', $username . ' (' . $role . ')');
                $_SESSION['flash'] = 'Редактор добавлен.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $editorError) {
                $_SESSION['flash'] = $editorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'set-role') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            $role = normalizeUserRole((string) ($_POST['role'] ?? 'editor'));
            try {
                updateUsers(static function (array $users) use ($username, $role, $editor): array {
                    $adminCount = 0;
                    $target = null;
                    foreach ($users as $candidate) {
                        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
                            $adminCount++;
                        }
                        if (is_array($candidate) && isset($candidate['username']) && strcasecmp((string) $candidate['username'], $username) === 0) {
                            $target = $candidate['username'];
                        }
                    }
                    if ($target === null) {
                        throw new RuntimeException('Редактор не найден. Обновите список.');
                    }
                    if ($role !== 'admin' && $adminCount <= 1 && strcasecmp((string) $editor['username'], $target) !== 0) {
                        throw new RuntimeException('Нельзя оставить систему без администратора.');
                    }
                    if ($role !== 'admin' && strcasecmp((string) $editor['username'], $target) === 0) {
                        throw new RuntimeException('Нельзя снять роль администратора с себя.');
                    }
                    foreach ($users as &$candidate) {
                        if (is_array($candidate) && isset($candidate['username']) && strcasecmp((string) $candidate['username'], $username) === 0) {
                            $candidate['role'] = $role;
                        }
                    }
                    unset($candidate);
                    return $users;
                });
                auditLog('Изменена роль', $username . ' → ' . $role);
                $_SESSION['flash'] = 'Роль обновлена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $roleError) {
                $_SESSION['flash'] = $roleError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'delete-editor') {
            $editor = requireAdmin();
            $username = trim((string) ($_POST['username'] ?? ''));
            try {
                updateUsers(static function (array $users) use ($username, $editor): array {
                    if ($username === '' || strcasecmp($username, (string) $editor['username']) === 0) {
                        throw new RuntimeException('Нельзя удалить собственную учётную запись.');
                    }
                    if (count($users) <= 1) {
                        throw new RuntimeException('Нельзя удалить последнего редактора.');
                    }
                    $found = false;
                    $remaining = [];
                    foreach ($users as $candidate) {
                        if (is_array($candidate)
                            && isset($candidate['username'])
                            && is_string($candidate['username'])
                            && strcasecmp($candidate['username'], $username) === 0) {
                            $found = true;
                            continue;
                        }
                        $remaining[] = $candidate;
                    }
                    if (!$found) {
                        throw new RuntimeException('Такой редактор не найден. Обновите список.');
                    }
                    return $remaining;
                });
                auditLog('Удалён редактор', $username);
                $_SESSION['flash'] = 'Редактор удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $editorError) {
                $_SESSION['flash'] = $editorError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=editors');
        }

        if ($action === 'add-site-link') {
            requireAdmin();
            try {
                $link = validateSiteLink(
                    is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
                    is_string($_POST['url'] ?? null) ? $_POST['url'] : ''
                );
                updateSiteLinks(static function (array $links) use ($link): array {
                    if (count($links) >= 12) {
                        throw new RuntimeException('Достигнут лимит в 12 полезных ссылок. Уберите одну, чтобы добавить новую.');
                    }
                    $links[] = ['id' => bin2hex(random_bytes(8))] + $link;
                    return $links;
                });
                $_SESSION['flash'] = 'Ссылка добавлена в верхнюю панель.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'update-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $link = validateSiteLink(
                    is_string($_POST['label'] ?? null) ? $_POST['label'] : '',
                    is_string($_POST['url'] ?? null) ? $_POST['url'] : ''
                );
                updateSiteLinks(static function (array $links) use ($id, $link): array {
                    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                        throw new RuntimeException('Некорректная ссылка. Обновите список.');
                    }
                    $found = false;
                    foreach ($links as &$item) {
                        if (hash_equals((string) $item['id'], $id)) {
                            $item = ['id' => (string) $item['id']] + $link;
                            $found = true;
                            break;
                        }
                    }
                    unset($item);
                    if (!$found) {
                        throw new RuntimeException('Ссылка не найдена. Обновите список.');
                    }
                    return $links;
                });
                $_SESSION['flash'] = 'Ссылка обновлена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'move-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            $direction = ($_POST['direction'] ?? '') === 'up' ? -1 : 1;
            try {
                updateSiteLinks(static function (array $links) use ($id, $direction): array {
                    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                        throw new RuntimeException('Некорректная ссылка. Обновите список.');
                    }
                    $index = null;
                    foreach ($links as $position => $item) {
                        if (hash_equals((string) $item['id'], $id)) {
                            $index = $position;
                            break;
                        }
                    }
                    if ($index === null) {
                        throw new RuntimeException('Ссылка не найдена. Обновите список.');
                    }
                    $target = $index + $direction;
                    if ($target < 0 || $target >= count($links)) {
                        return $links;
                    }
                    $moved = $links[$index];
                    array_splice($links, $index, 1);
                    array_splice($links, $target, 0, [$moved]);
                    return $links;
                });
                $_SESSION['flash'] = 'Порядок ссылок сохранён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'reorder-site-links') {
            requireAdmin();
            $order = $_POST['order'] ?? null;
            if (!is_array($order)) {
                sendJson(['error' => 'Не передан новый порядок ссылок.'], 422);
            }
            $ids = [];
            foreach ($order as $value) {
                if (!is_string($value) || preg_match('/^[a-f0-9]{16}$/', $value) !== 1) {
                    sendJson(['error' => 'Некорректный порядок ссылок.'], 422);
                }
                $ids[] = $value;
            }
            try {
                updateSiteLinks(static function (array $links) use ($ids): array {
                    if (count($ids) !== count($links) || count(array_unique($ids)) !== count($ids)) {
                        throw new RuntimeException('Список ссылок изменился. Обновите страницу.');
                    }
                    $byId = [];
                    foreach ($links as $item) {
                        $byId[(string) $item['id']] = $item;
                    }
                    $ordered = [];
                    foreach ($ids as $id) {
                        if (!isset($byId[$id])) {
                            throw new RuntimeException('Список ссылок изменился. Обновите страницу.');
                        }
                        $ordered[] = $byId[$id];
                    }
                    return $ordered;
                });
                auditLog('Изменён порядок ссылок', implode(', ', $ids));
                $_SESSION['flash'] = 'Порядок ссылок сохранён.';
                $_SESSION['flash_kind'] = 'success';
                sendJson(['ok' => true]);
            } catch (RuntimeException $linkError) {
                sendJson(['error' => $linkError->getMessage()], 422);
            }
        }

        if ($action === 'save-site-settings') {
            requireAdmin();
            $defaultPage = trim(is_string($_POST['default_page'] ?? null) ? $_POST['default_page'] : '');
            try {
                if ($defaultPage !== '' && (!validSlug($defaultPage) || !is_file(pagePath($defaultPage)))) {
                    throw new RuntimeException('Выберите существующую статью.');
                }
                updateSettings(static fn(array $settings): array => ['default_page' => $defaultPage]);
                auditLog(
                    'Изменена статья по умолчанию',
                    $defaultPage !== '' ? $defaultPage : 'первая статья в списке'
                );
                $_SESSION['flash'] = $defaultPage !== ''
                    ? 'Статья по умолчанию сохранена.'
                    : 'Главная страница будет открывать первую статью в списке.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $settingsError) {
                $_SESSION['flash'] = $settingsError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'delete-site-link') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
                    throw new RuntimeException('Некорректная ссылка. Обновите список.');
                }
                updateSiteLinks(static function (array $links) use ($id): array {
                    $remaining = array_values(array_filter(
                        $links,
                        static fn(array $link): bool => !hash_equals($link['id'], $id)
                    ));
                    if (count($remaining) === count($links)) {
                        throw new RuntimeException('Ссылка уже удалена. Обновите список.');
                    }
                    return $remaining;
                });
                $_SESSION['flash'] = 'Ссылка удалена из верхней панели.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $linkError) {
                $_SESSION['flash'] = $linkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=links');
        }

        if ($action === 'save-appearance') {
            requireAdmin();
            try {
                $width = is_string($_POST['article_width'] ?? null) ? $_POST['article_width'] : 'wide';
                if (!isset(articleWidthChoices()[$width])) {
                    throw new RuntimeException('Выберите ширину статьи из списка.');
                }
                $postedFonts = is_array($_POST['fonts'] ?? null) ? $_POST['fonts'] : [];
                $fonts = [];
                foreach (fontGroups() as $key => $group) {
                    $entry = is_array($postedFonts[$key] ?? null) ? $postedFonts[$key] : [];
                    $family = is_string($entry['family'] ?? null) ? $entry['family'] : $group['font'];
                    if (!isset(fontChoices()[$family])) {
                        $family = $group['font'];
                    }
                    $size = (int) ($entry['size'] ?? $group['size']);
                    if ($size < (int) $group['min'] || $size > (int) $group['max']) {
                        throw new RuntimeException('Размер для группы «' . $group['label'] . '» должен быть от ' . $group['min'] . ' до ' . $group['max'] . ' px.');
                    }
                    $fonts[$key] = ['family' => $family, 'size' => $size];
                }
                $theme = is_string($_POST['default_theme'] ?? null) ? $_POST['default_theme'] : 'auto';
                if (!in_array($theme, ['auto', 'light', 'dark'], true)) {
                    $theme = 'auto';
                }
                $storeIp = ($_POST['audit_store_ip'] ?? '') === '1';
                $retention = (int) ($_POST['audit_retention_days'] ?? 180);
                if ($retention < 0 || $retention > 3650) {
                    throw new RuntimeException('Срок хранения журнала должен быть от 0 до 3650 дней.');
                }
                $trashKeep = (int) ($_POST['trash_keep_days'] ?? 30);
                if ($trashKeep < 0 || $trashKeep > 3650) {
                    throw new RuntimeException('Срок хранения корзины должен быть от 0 до 3650 дней.');
                }
                updateSettings(static fn(array $settings): array => [
                    'article_width' => $width,
                    'fonts' => $fonts,
                    'default_theme' => $theme,
                    'audit_store_ip' => $storeIp,
                    'audit_retention_days' => $retention,
                    'trash_keep_days' => $trashKeep,
                ]);
                auditLog('Изменено оформление', 'ширина: ' . $width . ', шрифты: ' . count($fonts) . ' групп, тема: ' . $theme . ', срок журнала: ' . $retention . ' дн.');
                $_SESSION['flash'] = 'Оформление сохранено. Новые ширина и шрифты уже действуют на сайте.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $appearanceError) {
                $_SESSION['flash'] = $appearanceError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=appearance');
        }

        if ($action === 'add-section') {
            requireAdmin();
            try {
                $name = validSectionName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateSettings(static function (array $settings) use ($name): array {
                    foreach (allSectionNames($settings, getPages()) as $existing) {
                        if (lowerText($existing) === lowerText($name)) {
                            throw new RuntimeException('Раздел с названием «' . $existing . '» уже существует.');
                        }
                    }
                    $settings['category_order'][] = $name;
                    return $settings;
                });
                auditLog('Добавлен раздел', $name);
                $_SESSION['flash'] = 'Раздел «' . $name . '» добавлен.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'rename-section') {
            requireAdmin();
            $old = trim(is_string($_POST['old_name'] ?? null) ? $_POST['old_name'] : '');
            try {
                $new = validSectionName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                $settings = readSettings();
                $pages = getPages();
                $all = allSectionNames($settings, $pages);
                if (!in_array($old, $all, true)) {
                    throw new RuntimeException('Раздел не найден. Обновите страницу.');
                }
                if ($old !== $new) {
                    foreach ($all as $existing) {
                        if ($existing !== $old && lowerText($existing) === lowerText($new)) {
                            throw new RuntimeException('Раздел с названием «' . $existing . '» уже существует.');
                        }
                    }
                    $lock = fopen(PAGE_META_FILE . '.lock', 'c');
                    if ($lock === false || !flock($lock, LOCK_EX)) {
                        throw new RuntimeException('Не удалось заблокировать данные статей.');
                    }
                    try {
                        $map = readPageMetaMap();
                        $moved = 0;
                        foreach ($pages as $page) {
                            $category = trim((string) ($page['category'] ?? ''));
                            if (($category !== '' ? $category : 'Общее') === $old) {
                                $map[$page['slug']] = array_replace(defaultPageMeta(), $map[$page['slug']] ?? [], ['category' => $new]);
                                $moved++;
                            }
                        }
                        writePageMetaMap($map);
                    } finally {
                        flock($lock, LOCK_UN);
                        fclose($lock);
                    }
                    updateSettings(static function (array $settings) use ($old, $new): array {
                        $replaced = false;
                        foreach ($settings['category_order'] as &$category) {
                            if ($category === $old) {
                                $category = $new;
                                $replaced = true;
                            }
                        }
                        unset($category);
                        if (!$replaced) {
                            $settings['category_order'][] = $new;
                        }
                        return $settings;
                    });
                    auditLog('Переименован раздел', $old . ' → ' . $new . ' (' . $moved . ' статей)');
                    $_SESSION['flash'] = 'Раздел переименован. Статей перенесено: ' . $moved . '.';
                } else {
                    $_SESSION['flash'] = 'Название раздела не изменилось.';
                }
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'delete-section') {
            requireAdmin();
            $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            try {
                $settings = readSettings();
                $pages = getPages();
                $all = allSectionNames($settings, $pages);
                if (!in_array($name, $all, true) || $name === '') {
                    throw new RuntimeException('Раздел не найден. Обновите страницу.');
                }
                foreach ($pages as $page) {
                    $category = trim((string) ($page['category'] ?? ''));
                    if (($category !== '' ? $category : 'Общее') === $name) {
                        throw new RuntimeException('В разделе «' . $name . '» ещё есть статьи. Перенесите их в другой раздел через редактор статьи.');
                    }
                }
                updateSettings(static function (array $settings) use ($name): array {
                    $settings['category_order'] = array_values(array_filter(
                        $settings['category_order'],
                        static fn(string $category): bool => $category !== $name
                    ));
                    return $settings;
                });
                auditLog('Удалён пустой раздел', $name);
                $_SESSION['flash'] = 'Пустой раздел «' . $name . '» удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'move-section') {
            requireAdmin();
            $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            $direction = ($_POST['direction'] ?? '') === 'up' ? -1 : 1;
            try {
                updateSettings(static function (array $settings) use ($name, $direction): array {
                    $list = allSectionNames($settings, getPages());
                    $index = array_search($name, $list, true);
                    if ($index === false) {
                        throw new RuntimeException('Раздел не найден. Обновите страницу.');
                    }
                    $target = $index + $direction;
                    if ($target < 0 || $target >= count($list)) {
                        $settings['category_order'] = $list;
                        return $settings;
                    }
                    $moved = $list[$index];
                    array_splice($list, $index, 1);
                    array_splice($list, $target, 0, [$moved]);
                    $settings['category_order'] = $list;
                    return $settings;
                });
                $_SESSION['flash'] = 'Порядок разделов сохранён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $sectionError) {
                $_SESSION['flash'] = $sectionError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=sections');
        }

        if ($action === 'reorder-sections') {
            requireAdmin();
            $order = $_POST['order'] ?? null;
            if (!is_array($order)) {
                sendJson(['error' => 'Не передан новый порядок разделов.'], 422);
            }
            $names = [];
            foreach ($order as $value) {
                if (!is_string($value)) {
                    sendJson(['error' => 'Некорректный список разделов.'], 422);
                }
                $value = trim($value);
                if ($value === '' || in_array($value, $names, true)) {
                    sendJson(['error' => 'Некорректный список разделов.'], 422);
                }
                $names[] = $value;
            }
            try {
                updateSettings(static function (array $settings) use ($names): array {
                    $current = allSectionNames($settings, getPages());
                    $left = $current;
                    $right = $names;
                    sort($left);
                    sort($right);
                    if ($left !== $right) {
                        throw new RuntimeException('Список разделов изменился. Обновите страницу.');
                    }
                    $settings['category_order'] = $names;
                    return $settings;
                });
                auditLog('Изменён порядок разделов', implode(', ', $names));
                sendJson(['ok' => true]);
            } catch (RuntimeException $sectionError) {
                sendJson(['error' => $sectionError->getMessage()], 422);
            }
        }

        if ($action === 'add-icon-set') {
            requireAdmin();
            try {
                $name = validIconSetName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateIconSets(static function (array $sets) use ($name): array {
                    foreach ($sets as $set) {
                        if (lowerText($set['name']) === lowerText($name)) {
                            throw new RuntimeException('Набор с названием «' . $set['name'] . '» уже существует.');
                        }
                    }
                    $sets[] = ['id' => bin2hex(random_bytes(8)), 'name' => $name, 'icons' => []];
                    return $sets;
                });
                auditLog('Создан набор значков', $name);
                $_SESSION['flash'] = 'Набор значков «' . $name . '» создан. Загрузите в него изображения.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'rename-icon-set') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $name = validIconSetName(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                updateIconSets(static function (array $sets) use ($id, $name): array {
                    $found = false;
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $found = true;
                            $set['name'] = $name;
                        } elseif (lowerText($set['name']) === lowerText($name)) {
                            throw new RuntimeException('Набор с названием «' . $set['name'] . '» уже существует.');
                        }
                    }
                    unset($set);
                    if (!$found) {
                        throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                    }
                    return $sets;
                });
                $_SESSION['flash'] = 'Название набора сохранено.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'delete-icon-set') {
            requireAdmin();
            $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
            try {
                $removed = null;
                updateIconSets(static function (array $sets) use ($id, &$removed): array {
                    $remaining = [];
                    foreach ($sets as $set) {
                        if (hash_equals($set['id'], $id)) {
                            $removed = $set;
                            continue;
                        }
                        $remaining[] = $set;
                    }
                    if ($removed === null) {
                        throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                    }
                    return $remaining;
                });
                if (is_array($removed) && preg_match('/^[a-f0-9]{16}$/', (string) $removed['id']) === 1) {
                    removeDirectoryTree(iconSetDirectory((string) $removed['id']));
                }
                auditLog('Удалён набор значков', (string) ($removed['name'] ?? $id));
                $_SESSION['flash'] = 'Набор значков удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'upload-icon') {
            requireAdmin();
            $id = is_string($_POST['set'] ?? null) ? $_POST['set'] : '';
            try {
                $sets = readIconSets();
                $set = findIconSet($sets, $id);
                if ($set === null) {
                    throw new RuntimeException('Набор значков не найден. Обновите страницу.');
                }
                $label = trim(preg_replace('/\s+/u', ' ', is_string($_POST['label'] ?? null) ? $_POST['label'] : '') ?? '');
                if ($label === '' || unicodeLength($label) > 80 || preg_match('/[\p{C}]/u', $label) === 1) {
                    throw new RuntimeException('Подпись значка должна содержать от 1 до 80 печатных символов.');
                }
                $file = $_FILES['icon'] ?? ['error' => UPLOAD_ERR_NO_FILE];
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Выберите файл значка для загрузки.');
                }
                if ((int) ($file['size'] ?? 0) > 2_097_152) {
                    throw new RuntimeException('Файл значка превышает 2 МБ.');
                }
                if (!is_uploaded_file((string) $file['tmp_name'])) {
                    throw new RuntimeException('Файл значка не прошёл проверку загрузки.');
                }
                $original = basename(str_replace('\\', '/', (string) $file['name']));
                $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
                if (!in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
                    throw new RuntimeException('Для значков подходят только PNG, JPEG, GIF и WebP.');
                }
                $info = function_exists('getimagesize') ? @getimagesize((string) $file['tmp_name']) : null;
                if ($info === false || !isset($info[2])) {
                    throw new RuntimeException('Файл не похож на изображение.');
                }
                $expectedTypes = ['png' => [IMAGETYPE_PNG], 'jpg' => [IMAGETYPE_JPEG], 'jpeg' => [IMAGETYPE_JPEG], 'gif' => [IMAGETYPE_GIF], 'webp' => defined('IMAGETYPE_WEBP') ? [IMAGETYPE_WEBP] : []];
                if (!in_array((int) $info[2], $expectedTypes[$extension] ?? [], true)) {
                    throw new RuntimeException('Расширение файла не совпадает с форматом изображения.');
                }
                $directory = iconSetDirectory($id);
                if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                    throw new RuntimeException('Не удалось создать каталог набора значков.');
                }
                $name = bin2hex(random_bytes(8)) . '.' . ($extension === 'jpeg' ? 'jpg' : $extension);
                if (!move_uploaded_file((string) $file['tmp_name'], $directory . '/' . $name)) {
                    throw new RuntimeException('Не удалось сохранить файл значка.');
                }
                chmod($directory . '/' . $name, 0640);
                updateIconSets(static function (array $sets) use ($id, $name, $label): array {
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $set['icons'][] = ['name' => $name, 'label' => $label, 'added_at' => time()];
                        }
                    }
                    unset($set);
                    return $sets;
                });
                auditLog('Загружен значок', $set['name'] . ' · ' . $label);
                $_SESSION['flash'] = 'Значок «' . $label . '» загружен в набор «' . $set['name'] . '».';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'delete-icon') {
            requireAdmin();
            $id = is_string($_POST['set'] ?? null) ? $_POST['set'] : '';
            $name = is_string($_POST['name'] ?? null) ? strtolower($_POST['name']) : '';
            try {
                if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || preg_match('/^[a-f0-9]{16}\.(?:png|jpg|jpeg|gif|webp)$/', $name) !== 1) {
                    throw new RuntimeException('Некорректный значок.');
                }
                $removed = false;
                updateIconSets(static function (array $sets) use ($id, $name, &$removed): array {
                    foreach ($sets as &$set) {
                        if (hash_equals($set['id'], $id)) {
                            $before = count($set['icons']);
                            $set['icons'] = array_values(array_filter(
                                $set['icons'],
                                static fn(array $icon): bool => $icon['name'] !== $name
                            ));
                            $removed = count($set['icons']) !== $before;
                        }
                    }
                    unset($set);
                    if (!$removed) {
                        throw new RuntimeException('Значок не найден. Обновите страницу.');
                    }
                    return $sets;
                });
                $path = iconSetDirectory($id) . '/' . $name;
                if (is_file($path)) {
                    @unlink($path);
                }
                auditLog('Удалён значок', $name);
                $_SESSION['flash'] = 'Значок удалён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $iconError) {
                $_SESSION['flash'] = $iconError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=icons');
        }

        if ($action === 'import-page') {
            $editor = requireEditor();
            $url = trim(is_string($_POST['url'] ?? null) ? $_POST['url'] : '');
            if ($url !== '' && preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) !== 1) {
                $url = 'https://' . $url;
            }
            try {
                if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
                    throw new RuntimeException('Укажите корректный адрес страницы, например https://example.ru/instrukciya.');
                }
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                if (!in_array($scheme, ['http', 'https'], true)) {
                    throw new RuntimeException('Поддерживаются только адреса http и https.');
                }
                maybeCleanupStaging();
                $stageDirectory = stagingDirectory();
                $imported = importPageFromUrl($url, $stageDirectory);
                $pages = getPages();
                $externalImages = (int) ($imported['external_images'] ?? 0);
                $summary = 'Страница импортирована. Изображений сохранено: ' . (int) $imported['images'] . '.';
                if ((int) $imported['failed_images'] > 0) {
                    $summary .= ' Не удалось скачать изображений: ' . (int) $imported['failed_images'] . '.';
                }
                if ($externalImages > 0) {
                    $summary .= ' Осталось внешними ссылками: ' . $externalImages . ' — их можно догрузить кнопкой «Догрузить внешние изображения» в редакторе ниже.';
                }
                $summary .= ' Проверьте текст и нажмите «Сохранить статью»: только тогда статья появится в справочнике.';
                $content = renderMessage($summary, 'success');
                $content .= editorForm(
                    '',
                    (string) $imported['title'],
                    (string) $imported['markdown'],
                    '',
                    true,
                    $pages,
                    ['title' => '', 'slug' => '', 'content' => ''],
                    defaultPageMeta(),
                    (string) $imported['slug']
                );
                renderPageShell('Новая статья из импорта', $pages, $editor, $content);
                exit;
            } catch (Throwable $importError) {
                http_response_code(422);
                renderImportPage(getPages(), $importError->getMessage(), 'error', $url);
                exit;
            }
        }

        if ($action === 'delete-page') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['origin_slug'] ?? ''));
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья уже удалена или не найдена.');
                }
                $path = pagePath($slug);
                $markdown = file_get_contents($path);
                if ($markdown === false) {
                    throw new RuntimeException('Не удалось прочитать статью перед удалением.');
                }
                snapshotPage($slug, $markdown, (string) $editor['username']);
                moveArticleToTrash($slug, (string) $editor['username']);
                removePageMeta($slug);
                deleteServerDraft((string) $editor['username'], false, $slug);
                try {
                    if ((string) (readSettings()['default_page'] ?? '') === $slug) {
                        updateSettings(static fn(array $settings): array => ['default_page' => '']);
                    }
                } catch (Throwable $settingsError) {
                    error_log('Help default page reset failed: ' . $settingsError->getMessage());
                }
                rebuildSearchIndex();
                dispatchWebhook('article.trashed', ['slug' => $slug, 'actor' => (string) $editor['username']]);
                auditLog('Статья перемещена в корзину', $slug);
            } catch (Throwable $deleteError) {
                $_SESSION['flash'] = $deleteError->getMessage();
                $_SESSION['flash_kind'] = 'error';
                redirectTo();
            }
            $_SESSION['flash'] = 'Статья перемещена в корзину. Её можно восстановить в разделе «Корзина».';
            $_SESSION['flash_kind'] = 'success';
            redirectTo();
        }

        if ($action === 'restore-trash') {
            $editor = requireEditor();
            try {
                $restored = trashRestore(trim((string) ($_POST['id'] ?? '')), (string) $editor['username']);
                dispatchWebhook('article.restored', ['slug' => $restored['slug'], 'actor' => (string) $editor['username']]);
                auditLog('Статья восстановлена из корзины', $restored['slug']);
                $_SESSION['flash'] = 'Статья восстановлена: ' . $restored['title'] . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $trashError) {
                $_SESSION['flash'] = $trashError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=trash');
        }

        if ($action === 'delete-trash') {
            $editor = requireEditor();
            try {
                $id = trim((string) ($_POST['id'] ?? ''));
                trashDelete($id);
                auditLog('Статья удалена из корзины навсегда', $id);
                $_SESSION['flash'] = 'Элемент корзины удалён навсегда.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $trashError) {
                $_SESSION['flash'] = $trashError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=trash');
        }

        if ($action === 'empty-trash') {
            $editor = requireEditor();
            $removed = trashEmpty();
            auditLog('Корзина очищена', 'удалено: ' . $removed);
            $_SESSION['flash'] = 'Корзина очищена. Удалено элементов: ' . $removed . '.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=trash');
        }

        if ($action === 'save-snippet') {
            $editor = requireAdmin();
            try {
                $slug = trim((string) ($_POST['slug'] ?? ''));
                $title = trim((string) ($_POST['title'] ?? ''));
                $content = str_replace(["\r\n", "\r"], "\n", (string) ($_POST['content'] ?? ''));
                if (!validSlug($slug)) {
                    throw new RuntimeException('Адрес блока: латинские буквы, цифры и дефисы, до 63 символов.');
                }
                if ($title === '' || unicodeLength($title) > 120) {
                    throw new RuntimeException('Укажите название блока длиной до 120 символов.');
                }
                if (trim($content) === '' || strlen($content) > 100_000) {
                    throw new RuntimeException('Текст блока не должен быть пустым или больше 100 КБ.');
                }
                $snippets = readSnippets();
                $snippets[$slug] = [
                    'slug' => $slug,
                    'title' => $title,
                    'content' => $content,
                    'updated_at' => time(),
                    'updated_by' => (string) $editor['username'],
                ];
                writeSnippets($snippets);
                rebuildSearchIndex();
                auditLog('Сохранён общий блок', $slug);
                $_SESSION['flash'] = 'Общий блок сохранён.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $snippetError) {
                $_SESSION['flash'] = $snippetError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=snippets');
        }

        if ($action === 'delete-snippet') {
            $editor = requireAdmin();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $snippets = readSnippets();
            if (isset($snippets[$slug])) {
                unset($snippets[$slug]);
                writeSnippets($snippets);
                rebuildSearchIndex();
                auditLog('Удалён общий блок', $slug);
                $_SESSION['flash'] = 'Общий блок удалён.';
                $_SESSION['flash_kind'] = 'success';
            } else {
                $_SESSION['flash'] = 'Общий блок не найден.';
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=snippets');
        }

        if ($action === 'rename-tag') {
            requireEditor();
            try {
                $old = trim((string) ($_POST['old'] ?? ''));
                $new = trim((string) ($_POST['new'] ?? ''));
                $changed = renameTag($old, $new);
                auditLog('Переименован тег', '#' . $old . ' → #' . $new . ' · статей: ' . $changed);
                $_SESSION['flash'] = 'Тег #' . $new . ' сохранён. Затронуто статей: ' . $changed . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $tagError) {
                $_SESSION['flash'] = $tagError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=tags');
        }

        if ($action === 'merge-tag') {
            requireEditor();
            try {
                $source = trim((string) ($_POST['source'] ?? ''));
                $target = trim((string) ($_POST['target'] ?? ''));
                $changed = mergeTags($source, $target);
                auditLog('Объединены теги', '#' . $source . ' → #' . $target . ' · статей: ' . $changed);
                $_SESSION['flash'] = 'Теги объединены: #' . $source . ' → #' . $target . '. Затронуто статей: ' . $changed . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $tagError) {
                $_SESSION['flash'] = $tagError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=tags');
        }

        if ($action === 'bulk-pages') {
            $editor = requireEditor();
            try {
                $slugs = array_values(array_unique(array_filter(
                    array_map('strval', is_array($_POST['slugs'] ?? null) ? $_POST['slugs'] : []),
                    static fn(string $slug): bool => validSlug($slug) && is_file(pagePath($slug))
                )));
                if ($slugs === []) {
                    throw new RuntimeException('Отметьте хотя бы одну статью.');
                }
                $operation = trim((string) ($_POST['operation'] ?? ''));
                $category = trim((string) ($_POST['category'] ?? 'Общее'));
                if ($category === '' || unicodeLength($category) > 60 || preg_match('/[\p{C}]/u', $category) === 1) {
                    $category = 'Общее';
                }
                $type = normalizePageType(trim((string) ($_POST['type'] ?? 'article')));
                $tags = normalizeTagList((string) ($_POST['tags'] ?? ''));
                $affected = 0;
                foreach ($slugs as $slug) {
                    $markdown = file_get_contents(pagePath($slug));
                    if ($markdown === false) {
                        continue;
                    }
                    snapshotPage($slug, $markdown, (string) $editor['username']);
                    if ($operation === 'trash') {
                        moveArticleToTrash($slug, (string) $editor['username']);
                        removePageMeta($slug);
                        deleteServerDraft((string) $editor['username'], false, $slug);
                        $affected++;
                        continue;
                    }
                    $meta = pageMetaFor($slug);
                    $update = ['updated_at' => time(), 'updated_by' => (string) $editor['username']];
                    if ($operation === 'category') {
                        $update['category'] = $category;
                    } elseif ($operation === 'type') {
                        $update['type'] = $type;
                    } elseif ($operation === 'add-tags') {
                        $update['tags'] = normalizeTagList(array_merge((array) ($meta['tags'] ?? []), $tags));
                    } elseif ($operation === 'remove-tags') {
                        $update['tags'] = array_values(array_diff((array) ($meta['tags'] ?? []), $tags));
                    } elseif ($operation === 'pin') {
                        $update['pinned'] = true;
                    } elseif ($operation === 'unpin') {
                        $update['pinned'] = false;
                    } else {
                        throw new RuntimeException('Неизвестная массовая операция.');
                    }
                    updatePageMeta($slug, $update);
                    $affected++;
                }
                rebuildSearchIndex();
                dispatchWebhook('articles.bulk', ['operation' => $operation, 'count' => $affected, 'actor' => (string) $editor['username']]);
                auditLog('Массовая операция', $operation . ' · статей: ' . $affected);
                $_SESSION['flash'] = 'Массовая операция выполнена. Затронуто статей: ' . $affected . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $bulkError) {
                $_SESSION['flash'] = $bulkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=bulk');
        }

        if ($action === 'import-content') {
            $editor = requireEditor();
            try {
                $uploads = [];
                if (isset($_FILES['archive']) && is_array($_FILES['archive']) && ($_FILES['archive']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $uploads[] = $_FILES['archive'];
                }
                if (isset($_FILES['files']) && is_array($_FILES['files'])) {
                    $names = (array) ($_FILES['files']['name'] ?? []);
                    $tmps = (array) ($_FILES['files']['tmp_name'] ?? []);
                    $errors = (array) ($_FILES['files']['error'] ?? []);
                    foreach ($names as $index => $name) {
                        if ((int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                            continue;
                        }
                        $uploads[] = [
                            'name' => (string) $name,
                            'tmp_name' => (string) ($tmps[$index] ?? ''),
                            'error' => (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE),
                        ];
                    }
                }
                if ($uploads === []) {
                    throw new RuntimeException('Выберите ZIP-архив справочника или файлы Markdown.');
                }
                $imported = [];
                $snippets = 0;
                foreach ($uploads as $file) {
                    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                        throw new RuntimeException('Не удалось загрузить файл: ' . (string) ($file['name'] ?? ''));
                    }
                    if (!is_uploaded_file((string) $file['tmp_name'])) {
                        throw new RuntimeException('Не удалось получить загруженный файл.');
                    }
                    $originalName = (string) ($file['name'] ?? '');
                    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                    if (in_array($extension, ['md', 'markdown', 'txt'], true)) {
                        $result = importMarkdownContent((string) $file['tmp_name'], $originalName, (string) $editor['username']);
                    } else {
                        $isContentArchive = false;
                        $opened = false;
                        if ($extension === 'zip' && class_exists('ZipArchive')) {
                            $probe = new ZipArchive();
                            if ($probe->open((string) $file['tmp_name']) === true) {
                                $opened = true;
                                $isContentArchive = $probe->locateName('content/manifest.json') !== false
                                    || $probe->locateName('content/articles') !== false;
                                $probe->close();
                            }
                        }
                        $result = $extension === 'zip' && $opened && !$isContentArchive
                            ? importMarkdownContent((string) $file['tmp_name'], $originalName, (string) $editor['username'])
                            : importContentArchive((string) $file['tmp_name'], (string) $editor['username']);
                    }
                    $imported = array_merge($imported, $result['articles']);
                    $snippets += (int) ($result['snippets'] ?? 0);
                }
                dispatchWebhook('content.imported', ['articles' => count($imported), 'actor' => (string) $editor['username']]);
                auditLog('Импортирован справочник', 'статей: ' . count($imported) . ', блоков: ' . $snippets);
                $_SESSION['flash'] = 'Справочник импортирован. Статей: ' . count($imported) . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $importError) {
                $_SESSION['flash'] = $importError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=bulk');
        }

        if ($action === 'send-digest') {
            requireAdmin();
            $digest = contentDigest(getPages());
            dispatchWebhook('content.digest', contentDigestWebhookData($digest));
            auditLog('Отправлен дайджест проблем', 'битых ссылок: ' . $digest['counts']['broken_internal'] . ', устаревших статей: ' . $digest['counts']['stale']);
            $_SESSION['flash'] = 'Дайджест отправлен в webhook (событие content.digest).';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=digest');
        }

        if ($action === 'process-webhook-queue') {
            requireAdmin();
            try {
                $queueResult = processWebhookQueue(20);
                $_SESSION['flash'] = 'Очередь webhook обработана: отправлено ' . $queueResult['sent'] . ', ошибок ' . $queueResult['failed']
                    . ', осталось в очереди ' . $queueResult['pending'] . '.';
                $_SESSION['flash_kind'] = $queueResult['failed'] > 0 ? 'error' : 'success';
            } catch (Throwable $queueError) {
                $_SESSION['flash'] = $queueError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=integrations');
        }

        if ($action === 'verify-backup') {
            requireAdmin();
            try {
                $verification = backupVerifyLatest(BACKUP_DIR);
                $_SESSION['flash'] = $verification['ok']
                    ? 'Проверка восстановления пройдена: ' . $verification['name'] . ' · ' . $verification['details']
                    : 'Проверка восстановления не пройдена: ' . $verification['details'];
                $_SESSION['flash_kind'] = $verification['ok'] ? 'success' : 'error';
                auditLog('Проверка восстановления резервной копии', $verification['name'] . ' · ' . ($verification['ok'] ? 'успешно' : 'ошибка'));
            } catch (Throwable $verifyError) {
                $_SESSION['flash'] = $verifyError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=status');
        }

        if ($action === 'save-webhook') {
            requireAdmin();
            try {
                $url = trim((string) ($_POST['webhook_url'] ?? ''));
                $secret = trim((string) ($_POST['webhook_secret'] ?? ''));
                if ($url !== '') {
                    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                    if (filter_var($url, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                        throw new RuntimeException('Укажите корректный http(s)-адрес webhook.');
                    }
                }
                if (unicodeLength($secret) > 200) {
                    throw new RuntimeException('Секрет слишком длинный.');
                }
                updateSettings(static function (array $settings) use ($url, $secret): array {
                    $settings['webhook_url'] = $url;
                    $settings['webhook_secret'] = $secret;
                    return $settings;
                });
                auditLog('Изменены настройки webhook', $url !== '' ? $url : 'отключён');
                $_SESSION['flash'] = 'Настройки webhook сохранены.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $webhookError) {
                $_SESSION['flash'] = $webhookError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=integrations');
        }

        if ($action === 'check-external-links') {
            requireAdmin();
            try {
                $results = checkExternalLinks(getPages());
                $broken = count(array_filter($results, static fn(array $item): bool => empty($item['ok'])));
                auditLog('Проверены внешние ссылки', 'всего: ' . count($results) . ', недоступно: ' . $broken);
                $_SESSION['flash'] = 'Проверено внешних ссылок: ' . count($results) . ', недоступно: ' . $broken . '.';
                $_SESSION['flash_kind'] = $broken > 0 ? 'error' : 'success';
            } catch (Throwable $checkError) {
                $_SESSION['flash'] = $checkError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=link-check');
        }

        if ($action === 'save-backup-policy') {
            requireAdmin();
            try {
                $keep = (int) ($_POST['backup_keep'] ?? 5);
                if ($keep < 1 || $keep > 50) {
                    throw new RuntimeException('Хранить можно от 1 до 50 копий.');
                }
                $encrypt = ($_POST['backup_encrypt'] ?? '') === '1';
                if ($encrypt && (string) getenv('HELP_BACKUP_KEY') === '') {
                    throw new RuntimeException('Для шифрования задайте переменную окружения HELP_BACKUP_KEY.');
                }
                updateSettings(static function (array $settings) use ($keep, $encrypt): array {
                    $settings['backup_keep'] = $keep;
                    $settings['backup_encrypt'] = $encrypt;
                    return $settings;
                });
                auditLog('Изменена политика резервных копий', 'копий: ' . $keep . ', шифрование: ' . ($encrypt ? 'да' : 'нет'));
                $_SESSION['flash'] = 'Политика резервных копий сохранена.';
                $_SESSION['flash_kind'] = 'success';
            } catch (Throwable $policyError) {
                $_SESSION['flash'] = $policyError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('action=status');
        }

        if ($action === 'save-draft') {
            $editor = requireEditor();
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $title = trim((string) ($_POST['title'] ?? ''));
            $content = (string) ($_POST['content'] ?? '');
            if (!$isNew && (!validSlug($slug) || !is_file(pagePath($slug)))) {
                sendJson(['error' => 'Статья для черновика не найдена.'], 404);
            }
            if (strlen($content) > 500_000) {
                sendJson(['error' => 'Черновик слишком большой.'], 413);
            }
            if (unicodeLength($slug) > 63) {
                $slug = firstCharacters($slug, 63);
            }
            saveServerDraft((string) $editor['username'], $isNew, $isNew ? '' : $slug, [
                'title' => $title,
                'slug' => $slug,
                'content' => $content,
                'is_new' => $isNew,
            ]);
            sendJson(['saved' => true, 'updated_at' => time()]);
        }

        if ($action === 'delete-draft') {
            $editor = requireEditor();
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!$isNew && validSlug($slug)) {
                deleteServerDraft((string) $editor['username'], false, $slug);
            } else {
                deleteServerDraft((string) $editor['username'], true, '');
            }
            if (($_POST['ajax'] ?? '') === '1') {
                sendJson(['deleted' => true]);
            }
            $_SESSION['flash'] = 'Серверный черновик удалён.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=drafts');
        }

        if ($action === 'preview') {
            requireEditor();
            $content = (string) ($_POST['content'] ?? '');
            if (strlen($content) > 500_000) {
                sendJson(['error' => 'Текст слишком большой для предпросмотра.'], 413);
            }
            $headings = [];
            $html = renderMarkdown(trim($content), $headings);
            sendJson(['html' => $html]);
        }

        if ($action === 'feedback') {
            $slug = trim((string) ($_POST['slug'] ?? ''));
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья не найдена.');
                }
                $voterId = feedbackVoterId(true);
                $voterHash = hash('sha256', $voterId);
                $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                feedbackThrottle($ip, $voterId);
                $helpful = ($_POST['helpful'] ?? '') === '1';
                $comment = trim((string) ($_POST['comment'] ?? ''));
                $comment = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $comment) ?? $comment;
                if (unicodeLength($comment) > 800) {
                    throw new RuntimeException('Комментарий слишком длинный — максимум 800 символов.');
                }
                $actor = (string) (currentUser()['username'] ?? '');
                // Capture totals before changing the vote: for an article without
                // stored counters the totals are derived from the feedback files.
                $baseStats = feedbackStatsFor($slug);
                $vote = recordFeedbackVote($slug, $voterHash, $helpful, $comment, $actor, $ip);
                if ($vote['status'] !== 'same') {
                    $oldHelpful = $vote['old_helpful'];
                    try {
                        writeFeedbackStats(
                            $slug,
                            static fn(int $helpfulCount, int $unhelpfulCount): array => [
                                max(0, (int) $baseStats['helpful'] + ($helpful ? 1 : 0) - ($oldHelpful === true ? 1 : 0)),
                                max(0, (int) $baseStats['unhelpful'] + ($helpful ? 0 : 1) - ($oldHelpful === false ? 1 : 0)),
                            ],
                            $actor !== '' ? $actor : 'читатель'
                        );
                    } catch (RuntimeException $statsError) {
                        error_log('Feedback stats update failed: ' . $statsError->getMessage());
                    }
                }
                if ($vote['status'] === 'same') {
                    $_SESSION['flash'] = 'Ваш отзыв уже учтён — повторно голос не засчитан. Спасибо!';
                } elseif ($vote['status'] === 'updated') {
                    $_SESSION['flash'] = 'Ваш отзыв обновлён: прежний голос заменён новым. Спасибо!';
                } else {
                    $_SESSION['flash'] = $helpful ? 'Спасибо! Рады, что статья помогла.' : 'Спасибо за отзыв. Мы посмотрим, что улучшить.';
                }
                $_SESSION['flash_kind'] = 'success';
                if ($vote['status'] !== 'same') {
                    dispatchWebhook('feedback.created', ['slug' => $slug, 'helpful' => $helpful]);
                }
            } catch (RuntimeException $feedbackError) {
                $_SESSION['flash'] = $feedbackError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo('page=' . rawurlencode($slug !== '' ? $slug : (string) (readSettings()['default_page'] ?? '')));
        }

        if ($action === 'fetch-external-images') {
            requireEditor();
            try {
                $slug = trim((string) ($_POST['slug'] ?? ''));
                $stage = trim((string) ($_POST['stage'] ?? ''));
                $isNew = ($_POST['is_new'] ?? '') === '1';
                $content = (string) ($_POST['content'] ?? '');
                if (strlen($content) > 600_000) {
                    sendJson(['error' => 'Текст слишком большой для обработки.'], 413);
                }
                $scope = uploadScope($isNew ? '' : $slug, $stage);
                $result = fetchExternalMarkdownImages($content, $scope);
                sendJson($result);
            } catch (Throwable $imagesError) {
                sendJson(['error' => $imagesError->getMessage()], 422);
            }
        }

        if ($action === 'save-feedback-stats') {
            $editor = requireAdmin();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $returnTo = ($_POST['return'] ?? '') === 'page' ? 'page' : 'admin';
            try {
                if (!validSlug($slug) || !is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья не найдена.');
                }
                $options = ['options' => ['min_range' => 0, 'max_range' => 1000000]];
                $helpful = filter_var(trim((string) ($_POST['helpful'] ?? '')), FILTER_VALIDATE_INT, $options);
                $unhelpful = filter_var(trim((string) ($_POST['unhelpful'] ?? '')), FILTER_VALIDATE_INT, $options);
                if ($helpful === false || $unhelpful === false) {
                    throw new RuntimeException('Плюсы и минусы должны быть целыми числами от 0 до 1 000 000.');
                }
                writeFeedbackStats(
                    $slug,
                    static fn(int $currentHelpful, int $currentUnhelpful): array => [(int) $helpful, (int) $unhelpful],
                    (string) $editor['username']
                );
                auditLog('Изменена статистика отзывов', $slug . ': плюсы ' . $helpful . ', минусы ' . $unhelpful);
                $_SESSION['flash'] = 'Статистика отзывов сохранена: плюсы ' . $helpful . ', минусы ' . $unhelpful . '.';
                $_SESSION['flash_kind'] = 'success';
            } catch (RuntimeException $statsError) {
                $_SESSION['flash'] = $statsError->getMessage();
                $_SESSION['flash_kind'] = 'error';
            }
            redirectTo($returnTo === 'page' && validSlug($slug) ? 'page=' . rawurlencode($slug) : 'action=feedback');
        }

        if ($action === 'save-feedback-status') {
            $editor = requireAdmin();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена.');
            }
            $status = (string) ($_POST['status'] ?? 'new');
            if (!in_array($status, ['new', 'progress', 'resolved'], true)) {
                $status = 'new';
            }
            $assignee = trim((string) ($_POST['assignee'] ?? ''));
            if ($assignee !== '') {
                $validAssignee = false;
                foreach (readUsers() as $candidate) {
                    if (is_array($candidate) && isset($candidate['username']) && $candidate['username'] === $assignee) {
                        $validAssignee = true;
                        break;
                    }
                }
                if (!$validAssignee) {
                    $assignee = '';
                }
            }
            $response = trim((string) ($_POST['response'] ?? ''));
            if (unicodeLength($response) > 1000) {
                throw new RuntimeException('Ответ слишком длинный — максимум 1000 символов.');
            }
            updateFeedbackStatus($slug, [
                'status' => $status,
                'assignee' => $assignee,
                'response' => $response,
                'updated_at' => time(),
                'updated_by' => (string) $editor['username'],
            ]);
            $archivedCount = 0;
            $archiveError = '';
            if ($status === 'resolved') {
                try {
                    $archivedCount = archiveFeedbackForSlug($slug, (string) $editor['username']);
                } catch (RuntimeException $archiveFailure) {
                    $archiveError = $archiveFailure->getMessage();
                }
            }
            auditLog('Обновлён статус отзыва', $slug . ' → ' . $status . ($archivedCount > 0 ? ', в архив: ' . $archivedCount : ''));
            if ($archiveError !== '') {
                $_SESSION['flash'] = 'Статус сохранён, но отзывы не удалось перенести в архив: ' . $archiveError;
                $_SESSION['flash_kind'] = 'error';
            } else {
                $_SESSION['flash'] = $status === 'resolved'
                    ? ($archivedCount > 0
                        ? 'Статус «Завершён» сохранён. Отзывы перенесены в архив: ' . $archivedCount . '.'
                        : 'Статус «Завершён» сохранён. Новых отзывов для архива нет.')
                    : 'Статус отзыва сохранён.';
                $_SESSION['flash_kind'] = 'success';
            }
            redirectTo('action=feedback');
        }

        if ($action === 'restore') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $revisionId = trim((string) ($_POST['revision'] ?? ''));
            $revision = validSlug($slug) ? readPageHistory($slug, $revisionId) : null;
            if ($revision === null) {
                throw new RuntimeException('Версия не найдена. Обновите историю и попробуйте снова.');
            }
            if (is_file(pagePath($slug))) {
                $current = file_get_contents(pagePath($slug));
                if (is_string($current)) {
                    snapshotPage($slug, $current, (string) $editor['username']);
                }
            }
            savePage($slug, (string) $revision['markdown']);
            updatePageMeta($slug, ['updated_at' => time(), 'updated_by' => (string) $editor['username']]);
            deleteServerDraft((string) $editor['username'], false, $slug);
            rebuildSearchIndex();
            dispatchWebhook('article.revision-restored', ['slug' => $slug, 'revision' => $revisionId, 'actor' => (string) $editor['username']]);
            auditLog('Восстановлена версия', $slug . ' · ' . $revisionId);
            $_SESSION['flash'] = 'Версия восстановлена.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('page=' . rawurlencode($slug));
        }

        if ($action === 'save-synonyms') {
            requireAdmin();
            $groups = parseSynonymText((string) ($_POST['synonyms'] ?? ''));
            saveSynonyms($groups);
            auditLog('Обновлены синонимы поиска', count($groups) . ' групп');
            $_SESSION['flash'] = 'Синонимы поиска сохранены.';
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=search-insights');
        }

        if ($action === 'mark-search') {
            $query = trim((string) ($_POST['query'] ?? ''));
            $results = max(0, (int) ($_POST['results'] ?? 0));
            if ($query !== '' && unicodeLength($query) <= 120) {
                appendJsonLine(SEARCH_LOG_FILE, [
                    'at' => date('c'),
                    'query' => $query,
                    'results' => $results,
                ]);
                try {
                    pruneJsonLog(SEARCH_LOG_FILE, (int) (readSettings()['audit_retention_days'] ?? 0));
                } catch (Throwable $retentionError) {
                    error_log('Help search log retention failed: ' . $retentionError->getMessage());
                }
            }
            sendJson(['ok' => true]);
        }

        if ($action === 'merge-preview') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $originSlug = trim((string) ($_POST['origin_slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена. Возможно, её уже удалили — откройте редактор заново.');
            }
            if ($originSlug === '') {
                $originSlug = $slug;
            }
            $fields = postedEditorFields();
            $currentMarkdown = file_get_contents(pagePath($slug));
            if ($currentMarkdown === false) {
                throw new RuntimeException('Не удалось прочитать текущую версию статьи.');
            }
            $currentTitle = pageTitle($currentMarkdown, $slug);
            $currentBody = pageBodyFromMarkdown($currentMarkdown);
            $currentHash = pageContentHash($currentMarkdown);
            $yours = str_replace(["\r\n", "\r"], "\n", $fields['content']);
            $merged = mergeTextThreeWay($fields['base_content'], $currentBody, $yours);
            $conflicts = (int) $merged['conflicts'];
            if ($conflicts > 0) {
                $notice = 'Автоматически объединить удалось не всё: в тексте ' . $conflicts . ' '
                    . pluralRu($conflicts, 'место', 'места', 'мест')
                    . ' с маркерами конфликта (строки <<<<<<<, ======= и >>>>>>>). Оставьте нужный вариант в каждом месте, удалите строки-маркеры и сохраните статью.';
                $noticeKind = 'error';
            } else {
                $notice = 'Правки объединены автоматически: сохранены и изменения на сайте, и ваши. Проверьте текст и нажмите «Сохранить статью».';
                $noticeKind = 'success';
            }
            $meta = pageMetaFor($slug);
            $meta['category'] = $fields['category'];
            $meta['pinned'] = $fields['pinned'] === '1';
            $meta['width'] = $fields['width'];
            $meta['review_due'] = $fields['review_due'];
            $meta['mark_reviewed'] = $fields['mark_reviewed'] === '1' ? 1 : 0;
            $meta['type'] = normalizePageType((string) ($fields['type'] ?? 'article'));
            $meta['tags'] = normalizeTagList((string) ($fields['tags'] ?? ''));
            $meta['publish_at'] = $fields['publish_at'];
            $meta['expire_at'] = $fields['expire_at'];
            $title = $fields['title'] !== '' ? $fields['title'] : $currentTitle;
            $pages = getPages();
            $content = editorForm(
                $slug,
                $title,
                (string) $merged['text'],
                $notice,
                false,
                $pages,
                ['title' => $currentTitle, 'slug' => $slug, 'content' => $currentBody],
                $meta,
                null,
                $currentHash,
                $noticeKind,
                true
            );
            renderPageShell('Объединение версий', $pages, $editor, $content, $slug);
            exit;
        }

        if ($action === 'review-page') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                throw new RuntimeException('Статья не найдена. Обновите список и попробуйте снова.');
            }
            $meta = pageMetaFor($slug);
            $reviewDue = (string) ($meta['review_due'] ?? '');
            $clearedDue = false;
            if ($reviewDue !== '' && (reviewDaysLeft($reviewDue) ?? 0) < 0) {
                $reviewDue = '';
                $clearedDue = true;
            }
            updatePageMeta($slug, [
                'reviewed_at' => time(),
                'reviewed_by' => (string) $editor['username'],
                'review_due' => $reviewDue,
            ]);
            auditLog('Отмечена проверка актуальности', $slug . ($clearedDue ? ' · просроченный срок сброшен' : ($reviewDue !== '' ? ' · следующий срок ' . $reviewDue : '')));
            $_SESSION['flash'] = 'Статья отмечена проверенной.' . ($clearedDue ? ' Просроченный срок проверки сброшен — при необходимости назначьте новый в редакторе.' : '');
            $_SESSION['flash_kind'] = 'success';
            redirectTo('action=review');
        }

        if ($action === 'save') {
            $editor = requireEditor();
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $originSlug = trim((string) ($_POST['origin_slug'] ?? ''));
            $isNew = ($_POST['is_new'] ?? '') === '1';
            $title = trim((string) ($_POST['title'] ?? ''));
            $rawContent = (string) ($_POST['content'] ?? '');
            $category = trim((string) ($_POST['category'] ?? ''));
            if ($category === '') {
                $category = 'Общее';
            }
            if (unicodeLength($category) > 60 || preg_match('/[\p{C}]/u', $category) === 1) {
                $category = 'Общее';
            }
            $pinned = ($_POST['pinned'] ?? '') === '1';
            $fields = postedEditorFields();
            $width = $fields['width'];
            $baseVersion = trim((string) ($_POST['base_version'] ?? ''));
            $overwrite = ($_POST['overwrite'] ?? '') === '1';
            $reviewDue = $fields['review_due'];
            $markReviewed = $fields['mark_reviewed'] === '1';
            $cleanupFailures = [];
            $renamedFrom = '';
            $rewrittenLinks = 0;
            try {
                if (!$isNew && $slug === '') {
                    $slug = $originSlug;
                }
                if (!validSlug($slug)) {
                    throw new RuntimeException('Адрес статьи: латинские буквы, цифры и дефисы, до 63 символов.');
                }
                if ($isNew && is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья с таким адресом уже существует. Откройте её для редактирования.');
                }
                if (!$isNew && (!validSlug($originSlug) || !is_file(pagePath($originSlug)))) {
                    throw new RuntimeException('Статья изменилась или больше не существует. Обновите редактор.');
                }
                if (!$isNew && $slug !== $originSlug && is_file(pagePath($slug))) {
                    throw new RuntimeException('Статья с адресом «' . $slug . '» уже существует. Выберите другой адрес.');
                }
                if ($title === '' || unicodeLength($title) > 120) {
                    throw new RuntimeException('Укажите заголовок длиной до 120 символов.');
                }
                if (strlen($rawContent) > 500_000) {
                    throw new RuntimeException('Текст статьи слишком большой (максимум 500 КБ).');
                }
                if (preg_match('/^(?:<{7}|>{7}) /m', $rawContent) === 1) {
                    throw new RuntimeException('В тексте остались маркеры конфликта (строки <<<<<<< … и >>>>>>> …). Удалите маркеры и оставьте нужный вариант текста, затем сохраните статью снова.');
                }
                $previousAttachments = [];
                if (!$isNew) {
                    $previousMarkdown = file_get_contents(pagePath($originSlug));
                    if ($previousMarkdown === false) {
                        throw new RuntimeException('Не удалось прочитать текущую версию статьи.');
                    }
                    if (!$overwrite && $baseVersion !== '' && !hash_equals($baseVersion, pageContentHash($previousMarkdown))) {
                        renderSaveConflict($editor, $originSlug, $originSlug, $fields, $baseVersion, $previousMarkdown, getPages());
                    }
                    $previousAttachments = array_keys(attachmentReferences($previousMarkdown));
                }
                $markdown = $rawContent;
                $markdown = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown;
                $markdown = '# ' . $title . "\n\n" . ltrim($markdown);

                if (isset($_FILES['attachment']) && ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $attachment = storeUpload($_FILES['attachment'], $isNew ? '' : $originSlug);
                    $markdown .= "\n\n" . $attachment['markdown'];
                }
                if ($isNew) {
                    $markdown = promoteStagedUploads($slug, $markdown);
                }
                if (!$isNew && $slug !== $originSlug) {
                    $renamedFrom = $originSlug;
                    $markdown = rewriteSlugInMarkdown($markdown, $originSlug, $slug);
                    snapshotPage($originSlug, (string) $previousMarkdown, (string) $editor['username']);
                    $rewrittenLinks = moveArticleToSlug($originSlug, $slug, (string) $editor['username']);
                } elseif (!$isNew && isset($previousMarkdown) && is_string($previousMarkdown)) {
                    snapshotPage($slug, $previousMarkdown, (string) $editor['username']);
                }
                savePage($slug, $markdown);
                $metaUpdate = [
                    'category' => $category,
                    'pinned' => $pinned,
                    'width' => $width,
                    'type' => normalizePageType((string) ($fields['type'] ?? 'article')),
                    'tags' => normalizeTagList((string) ($fields['tags'] ?? '')),
                    'publish_at' => $fields['publish_at'],
                    'expire_at' => $fields['expire_at'],
                    'updated_at' => time(),
                    'updated_by' => (string) $editor['username'],
                ];
                if ($markReviewed) {
                    $metaUpdate['reviewed_at'] = time();
                    $metaUpdate['reviewed_by'] = (string) $editor['username'];
                    // An overdue deadline refers to the check being done right now:
                    // drop it instead of leaving the freshly checked article "overdue".
                    $metaUpdate['review_due'] = ($reviewDue !== '' && (reviewDaysLeft($reviewDue) ?? 0) < 0) ? '' : $reviewDue;
                } else {
                    $metaUpdate['review_due'] = $reviewDue;
                }
                updatePageMeta($slug, $metaUpdate);
                rebuildSearchIndex();
                dispatchWebhook($isNew ? 'article.created' : 'article.updated', [
                    'slug' => $slug,
                    'title' => $title,
                    'category' => $category,
                    'actor' => (string) $editor['username'],
                ]);
                try {
                    updateSettings(static function (array $settings) use ($category): array {
                        $order = is_array($settings['category_order'] ?? null) ? $settings['category_order'] : [];
                        foreach ($order as $existing) {
                            if (is_string($existing) && lowerText($existing) === lowerText($category)) {
                                return $settings;
                            }
                        }
                        $order[] = $category;
                        $settings['category_order'] = array_values($order);
                        return $settings;
                    });
                } catch (Throwable $sectionError) {
                    error_log('Help section order update failed: ' . $sectionError->getMessage());
                }
                deleteServerDraft((string) $editor['username'], true, '');
                if (!$isNew) {
                    deleteServerDraft((string) $editor['username'], false, $slug);
                }
                if ($renamedFrom !== '') {
                    auditLog('Переименован адрес статьи', $renamedFrom . ' → ' . $slug . ' · обновлено ссылок в статьях: ' . $rewrittenLinks);
                } else {
                    auditLog($isNew ? 'Создана статья' : 'Изменена статья', $slug . ($width !== '' ? ' · ширина ' . $width : ''));
                }
                try {
                    if ($isNew) {
                        cleanStagingUploads();
                        $cleanupFailures = [];
                    } else {
                        $cleanupFailures = cleanupArticleUploads($slug, $previousAttachments);
                    }
                } catch (Throwable $cleanupError) {
                    error_log('Help page attachment cleanup failed: ' . $cleanupError->getMessage());
                    $cleanupFailures = $previousAttachments;
                }
            } catch (Throwable $saveError) {
                http_response_code(422);
                $pageTitle = $title !== '' ? $title : 'Новая статья';
                $baseline = ['title' => '', 'slug' => '', 'content' => ''];
                $refreshBaseVersion = '';
                if (!$isNew && is_file(pagePath($originSlug))) {
                    $savedMarkdown = file_get_contents(pagePath($originSlug));
                    if ($savedMarkdown !== false) {
                        $refreshBaseVersion = pageContentHash($savedMarkdown);
                        $baseline = [
                            'title' => pageTitle($savedMarkdown, $originSlug),
                            'slug' => $originSlug,
                            'content' => pageBodyFromMarkdown($savedMarkdown),
                        ];
                    }
                }
                $formMeta = ($isNew || !validSlug($originSlug) || !is_file(pagePath($originSlug)))
                    ? defaultPageMeta()
                    : pageMetaFor($originSlug);
                $formMeta['category'] = $category;
                $formMeta['pinned'] = $pinned;
                $formMeta['width'] = $width;
                $formMeta['review_due'] = $reviewDue;
                $formMeta['mark_reviewed'] = $markReviewed ? 1 : 0;
                $formMeta['type'] = normalizePageType((string) ($fields['type'] ?? 'article'));
                $formMeta['tags'] = normalizeTagList((string) ($fields['tags'] ?? ''));
                $formMeta['publish_at'] = $fields['publish_at'];
                $formMeta['expire_at'] = $fields['expire_at'];
                $pages = getPages();
                renderPageShell(
                    $pageTitle,
                    $pages,
                    $editor,
                    editorForm($slug, $title, $rawContent, $saveError->getMessage(), $isNew, $pages, $baseline, $formMeta, $isNew ? $slug : null, $refreshBaseVersion),
                    $slug
                );
                exit;
            }
            $savedPages = getPages();
            $missingLinks = missingInternalLinks($markdown, array_map(static fn(array $page): string => (string) $page['slug'], $savedPages));
            $message = $renamedFrom !== ''
                ? 'Статья сохранена. Новый адрес: ' . $slug . '. Ссылки в других статьях обновлены: ' . $rewrittenLinks . '. Старый адрес перенаправляет на новый.'
                : 'Статья сохранена.';
            if ($cleanupFailures !== []) {
                $message = 'Статья сохранена, но не все неиспользуемые вложения удалось удалить.';
            }
            if ($missingLinks !== []) {
                $message .= ' Битые внутренние ссылки: ' . implode(', ', array_map(static fn(string $link): string => '[[' . $link . ']]', $missingLinks)) . '.';
            }
            $_SESSION['flash'] = $message;
            $_SESSION['flash_kind'] = ($cleanupFailures === [] && $missingLinks === []) ? 'success' : 'error';
            redirectTo('page=' . rawurlencode($slug));
        }
    }

    if ($action === 'setup' && is_file(USERS_FILE)) {
        redirectTo('action=login');
    }

    if ($action === 'setup' && !is_file(USERS_FILE)) {
        $form = $flash !== '' ? renderMessage($flash, 'success') : '';
        if (isset($pageError) && $pageError !== '') {
            $form .= renderMessage($pageError);
        }
        $form .= '<form method="post" action="?action=setup" class="stack-form">'
            . csrfField()
            . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="username"></label>'
            . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
            . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
            . '<button class="primary-button" type="submit">Создать редактора <span aria-hidden="true">→</span></button>'
            . '</form><p class="fine-print">Пароль сохранится в JSON только в виде криптографического хеша.</p>';
        renderFormPage('Создайте редактора', 'Первый редактор сможет вести справочник. Выберите уникальный логин и пароль от 12 символов.', $form);
        exit;
    }

    if ($action === '2fa') {
        $pending = $_SESSION['pending_2fa'] ?? null;
        if (!is_array($pending) || !is_string($pending['username'] ?? null) || (int) ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION['pending_2fa']);
            redirectTo('action=login');
        }
        $form = $flash !== '' ? renderMessage($flash, $flashKind) : '';
        $form .= '<form method="post" action="?action=2fa" class="stack-form">'
            . csrfField()
            . '<p class="fine-print">Учётная запись: <strong>' . h((string) $pending['username']) . '</strong></p>'
            . '<label>Код подтверждения или резервный код<input name="code" maxlength="9" required autocomplete="one-time-code" autofocus placeholder="123456 или ABCD-EFGH"></label>'
            . '<span class="field-help">Подходит шестизначный код из приложения или один из резервных кодов.</span>'
            . '<button class="primary-button" type="submit">Подтвердить <span aria-hidden="true">→</span></button>'
            . '</form><p class="fine-print"><a href="?action=login">Войти под другим логином</a></p>';
        renderFormPage('Двухфакторная аутентификация', 'Введите текущий код из приложения-аутентификатора.', $form, getPages());
        exit;
    }

    if ($action === 'login') {
        $form = $flash !== '' ? renderMessage($flash, 'success') : '';
        if (isset($pageError) && $pageError !== '') {
            $form .= renderMessage($pageError);
        }
        $form .= '<form method="post" action="?action=login" class="stack-form">'
            . csrfField()
            . '<label>Логин<input id="login-username" name="username" required autocomplete="username"></label>'
            . '<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<button class="primary-button" type="submit">Войти <span aria-hidden="true">→</span></button>'
            . '</form>'
            . '<form class="stack-form" data-passkey-login-form>' . csrfField()
            . '<p class="field-help" data-passkey-login-status role="status" aria-live="polite"></p>'
            . '<button class="secondary-button" type="button" data-passkey-login>Войти по passkey</button></form>';
        if (oidcConfig() !== null) {
            $form .= '<p><a class="secondary-button" href="?action=oidc-start">Войти через OIDC</a></p>';
        }
        $form .= '<p class="fine-print">Доступ редактора. Чтение справочника открыто сотрудникам.</p>';
        renderFormPage('Вход редактора', 'Авторизуйтесь, чтобы создавать и обновлять инструкции.', $form, getPages());
        exit;
    }

    if ($action === 'draft') {
        $editor = requireEditor();
        $isNew = ($_GET['is_new'] ?? '') === '1';
        $slug = is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '';
        if (!$isNew && !validSlug($slug)) {
            sendJson(['draft' => null]);
        }
        sendJson(['draft' => readServerDraft((string) $editor['username'], $isNew, $isNew ? '' : $slug)]);
    }

    if ($action === 'trash') {
        renderTrashPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'tags') {
        renderTagsPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'snippets') {
        renderSnippetsPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'bulk') {
        renderBulkPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'reports') {
        renderReportsPage(getPages());
        exit;
    }

    if ($action === 'integrations') {
        renderIntegrationsPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'digest') {
        renderDigestPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'login-log') {
        renderLoginLogPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'search') {
        renderSearchPage(getVisiblePages(currentUser()), $flash, $flashKind);
        exit;
    }

    if ($action === 'search-api') {
        $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $category = isset($_GET['category']) && is_string($_GET['category']) ? trim($_GET['category']) : '';
        $type = isset($_GET['type']) && is_string($_GET['type']) && trim($_GET['type']) !== '' ? normalizePageType($_GET['type']) : '';
        $tag = isset($_GET['tag']) && is_string($_GET['tag']) ? trim($_GET['tag']) : '';
        $items = searchQuery($query, ['category' => $category, 'type' => $type, 'tag' => $tag, 'include_hidden' => currentUser() !== null]);
        sendJson([
            'query' => $query,
            'count' => count($items),
            'results' => $items,
        ]);
    }

    if ($action === 'rss') {
        $pages = getVisiblePages(null);
        usort($pages, static fn(array $a, array $b): int => (int) $b['updated_at'] <=> (int) $a['updated_at']);
        $base = requestBaseUrl();
        header('Content-Type: application/rss+xml; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0"><channel>'
            . '<title>' . h('Самопомощь · База знаний') . '</title>'
            . '<link>' . h($base) . '</link>'
            . '<description>' . h('Последние обновления базы знаний') . '</description>'
            . '<language>ru</language>';
        foreach (array_slice($pages, 0, 50) as $rssPage) {
            $link = $base . '?page=' . rawurlencode((string) $rssPage['slug']);
            $updated = (int) ($rssPage['updated_at'] ?? 0);
            $xml .= '<item><title>' . h((string) $rssPage['title']) . '</title>'
                . '<link>' . h($link) . '</link>'
                . '<guid isPermaLink="true">' . h($link) . '</guid>'
                . '<category>' . h((string) $rssPage['category']) . '</category>'
                . '<description>' . h((string) $rssPage['searchText']) . '</description>'
                . ($updated > 0 ? '<pubDate>' . h(date(DATE_RSS, $updated)) . '</pubDate>' : '')
                . '</item>';
        }
        $xml .= '</channel></rss>';
        echo $xml;
        exit;
    }

    if ($action === 'oidc-start') {
        require_once ROOT . '/lib/oidc.php';
        $config = oidcConfig();
        if ($config === null) {
            $_SESSION['flash'] = 'Вход через OIDC не настроен.';
            $_SESSION['flash_kind'] = 'error';
            redirectTo('action=login');
        }
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['oidc_state'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'expires' => time() + 600];
        header('Location: ' . oidcAuthorizeUrl($config, $state, $nonce, $verifier));
        exit;
    }

    if ($action === 'oidc-callback') {
        $config = oidcConfig();
        $pendingOidc = $_SESSION['oidc_state'] ?? null;
        unset($_SESSION['oidc_state']);
        try {
            if ($config === null || !is_array($pendingOidc) || (int) ($pendingOidc['expires'] ?? 0) < time()) {
                throw new RuntimeException('Сессия входа через OIDC истекла. Попробуйте снова.');
            }
            if (isset($_GET['error'])) {
                throw new RuntimeException('Поставщик входа отклонил запрос.');
            }
            $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
            if ($state === '' || !hash_equals((string) $pendingOidc['state'], $state)) {
                throw new RuntimeException('Некорректное состояние OIDC.');
            }
            $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
            if ($code === '') {
                throw new RuntimeException('Поставщик входа не вернул код.');
            }
            $tokens = oidcTokenRequest($config, $code, (string) $pendingOidc['verifier']);
            $claims = oidcVerifyIdToken((string) $tokens['id_token'], $config, (string) $pendingOidc['nonce']);
            $email = (string) ($claims['email'] ?? '');
            if ($email !== '' && ($config['allowed_domains'] ?? []) !== []) {
                $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
                if (!in_array($domain, (array) $config['allowed_domains'], true)) {
                    throw new RuntimeException('Домен почты не разрешён для входа.');
                }
            }
            $usernameClaim = (string) ($config['username_claim'] ?? 'preferred_username');
            $username = trim((string) ($claims[$usernameClaim] ?? $claims['preferred_username'] ?? $claims['email'] ?? ''));
            if ($username === '') {
                $username = 'user-' . substr((string) ($claims['sub'] ?? ''), 0, 12);
            }
            $candidate = externalIdentityProvision(
                $username,
                $email,
                (string) ($config['default_role'] ?? 'editor'),
                (array) ($config['admin_users'] ?? []),
                'oidc',
                (string) ($claims['sub'] ?? '')
            );
            if ($candidate === []) {
                throw new RuntimeException('Не удалось создать учётную запись.');
            }
            auditLog('Вход через OIDC', (string) $candidate['username']);
            finishLogin($candidate, 'oidc');
        } catch (Throwable $oidcError) {
            $_SESSION['flash'] = $oidcError->getMessage();
            $_SESSION['flash_kind'] = 'error';
            redirectTo('action=login');
        }
    }

    if ($action === 'drafts') {
        renderDraftsPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'history') {
        requireEditor();
        $slug = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        if (!validSlug($slug) || !is_file(pagePath($slug))) {
            http_response_code(404);
            exit('Статья не найдена.');
        }
        renderHistoryPage($slug, getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'account') {
        renderAccountPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'link-check') {
        renderLinkCheckPage(getPages());
        exit;
    }

    if ($action === 'reading') {
        renderReadingInsights(getPages());
        exit;
    }

    if ($action === 'admin') {
        renderAdminDashboard(getPages());
        exit;
    }

    if ($action === 'review') {
        renderReviewQueue(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'feedback') {
        renderFeedbackManagement(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'audit') {
        renderAuditPage(getPages());
        exit;
    }

    if ($action === 'export-audit-csv') {
        requireAdminRead();
        $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $auditFilters = [
            'actor' => isset($_GET['actor']) && is_string($_GET['actor']) ? trim($_GET['actor']) : '',
            'from' => isset($_GET['from']) && is_string($_GET['from']) ? trim($_GET['from']) : '',
            'to' => isset($_GET['to']) && is_string($_GET['to']) ? trim($_GET['to']) : '',
        ];
        $rows = [];
        foreach (auditEntries(0, 0, $query, $auditFilters) as $entry) {
            $rows[] = [
                (string) ($entry['at'] ?? ''),
                (string) ($entry['actor'] ?? ''),
                (string) ($entry['action'] ?? ''),
                (string) ($entry['details'] ?? ''),
                (string) ($entry['ua'] ?? ''),
                (string) ($entry['ip'] ?? ''),
            ];
        }
        auditLog('Экспортирован журнал действий', 'CSV, записей: ' . count($rows));
        sendCsvDownload('help-audit-' . date('Y-m-d-His') . '.csv', ['at', 'actor', 'action', 'details', 'client', 'ip'], $rows);
    }

    if ($action === 'export-reading-csv') {
        requireAdminRead();
        $views = readPageViews();
        $rows = [];
        foreach (getPages() as $page) {
            $slug = (string) $page['slug'];
            $entry = is_array($views[$slug] ?? null) ? $views[$slug] : [];
            $rows[] = [
                (string) $page['title'],
                $slug,
                (string) $page['category'],
                (int) ($entry['views'] ?? 0),
                (int) ($entry['first_viewed'] ?? 0) > 0 ? date('c', (int) $entry['first_viewed']) : '',
                (int) ($entry['last_viewed'] ?? 0) > 0 ? date('c', (int) $entry['last_viewed']) : '',
            ];
        }
        auditLog('Экспортирована статистика чтения', 'CSV');
        sendCsvDownload('help-reading-' . date('Y-m-d-His') . '.csv', ['title', 'slug', 'category', 'views', 'first_viewed', 'last_viewed'], $rows);
    }

    if ($action === 'export-feedback-csv') {
        requireAdminRead();
        $titles = [];
        foreach (getPages() as $page) {
            $titles[(string) $page['slug']] = (string) $page['title'];
        }
        $rows = [];
        foreach (feedbackEntries(100000) as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            $status = feedbackStatusFor($slug);
            $rows[] = [
                (string) ($entry['at'] ?? ''),
                $slug,
                $titles[$slug] ?? '',
                !empty($entry['helpful']) ? '1' : '0',
                (string) ($entry['comment'] ?? ''),
                (string) ($entry['actor'] ?? ''),
                (string) ($status['status'] ?? 'new'),
                (string) ($status['assignee'] ?? ''),
            ];
        }
        foreach (feedbackArchiveEntries(100000) as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            $rows[] = [
                (string) ($entry['at'] ?? ''),
                $slug,
                $titles[$slug] ?? '',
                !empty($entry['helpful']) ? '1' : '0',
                (string) ($entry['comment'] ?? ''),
                (string) ($entry['actor'] ?? ''),
                'archived',
                '',
            ];
        }
        auditLog('Экспортированы отзывы', 'CSV, записей: ' . count($rows));
        sendCsvDownload('help-feedback-' . date('Y-m-d-His') . '.csv', ['at', 'slug', 'title', 'helpful', 'comment', 'actor', 'status', 'assignee'], $rows);
    }

    if ($action === 'status') {
        renderStatusPage(getPages());
        exit;
    }

    if ($action === 'search-insights') {
        renderSearchInsights(getPages());
        exit;
    }

    if ($action === 'export-webhook-log') {
        requireAdminRead();
        $format = isset($_GET['format']) && is_string($_GET['format']) ? $_GET['format'] : 'csv';
        if ($format === 'jsonl') {
            $contents = is_file(WEBHOOK_LOG_FILE) ? (string) file_get_contents(WEBHOOK_LOG_FILE) : '';
            header('Content-Type: application/x-ndjson; charset=utf-8');
            header('Content-Disposition: attachment; filename="help-webhook-log-' . date('Y-m-d-His') . '.jsonl"');
            header('Content-Length: ' . (string) strlen($contents));
            header('Cache-Control: no-store');
            echo $contents;
            exit;
        }
        $rows = [];
        foreach (readJsonLines(WEBHOOK_LOG_FILE) as $entry) {
            $rows[] = [
                (string) ($entry['at'] ?? ''),
                (string) ($entry['event'] ?? ''),
                (int) ($entry['status'] ?? 0),
                !empty($entry['ok']) ? '1' : '0',
                (string) ($entry['error'] ?? ''),
                (int) ($entry['attempt'] ?? 1),
            ];
        }
        auditLog('Экспортирован журнал webhook', 'CSV, записей: ' . count($rows));
        sendCsvDownload('help-webhook-log-' . date('Y-m-d-His') . '.csv', ['at', 'event', 'status', 'ok', 'error', 'attempt'], $rows);
    }

    if ($action === 'export-login-log-csv') {
        requireAdminRead();
        $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $rows = [];
        foreach (loginLogEntries(0, $query) as $entry) {
            $rows[] = [
                (string) ($entry['at'] ?? ''),
                (string) ($entry['username'] ?? ''),
                (string) ($entry['event'] ?? ''),
                (string) ($entry['status'] ?? ''),
                (string) ($entry['details'] ?? ''),
                (string) ($entry['ua'] ?? ''),
                (string) ($entry['ip'] ?? ''),
            ];
        }
        auditLog('Экспортирован журнал входов', 'CSV, записей: ' . count($rows));
        sendCsvDownload('help-login-log-' . date('Y-m-d-His') . '.csv', ['at', 'username', 'event', 'status', 'details', 'client', 'ip'], $rows);
    }

    if ($action === 'export-content') {
        requireEditor();
        $archive = exportContentArchive();
        auditLog('Экспортирован справочник', 'ZIP');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="help-content-' . date('Y-m-d-His') . '.zip"');
        header('Content-Length: ' . (string) filesize($archive));
        header('Cache-Control: no-store');
        readfile($archive);
        @unlink($archive);
        exit;
    }

    if ($action === 'download-backup') {
        requireAdmin();
        $name = isset($_GET['name']) && is_string($_GET['name']) ? $_GET['name'] : '';
        if (preg_match('/^backup-[A-Za-z0-9._-]+\.zip(?:\.enc)?$/', $name) !== 1) {
            http_response_code(400);
            exit('Некорректное имя файла.');
        }
        $path = BACKUP_DIR . '/' . $name;
        if (!is_file($path)) {
            http_response_code(404);
            exit('Файл не найден.');
        }
        header('Content-Type: ' . (str_ends_with($name, '.enc') ? 'application/octet-stream' : 'application/zip'));
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    if ($action === 'backup') {
        requireAdmin();
        $archive = tempnam(sys_get_temp_dir(), 'help-backup-');
        if ($archive === false) {
            throw new RuntimeException('Не удалось подготовить резервную копию.');
        }
        $downloadName = 'help-backup-' . date('Y-m-d-His');
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($archive, ZipArchive::OVERWRITE) !== true) {
                @unlink($archive);
                throw new RuntimeException('Не удалось создать ZIP-архив.');
            }
            $addDirectory = static function (string $directory, string $prefix) use ($zip, &$addDirectory): void {
                foreach (scandir($directory) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $path = $directory . DIRECTORY_SEPARATOR . $entry;
                    $local = $prefix . '/' . $entry;
                    if (is_dir($path)) {
                        $zip->addEmptyDir($local);
                        $addDirectory($path, $local);
                    } elseif (is_file($path)) {
                        $zip->addFile($path, $local);
                    }
                }
            };
            $addDirectory(DATA_DIR, 'data');
            $zip->close();
            auditLog('Скачана резервная копия', 'ZIP');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $downloadName . '.zip"');
            header('Content-Length: ' . (string) filesize($archive));
            header('Cache-Control: no-store');
            readfile($archive);
            @unlink($archive);
            exit;
        }
        $backup = [
            'created_at' => date('c'),
            'pages' => [],
            'page_meta' => readPageMetaMap(),
            'users' => readUsers(),
            'site_links' => readSiteLinks(),
            'settings' => readSettings(),
            'synonyms' => readSynonyms(),
            'feedback' => feedbackEntries(100000),
            'feedback_archive' => feedbackArchiveEntries(100000),
            'feedback_stats' => readFeedbackStats(),
            'feedback_status' => readFeedbackStatuses(),
            'page_views' => readPageViews(),
            'audit' => auditEntries(100000),
            'search_log' => searchLogEntries(100000),
            'articles' => [],
            'uploads' => [],
        ];
        foreach (getPages() as $backupPage) {
            $backupSlug = (string) $backupPage['slug'];
            $backup['articles'][$backupSlug] = (string) file_get_contents(pagePath($backupSlug));
            $backup['uploads'][$backupSlug] = listUploads($backupSlug);
        }
        $backup['icon_sets'] = readIconSets();
        auditLog('Скачана резервная копия', 'JSON (ZipArchive недоступен)');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $downloadName . '.json"');
        header('Cache-Control: no-store');
        echo json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        @unlink($archive);
        exit;
    }

    if ($action === 'editors') {
        $editor = requireEditor();
        renderEditorManagement(readUsers(), $editor, $flash, $flashKind);
        exit;
    }

    if ($action === 'links') {
        requireAdmin();
        renderSiteLinksManagement(readSiteLinks(), getPages(), readSettings(), $flash, $flashKind);
        exit;
    }

    if ($action === 'appearance') {
        requireAdmin();
        renderAppearanceSettings(readSettings(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'sections') {
        requireAdmin();
        renderSectionManagement(readSettings(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'icons') {
        requireAdmin();
        renderIconManagement(readIconSets(), getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'import') {
        requireEditor();
        maybeCleanupStaging();
        renderImportPage(getPages(), $flash, $flashKind);
        exit;
    }

    if ($action === 'new' || $action === 'edit') {
        requireEditor();
        maybeCleanupStaging();
        $slug = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $baseVersion = '';
        if ($action === 'new') {
            $slug = '';
            $title = '';
            $body = '';
        } else {
            if (!validSlug($slug) || !is_file(pagePath($slug))) {
                http_response_code(404);
                exit('Статья не найдена.');
            }
            $source = file_get_contents(pagePath($slug));
            if ($source === false) {
                throw new RuntimeException('Не удалось прочитать статью.');
            }
            $baseVersion = pageContentHash($source);
            $title = pageTitle($source, $slug);
            $body = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $source, 1) ?? $source;
            $body = ltrim($body);
        }
        $content = ($flash !== '' ? renderMessage($flash, $flashKind) : '');
        $pages = getPages();
        $content .= editorForm($slug, $title, $body, '', $action === 'new', $pages, null, null, null, $baseVersion);
        renderPageShell($slug !== '' ? 'Редактирование статьи' : 'Новая статья', $pages, currentUser(), $content, $slug);
        exit;
    }

    $pages = getVisiblePages(currentUser());
    $requestedPage = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page']) : '';
    if ($requestedPage !== '' && validSlug($requestedPage) && !is_file(pagePath($requestedPage))) {
        $redirectedSlug = resolveRedirect($requestedPage);
        if ($redirectedSlug !== null) {
            redirectPermanentTo('page=' . rawurlencode($redirectedSlug));
        }
    }
    if ($requestedPage !== '') {
        $slug = $requestedPage;
    } else {
        $slug = (string) (readSettings()['default_page'] ?? '');
        if ($slug === '' || !validSlug($slug) || !is_file(pagePath($slug))) {
            $slug = $pages[0]['slug'] ?? '';
        }
    }
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    if (!validSlug($slug) || !is_file(pagePath($slug))) {
        http_response_code(404);
        $content .= '<section class="not-found"><p class="overline">404 · СТРАНИЦА НЕ НАЙДЕНА</p><h1>Такой инструкции пока нет</h1><p>Проверьте адрес или выберите статью из справочника.</p><a class="secondary-button" href="./">К главной</a></section>';
        renderPageShell('Страница не найдена', $pages, currentUser(), $content);
        exit;
    }
    $visibilityMeta = pageMetaFor($slug);
    $publicationState = pagePublicationState($visibilityMeta);
    if ($publicationState !== 'published' && currentUser() === null) {
        http_response_code(404);
        $content .= '<section class="not-found"><p class="overline">404 · СТРАНИЦА НЕ НАЙДЕНА</p><h1>Такой инструкции пока нет</h1><p>Статья ещё не опубликована или уже снята с публикации.</p><a class="secondary-button" href="./">К главной</a></section>';
        renderPageShell('Страница не найдена', $pages, currentUser(), $content);
        exit;
    }

    $markdown = file_get_contents(pagePath($slug));
    if ($markdown === false) {
        throw new RuntimeException('Не удалось прочитать статью.');
    }
    $title = pageTitle($markdown, $slug);
    $meta = pageMetaFor($slug);
    $headings = [];
    $bodyMarkdown = preg_replace('/^\s*#\s+.+(?:\R|$)/u', '', $markdown, 1) ?? $markdown;
    $articleHtml = renderMarkdown(ltrim($bodyMarkdown), $headings);
    $articleLayoutClass = $headings === [] ? 'without-toc' : 'has-toc';
    $siteSettings = readSettings();
    $articleWidth = (string) ($meta['width'] ?? '');
    if ($articleWidth === '' || !isset(articleWidthChoices()[$articleWidth])) {
        $articleWidth = (string) $siteSettings['article_width'];
    }
    if (!isset(articleWidthChoices()[$articleWidth])) {
        $articleWidth = 'wide';
    }
    $updatedLine = 'Инструкция · база знаний';
    if ((int) $meta['updated_at'] > 0) {
        $updatedLine .= ' · обновлено ' . h(formatDateTime((int) $meta['updated_at']));
        if ((string) $meta['updated_by'] !== '') {
            $updatedLine .= ', ' . h((string) $meta['updated_by']);
        }
    }
    $freshness = freshnessBadge($meta);
    $publicationBadge = pagePublicationBadge($meta);
    $viewKey = 'page-view:' . $slug;
    if (time() - (int) ($_SESSION[$viewKey] ?? 0) > 1800) {
        recordPageView($slug);
        $_SESSION[$viewKey] = time();
    }
    $related = relatedPages($slug, $pages);
    $backlinks = backlinkPages($slug, $pages);
    $backlinksHtml = '';
    if ($backlinks !== []) {
        $backlinksHtml = '<section class="backlinks" aria-labelledby="backlinks-title"><h2 id="backlinks-title">На эту статью ссылаются</h2><ul>';
        foreach ($backlinks as $backlink) {
            $backlinksHtml .= '<li><a href="?page=' . rawurlencode($backlink['slug']) . '">' . h($backlink['title']) . '</a></li>';
        }
        $backlinksHtml .= '</ul></section>';
    }
    $pageIndex = 0;
    foreach ($pages as $index => $candidatePage) {
        if ($candidatePage['slug'] === $slug) {
            $pageIndex = $index;
            break;
        }
    }
    $previousPage = $pages[$pageIndex - 1] ?? null;
    $nextPage = $pages[$pageIndex + 1] ?? null;
    $pagerHtml = '';
    if ($previousPage !== null || $nextPage !== null) {
        $pagerHtml = '<nav class="article-pager" aria-label="Другие статьи">';
        $pagerHtml .= $previousPage !== null
            ? '<a class="pager-link pager-prev" href="?page=' . rawurlencode($previousPage['slug']) . '"><span>← Предыдущая</span><strong>' . h($previousPage['title']) . '</strong></a>'
            : '<span></span>';
        $pagerHtml .= $nextPage !== null
            ? '<a class="pager-link pager-next" href="?page=' . rawurlencode($nextPage['slug']) . '"><span>Следующая →</span><strong>' . h($nextPage['title']) . '</strong></a>'
            : '<span></span>';
        $pagerHtml .= '</nav>';
    }
    $relatedHtml = '';
    if ($related !== []) {
        $relatedHtml = '<section class="related-pages" aria-labelledby="related-title"><h2 id="related-title">Читайте также</h2><ul>';
        foreach ($related as $relatedPage) {
            $relatedHtml .= '<li><a href="?page=' . rawurlencode($relatedPage['slug']) . '"><span>' . h($relatedPage['title']) . '</span><small>' . h((string) $relatedPage['category']) . '</small></a></li>';
        }
        $relatedHtml .= '</ul></section>';
    }
    $articleType = normalizePageType((string) ($meta['type'] ?? 'article'));
    $articleTags = normalizeTagList((array) ($meta['tags'] ?? []));
    $typeLabel = pageTypes()[$articleType] ?? 'Статья';
    $metaLine = $typeLabel . ' · база знаний';
    if ((int) $meta['updated_at'] > 0) {
        $metaLine .= ' · обновлено ' . h(formatDateTime((int) $meta['updated_at']));
        if ((string) $meta['updated_by'] !== '') {
            $metaLine .= ', ' . h((string) $meta['updated_by']);
        }
    }
    $tagsHtml = '';
    if ($articleTags !== []) {
        $tagsHtml = '<p class="article-tags" aria-label="Теги статьи">';
        foreach ($articleTags as $tag) {
            $tagsHtml .= '<a class="tag-chip" href="?action=search&amp;tag=' . rawurlencode($tag) . '">#' . h($tag) . '</a>';
        }
        $tagsHtml .= '</p>';
    }
    $content .= '<div class="article-topline"><span class="route-label"><span class="route-dot"></span> МАРШРУТ ПОМОЩИ</span>'
        . '<div class="article-tools">'
        . '<button class="tool-button" type="button" data-font-step="-1" aria-label="Уменьшить размер текста">A−</button>'
        . '<button class="tool-button" type="button" data-font-step="1" aria-label="Увеличить размер текста">A+</button>'
        . '<button class="tool-button" type="button" data-text-mode aria-pressed="false">Текстовый режим</button>'
        . '<button class="tool-button" type="button" data-copy-link>Скопировать ссылку</button>'
        . '<button class="tool-button" type="button" data-width-toggle aria-pressed="false">Комфортная ширина</button>'
        . '<button class="tool-button" type="button" data-print-page>Печать</button>'
        . ($user !== null && ($user['role'] ?? 'editor') !== 'observer' ? '<a class="edit-link" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Редактировать <span aria-hidden="true">↗</span></a>' : '')
        . '</div></div>'
        . '<div class="article-layout ' . $articleLayoutClass . ' width-' . h($articleWidth) . '"><article class="article">'
        . '<header class="article-header"><nav class="breadcrumb" aria-label="Хлебные крошки"><a href="./">Главная</a><span aria-hidden="true">/</span> '
        . '<a href="?action=search&amp;category=' . rawurlencode((string) $meta['category']) . '">' . h((string) $meta['category']) . '</a><span aria-hidden="true">/</span> '
        . '<span aria-current="page">' . h($title) . '</span></nav>'
        . '<h1>' . h($title) . '</h1><p class="article-meta">' . $metaLine . '</p>' . $tagsHtml
        . ($freshness !== '' ? '<p class="article-freshness">' . $freshness . '</p>' : '')
        . ($publicationBadge !== '' ? '<p class="article-freshness">' . $publicationBadge . '</p>' : '')
        . '</header>'
        . '<div class="article-body">' . $articleHtml . '</div>'
        . '<div class="article-end"><span class="end-mark" aria-hidden="true">✓</span><p>Это всё по этой теме</p></div>'
        . $pagerHtml
        . renderArticleFeedback($slug)
        . $relatedHtml
        . $backlinksHtml
        . '</article>';
    if ($headings !== []) {
        $content .= '<aside class="toc" aria-label="На этой странице"><p>НА ЭТОЙ СТРАНИЦЕ</p><nav>';
        foreach ($headings as $heading) {
            $content .= '<a class="toc-level-' . $heading['level'] . '" href="#' . h($heading['id']) . '">' . h($heading['title']) . '</a>';
        }
        $content .= '</nav></aside>';
    }
    $content .= '</div>';
    ob_start();
    renderPageShell($title, $pages, currentUser(), $content, $slug);
    $renderedHtml = (string) ob_get_clean();
    if (sendEtagHeaders($renderedHtml, 'private, must-revalidate')) {
        exit;
    }
    header('Content-Length: ' . (string) strlen($renderedHtml));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo $renderedHtml;
    }
} catch (Throwable $exception) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['setup', 'login'], true)) {
        $pageError = $exception->getMessage();
        $action = $action === 'setup' && !is_file(USERS_FILE) ? 'setup' : 'login';
        if ($action === 'setup') {
            $form = renderMessage($pageError);
            $form .= '<form method="post" action="?action=setup" class="stack-form">'
                . csrfField()
                . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="username"></label>'
                . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
                . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
                . '<button class="primary-button" type="submit">Создать редактора <span aria-hidden="true">→</span></button>'
                . '</form>';
            renderFormPage('Создайте редактора', 'Первый редактор сможет вести справочник. Выберите уникальный логин и пароль от 12 символов.', $form);
        } else {
            $form = renderMessage($pageError)
                . '<form method="post" action="?action=login" class="stack-form">'
                . csrfField()
                . '<label>Логин<input name="username" required autocomplete="username"></label>'
                . '<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>'
                . '<button class="primary-button" type="submit">Войти <span aria-hidden="true">→</span></button>'
                . '</form>';
            renderFormPage('Вход редактора', 'Авторизуйтесь, чтобы создавать и обновлять инструкции.', $form, getPages());
        }
        exit;
    }

    http_response_code(500);
    $errorId = bin2hex(random_bytes(4));
    $errorClient = describeUserAgent();
    error_log('Help page error ' . $errorId . ': ' . $exception->getMessage() . ' | action=' . $action . ' | client=' . $errorClient['label']);
    $errorContent = '<section class="not-found"><p class="overline">НЕ УДАЛОСЬ ОТКРЫТЬ СТРАНИЦУ</p><h1>Возникла ошибка</h1>'
        . '<p>Обновите страницу. Если проблема повторится, передайте администратору код <code>' . h($errorId) . '</code>.</p></section>';
    renderPageShell('Ошибка', [], currentUser(), $errorContent);
}

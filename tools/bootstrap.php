<?php
declare(strict_types=1);

/**
 * Shared bootstrap for CLI tools. Keeps the same constants and libraries as the
 * web entry point without starting a session or sending HTTP headers.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Скрипт запускается только из командной строки.\n");
    exit(2);
}

if (!defined('ROOT')) {
    $timezone = getenv('HELP_TIMEZONE');
    date_default_timezone_set(is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Yekaterinburg');
    define('ROOT', dirname(__DIR__));
    define('DATA_DIR', ROOT . '/data');
    define('PAGES_DIR', DATA_DIR . '/pages');
    define('ARTICLES_DIR', DATA_DIR . '/articles');
    define('UPLOADS_DIR', DATA_DIR . '/uploads');
    define('STAGING_DIR', DATA_DIR . '/staging');
    define('ICONS_DIR', DATA_DIR . '/icons');
    define('ICON_SETS_FILE', DATA_DIR . '/icon-sets.json');
    define('USERS_FILE', DATA_DIR . '/users.json');
    define('SITE_LINKS_FILE', DATA_DIR . '/site-links.json');
    define('SETTINGS_FILE', DATA_DIR . '/settings.json');
    define('PAGE_META_FILE', DATA_DIR . '/page-meta.json');
    define('UPLOAD_META_FILE', DATA_DIR . '/upload-meta.json');
    define('FEEDBACK_FILE', DATA_DIR . '/feedback.jsonl');
    define('FEEDBACK_ARCHIVE_FILE', DATA_DIR . '/feedback-archive.jsonl');
    define('FEEDBACK_STATS_FILE', DATA_DIR . '/feedback-stats.json');
    define('FEEDBACK_THROTTLE_FILE', DATA_DIR . '/feedback-throttle.json');
    define('FEEDBACK_STATUS_FILE', DATA_DIR . '/feedback-status.json');
    define('PAGE_VIEWS_FILE', DATA_DIR . '/page-views.json');
    define('AUDIT_FILE', DATA_DIR . '/audit.jsonl');
    define('SEARCH_LOG_FILE', DATA_DIR . '/search-log.jsonl');
    define('SYNONYMS_FILE', DATA_DIR . '/search-synonyms.json');
    define('HISTORY_DIR', DATA_DIR . '/history');
    define('DRAFTS_DIR', DATA_DIR . '/drafts');
    define('LOGIN_ATTEMPTS_FILE', DATA_DIR . '/login-attempts.json');
    define('REDIRECTS_FILE', DATA_DIR . '/redirects.json');
    define('BACKUP_DIR', DATA_DIR . '/backup');
    define('TRASH_DIR', DATA_DIR . '/trash');
    define('SNIPPETS_FILE', DATA_DIR . '/snippets.json');
    define('SEARCH_INDEX_FILE', DATA_DIR . '/search-index.json');
    define('SESSIONS_FILE', DATA_DIR . '/sessions.json');
    define('SCHEMA_FILE', DATA_DIR . '/schema.json');
    define('LINK_CHECK_FILE', DATA_DIR . '/link-check.json');
    define('RATE_LIMIT_FILE', DATA_DIR . '/rate-limit.json');
    define('WEBHOOK_LOG_FILE', DATA_DIR . '/webhook-log.jsonl');
    define('WEBHOOK_QUEUE_FILE', DATA_DIR . '/webhook-queue.json');
    define('LOGIN_LOG_FILE', DATA_DIR . '/login-log.jsonl');
    define('AUDIT_KEY_FILE', DATA_DIR . '/audit.key');
    define('BACKUP_VERIFY_FILE', DATA_DIR . '/backup-verify.json');
    define('OIDC_CONFIG_FILE', DATA_DIR . '/oidc.json');
    define('LDAP_CONFIG_FILE', DATA_DIR . '/ldap.json');
    define('OIDC_JWKS_FILE', DATA_DIR . '/oidc-jwks.json');
    define('SCHEMA_VERSION', 2);
    define('LOG_MAX_BYTES', 5_000_000);
    define('LOG_MAX_FILES', 3);
    define('MAX_UPLOAD_BYTES', 1_000_000_000);
    define('SESSION_TIMEOUT_SECONDS', 3600);
    define('LOGIN_MAX_ATTEMPTS', 5);
    define('LOGIN_WINDOW_SECONDS', 900);
    define('LOGIN_LOCK_SECONDS', 900);
    define('REVIEW_SOON_DAYS', 14);
    define('STAGING_TTL_SECONDS', 172800);
    define('STAGING_CLEANUP_INTERVAL', 3600);
    define('FEEDBACK_THROTTLE_WINDOW', 600);
    define('FEEDBACK_THROTTLE_MAX_VOTER', 10);
    define('FEEDBACK_THROTTLE_MAX_IP', 60);
    define('FEEDBACK_THROTTLE_MIN_INTERVAL', 1);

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
}

foreach ([DATA_DIR, PAGES_DIR, ARTICLES_DIR, UPLOADS_DIR, STAGING_DIR, ICONS_DIR, HISTORY_DIR, DRAFTS_DIR, TRASH_DIR] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        fwrite(STDERR, "Не удалось создать каталог данных: {$directory}\n");
        exit(1);
    }
}

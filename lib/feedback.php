<?php
declare(strict_types=1);

// Reader votes, feedback queues, throttling and aggregate counters.

function feedbackEntries(int $limit = 300): array
{
    return array_reverse(readJsonLines(FEEDBACK_FILE, $limit));
}

function feedbackArchiveEntries(int $limit = 0): array
{
    return array_reverse(readJsonLines(FEEDBACK_ARCHIVE_FILE, $limit));
}

function defaultFeedbackStats(): array
{
    return ['helpful' => 0, 'unhelpful' => 0, 'updated_at' => 0, 'updated_by' => ''];
}

function readFeedbackStats(): array
{
    if (!is_file(FEEDBACK_STATS_FILE)) {
        return [];
    }
    $contents = file_get_contents(FEEDBACK_STATS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])
        ? $decoded['pages']
        : [];
}

function feedbackCountsBySlug(bool $includeArchive = true): array
{
    $counts = [];
    $files = $includeArchive ? [FEEDBACK_FILE, FEEDBACK_ARCHIVE_FILE] : [FEEDBACK_FILE];
    foreach ($files as $file) {
        foreach (readJsonLines($file) as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $counts[$slug] ??= ['helpful' => 0, 'unhelpful' => 0];
            if (!empty($entry['helpful'])) {
                $counts[$slug]['helpful']++;
            } else {
                $counts[$slug]['unhelpful']++;
            }
        }
    }
    return $counts;
}

function feedbackStatsFor(string $slug, ?array $storedStats = null, ?array $allCounts = null): array
{
    $stored = $storedStats ?? readFeedbackStats();
    if (isset($stored[$slug]) && is_array($stored[$slug])) {
        $stats = array_replace(defaultFeedbackStats(), $stored[$slug]);
        $stats['helpful'] = max(0, (int) $stats['helpful']);
        $stats['unhelpful'] = max(0, (int) $stats['unhelpful']);
        return $stats;
    }
    $derived = ($allCounts ?? feedbackCountsBySlug(true))[$slug] ?? ['helpful' => 0, 'unhelpful' => 0];
    return array_replace(defaultFeedbackStats(), $derived);
}

/**
 * Store plus/minus counters for an article. $compute receives the current
 * [helpful, unhelpful] pair (stored manually or counted from feedback) and
 * returns the new pair.
 */
function writeFeedbackStats(string $slug, callable $compute, string $updatedBy): array
{
    $lock = fopen(FEEDBACK_STATS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить статистику отзывов.');
    }
    try {
        $pages = readFeedbackStats();
        $stored = isset($pages[$slug]) && is_array($pages[$slug]) ? $pages[$slug] : null;
        if ($stored === null) {
            $stored = feedbackCountsBySlug(true)[$slug] ?? ['helpful' => 0, 'unhelpful' => 0];
        }
        [$helpful, $unhelpful] = $compute(
            max(0, (int) ($stored['helpful'] ?? 0)),
            max(0, (int) ($stored['unhelpful'] ?? 0))
        );
        $pages[$slug] = [
            'helpful' => max(0, (int) $helpful),
            'unhelpful' => max(0, (int) $unhelpful),
            'updated_at' => time(),
            'updated_by' => $updatedBy,
        ];
        writeJsonAtomic(FEEDBACK_STATS_FILE, ['pages' => $pages]);
        return $pages[$slug];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function archiveFeedbackForSlug(string $slug, string $archivedBy): int
{
    $lock = fopen(FEEDBACK_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось перенести отзывы в архив.');
    }
    try {
        $remaining = [];
        $archived = 0;
        $archivedAt = date('c');
        foreach (readJsonLines(FEEDBACK_FILE) as $entry) {
            if ((string) ($entry['slug'] ?? '') !== $slug) {
                $remaining[] = $entry;
                continue;
            }
            $entry['archived_at'] = $archivedAt;
            $entry['archived_by'] = $archivedBy;
            appendJsonLine(FEEDBACK_ARCHIVE_FILE, $entry);
            $archived++;
        }
        if ($archived > 0) {
            $contents = '';
            foreach ($remaining as $entry) {
                $contents .= json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
            }
            writeTextAtomic(FEEDBACK_FILE, $contents);
        }
        return $archived;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Stable anonymous reader id for one vote per article. Stored in a long-lived
 * cookie and mirrored in the session when cookies are unavailable.
 */
function feedbackVoterId(bool $create = true): string
{
    static $voter = null;
    if (is_string($voter)) {
        return $voter;
    }
    $cookie = $_COOKIE['help_voter'] ?? '';
    if (is_string($cookie) && preg_match('/^[a-f0-9]{32}$/', $cookie) === 1) {
        $_SESSION['feedback_voter'] = $cookie;
        return $voter = $cookie;
    }
    $sessionVoter = $_SESSION['feedback_voter'] ?? '';
    if (is_string($sessionVoter) && preg_match('/^[a-f0-9]{32}$/', $sessionVoter) === 1) {
        $voter = $sessionVoter;
        if (!headers_sent()) {
            setcookie('help_voter', $voter, [
                'expires' => time() + 31536000,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        return $voter;
    }
    if (!$create) {
        return '';
    }
    $voter = bin2hex(random_bytes(16));
    $_SESSION['feedback_voter'] = $voter;
    if (!headers_sent()) {
        setcookie('help_voter', $voter, [
            'expires' => time() + 31536000,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $voter;
}

function feedbackVoteFor(string $slug, string $voterId): ?array
{
    if ($voterId === '') {
        return null;
    }
    $voterHash = hash('sha256', $voterId);
    foreach (readJsonLines(FEEDBACK_FILE) as $entry) {
        $stored = is_string($entry['voter'] ?? null) ? $entry['voter'] : '';
        if ((string) ($entry['slug'] ?? '') === $slug && $stored !== '' && hash_equals($stored, $voterHash)) {
            return $entry;
        }
    }
    return null;
}

/**
 * Simple anti-spam throttle: per-voter burst limit (and a much looser per-IP
 * ceiling that also covers visitors who clear cookies). Records the attempt.
 */
function feedbackThrottle(string $ip, string $voterId): void
{
    $now = time();
    $voterKey = 'voter:' . hash('sha256', $voterId);
    $ipKey = 'ip:' . hash('sha256', $ip !== '' ? $ip : 'unknown');
    $lock = fopen(FEEDBACK_THROTTLE_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось проверить частоту отзывов. Повторите через минуту.');
    }
    try {
        $buckets = [];
        if (is_file(FEEDBACK_THROTTLE_FILE)) {
            $decoded = json_decode((string) file_get_contents(FEEDBACK_THROTTLE_FILE), true);
            if (is_array($decoded) && isset($decoded['buckets']) && is_array($decoded['buckets'])) {
                $buckets = $decoded['buckets'];
            }
        }
        $recent = [];
        foreach ($buckets as $key => $timestamps) {
            if (!is_array($timestamps)) {
                continue;
            }
            $kept = [];
            foreach ($timestamps as $timestamp) {
                $timestamp = (int) $timestamp;
                if ($timestamp > $now - FEEDBACK_THROTTLE_WINDOW && $timestamp <= $now + 60) {
                    $kept[] = $timestamp;
                }
            }
            if ($kept !== []) {
                $recent[(string) $key] = $kept;
            }
        }
        $voterAttempts = $recent[$voterKey] ?? [];
        $lastAttempt = $voterAttempts === [] ? 0 : max($voterAttempts);
        if ($lastAttempt > 0 && $now - $lastAttempt < FEEDBACK_THROTTLE_MIN_INTERVAL) {
            throw new RuntimeException('Слишком часто отправляете отзыв. Подождите пару секунд и попробуйте снова.');
        }
        if (count($voterAttempts) >= FEEDBACK_THROTTLE_MAX_VOTER) {
            $wait = max(1, (int) ceil((min($voterAttempts) + FEEDBACK_THROTTLE_WINDOW - $now) / 60));
            throw new RuntimeException('Слишком много отзывов подряд. Попробуйте через ' . $wait . ' мин.');
        }
        $ipAttempts = $recent[$ipKey] ?? [];
        if (count($ipAttempts) >= FEEDBACK_THROTTLE_MAX_IP) {
            $wait = max(1, (int) ceil((min($ipAttempts) + FEEDBACK_THROTTLE_WINDOW - $now) / 60));
            throw new RuntimeException('Слишком много отзывов с этого адреса. Попробуйте через ' . $wait . ' мин.');
        }
        $recent[$voterKey] = array_merge($voterAttempts, [$now]);
        $recent[$ipKey] = array_merge($ipAttempts, [$now]);
        writeJsonAtomic(FEEDBACK_THROTTLE_FILE, ['buckets' => $recent]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Create or update the reader's vote for an article. One reader keeps one
 * active entry per article, so changing the choice never double-counts it.
 *
 * @return array{status: string, old_helpful: ?bool, new_helpful: bool}
 */
function recordFeedbackVote(string $slug, string $voterHash, bool $helpful, string $comment, string $actor, string $ip): array
{
    $lock = fopen(FEEDBACK_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить отзыв. Попробуйте ещё раз.');
    }
    try {
        $entries = readJsonLines(FEEDBACK_FILE);
        $now = date('c');
        $index = null;
        foreach ($entries as $entryIndex => $entry) {
            $stored = is_string($entry['voter'] ?? null) ? $entry['voter'] : '';
            if ((string) ($entry['slug'] ?? '') === $slug && $voterHash !== '' && $stored !== '' && hash_equals($stored, $voterHash)) {
                $index = $entryIndex;
                break;
            }
        }
        if ($index === null) {
            $entry = [
                'at' => $now,
                'slug' => $slug,
                'helpful' => $helpful,
                'comment' => $comment,
                'actor' => $actor,
                'ip' => $ip,
            ];
            if ($voterHash !== '') {
                $entry['voter'] = $voterHash;
            }
            appendJsonLine(FEEDBACK_FILE, $entry);
            return ['status' => 'created', 'old_helpful' => null, 'new_helpful' => $helpful];
        }
        $existing = $entries[$index];
        $oldHelpful = !empty($existing['helpful']);
        $oldComment = (string) ($existing['comment'] ?? '');
        $nextComment = $comment !== '' ? $comment : $oldComment;
        if ($oldHelpful === $helpful && $nextComment === $oldComment) {
            return ['status' => 'same', 'old_helpful' => $oldHelpful, 'new_helpful' => $helpful];
        }
        $entries[$index] = array_replace($existing, [
            'helpful' => $helpful,
            'comment' => $nextComment,
            'at' => $now,
            'updated_at' => $now,
            'actor' => $actor !== '' ? $actor : (string) ($existing['actor'] ?? ''),
            'ip' => $ip,
            'voter' => $voterHash,
        ]);
        $contents = '';
        foreach ($entries as $entry) {
            $contents .= json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
        }
        writeTextAtomic(FEEDBACK_FILE, $contents);
        return ['status' => 'updated', 'old_helpful' => $oldHelpful, 'new_helpful' => $helpful];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function defaultFeedbackStatus(): array
{
    return ['status' => 'new', 'assignee' => '', 'response' => '', 'updated_at' => 0, 'updated_by' => ''];
}

function readFeedbackStatuses(): array
{
    if (!is_file(FEEDBACK_STATUS_FILE)) {
        return [];
    }
    $contents = file_get_contents(FEEDBACK_STATUS_FILE);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['pages']) && is_array($decoded['pages'])
        ? $decoded['pages']
        : [];
}

function feedbackStatusFor(string $slug): array
{
    $statuses = readFeedbackStatuses();
    $status = isset($statuses[$slug]) && is_array($statuses[$slug]) ? $statuses[$slug] : [];
    $status = array_replace(defaultFeedbackStatus(), $status);
    if (!in_array($status['status'], ['new', 'progress', 'resolved'], true)) {
        $status['status'] = 'new';
    }
    return $status;
}

function updateFeedbackStatus(string $slug, array $fields): void
{
    $lock = fopen(FEEDBACK_STATUS_FILE . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Не удалось сохранить статус отзыва.');
    }
    try {
        $pages = readFeedbackStatuses();
        $pages[$slug] = array_replace(defaultFeedbackStatus(), $pages[$slug] ?? [], $fields);
        writeJsonAtomic(FEEDBACK_STATUS_FILE, ['pages' => $pages]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}


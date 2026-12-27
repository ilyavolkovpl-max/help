<?php
declare(strict_types=1);

// Article snapshots, line diffs, three-way merge and server-side drafts.

function historyPathFor(string $slug): string
{
    if (!validSlug($slug)) {
        throw new InvalidArgumentException('Некорректный адрес статьи.');
    }
    return HISTORY_DIR . '/' . $slug;
}

function snapshotPage(string $slug, string $markdown, string $author): void
{
    $directory = historyPathFor($slug);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Не удалось создать каталог истории статьи.');
    }
    $id = date('Ymd\THis') . '-' . bin2hex(random_bytes(3));
    $revision = [
        'id' => $id,
        'title' => pageTitle($markdown, $slug),
        'markdown' => $markdown,
        'author' => $author,
        'saved_at' => date('c'),
    ];
    writeJsonAtomic($directory . '/' . $id . '.json', $revision);

    $revisions = glob($directory . '/*.json') ?: [];
    usort($revisions, static fn(string $a, string $b): int => strcmp(basename($b), basename($a)));
    foreach (array_slice($revisions, 50) as $old) {
        if (is_file($old)) {
            unlink($old);
        }
    }
}

function listPageHistory(string $slug): array
{
    $directory = historyPathFor($slug);
    $revisions = [];
    foreach (glob($directory . '/*.json') ?: [] as $path) {
        $contents = file_get_contents($path);
        $decoded = $contents === false ? null : json_decode($contents, true);
        if (!is_array($decoded) || !isset($decoded['id'], $decoded['markdown'])) {
            continue;
        }
        $revisions[] = [
            'id' => (string) $decoded['id'],
            'title' => (string) ($decoded['title'] ?? $slug),
            'author' => (string) ($decoded['author'] ?? ''),
            'saved_at' => (string) ($decoded['saved_at'] ?? ''),
            'markdown' => (string) $decoded['markdown'],
        ];
    }
    usort($revisions, static fn(array $a, array $b): int => strcmp($b['saved_at'], $a['saved_at']));
    return $revisions;
}

function readPageHistory(string $slug, string $id): ?array
{
    if (preg_match('/^[0-9]{8}T[0-9]{6}-[a-f0-9]{6}$/', $id) !== 1) {
        return null;
    }
    $path = historyPathFor($slug) . '/' . $id . '.json';
    if (!is_file($path)) {
        return null;
    }
    $contents = file_get_contents($path);
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) && isset($decoded['markdown']) ? $decoded : null;
}

function diffLines(string $old, string $new): array
{
    $oldLines = preg_split('/\R/u', $old) ?: [];
    $newLines = preg_split('/\R/u', $new) ?: [];
    if (count($oldLines) > 4000 || count($newLines) > 4000) {
        return [['type' => 'notice', 'text' => 'Версии слишком большие для построчного сравнения. Откройте нужную версию для просмотра.']];
    }
    $result = [];
    $i = 0;
    $j = 0;
    $oldCount = count($oldLines);
    $newCount = count($newLines);
    while ($i < $oldCount || $j < $newCount) {
        if ($i < $oldCount && $j < $newCount && $oldLines[$i] === $newLines[$j]) {
            $result[] = ['type' => 'same', 'text' => $oldLines[$i]];
            $i++;
            $j++;
            continue;
        }
        $nextOld = null;
        for ($k = 1; $k <= 40 && $j + $k < $newCount; $k++) {
            if ($i < $oldCount && $newLines[$j + $k] === $oldLines[$i]) {
                $nextOld = $k;
                break;
            }
        }
        $nextNew = null;
        for ($k = 1; $k <= 40 && $i + $k < $oldCount; $k++) {
            if ($j < $newCount && $oldLines[$i + $k] === $newLines[$j]) {
                $nextNew = $k;
                break;
            }
        }
        if ($nextOld !== null && ($nextNew === null || $nextOld <= $nextNew)) {
            for ($k = 0; $k < $nextOld; $k++) {
                $result[] = ['type' => 'add', 'text' => $newLines[$j + $k]];
            }
            $j += $nextOld;
        } elseif ($nextNew !== null) {
            for ($k = 0; $k < $nextNew; $k++) {
                $result[] = ['type' => 'remove', 'text' => $oldLines[$i + $k]];
            }
            $i += $nextNew;
        } else {
            if ($i < $oldCount) {
                $result[] = ['type' => 'remove', 'text' => $oldLines[$i++]];
            }
            if ($j < $newCount) {
                $result[] = ['type' => 'add', 'text' => $newLines[$j++]];
            }
        }
    }
    return $result;
}

/**
 * Convert a diffLines() script into replacement hunks against the old text.
 * Each hunk replaces old lines [start, end) with lines[].
 */
function diffHunks(string $base, string $variant): array
{
    $baseLines = preg_split('/\R/u', $base) ?: [];
    $hunks = [];
    $current = null;
    $baseIndex = 0;
    foreach (diffLines($base, $variant) as $op) {
        $type = (string) ($op['type'] ?? 'same');
        $text = (string) ($op['text'] ?? '');
        if ($type === 'same') {
            if ($current !== null) {
                $hunks[] = $current;
                $current = null;
            }
            $baseIndex++;
            continue;
        }
        if ($type === 'notice') {
            return [['start' => 0, 'end' => count($baseLines), 'lines' => preg_split('/\R/u', $variant) ?: []]];
        }
        if ($current === null) {
            $current = ['start' => $baseIndex, 'end' => $baseIndex, 'lines' => []];
        }
        if ($type === 'remove') {
            $baseIndex++;
            $current['end'] = $baseIndex;
        } elseif ($type === 'add') {
            $current['lines'][] = $text;
        }
    }
    if ($current !== null) {
        $hunks[] = $current;
    }
    return $hunks;
}

/**
 * Two hunks conflict when they change the same base lines or insert at the
 * same position. Insertions touching a replacement boundary are compatible.
 */
function mergeHunksOverlap(array $a, array $b): bool
{
    $aEmpty = $a['start'] === $a['end'];
    $bEmpty = $b['start'] === $b['end'];
    if ($aEmpty && $bEmpty) {
        return $a['start'] === $b['start'];
    }
    if ($aEmpty) {
        return $b['start'] < $a['start'] && $a['start'] < $b['end'];
    }
    if ($bEmpty) {
        return $a['start'] < $b['start'] && $b['start'] < $a['end'];
    }
    return max($a['start'], $b['start']) < min($a['end'], $b['end']);
}

function mergeApplyHunks(array $baseLines, array $hunks, int $start, int $end): array
{
    $lines = array_slice($baseLines, $start, $end - $start);
    for ($index = count($hunks) - 1; $index >= 0; $index--) {
        $hunk = $hunks[$index];
        if ($hunk['start'] < $start || $hunk['end'] > $end) {
            continue;
        }
        $from = $hunk['start'] - $start;
        $to = $hunk['end'] - $start;
        array_splice($lines, $from, $to - $from, $hunk['lines']);
    }
    return $lines;
}

/**
 * Line-based three-way merge. Non-overlapping edits from both sides are
 * combined; intersecting edits are wrapped in conflict markers and counted.
 *
 * @return array{text: string, conflicts: int}
 */
function mergeTextThreeWay(string $base, string $current, string $yours): array
{
    $normalize = static fn(string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
    $base = $normalize($base);
    $current = $normalize($current);
    $yours = $normalize($yours);
    if ($current === $yours) {
        return ['text' => $current, 'conflicts' => 0];
    }
    if ($base === $current) {
        return ['text' => $yours, 'conflicts' => 0];
    }
    if ($base === $yours) {
        return ['text' => $current, 'conflicts' => 0];
    }
    $baseLines = explode("\n", $base);
    $currentHunks = diffHunks($base, $current);
    $yoursHunks = diffHunks($base, $yours);
    $currentCount = count($currentHunks);
    $yoursCount = count($yoursHunks);
    $output = [];
    $conflicts = 0;
    $cursor = 0;
    $i = 0;
    $j = 0;
    $appendBase = static function (int $until) use (&$output, &$cursor, $baseLines): void {
        for (; $cursor < $until; $cursor++) {
            $output[] = $baseLines[$cursor] ?? '';
        }
    };
    while ($i < $currentCount || $j < $yoursCount) {
        $hunkA = $currentHunks[$i] ?? null;
        $hunkB = $yoursHunks[$j] ?? null;
        if ($hunkA !== null && $hunkB !== null && mergeHunksOverlap($hunkA, $hunkB)) {
            $start = min($hunkA['start'], $hunkB['start']);
            $end = max($hunkA['end'], $hunkB['end']);
            $clusterA = [];
            $clusterB = [];
            do {
                $expanded = false;
                while ($i < $currentCount) {
                    $hunk = $currentHunks[$i];
                    $inside = ($hunk['start'] < $end && $hunk['end'] > $start)
                        || ($hunk['start'] === $hunk['end'] && $hunk['start'] >= $start && $hunk['start'] <= $end);
                    if (!$inside) {
                        break;
                    }
                    $clusterA[] = $hunk;
                    $i++;
                    $newStart = min($start, $hunk['start']);
                    $newEnd = max($end, $hunk['end']);
                    if ($newStart !== $start || $newEnd !== $end) {
                        $start = $newStart;
                        $end = $newEnd;
                        $expanded = true;
                    }
                }
                while ($j < $yoursCount) {
                    $hunk = $yoursHunks[$j];
                    $inside = ($hunk['start'] < $end && $hunk['end'] > $start)
                        || ($hunk['start'] === $hunk['end'] && $hunk['start'] >= $start && $hunk['start'] <= $end);
                    if (!$inside) {
                        break;
                    }
                    $clusterB[] = $hunk;
                    $j++;
                    $newStart = min($start, $hunk['start']);
                    $newEnd = max($end, $hunk['end']);
                    if ($newStart !== $start || $newEnd !== $end) {
                        $start = $newStart;
                        $end = $newEnd;
                        $expanded = true;
                    }
                }
            } while ($expanded);
            $baseRegion = array_slice($baseLines, $start, $end - $start);
            $regionA = mergeApplyHunks($baseLines, $clusterA, $start, $end);
            $regionB = mergeApplyHunks($baseLines, $clusterB, $start, $end);
            if ($regionA === $regionB) {
                $chosen = $regionA;
            } elseif ($regionA === $baseRegion) {
                $chosen = $regionB;
            } elseif ($regionB === $baseRegion) {
                $chosen = $regionA;
            } else {
                $conflicts++;
                $chosen = array_merge(
                    ['<<<<<<< Ваша версия'],
                    $regionB,
                    ['======='],
                    $regionA,
                    ['>>>>>>> Версия на сайте']
                );
            }
            $appendBase($start);
            foreach ($chosen as $line) {
                $output[] = $line;
            }
            $cursor = $end;
            continue;
        }
        $takeA = $hunkA !== null && (
            $hunkB === null
            || $hunkA['start'] < $hunkB['start']
            || ($hunkA['start'] === $hunkB['start'] && $hunkA['end'] <= $hunkB['end'])
        );
        if ($takeA) {
            $appendBase($hunkA['start']);
            foreach ($hunkA['lines'] as $line) {
                $output[] = $line;
            }
            $cursor = max($cursor, $hunkA['end']);
            $i++;
        } else {
            $appendBase($hunkB['start']);
            foreach ($hunkB['lines'] as $line) {
                $output[] = $line;
            }
            $cursor = max($cursor, $hunkB['end']);
            $j++;
        }
    }
    $appendBase(count($baseLines));
    return ['text' => implode("\n", $output), 'conflicts' => $conflicts];
}

function draftPath(string $username, bool $isNew, string $slug): string
{
    $key = hash('sha256', $username);
    $suffix = $isNew ? 'new' : 'page-' . $slug;
    return DRAFTS_DIR . '/' . $key . '-' . $suffix . '.json';
}

function readServerDraft(string $username, bool $isNew, string $slug): ?array
{
    $path = draftPath($username, $isNew, $slug);
    if (!is_file($path)) {
        return null;
    }
    $contents = file_get_contents($path);
    $decoded = $contents === false ? null : json_decode($contents, true);
    if (!is_array($decoded) || !isset($decoded['content'])) {
        return null;
    }
    return $decoded;
}

function saveServerDraft(string $username, bool $isNew, string $slug, array $draft): void
{
    $draft['updated_at'] = time();
    $draft['username'] = $username;
    writeJsonAtomic(draftPath($username, $isNew, $slug), $draft);
}

function deleteServerDraft(string $username, bool $isNew, string $slug): void
{
    $path = draftPath($username, $isNew, $slug);
    if (is_file($path)) {
        unlink($path);
    }
}


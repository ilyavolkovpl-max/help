<?php
declare(strict_types=1);

// Shared page shell and response helpers.

function renderPageShell(string $title, array $pages, ?array $user, string $content, string $activeSlug = ''): void
{
    $siteLinks = readSiteLinks();
    $settings = readSettings();
    ?>
    <!doctype html>
    <html lang="ru">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <meta name="color-scheme" content="light dark">
      <meta name="theme-default" content="<?= h((string) (readSettings()['default_theme'] ?? 'auto')) ?>">
      <title><?= h($title) ?> · Страница самопомощи</title>
      <meta name="csrf" content="<?= h((string) $_SESSION['csrf']) ?>">
      <script src="assets/theme.js"></script>
      <link rel="stylesheet" href="assets/app.css">
      <link rel="stylesheet" href="?action=appearance-css">
      <script type="application/json" data-search-synonyms<?= nonceAttribute() ?>><?= json_encode(readSynonyms(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
      <script src="assets/app.js" defer></script>
      <script src="assets/webauthn.js" defer></script>
    </head>
    <body>
    <a class="skip-link" href="#main-content">Перейти к содержанию</a>
    <?php if ($activeSlug !== ''): ?>
      <div class="reading-progress" data-reading-progress hidden><span></span></div>
    <?php endif; ?>
    <header class="topbar">
      <a class="brand" href="./" aria-label="Страница самопомощи — главная">
        <span class="brand-mark" aria-hidden="true"><span></span><span></span><span></span></span>
        <span class="brand-copy"><strong>Самопомощь</strong><small>База знаний</small></span>
      </a>
      <nav class="utility-links" aria-label="Полезные ссылки">
        <?php foreach ($siteLinks as $siteLink): ?>
          <?php $external = in_array(strtolower((string) parse_url($siteLink['url'], PHP_URL_SCHEME)), ['http', 'https'], true); ?>
          <a href="<?= h($siteLink['url']) ?>"<?= $external ? ' target="_blank" rel="noopener noreferrer"' : '' ?>><?= h($siteLink['label']) ?><?= $external ? '<span aria-hidden="true">↗</span>' : '' ?></a>
        <?php endforeach; ?>
      </nav>
      <div class="account-area">
        <span class="font-controls" role="group" aria-label="Размер текста">
          <button class="text-button" type="button" data-font-step="-1" aria-label="Уменьшить размер текста" title="Мельче">A−</button>
          <button class="text-button" type="button" data-font-step="1" aria-label="Увеличить размер текста" title="Крупнее">A+</button>
        </span>
        <button class="text-button text-mode-toggle" type="button" data-text-mode aria-pressed="false" title="Упрощённый вид без бокового меню и оформления">Текстовый режим</button>
        <button class="theme-toggle" type="button" data-theme-toggle aria-label="Переключить светлую и тёмную тему" title="Тема оформления"><span aria-hidden="true">◐</span><span class="theme-toggle-label">Тема</span></button>
        <?php if ($user !== null): ?>
          <?php if (in_array(($user['role'] ?? 'editor'), ['admin', 'observer'], true)): ?>
            <a class="account-link" href="?action=admin">Админка</a>
          <?php endif; ?>
          <?php if (($user['role'] ?? 'editor') !== 'observer'): ?>
            <a class="account-link" href="?action=drafts">Черновики</a>
            <a class="account-link" href="?action=review">Актуальность</a>
          <?php endif; ?>
          <?php if (($user['role'] ?? 'editor') === 'admin'): ?>
            <a class="account-link" href="?action=links">Ссылки</a>
          <?php endif; ?>
          <a class="account-link account-name" href="?action=account" title="Настройки учётной записи"><?= h((string) $user['username']) ?></a>
          <form method="post" action="?action=logout" class="inline-form">
            <?= csrfField() ?>
            <button class="text-button" type="submit">Выйти</button>
          </form>
        <?php else: ?>
          <a class="login-link" href="?action=login">Вход редактора <span aria-hidden="true">↗</span></a>
        <?php endif; ?>
      </div>
    </header>
    <div class="workspace">
      <aside class="sidebar" aria-label="Навигация по статьям">
        <div class="sidebar-title">
          <span class="overline">СПРАВОЧНИК</span>
          <span class="page-count"><?= count($pages) ?> <?= count($pages) === 1 ? 'статья' : 'статей' ?></span>
        </div>
        <form class="search-field" role="search" action="./" method="get">
          <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
          <input type="hidden" name="action" value="search">
          <input type="search" id="page-search" name="q" placeholder="Найти инструкцию" autocomplete="off" aria-label="Поиск по статьям" aria-controls="search-results" aria-expanded="false">
          <kbd aria-hidden="true">⌕</kbd>
        </form>
        <nav class="page-list" id="page-list">
          <div class="page-links" id="page-links">
          <?php
            $groups = [];
            $pinnedPages = [];
            foreach ($pages as $page) {
                if (!empty($page['pinned'])) {
                    $pinnedPages[] = $page;
                }
            }
            if ($pinnedPages !== []) {
                $groups['Закреплено'] = $pinnedPages;
            }
            foreach ($pages as $page) {
                if (!empty($page['pinned'])) {
                    continue;
                }
                $category = trim((string) ($page['category'] ?? ''));
                $groups[$category !== '' ? $category : 'Общее'][] = $page;
            }
            $groupNames = array_keys($groups);
            $categoryOrder = orderedCategories($pages, $settings);
            usort($groupNames, static function (string $a, string $b) use ($categoryOrder): int {
                if ($a === 'Закреплено') return -1;
                if ($b === 'Закреплено') return 1;
                $left = array_search($a, $categoryOrder, true);
                $right = array_search($b, $categoryOrder, true);
                $left = $left === false ? PHP_INT_MAX : $left;
                $right = $right === false ? PHP_INT_MAX : $right;
                if ($left !== $right) {
                    return $left <=> $right;
                }
                if ($a === 'Общее') return 1;
                if ($b === 'Общее') return -1;
                return strcasecmp($a, $b);
            });
          ?>
          <?php foreach ($groupNames as $groupName): ?>
            <div class="page-group" data-page-group>
              <p class="page-group-title"><?= h($groupName) ?></p>
              <?php foreach ($groups[$groupName] as $page): ?>
                <?php
                  $searchText = $page['title'] . ' ' . $page['searchText'] . ' ' . $page['category'];
                  $stemList = searchStems($searchText);
                ?>
                <a class="page-link<?= $page['slug'] === $activeSlug ? ' is-active' : '' ?><?= !empty($page['pinned']) ? ' is-pinned' : '' ?>"
                   href="?page=<?= rawurlencode($page['slug']) ?>"
                   data-title="<?= h($page['title']) ?>"
                   data-slug="<?= h($page['slug']) ?>"
                   data-search="<?= h($searchText) ?>"
                   data-search-stems="<?= h(implode(' ', array_slice($stemList, 0, 250))) ?>">
                  <span class="page-link-mark" aria-hidden="true"></span>
                  <span><?= h($page['title']) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
          <?php if ($pages === []): ?>
            <p class="empty-note">Статей пока нет.</p>
          <?php endif; ?>
          </div>
          <p class="search-count" id="search-count" hidden></p>
          <div class="search-results" id="search-results" aria-label="Найденные статьи" aria-live="polite" hidden></div>
          <p class="empty-note search-empty" id="search-empty" hidden>По запросу ничего не найдено.</p>
          <p class="visually-hidden" id="search-status" role="status" aria-live="polite"></p>
        </nav>
        <section class="recent-pages" id="recent-pages" hidden aria-labelledby="recent-pages-title">
          <p class="page-group-title" id="recent-pages-title">Недавно прочитанное</p>
          <div id="recent-page-links" class="recent-page-links"></div>
        </section>
        <?php if ($user !== null && ($user['role'] ?? 'editor') !== 'observer'): ?>
          <a class="new-page-link" href="?action=new"><span aria-hidden="true">＋</span> Новая статья</a>
        <?php endif; ?>
        <div class="sidebar-foot">
          <span class="status-dot"></span>
          <span>Локальная база знаний</span>
        </div>
      </aside>
      <main class="main-content" id="main-content" tabindex="-1">
        <?= $content ?>
      </main>
    </div>
    <?php if ($activeSlug !== ''): ?>
      <button class="back-to-top" type="button" data-back-to-top hidden aria-label="Вернуться наверх">↑ Наверх</button>
    <?php endif; ?>
    <footer class="site-footer">
      <span>© <?= date('Y') ?> Страница самопомощи</span>
      <span>База знаний</span>
    </footer>
    </body>
    </html>
    <?php
}

function renderFormPage(string $heading, string $description, string $form, array $pages = [], string $panelClass = ''): void
{
    ob_start();
    ?>
    <section class="form-panel <?= h($panelClass) ?>">
      <p class="overline">СТРАНИЦА САМОПОМОЩИ</p>
      <h1><?= h($heading) ?></h1>
      <p class="form-description"><?= h($description) ?></p>
      <?= $form ?>
    </section>
    <?php
    renderPageShell($heading, $pages, currentUser(), (string) ob_get_clean());
}

function renderMessage(string $message, string $kind = 'error'): string
{
    return '<div class="notice notice-' . h($kind) . '" role="' . ($kind === 'error' ? 'alert' : 'status') . '" aria-live="' . ($kind === 'error' ? 'assertive' : 'polite') . '">' . h($message) . '</div>';
}

function sendJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}


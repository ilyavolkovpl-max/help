<?php
declare(strict_types=1);

// Admin, editor and feedback management screens.

function renderEditorManagement(array $users, array $editor, string $flash = '', string $flashKind = 'success'): void
{
    requireAdmin();
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $accounts = '';
    $otherEditors = 0;
    $adminCount = 0;
    foreach ($users as $candidate) {
        if (is_array($candidate) && (string) ($candidate['role'] ?? 'editor') === 'admin') {
            $adminCount++;
        }
    }
    foreach ($users as $candidate) {
        if (!is_array($candidate) || !isset($candidate['username']) || !is_string($candidate['username'])) {
            continue;
        }
        $username = $candidate['username'];
        $role = normalizeUserRole((string) ($candidate['role'] ?? 'editor'));
        $roleLabel = userRoleLabel($role);
        $isCurrent = hash_equals((string) $editor['username'], $username);
        if (!$isCurrent) {
            $otherEditors++;
        }
        $lastLoginAt = (int) ($candidate['last_login_at'] ?? 0);
        $lastLoginUa = (string) ($candidate['last_login_ua'] ?? '');
        $accounts .= '<li class="editor-account"><span class="editor-account-name">' . h($username) . '</span>';
        if ($lastLoginAt > 0) {
            $accounts .= '<span class="editor-last-login">Последний вход: ' . h(formatDateTime($lastLoginAt)) . ($lastLoginUa !== '' ? ' · ' . h($lastLoginUa) : '') . '</span>';
        }
        $accounts .= '<span class="role-badge role-' . h($role) . '">' . h($roleLabel) . '</span>';
        if ($isCurrent) {
            $accounts .= '<span class="editor-current">Вы</span>';
        } else {
            $roleOptions = '';
            foreach (['editor' => 'Редактор', 'observer' => 'Наблюдатель', 'admin' => 'Администратор'] as $value => $label) {
                $roleOptions .= '<option value="' . h($value) . '"' . ($role === $value ? ' selected' : '') . '>' . h($label) . '</option>';
            }
            $roleAction = '<form method="post" action="?action=set-role" class="inline-form">'
                . csrfField() . '<input type="hidden" name="username" value="' . h($username) . '">'
                . '<label class="sr-only" for="role-' . h(md5($username)) . '">Роль ' . h($username) . '</label>'
                . '<select id="role-' . h(md5($username)) . '" name="role">' . $roleOptions . '</select>'
                . '<button class="tool-button" type="submit">Сменить роль</button></form>';
            $accounts .= $roleAction
                . '<form method="post" action="?action=delete-editor" data-confirm="Удалить редактора ' . h($username) . '?">'
                . csrfField() . '<input type="hidden" name="username" value="' . h($username) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form>';
        }
        $accounts .= '</li>';
    }

    $content .= '<section class="editor-management">'
        . '<div class="management-section"><h2>Список редакторов</h2>'
        . ($otherEditors === 0 ? '<p class="empty-note">Пока есть только ваша учётная запись. Добавьте коллег, которым нужно обновлять инструкции.</p>' : '')
        . '<ul class="editor-accounts">' . $accounts . '</ul></div>'
        . '<div class="management-section"><h2>Добавить редактора</h2>'
        . '<form method="post" action="?action=add-editor" class="stack-form">'
        . csrfField()
        . '<label>Логин<input name="username" required minlength="3" maxlength="32" autocomplete="off"></label>'
        . '<label>Пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Повторите пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Роль<select name="role"><option value="editor">Редактор — создаёт и правит статьи</option><option value="observer">Наблюдатель — только читает админку</option><option value="admin">Администратор — управляет доступом и настройками</option></select></label>'
        . '<button class="primary-button" type="submit">Добавить редактора <span aria-hidden="true">→</span></button>'
        . '</form><p class="fine-print">Пароль хранится только в виде криптографического хеша.</p></div>'
        . '</section>';
    renderFormPage('Редакторы', 'Добавляйте коллег, которым нужно создавать и обновлять инструкции.', $content, getPages(), 'wide-form-panel');
}

function renderSiteLinksManagement(array $links, array $pages, array $settings, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $defaultPage = (string) ($settings['default_page'] ?? '');
    $pageOptions = '<option value="">Первая статья в списке</option>';
    $defaultFound = $defaultPage === '';
    foreach ($pages as $page) {
        $selected = $defaultPage === $page['slug'];
        if ($selected) {
            $defaultFound = true;
        }
        $pageOptions .= '<option value="' . h((string) $page['slug']) . '"' . ($selected ? ' selected' : '') . '>'
            . h((string) $page['title']) . '</option>';
    }
    if (!$defaultFound) {
        $pageOptions .= '<option value="' . h($defaultPage) . '" selected>Статья не найдена — выберите другую</option>';
    }

    $items = '';
    foreach ($links as $link) {
        $items .= '<li class="site-link-item" data-link-id="' . h((string) $link['id']) . '">'
            . '<span class="site-link-drag" data-link-drag draggable="true" title="Перетащите, чтобы изменить порядок" aria-hidden="true">⋮⋮</span>'
            . '<div class="site-link-body">'
            . '<form method="post" action="?action=update-site-link" class="site-link-edit">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<label>Название<input name="label" value="' . h((string) $link['label']) . '" required maxlength="50"></label>'
            . '<label>Адрес<input name="url" type="text" inputmode="url" value="' . h((string) $link['url']) . '" required></label>'
            . '<button class="tool-button" type="submit">Сохранить</button>'
            . '</form>'
            . '<div class="site-link-actions">'
            . '<form method="post" action="?action=move-site-link" class="inline-form">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="up" title="Выше" aria-label="Поднять ссылку «' . h((string) $link['label']) . '»">↑</button>'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="down" title="Ниже" aria-label="Опустить ссылку «' . h((string) $link['label']) . '»">↓</button>'
            . '</form>'
            . '<form method="post" action="?action=delete-site-link" data-confirm="Убрать ссылку «' . h((string) $link['label']) . '» из верхней панели?">' . csrfField()
            . '<input type="hidden" name="id" value="' . h((string) $link['id']) . '">'
            . '<button class="danger-button" type="submit">Убрать</button>'
            . '</form></div></div></li>';
    }
    if ($items === '') {
        $items = '<li class="empty-note">Ссылок пока нет. Добавьте нужные адреса для верхней панели.</li>';
    }

    $content .= '<section class="editor-management site-link-management">'
        . '<div class="management-section site-default-section"><h2>Статья при открытии</h2>'
        . '<p class="fine-print">Выберите статью, которая открывается на главной странице базы знаний. Если оставить «Первую статью в списке», будет показана верхняя статья справочника.</p>'
        . '<form method="post" action="?action=save-site-settings" class="stack-form">' . csrfField()
        . '<label>Статья по умолчанию<select name="default_page">' . $pageOptions . '</select></label>'
        . '<button class="primary-button" type="submit">Сохранить настройку <span aria-hidden="true">→</span></button>'
        . '</form></div>'
        . '<div class="management-section site-links-section"><h2>Ссылки в верхней панели</h2>'
        . '<p class="fine-print">Измените название и адрес, перетащите ссылку за маркер <strong>⋮⋮</strong> или используйте кнопки ↑/↓. Изменения вступают в силу сразу после сохранения.</p>'
        . '<ul class="site-link-list" data-sortable-links>' . $items . '</ul>'
        . '<p class="site-link-status" data-links-status role="status" aria-live="polite" hidden></p></div>'
        . '<div class="management-section"><h2>Добавить ссылку</h2>'
        . '<form method="post" action="?action=add-site-link" class="stack-form">'
        . csrfField()
        . '<label>Название<input name="label" required maxlength="50" placeholder="Например, портал заявок"></label>'
        . '<label>Адрес<input name="url" required type="text" inputmode="url" placeholder="https://example.local"></label>'
        . '<span class="field-help">Поддерживаются адреса http, https, mailto и tel. Максимум — 12 ссылок.</span>'
        . '<button class="primary-button" type="submit">Добавить ссылку <span aria-hidden="true">→</span></button>'
        . '</form></div>'
        . '</section>';
    renderFormPage('Ссылки и главная', 'Настройте статью, которая открывается по умолчанию, и ссылки в верхней панели сайта.', $content, $pages, 'wide-form-panel');
}

function renderAppearanceSettings(array $settings, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $widthOptions = '';
    foreach (articleWidthChoices() as $value => $label) {
        $widthOptions .= '<option value="' . h($value) . '"' . ($settings['article_width'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $families = fontChoices();
    $fontRows = '';
    foreach (fontGroups() as $key => $group) {
        $entry = $settings['fonts'][$key] ?? ['family' => $group['font'], 'size' => $group['size']];
        $familyOptions = '';
        foreach ($families as $familyKey => $familyStack) {
            $familyOptions .= '<option value="' . h($familyKey) . '"' . ($entry['family'] === $familyKey ? ' selected' : '') . '>'
                . h(match ($familyKey) {
                    'segoe' => 'Segoe UI',
                    'arial' => 'Arial',
                    'verdana' => 'Verdana',
                    'georgia' => 'Georgia',
                    'times' => 'Times New Roman',
                    'system' => 'Системный шрифт',
                    'consolas' => 'Consolas',
                    'courier' => 'Courier New',
                    default => $familyKey,
                }) . '</option>';
        }
        $fontRows .= '<div class="font-setting-row" data-font-row="' . h($key) . '">'
            . '<strong>' . h($group['label']) . '</strong>'
            . '<label>Шрифт<select name="fonts[' . h($key) . '][family]" data-font-family="' . h($key) . '">' . $familyOptions . '</select></label>'
            . '<label>Размер, px<input type="number" name="fonts[' . h($key) . '][size]" min="' . (int) $group['min'] . '" max="' . (int) $group['max'] . '" value="' . (int) $entry['size'] . '" data-font-size="' . h($key) . '"></label>'
            . '</div>';
    }
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Оформление</h1>'
        . '<p>Ширина статей по умолчанию и шрифты интерфейса. Для отдельной статьи ширину можно переопределить в редакторе.</p></div>'
        . '<form method="post" action="?action=save-appearance" class="editor-form appearance-form">' . csrfField()
        . '<section class="editor-management"><div class="management-section"><h2>Ширина статьи по умолчанию</h2>'
        . '<label>Ширина<select name="article_width">' . $widthOptions . '</select></label>'
        . '<p class="field-help">Действует для статей, у которых в редакторе выбрано «Как задано в оформлении сайта».</p></div>'
        . '<div class="management-section"><h2>Шрифты по группам элементов</h2>'
        . '<p class="field-help">Выберите семейство шрифта и размер в пикселях. Значения применяются ко всему сайту сразу после сохранения.</p>'
        . '<div class="font-settings">' . $fontRows . '</div></div>'
        . '<div class="management-section"><h2>Тема оформления</h2>'
        . '<label>Тема по умолчанию<select name="default_theme">'
        . '<option value="auto"' . (($settings['default_theme'] ?? 'auto') === 'auto' ? ' selected' : '') . '>Как в системе (авто)</option>'
        . '<option value="light"' . (($settings['default_theme'] ?? 'auto') === 'light' ? ' selected' : '') . '>Светлая</option>'
        . '<option value="dark"' . (($settings['default_theme'] ?? 'auto') === 'dark' ? ' selected' : '') . '>Тёмная</option>'
        . '</select></label>'
        . '<p class="field-help">Читатель может переключить тему кнопкой в верхней панели; выбор сохраняется в браузере.</p></div>'
        . '<div class="management-section"><h2>Журналы и приватность</h2>'
        . '<label class="checkbox-label"><input type="checkbox" name="audit_store_ip" value="1"' . (!empty($settings['audit_store_ip']) ? ' checked' : '') . '> Хранить IP-адрес в журнале действий</label>'
        . '<p class="field-help">По умолчанию IP-адреса не записываются. Журналы действий и поиска ротируются (до трёх файлов по 5 МБ).</p>'
        . '<label>Срок хранения записей журнала, дней<input type="number" name="audit_retention_days" min="0" max="3650" value="' . (int) ($settings['audit_retention_days'] ?? 180) . '"></label>'
        . '<p class="field-help">0 — не удалять по возрасту. Старые записи удаляются при следующей записи в журнал.</p>'
        . '<label>Автоочистка корзины через, дней<input type="number" name="trash_keep_days" min="0" max="3650" value="' . (int) ($settings['trash_keep_days'] ?? 30) . '"></label>'
        . '<p class="field-help">0 — хранить корзину бессрочно. Статьи, удалённые раньше указанного срока, удаляются навсегда при следующей проверке.</p></div>'
        . '<div class="editor-actions"><button class="primary-button" type="submit">Сохранить оформление <span aria-hidden="true">→</span></button></div>'
        . '</section></form>';
    renderPageShell('Оформление', $pages, currentUser(), $content);
}

function renderSectionManagement(array $settings, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $counts = [];
    foreach ($pages as $page) {
        $category = trim((string) ($page['category'] ?? ''));
        $category = $category !== '' ? $category : 'Общее';
        $counts[$category] = ($counts[$category] ?? 0) + 1;
    }
    $names = [];
    foreach ((array) ($settings['category_order'] ?? []) as $category) {
        if (is_string($category) && !in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    foreach (array_keys($counts) as $category) {
        if (!in_array($category, $names, true)) {
            $names[] = $category;
        }
    }
    $items = '';
    foreach ($names as $category) {
        $count = $counts[$category] ?? 0;
        $items .= '<li class="section-row" data-section-name="' . h($category) . '">'
            . '<span class="section-drag" data-section-drag draggable="true" title="Перетащите, чтобы изменить порядок" aria-hidden="true">⋮⋮</span>'
            . '<div class="section-row-body">'
            . '<form method="post" action="?action=rename-section" class="section-rename-form">' . csrfField()
            . '<input type="hidden" name="old_name" value="' . h($category) . '">'
            . '<label>Название раздела<input name="name" value="' . h($category) . '" required maxlength="60"></label>'
            . '<button class="tool-button" type="submit">Переименовать</button>'
            . '</form>'
            . '<div class="section-row-meta"><span>Статей: ' . $count . '</span>'
            . '<span class="section-row-actions">'
            . '<form method="post" action="?action=move-section" class="inline-form">' . csrfField()
            . '<input type="hidden" name="name" value="' . h($category) . '">'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="up" title="Выше" aria-label="Поднять раздел «' . h($category) . '»">↑</button>'
            . '<button class="tool-button site-link-move" type="submit" name="direction" value="down" title="Ниже" aria-label="Опустить раздел «' . h($category) . '»">↓</button>'
            . '</form>'
            . '<a class="tool-button" href="?action=new">Добавить статью</a>'
            . '</span></div></div>';
        if ($count === 0) {
            $items .= '<form method="post" action="?action=delete-section" class="section-delete-form" data-confirm="Удалить пустой раздел «' . h($category) . '»?">' . csrfField()
                . '<input type="hidden" name="name" value="' . h($category) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form>';
        }
        $items .= '</li>';
    }
    if ($items === '') {
        $items = '<li class="empty-note">Разделов пока нет.</li>';
    }
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Разделы</h1>'
        . '<p>Отдельное управление разделами справочника: переименование, порядок в боковом меню и удаление пустых разделов.</p></div>'
        . '<section class="editor-management">'
        . '<div class="management-section"><h2>Порядок и названия разделов</h2>'
        . '<p class="field-help">Перетащите раздел за маркер <strong>⋮⋮</strong> или используйте кнопки ↑/↓. Переименование сразу переносит в новый раздел все статьи старого. Раздел «Общее» используется для статей без раздела.</p>'
        . '<ul class="section-row-list" data-sortable-sections>' . $items . '</ul>'
        . '<p class="site-link-status" data-sections-status role="status" aria-live="polite" hidden></p></div>'
        . '<div class="management-section"><h2>Добавить раздел</h2>'
        . '<form method="post" action="?action=add-section" class="stack-form">' . csrfField()
        . '<label>Название<input name="name" required maxlength="60" placeholder="Например, Рабочее место"></label>'
        . '<button class="primary-button" type="submit">Добавить раздел <span aria-hidden="true">→</span></button></form></div>'
        . '</section>';
    renderPageShell('Разделы', $pages, currentUser(), $content);
}

function renderIconManagement(array $sets, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Наборы значков</h1>'
        . '<p>Маленькие изображения для вставки в текст статей. Значки группируются в наборы; в редакторе они доступны по кнопке «значок».</p></div>';
    if ($sets === []) {
        $content .= '<p class="empty-note">Наборов значков пока нет. Создайте первый набор ниже и загрузите в него изображения.</p>';
    }
    $content .= '<div class="icon-admin-grid">';
    foreach ($sets as $set) {
        $icons = '';
        foreach ($set['icons'] as $icon) {
            $url = '?action=icon&set=' . $set['id'] . '&name=' . $icon['name'];
            $icons .= '<li class="icon-admin-item"><img src="' . h($url) . '" alt="' . h($icon['label']) . '" loading="lazy">'
                . '<span>' . h($icon['label']) . '</span>'
                . '<form method="post" action="?action=delete-icon" data-confirm="Удалить значок «' . h($icon['label']) . '»?">' . csrfField()
                . '<input type="hidden" name="set" value="' . h($set['id']) . '"><input type="hidden" name="name" value="' . h($icon['name']) . '">'
                . '<button class="attachment-remove" type="submit">Удалить</button></form></li>';
        }
        if ($icons === '') {
            $icons = '<li class="empty-note">В наборе пока нет значков.</li>';
        }
        $content .= '<section class="editor-management icon-set-card">'
            . '<div class="management-section"><h2>' . h($set['name']) . '</h2>'
            . '<div class="icon-set-tools">'
            . '<form method="post" action="?action=rename-icon-set" class="inline-form">' . csrfField()
            . '<input type="hidden" name="id" value="' . h($set['id']) . '">'
            . '<label>Название набора<input name="name" value="' . h($set['name']) . '" required maxlength="60"></label>'
            . '<button class="tool-button" type="submit">Переименовать</button></form>'
            . '<form method="post" action="?action=delete-icon-set" data-confirm="Удалить набор «' . h($set['name']) . '» вместе со всеми значками? Статьи, где они использованы, потеряют изображения.">' . csrfField()
            . '<input type="hidden" name="id" value="' . h($set['id']) . '">'
            . '<button class="danger-button" type="submit">Удалить набор</button></form></div>'
            . '<ul class="icon-admin-list">' . $icons . '</ul>'
            . '<form method="post" action="?action=upload-icon" enctype="multipart/form-data" class="stack-form icon-upload-form">' . csrfField()
            . '<input type="hidden" name="set" value="' . h($set['id']) . '">'
            . '<label>Подпись значка<input name="label" required maxlength="80" placeholder="Например, Готово"></label>'
            . '<label>Файл значка<input type="file" name="icon" required accept=".png,.jpg,.jpeg,.gif,.webp"><span class="field-help">PNG, JPEG, GIF или WebP до 2 МБ. Рекомендуется квадратное изображение от 32×32 до 128×128.</span></label>'
            . '<button class="primary-button" type="submit">Загрузить значок <span aria-hidden="true">→</span></button></form>'
            . '</div></section>';
    }
    $content .= '</div>'
        . '<section class="editor-management"><div class="management-section"><h2>Создать набор</h2>'
        . '<form method="post" action="?action=add-icon-set" class="stack-form">' . csrfField()
        . '<label>Название набора<input name="name" required maxlength="60" placeholder="Например, Интерфейс"></label>'
        . '<button class="primary-button" type="submit">Создать набор <span aria-hidden="true">→</span></button></form></div></section>';
    renderPageShell('Наборы значков', $pages, currentUser(), $content);
}

function renderImportPage(array $pages, string $flash = '', string $flashKind = 'success', string $url = ''): void
{
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=new">← К новой статье</a><h1>Импорт страницы сайта</h1>'
        . '<p>Укажите адрес страницы в интернете. Сайт скачает заголовок, текст и изображения, а затем откроет редактор новой статьи с готовым черновиком.</p></div>'
        . '<form method="post" action="?action=import-page" class="editor-form stack-form">' . csrfField()
        . '<label>Адрес страницы<input type="text" name="url" inputmode="url" required value="' . h($url) . '" placeholder="https://example.ru/instrukciya"></label>'
        . '<p class="field-help">Поддерживаются только общедоступные страницы http и https. Скрипты, меню и служебные блоки отбрасываются, изображения сохраняются вложениями новой статьи. Ничего не сохраняется в справочник, пока вы не нажмёте «Сохранить статью».</p>'
        . '<div class="editor-actions"><a class="secondary-button" href="?action=new">Отмена</a>'
        . '<button class="primary-button" type="submit">Импортировать страницу <span aria-hidden="true">→</span></button></div>'
        . '</form>';
    renderPageShell('Импорт страницы сайта', $pages, currentUser(), $content);
}

function listServerDrafts(string $username): array
{
    $prefix = hash('sha256', $username) . '-';
    $drafts = [];
    foreach (glob(DRAFTS_DIR . '/*.json') ?: [] as $path) {
        $name = basename($path);
        if (!str_starts_with($name, $prefix)) {
            continue;
        }
        $contents = file_get_contents($path);
        $decoded = $contents === false ? null : json_decode($contents, true);
        if (!is_array($decoded) || !isset($decoded['content'])) {
            continue;
        }
        $drafts[] = $decoded + [
            'title' => '',
            'slug' => '',
            'is_new' => false,
            'updated_at' => 0,
        ];
    }
    usort($drafts, static fn(array $a, array $b): int => (int) $b['updated_at'] <=> (int) $a['updated_at']);
    return $drafts;
}

function formatDateTime(int $timestamp): string
{
    if ($timestamp <= 0) {
        return '';
    }
    return date('d.m.Y, H:i', $timestamp);
}

function renderHistoryPage(string $slug, array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $revisions = listPageHistory($slug);
    $current = is_file(pagePath($slug)) ? (string) file_get_contents(pagePath($slug)) : '';
    $compareId = is_string($_GET['compare'] ?? null) ? $_GET['compare'] : '';
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=edit&amp;page=' . rawurlencode($slug) . '">← К редактору</a>'
        . '<h1>История версий</h1><p>Здесь сохраняются копии статьи перед каждым изменением. Можно сравнить и восстановить любую версию.</p></div>';
    if ($revisions === []) {
        $content .= '<p class="empty-note">История пока пуста. Она начнёт заполняться после следующего сохранения статьи.</p>';
    }
    $content .= '<section class="history-list">';
    foreach ($revisions as $revision) {
        $isCompared = $compareId !== '' && $revision['id'] === $compareId;
        $content .= '<article class="history-item' . ($isCompared ? ' is-compared' : '') . '">'
            . '<div class="history-head"><div><strong>' . h($revision['saved_at'] !== '' ? date('d.m.Y, H:i', strtotime($revision['saved_at']) ?: time()) : 'Без даты') . '</strong>'
            . '<span class="history-author">' . h($revision['author'] !== '' ? $revision['author'] : 'неизвестный редактор') . '</span></div>'
            . '<div class="history-actions"><a class="tool-button" href="?action=history&amp;page=' . rawurlencode($slug) . '&amp;compare=' . rawurlencode($revision['id']) . '">Сравнить</a>'
            . '<form method="post" action="?action=restore" data-confirm="Восстановить версию от ' . h(date('d.m.Y, H:i', strtotime($revision['saved_at']) ?: time())) . '? Текущая версия тоже сохранится в истории.">'
            . csrfField() . '<input type="hidden" name="slug" value="' . h($slug) . '"><input type="hidden" name="revision" value="' . h($revision['id']) . '">'
            . '<button class="secondary-button" type="submit">Восстановить</button></form></div></div>';
        if ($isCompared) {
            $content .= '<p class="history-compare-note">Сравнение с текущей версией: <span class="diff-add">добавлено</span>, <span class="diff-remove">удалено</span>.</p>';
            $content .= '<pre class="history-diff">';
            foreach (diffLines($revision['markdown'], $current) as $line) {
                $content .= '<span class="diff-' . h($line['type']) . '">' . h(($line['type'] === 'add' ? '+ ' : ($line['type'] === 'remove' ? '− ' : '  ')) . $line['text']) . '</span>' . "\n";
            }
            $content .= '</pre>';
        } else {
            $content .= '<pre class="history-preview">' . h(firstCharacters($revision['markdown'], 600)) . (unicodeLength($revision['markdown']) > 600 ? '…' : '') . '</pre>';
        }
        $content .= '</article>';
    }
    $content .= '</section>';
    renderPageShell('История версий', $pages, currentUser(), $content, $slug);
}

function renderDraftsPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireEditor();
    $drafts = listServerDrafts((string) $user['username']);
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><h1>Серверные черновики</h1><p>Черновики сохраняются на сервере и доступны с любого устройства после входа под своей учётной записью.</p></div>';
    if ($drafts === []) {
        $content .= '<p class="empty-note">Серверных черновиков нет. Начните новую статью или откройте существующую — прогресс будет сохраняться автоматически.</p>';
    } else {
        $content .= '<ul class="draft-list">';
        foreach ($drafts as $draft) {
            $slug = (string) ($draft['slug'] ?? '');
            $editUrl = !empty($draft['is_new']) || $slug === ''
                ? '?action=new'
                : '?action=edit&amp;page=' . rawurlencode($slug);
            $content .= '<li class="draft-item"><div><strong>' . h((string) ($draft['title'] !== '' ? $draft['title'] : 'Без названия')) . '</strong>'
                . '<span class="draft-meta">' . h(!empty($draft['is_new']) ? 'Новая статья' : ($slug !== '' ? 'Статья: ' . $slug : 'Черновик'))
                . ' · ' . h(formatDateTime((int) ($draft['updated_at'] ?? 0))) . '</span></div>'
                . '<div class="draft-actions"><a class="tool-button" href="' . $editUrl . '">Продолжить</a>'
                . '<form method="post" action="?action=delete-draft" data-confirm="Удалить этот серверный черновик?">'
                . csrfField() . '<input type="hidden" name="is_new" value="' . (!empty($draft['is_new']) ? '1' : '0') . '">'
                . '<input type="hidden" name="slug" value="' . h($slug) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form></div></li>';
        }
        $content .= '</ul>';
    }
    renderPageShell('Серверные черновики', $pages, $user, $content);
}

function renderAdminDashboard(array $pages): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $feedback = feedbackEntries(1000);
    $feedbackCount = count($feedback);
    $negative = 0;
    foreach ($feedback as $entry) {
        if (empty($entry['helpful'])) {
            $negative++;
        }
    }
    $searchQueries = searchLogEntries();
    $zero = 0;
    foreach ($searchQueries as $entry) {
        if ((int) ($entry['results'] ?? 0) === 0) {
            $zero++;
        }
    }
    $reviewOverdue = 0;
    $reviewSoon = 0;
    $reviewUnscheduled = 0;
    foreach ($pages as $reviewPage) {
        $reviewMeta = pageMetaFor((string) $reviewPage['slug']);
        $reviewState = pageReviewState($reviewMeta);
        if ($reviewState === 'overdue') {
            $reviewOverdue++;
        } elseif ($reviewState === 'soon') {
            $reviewSoon++;
        } elseif ($reviewState === 'none' && (int) ($reviewMeta['reviewed_at'] ?? 0) <= 0) {
            $reviewUnscheduled++;
        }
    }
    $newFeedback = 0;
    foreach ($pages as $feedbackPage) {
        $slug = (string) $feedbackPage['slug'];
        $status = feedbackStatusFor($slug);
        $latest = 0;
        foreach ($feedback as $entry) {
            if ((string) ($entry['slug'] ?? '') === $slug) {
                $latest = max($latest, (int) strtotime((string) ($entry['at'] ?? '')));
            }
        }
        if ($status['status'] === 'new' || ($status['status'] !== 'resolved' && $latest > (int) $status['updated_at'])) {
            if ($latest > 0) {
                $newFeedback++;
            }
        }
    }
    $broken = brokenInternalLinks($pages);
    $views = readPageViews();
    $unviewed = 0;
    foreach ($pages as $viewPage) {
        $viewEntry = $views[(string) $viewPage['slug']] ?? null;
        if (!is_array($viewEntry) || (int) ($viewEntry['views'] ?? 0) <= 0) {
            $unviewed++;
        }
    }
    $failedLogins = 0;
    foreach (auditEntries(5000) as $auditEntry) {
        if ((string) ($auditEntry['action'] ?? '') === 'Неудачный вход') {
            $failedLogins++;
        }
    }
    $attentionItems = [];
    if ($newFeedback > 0) {
        $attentionItems[] = ['href' => '?action=feedback', 'label' => 'Новые отзывы', 'count' => $newFeedback, 'kind' => 'warning'];
    }
    if ($reviewOverdue > 0) {
        $attentionItems[] = ['href' => '?action=review', 'label' => 'Просрочена актуальность статей', 'count' => $reviewOverdue, 'kind' => 'danger'];
    }
    if (count($broken) > 0) {
        $attentionItems[] = ['href' => '?action=link-check', 'label' => 'Битые внутренние ссылки', 'count' => count($broken), 'kind' => 'danger'];
    }
    if ($unviewed > 0) {
        $attentionItems[] = ['href' => '?action=reading', 'label' => 'Статьи без просмотров', 'count' => $unviewed, 'kind' => 'muted'];
    }
    if ($failedLogins > 0) {
        $attentionItems[] = ['href' => '?action=audit&q=' . rawurlencode('Неудачный вход'), 'label' => 'Неудачные попытки входа', 'count' => $failedLogins, 'kind' => 'warning'];
    }
    $attentionTotal = array_sum(array_map(static fn(array $item): int => (int) $item['count'], $attentionItems));
    $attention = '<section class="attention-center" aria-labelledby="attention-title">'
        . '<div class="attention-head"><h2 id="attention-title">Центр внимания</h2>'
        . '<span class="attention-badge' . ($attentionTotal === 0 ? ' is-clear' : '') . '">' . $attentionTotal . '</span></div>';
    if ($attentionItems === []) {
        $attention .= '<p class="empty-note">Всё спокойно: новых отзывов, просроченных статей, битых ссылок и неудачных входов нет.</p>';
    } else {
        $attention .= '<ul class="attention-list">';
        foreach ($attentionItems as $item) {
            $attention .= '<li class="attention-item attention-' . h($item['kind']) . '"><a href="' . h($item['href']) . '">'
                . '<span>' . h($item['label']) . '</span><strong>' . (int) $item['count'] . '</strong></a></li>';
        }
        $attention .= '</ul>';
    }
    $attention .= '</section>';
    $content = '<div class="editor-heading"><h1>Обзор</h1><p>Управление доступом, качеством статей и состоянием хранилища.</p></div>'
        . $attention
        . '<p class="attention-badge" data-attention-badge>Требует внимания: ' . $attentionTotal . '</p>'
        . '<div class="admin-grid">'
        . '<a class="admin-card" href="?action=review"><span class="admin-card-value">' . $reviewOverdue . '</span><strong>Актуальность статей</strong><span>Просрочено: ' . $reviewOverdue . ' · скоро: ' . $reviewSoon . ' · без срока: ' . $reviewUnscheduled . '</span></a>'
        . '<a class="admin-card" href="?action=feedback"><span class="admin-card-value">' . $feedbackCount . '</span><strong>Отзывы о статьях</strong><span>' . $negative . ' отметили, что статья не помогла</span></a>'
        . '<a class="admin-card" href="?action=search-insights"><span class="admin-card-value">' . count($searchQueries) . '</span><strong>Поисковые запросы</strong><span>' . $zero . ' без результатов</span></a>'
        . '<a class="admin-card" href="?action=link-check"><span class="admin-card-value">' . count(brokenInternalLinks($pages)) . '</span><strong>Битые ссылки</strong><span>Статьи с несуществующими переходами</span></a>'
        . '<a class="admin-card" href="?action=reading"><span class="admin-card-value">' . array_sum(array_map(static fn(array $entry): int => (int) ($entry['views'] ?? 0), readPageViews())) . '</span><strong>Статистика чтения</strong><span>Популярные и забытые статьи</span></a>'
        . '<a class="admin-card" href="?action=audit"><span class="admin-card-value">' . auditCount() . '</span><strong>Журнал действий</strong><span>Последние изменения в справочнике</span></a>'
        . '<a class="admin-card" href="?action=status"><span class="admin-card-value">' . count($pages) . '</span><strong>Состояние системы</strong><span>Права, лимиты и резервная копия</span></a>';
    if (!$readOnly) {
        $content .= '<a class="admin-card" href="?action=editors"><span class="admin-card-value">' . count(readUsers()) . '</span><strong>Редакторы</strong><span>Учётные записи и роли</span></a>'
            . '<a class="admin-card" href="?action=links"><span class="admin-card-value">' . count(readSiteLinks()) . '</span><strong>Ссылки и главная</strong><span>Верхняя панель и статья по умолчанию</span></a>'
            . '<a class="admin-card" href="?action=sections"><span class="admin-card-value">' . count(pageCategories($pages)) . '</span><strong>Разделы</strong><span>Порядок и переименование разделов</span></a>'
            . '<a class="admin-card" href="?action=appearance"><span class="admin-card-value">' . h(explode(' — ', (string) (articleWidthChoices()[readSettings()['article_width']] ?? ''))[0]) . '</span><strong>Оформление</strong><span>Ширина статей и шрифты</span></a>'
            . '<a class="admin-card" href="?action=icons"><span class="admin-card-value">' . count(readIconSets()) . '</span><strong>Наборы значков</strong><span>Маленькие изображения для статей</span></a>'
            . '<a class="admin-card" href="?action=import"><span class="admin-card-value">URL</span><strong>Импорт страницы</strong><span>Создать статью из страницы сайта</span></a>';
    }
    $content .= '<a class="admin-card" href="?action=search"><span class="admin-card-value">⌕</span><strong>Поиск по справочнику</strong><span>Фильтры по разделам, типам и тегам</span></a>';
    if (!$readOnly) {
        $content .= '<a class="admin-card" href="?action=bulk"><span class="admin-card-value">' . count($pages) . '</span><strong>Массовые операции</strong><span>Раздел, тип, теги, корзина, экспорт и импорт</span></a>'
            . '<a class="admin-card" href="?action=trash"><span class="admin-card-value">' . count(trashEntries()) . '</span><strong>Корзина</strong><span>Восстановление удалённых статей</span></a>'
            . '<a class="admin-card" href="?action=snippets"><span class="admin-card-value">' . count(readSnippets()) . '</span><strong>Общие блоки</strong><span>Тексты для вставки в статьи</span></a>'
            . '<a class="admin-card" href="?action=tags"><span class="admin-card-value">#' . count(tagUsage($pages)) . '</span><strong>Теги</strong><span>Переименование и объединение</span></a>';
    }
    $content .= '<a class="admin-card" href="?action=reports"><span class="admin-card-value">SVG</span><strong>Отчёты за период</strong><span>Действия, отзывы и графики</span></a>'
        . '<a class="admin-card" href="?action=integrations"><span class="admin-card-value">API</span><strong>Интеграции</strong><span>Webhook, RSS, OIDC и LDAP</span></a>'
        . '<a class="admin-card" href="?action=digest"><span class="admin-card-value">' . (int) array_sum(contentDigest($pages)['counts']) . '</span><strong>Дайджест проблем</strong><span>Битые ссылки и устаревшие статьи</span></a>'
        . '<a class="admin-card" href="?action=login-log"><span class="admin-card-value">' . count(loginLogEntries()) . '</span><strong>Журнал входов</strong><span>Входы, выходы и смена пароля</span></a>'
        . '</div>';
    renderPageShell('Обзор', $pages, $user, $content);
}

/**
 * Review queue: articles that are overdue, due soon, or have no review
 * deadline yet and have never been marked as checked.
 */
function renderReviewQueue(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAuthenticated(['admin', 'editor', 'observer']);
    $readOnly = ($user['role'] ?? '') === 'observer';
    $overdue = [];
    $soon = [];
    $unscheduled = [];
    $fine = 0;
    foreach ($pages as $page) {
        $slug = (string) $page['slug'];
        $meta = pageMetaFor($slug);
        $state = pageReviewState($meta);
        $item = ['page' => $page, 'meta' => $meta, 'days' => reviewDaysLeft((string) $meta['review_due']) ?? 0];
        if ($state === 'overdue') {
            $overdue[] = $item;
        } elseif ($state === 'soon') {
            $soon[] = $item;
        } elseif ($state === 'none' && (int) ($meta['reviewed_at'] ?? 0) <= 0) {
            $unscheduled[] = $item;
        } else {
            $fine++;
        }
    }
    usort($overdue, static fn(array $a, array $b): int => $a['days'] <=> $b['days']);
    usort($soon, static fn(array $a, array $b): int => $a['days'] <=> $b['days']);

    $row = static function (array $item) use ($readOnly): string {
        $page = $item['page'];
        $meta = $item['meta'];
        $slug = (string) $page['slug'];
        $badge = freshnessBadge($meta);
        if ($badge === '') {
            $badge = '<span class="freshness-badge freshness-none">Проверка не назначена</span>';
        }
        $checked = (int) ($meta['reviewed_at'] ?? 0) > 0
            ? '<span class="review-item-checked">Последняя проверка: ' . h(formatReviewDate((int) $meta['reviewed_at']))
                . (!empty($meta['reviewed_by']) ? ', ' . h((string) $meta['reviewed_by']) : '') . '</span>'
            : '';
        return '<li class="review-item"><div class="review-item-main">'
            . '<a href="?page=' . rawurlencode($slug) . '"><strong>' . h((string) $page['title']) . '</strong></a>'
            . '<span class="review-item-meta">' . h((string) $page['category']) . '</span>'
            . $badge . $checked
            . '</div>'
            . ($readOnly ? '' : '<form method="post" action="?action=review-page" class="review-item-action">' . csrfField()
                . '<input type="hidden" name="slug" value="' . h($slug) . '">'
                . '<button class="tool-button" type="submit">Отметить проверенной</button>'
                . '</form>')
            . '</li>';
    };
    $list = static function (array $items) use ($row): string {
        $html = '<ul class="review-list">';
        foreach ($items as $item) {
            $html .= $row($item);
        }
        return $html . '</ul>';
    };

    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Актуальность статей</h1>'
        . '<p>Статьи, у которых истёк или скоро истекает срок проверки («Проверить до»), и статьи, которые ещё ни разу не отмечали проверенными. Срок и отметку можно изменить в редакторе статьи.</p></div>';
    $summary = '<p class="review-summary"><span class="review-summary-item review-summary-overdue">Просрочено: <strong>' . count($overdue) . '</strong></span>'
        . '<span class="review-summary-item review-summary-soon">Скоро (до ' . REVIEW_SOON_DAYS . ' дней): <strong>' . count($soon) . '</strong></span>'
        . '<span class="review-summary-item">Без срока: <strong>' . count($unscheduled) . '</strong></span>'
        . '<span class="review-summary-item">В порядке: <strong>' . $fine . '</strong></span></p>';
    $content .= $summary;
    if ($overdue === [] && $soon === []) {
        $content .= renderMessage('Просроченных статей и статей с близким сроком проверки нет.', 'success');
    }
    if ($overdue !== []) {
        $content .= '<section class="review-section" aria-labelledby="review-overdue-title"><h2 id="review-overdue-title">Просрочены</h2>' . $list($overdue) . '</section>';
    }
    if ($soon !== []) {
        $content .= '<section class="review-section" aria-labelledby="review-soon-title"><h2 id="review-soon-title">Пора проверить в ближайшие ' . REVIEW_SOON_DAYS . ' дней</h2>' . $list($soon) . '</section>';
    }
    if ($unscheduled !== []) {
        $content .= '<details class="review-section review-unscheduled"><summary>Без срока проверки — ' . count($unscheduled) . '</summary>'
            . '<p class="field-help">Эти статьи ещё не отмечали проверенными и не назначили им срок. Отметьте проверку здесь или укажите дату в редакторе.</p>'
            . $list($unscheduled) . '</details>';
    }
    $content .= '<p class="field-help">«Отметить проверенной» записывает сегодняшнюю дату и ваше имя. Если срок «Проверить до» уже прошёл, он сбрасывается — назначьте следующий срок в редакторе.</p>';
    renderPageShell('Актуальность статей', $pages, $user, $content);
}

function feedbackStatsForm(string $slug, array $stats, string $return = 'admin'): string
{
    return '<form method="post" action="?action=save-feedback-stats" class="feedback-manual-form">' . csrfField()
        . '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<input type="hidden" name="return" value="' . h($return) . '">'
        . '<label>Плюсы<input type="number" name="helpful" min="0" max="1000000" step="1" required value="' . (int) $stats['helpful'] . '"></label>'
        . '<label>Минусы<input type="number" name="unhelpful" min="0" max="1000000" step="1" required value="' . (int) $stats['unhelpful'] . '"></label>'
        . '<button class="tool-button" type="submit">Сохранить статистику</button>'
        . '</form>';
}

function renderFeedbackManagement(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $entries = feedbackEntries(1000);
    $archivedEntries = feedbackArchiveEntries(200);
    $archiveTotal = count(readJsonLines(FEEDBACK_ARCHIVE_FILE));
    $users = readUsers();
    $statusMap = readFeedbackStatuses();
    $storedStats = readFeedbackStats();
    $allCounts = feedbackCountsBySlug(true);

    $titles = [];
    foreach ($pages as $page) {
        $titles[(string) $page['slug']] = (string) $page['title'];
    }

    $stats = [];
    foreach ($entries as $entry) {
        $slug = (string) ($entry['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        $stats[$slug] ??= ['helpful' => 0, 'unhelpful' => 0, 'comments' => [], 'latest' => 0];
        if (!empty($entry['helpful'])) {
            $stats[$slug]['helpful']++;
        } else {
            $stats[$slug]['unhelpful']++;
        }
        $stats[$slug]['latest'] = max($stats[$slug]['latest'], (int) strtotime((string) ($entry['at'] ?? '')));
        if (trim((string) ($entry['comment'] ?? '')) !== '') {
            $stats[$slug]['comments'][] = $entry;
        }
    }

    $managed = [];
    foreach ([$stats, $statusMap, $storedStats, $allCounts] as $slugMap) {
        foreach ($slugMap as $slug => $_) {
            $slug = (string) $slug;
            if (isset($titles[$slug])) {
                $managed[$slug] = true;
            }
        }
    }
    uksort($managed, static function (string $a, string $b) use ($stats, $titles): int {
        $aActive = isset($stats[$a]);
        $bActive = isset($stats[$b]);
        if ($aActive !== $bActive) {
            return $aActive ? -1 : 1;
        }
        if ($aActive) {
            $order = ($stats[$b]['unhelpful'] <=> $stats[$a]['unhelpful']) ?: ($stats[$b]['helpful'] <=> $stats[$a]['helpful']);
            if ($order !== 0) {
                return $order;
            }
        }
        return strcasecmp($titles[$a], $titles[$b]);
    });

    $statusLabels = ['new' => 'Новый', 'progress' => 'В работе', 'resolved' => 'Завершён'];
    $assigneeNames = [];
    foreach ($users as $candidate) {
        if (is_array($candidate) && isset($candidate['username'])) {
            $assigneeNames[] = (string) $candidate['username'];
        }
    }

    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Обратная связь</h1>'
        . '<p>Отзывы читателей, архив и статистика оценок. Статус «Завершён» переносит отзывы статьи в архив, а плюсы и минусы можно поправить вручную.</p>'
        . '<p><a class="secondary-button" href="?action=export-feedback-csv">Экспорт отзывов в CSV</a></p></div>';
    if ($managed === []) {
        $content .= '<p class="empty-note">Отзывов пока нет. Блок оценки появится в конце каждой статьи.</p>';
    } else {
        $content .= '<ul class="feedback-stats">';
        foreach (array_keys($managed) as $slug) {
            $slug = (string) $slug;
            $title = $titles[$slug] ?? $slug;
            $stat = $stats[$slug] ?? ['helpful' => 0, 'unhelpful' => 0, 'comments' => [], 'latest' => 0];
            $status = feedbackStatusFor($slug);
            $hasNew = $status['status'] === 'resolved'
                ? isset($stats[$slug])
                : ($stat['latest'] > (int) $status['updated_at'] && $status['status'] !== 'new');
            $totals = feedbackStatsFor($slug, $storedStats, $allCounts);
            $assigneeOptions = '<option value="">Не назначен</option>';
            foreach ($assigneeNames as $name) {
                $assigneeOptions .= '<option value="' . h($name) . '"' . ($status['assignee'] === $name ? ' selected' : '') . '>' . h($name) . '</option>';
            }
            $statusOptions = '';
            foreach ($statusLabels as $value => $label) {
                $statusOptions .= '<option value="' . h($value) . '"' . ($status['status'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
            }
            $content .= '<li class="feedback-stat feedback-card" id="feedback-' . h($slug) . '" data-feedback-slug="' . h($slug) . '">'
                . '<div class="feedback-stat-head"><div><a href="?page=' . rawurlencode($slug) . '">' . h($title) . '</a>'
                . '<span class="feedback-badges"><span class="feedback-status status-' . h($status['status']) . '">' . h($statusLabels[$status['status']] ?? 'Новый') . '</span>'
                . ($hasNew ? '<span class="feedback-new">Есть новый отзыв</span>' : '')
                . '</span></div>'
                . '<span class="feedback-stat-counts"><span class="feedback-positive">Плюсы: <strong data-feedback-helpful>' . (int) $totals['helpful'] . '</strong></span>'
                . '<span class="feedback-negative">Минусы: <strong data-feedback-unhelpful>' . (int) $totals['unhelpful'] . '</strong></span></span></div>';
            foreach ($stat['comments'] as $comment) {
                $content .= '<blockquote class="feedback-comment">' . h((string) ($comment['comment'] ?? ''))
                    . '<cite>' . h(formatDateTime((int) strtotime((string) ($comment['at'] ?? ''))))
                    . (!empty($comment['helpful']) ? ' · отметил «помогла»' : ' · отметил «нужна доработка»') . '</cite></blockquote>';
            }
            if (isset($stats[$slug]) && $stat['comments'] === []) {
                $content .= '<p class="feedback-archived-note">Комментариев нет — есть только оценки.</p>';
            } elseif (!isset($stats[$slug])) {
                $content .= '<p class="feedback-archived-note">' . ($status['status'] === 'resolved'
                    ? 'Активных отзывов нет: отзывы перенесены в архив.'
                    : 'Активных отзывов пока нет.') . '</p>';
            }
            if ($readOnly) {
                $content .= '<p class="field-help">Статус: ' . h($statusLabels[$status['status']] ?? 'Новый')
                    . (!empty($status['assignee']) ? ' · ответственный: ' . h((string) $status['assignee']) : '')
                    . (!empty($status['response']) ? ' · ' . h((string) $status['response']) : '') . '</p></li>';
                continue;
            }
            $content .= feedbackStatsForm($slug, $totals);
            $content .= '<form method="post" action="?action=save-feedback-status" class="feedback-workflow">' . csrfField()
                . '<input type="hidden" name="slug" value="' . h($slug) . '">'
                . '<div class="feedback-workflow-row">'
                . '<label>Статус<select name="status">' . $statusOptions . '</select></label>'
                . '<label>Ответственный<select name="assignee">' . $assigneeOptions . '</select></label>'
                . '</div>'
                . '<label>Ответ или комментарий редактора<textarea name="response" rows="2" maxlength="1000" placeholder="Что сделано или что планируется исправить">' . h((string) $status['response']) . '</textarea></label>'
                . '<div class="feedback-workflow-actions"><span class="field-help">' . ($status['updated_at'] > 0 ? 'Обновлено ' . h(formatDateTime((int) $status['updated_at'])) . (!empty($status['updated_by']) ? ', ' . h((string) $status['updated_by']) : '') : 'Статус ещё не менялся') . '</span>'
                . '<a class="tool-button" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Редактировать статью</a>'
                . '<button class="primary-button" type="submit">Сохранить</button></div></form></li>';
        }
        $content .= '</ul>';
    }

    $content .= '<section class="feedback-archive" aria-labelledby="feedback-archive-title"><h2 id="feedback-archive-title">Архив отзывов</h2>';
    if ($archivedEntries === []) {
        $content .= '<p class="empty-note">Архив пока пуст. Сюда переносятся отзывы после перевода статьи в статус «Завершён».</p>';
    } else {
        $content .= '<p class="field-help">Показаны последние ' . count($archivedEntries) . ' из ' . $archiveTotal . ' отзывов архива.</p><ul class="feedback-archive-list">';
        foreach ($archivedEntries as $entry) {
            $slug = (string) ($entry['slug'] ?? '');
            $title = $titles[$slug] ?? $slug;
            $archivedTimestamp = (int) strtotime((string) ($entry['archived_at'] ?? ''));
            $content .= '<li class="feedback-archive-item">'
                . '<div class="feedback-archive-head"><a href="?page=' . rawurlencode($slug) . '">' . h($title) . '</a>'
                . '<span class="' . (!empty($entry['helpful']) ? 'feedback-positive' : 'feedback-negative') . '">'
                . (!empty($entry['helpful']) ? 'Помогла' : 'Нужна доработка') . '</span></div>';
            $comment = trim((string) ($entry['comment'] ?? ''));
            if ($comment !== '') {
                $content .= '<blockquote class="feedback-comment">' . h($comment) . '</blockquote>';
            }
            $content .= '<p class="feedback-archive-meta">Отзыв: ' . h(formatDateTime((int) strtotime((string) ($entry['at'] ?? ''))))
                . ($archivedTimestamp > 0 ? ' · в архиве: ' . h(formatDateTime($archivedTimestamp)) : '')
                . (!empty($entry['archived_by']) ? ', ' . h((string) $entry['archived_by']) : '') . '</p></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';

    $otherPages = [];
    foreach ($titles as $slug => $title) {
        if (!isset($managed[$slug])) {
            $otherPages[$slug] = $title;
        }
    }
    if ($otherPages !== []) {
        $content .= '<details class="feedback-all-stats"><summary>Статистика остальных статей (' . count($otherPages) . ')</summary>'
            . '<p class="field-help">Плюсы и минусы можно задать вручную для любой статьи, даже если отзывов ещё нет.</p>'
            . '<ul class="feedback-other-list">';
        foreach ($otherPages as $slug => $title) {
            $totals = feedbackStatsFor((string) $slug, $storedStats, $allCounts);
            $content .= '<li class="feedback-other-item"><div class="feedback-other-title"><a href="?page=' . rawurlencode((string) $slug) . '">' . h($title) . '</a>'
                . '<span class="feedback-stat-counts"><span class="feedback-positive">Плюсы: ' . (int) $totals['helpful'] . '</span>'
                . '<span class="feedback-negative">Минусы: ' . (int) $totals['unhelpful'] . '</span></span></div>'
                . ($readOnly ? '' : feedbackStatsForm((string) $slug, $totals)) . '</li>';
        }
        $content .= '</ul></details>';
    }
    renderPageShell('Обратная связь', $pages, $user, $content);
}

function renderAuditPage(array $pages): void
{
    $user = requireAdminRead();
    $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    $actor = isset($_GET['actor']) && is_string($_GET['actor']) ? trim($_GET['actor']) : '';
    $from = isset($_GET['from']) && is_string($_GET['from']) && validReviewDate($_GET['from']) !== null ? $_GET['from'] : '';
    $to = isset($_GET['to']) && is_string($_GET['to']) && validReviewDate($_GET['to']) !== null ? $_GET['to'] : '';
    $filters = ['actor' => $actor, 'from' => $from, 'to' => $to];
    $pageNumber = isset($_GET['p']) && is_string($_GET['p']) ? max(1, (int) $_GET['p']) : 1;
    $perPage = 50;
    $total = auditCount($query, $filters);
    $pagesTotal = max(1, (int) ceil($total / $perPage));
    if ($pageNumber > $pagesTotal) {
        $pageNumber = $pagesTotal;
    }
    $entries = auditEntries($perPage, ($pageNumber - 1) * $perPage, $query, $filters);
    $exportQuery = ($query !== '' ? '&q=' . rawurlencode($query) : '')
        . ($actor !== '' ? '&actor=' . rawurlencode($actor) : '')
        . ($from !== '' ? '&from=' . rawurlencode($from) : '')
        . ($to !== '' ? '&to=' . rawurlencode($to) : '');
    $hasFilters = $query !== '' || $actor !== '' || $from !== '' || $to !== '';
    $actorOptions = '<option value="">Все пользователи</option>';
    $actors = [];
    foreach (readUsers() as $account) {
        if (is_array($account) && isset($account['username'])) {
            $actors[] = (string) $account['username'];
        }
    }
    $actors[] = 'система';
    foreach (array_unique($actors) as $actorName) {
        $actorOptions .= '<option value="' . h($actorName) . '"' . ($actorName === $actor ? ' selected' : '') . '>' . h($actorName) . '</option>';
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Журнал действий</h1><p>Кто создавал, изменял и удалял статьи, вложения, настройки и учётные записи. Журнал ротируется автоматически.</p></div>';
    $content .= '<form class="audit-filter" method="get" action="./" role="search">'
        . '<input type="hidden" name="action" value="audit">'
        . '<label class="sr-only" for="audit-filter-q">Поиск по журналу</label>'
        . '<input id="audit-filter-q" type="search" name="q" value="' . h($query) . '" placeholder="Действие, пользователь, детали…">'
        . '<label class="sr-only" for="audit-filter-actor">Пользователь</label><select id="audit-filter-actor" name="actor">' . $actorOptions . '</select>'
        . '<label class="sr-only" for="audit-filter-from">С даты</label><input id="audit-filter-from" type="date" name="from" value="' . h($from) . '" aria-label="С даты">'
        . '<label class="sr-only" for="audit-filter-to">По дату</label><input id="audit-filter-to" type="date" name="to" value="' . h($to) . '" aria-label="По дату">'
        . '<button class="tool-button" type="submit">Найти</button>'
        . ($hasFilters ? '<a class="secondary-button" href="?action=audit">Сбросить</a>' : '')
        . '<a class="secondary-button" href="?action=export-audit-csv' . h($exportQuery) . '">Экспорт CSV</a>'
        . '</form>';
    $content .= '<p class="field-help">Найдено записей: ' . $total . ' · страница ' . $pageNumber . ' из ' . $pagesTotal . '</p>';
    if ($entries === []) {
        $content .= '<p class="empty-note">' . ($hasFilters ? 'По фильтрам ничего не найдено.' : 'Журнал пока пуст.') . '</p>';
    } else {
        $content .= '<ul class="audit-list">';
        foreach ($entries as $entry) {
            $clientLabel = (string) ($entry['ua'] ?? '');
            $ip = (string) ($entry['ip'] ?? '');
            $content .= '<li class="audit-item"><span class="audit-time">' . h(formatDateTime((int) strtotime((string) ($entry['at'] ?? '')))) . '</span>'
                . '<span class="audit-actor">' . h((string) ($entry['actor'] ?? '—')) . '</span>'
                . '<span class="audit-action">' . h((string) ($entry['action'] ?? '')) . '</span>'
                . '<span class="audit-details">' . h((string) ($entry['details'] ?? '')) . '</span>'
                . '<span class="audit-client">' . h($clientLabel !== '' ? $clientLabel : '—') . ($ip !== '' ? ' · ' . h($ip) : '') . '</span></li>';
        }
        $content .= '</ul>';
    }
    $content .= '<nav class="pagination audit-pagination" aria-label="Страницы журнала">';
    $link = static function (int $target, string $label) use ($query, $actor, $from, $to): string {
        $url = '?action=audit&p=' . $target . ($query !== '' ? '&q=' . rawurlencode($query) : '')
            . ($actor !== '' ? '&actor=' . rawurlencode($actor) : '')
            . ($from !== '' ? '&from=' . rawurlencode($from) : '')
            . ($to !== '' ? '&to=' . rawurlencode($to) : '');
        return '<a class="pagination-link" href="' . h($url) . '">' . h($label) . '</a>';
    };
    if ($pageNumber > 1) {
        $content .= $link($pageNumber - 1, '← Назад');
    }
    for ($index = max(1, $pageNumber - 2); $index <= min($pagesTotal, $pageNumber + 2); $index++) {
        $content .= $index === $pageNumber
            ? '<span class="pagination-current" aria-current="page">' . $index . '</span>'
            : $link($index, (string) $index);
    }
    if ($pageNumber < $pagesTotal) {
        $content .= $link($pageNumber + 1, 'Вперёд →');
    }
    $content .= '</nav>';
    renderPageShell('Журнал действий', $pages, $user, $content);
}

function renderLoginLogPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    requireAdminRead();
    $query = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    $entries = loginLogEntries(500, $query);
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $content .= '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Журнал входов</h1>'
        . '<p>Успешные и неудачные входы, выходы, смена пароля и операции с passkey. Хранится отдельно от журнала действий.</p>'
        . '<p><a class="secondary-button" href="?action=export-login-log-csv' . ($query !== '' ? '&amp;q=' . rawurlencode($query) : '') . '">Экспорт CSV</a></p></div>';
    $content .= '<form class="audit-filter" method="get" action="./" role="search">'
        . '<input type="hidden" name="action" value="login-log">'
        . '<label class="sr-only" for="login-log-q">Поиск по журналу входов</label>'
        . '<input id="login-log-q" type="search" name="q" value="' . h($query) . '" placeholder="Логин, событие, IP…">'
        . '<button class="tool-button" type="submit">Найти</button>'
        . ($query !== '' ? '<a class="secondary-button" href="?action=login-log">Сбросить</a>' : '')
        . '</form>';
    if ($entries === []) {
        $content .= '<p class="empty-note">' . ($query !== '' ? 'По фильтру ничего не найдено.' : 'Журнал входов пока пуст.') . '</p>';
    } else {
        $content .= '<ul class="audit-list">';
        foreach ($entries as $entry) {
            $event = (string) ($entry['event'] ?? '');
            $status = (string) ($entry['status'] ?? '');
            $content .= '<li class="audit-item"><span class="audit-time">' . h(formatDateTime((int) strtotime((string) ($entry['at'] ?? '')))) . '</span>'
                . '<span class="audit-actor">' . h((string) ($entry['username'] ?? '—')) . '</span>'
                . '<span class="audit-action">' . h(loginLogEventLabel($event)) . '</span>'
                . '<span class="audit-details">' . h((string) ($entry['details'] ?? '')) . '</span>'
                . '<span class="audit-client">' . h((string) ($entry['ua'] ?? '—'))
                . (!empty($entry['ip']) ? ' · ' . h((string) $entry['ip']) : '')
                . ($status === 'failure' ? ' · ошибка' : '') . '</span></li>';
        }
        $content .= '</ul>';
    }
    renderPageShell('Журнал входов', $pages, currentUser(), $content);
}

function renderStatusPage(array $pages): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $checks = [];
    foreach (['data' => DATA_DIR, 'статьи' => ARTICLES_DIR, 'временные вложения' => STAGING_DIR, 'значки' => ICONS_DIR, 'история' => HISTORY_DIR, 'черновики' => DRAFTS_DIR] as $label => $directory) {
        $checks[] = [
            'label' => 'Запись: ' . $label,
            'ok' => is_dir($directory) && is_writable($directory),
            'details' => is_dir($directory) ? $directory : 'каталог не найден',
        ];
    }
    $uploadLimit = effectiveUploadLimit();
    $checks[] = [
        'label' => 'Лимит загрузки',
        'ok' => $uploadLimit >= 100 * 1024 * 1024,
        'details' => formatByteSize($uploadLimit) . ' (upload_max_filesize=' . (string) ini_get('upload_max_filesize') . ', post_max_size=' . (string) ini_get('post_max_size') . ')',
    ];
    $checks[] = [
        'label' => 'PHP',
        'ok' => version_compare(PHP_VERSION, '8.2', '>='),
        'details' => PHP_VERSION,
    ];
    $integrity = integrityIssues();
    $checks[] = [
        'label' => 'Целостность данных',
        'ok' => $integrity === [],
        'details' => $integrity === [] ? 'Все каталоги и JSON-файлы в порядке' : implode('; ', array_slice($integrity, 0, 4)),
    ];
    $schemaVersion = 0;
    if (is_file(SCHEMA_FILE)) {
        $schemaData = json_decode((string) @file_get_contents(SCHEMA_FILE), true);
        $schemaVersion = is_array($schemaData) ? (int) ($schemaData['version'] ?? 0) : 0;
    }
    $checks[] = [
        'label' => 'Схема данных',
        'ok' => $schemaVersion >= SCHEMA_VERSION,
        'details' => 'версия ' . $schemaVersion . ' из ' . SCHEMA_VERSION,
    ];
    $contrastReport = themeContrastChecks();
    $contrastFailed = array_values(array_filter($contrastReport, static fn(array $item): bool => empty($item['ok'])));
    $checks[] = [
        'label' => 'Контраст тем (WCAG)',
        'ok' => $contrastFailed === [],
        'details' => $contrastFailed === []
            ? 'Проверено пар: ' . count($contrastReport) . ', все соответствуют порогам'
            : 'Ниже порога: ' . implode('; ', array_map(static fn(array $item): string => $item['theme'] . ': ' . $item['pair'] . ' (' . $item['ratio'] . ')', $contrastFailed)),
    ];
    $auditCheck = verifyAuditChain();
    $checks[] = [
        'label' => 'Цепочка подписей журнала действий',
        'ok' => !empty($auditCheck['ok']),
        'details' => (!empty($auditCheck['ok']) ? 'Проверено записей: ' . (int) $auditCheck['checked'] . ' · ' : 'Ошибка: ') . (string) $auditCheck['reason'],
    ];
    $backupVerification = readBackupVerification();
    $checks[] = [
        'label' => 'Проверка восстановления резервной копии',
        'ok' => $backupVerification === null || !empty($backupVerification['ok']),
        'details' => $backupVerification === null
            ? 'Ещё не выполнялась. Запуск по расписанию: php tools/backup-verify.php'
            : ((string) ($backupVerification['name'] ?? '—') !== '' ? (string) $backupVerification['name'] . ' · ' : '')
                . formatDateTime((int) ($backupVerification['timestamp'] ?? 0)) . ' · ' . (string) ($backupVerification['details'] ?? ''),
    ];
    $libre = getenv('HELP_LIBREOFFICE_BIN');
    $libre = is_string($libre) ? trim($libre) : '';
    $libreFound = $libre !== '' && is_executable($libre);
    if (!$libreFound) {
        foreach (['/usr/bin/libreoffice', '/usr/bin/soffice', '/usr/local/bin/libreoffice'] as $candidate) {
            if (is_executable($candidate)) {
                $libreFound = true;
                $libre = $candidate;
                break;
            }
        }
    }
    $checks[] = [
        'label' => 'Конвертация презентаций',
        'ok' => $libreFound,
        'details' => $libreFound ? $libre : 'LibreOffice не найден — загрузка PPT/PPTX вернёт ошибку',
    ];
    $storage = 0;
    foreach ([ARTICLES_DIR, ICONS_DIR, HISTORY_DIR, DRAFTS_DIR] as $directory) {
        if (!is_dir($directory)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isFile()) {
                $storage += (int) $entry->getSize();
            }
        }
    }
    $attachmentCount = 0;
    foreach ($pages as $page) {
        $attachmentCount += count(listUploads((string) $page['slug']));
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Состояние системы</h1><p>Быстрая проверка окружения после развёртывания или переноса сайта.</p></div>'
        . '<ul class="status-list">';
    foreach ($checks as $check) {
        $content .= '<li class="status-item ' . ($check['ok'] ? 'is-ok' : 'is-bad') . '"><span class="status-mark" aria-hidden="true">' . ($check['ok'] ? '✓' : '!') . '</span>'
            . '<div><strong>' . h($check['label']) . '</strong><span>' . h($check['details']) . '</span></div></li>';
    }
    $zipAvailable = class_exists('ZipArchive');
    $serverCopies = backupListServerCopies(BACKUP_DIR);
    $backupSettings = readSettings();
    $backupKeySet = (string) getenv('HELP_BACKUP_KEY') !== '';
    $content .= '</ul>'
        . '<div class="status-summary"><span>Статей: ' . count($pages) . '</span><span>Вложений: ' . $attachmentCount . '</span><span>Занято: ' . h(formatByteSize($storage)) . '</span></div>'
        . '<section class="management-section backup-policy"><h2>Политика резервных копий</h2>';
    if (!$readOnly) {
        $content .= '<form method="post" action="?action=save-backup-policy" class="stack-form">' . csrfField()
            . '<label>Хранить последних копий<input type="number" name="backup_keep" min="1" max="50" required value="' . (int) ($backupSettings['backup_keep'] ?? BACKUP_KEEP_COUNT) . '"></label>'
            . '<label class="checkbox-label"><input type="checkbox" name="backup_encrypt" value="1"' . (!empty($backupSettings['backup_encrypt']) ? ' checked' : '') . '> Шифровать серверные копии (AES-256-GCM, ключ из HELP_BACKUP_KEY)</label>'
            . '<p class="field-help">Ключ шифрования сейчас ' . ($backupKeySet ? 'задан' : 'не задан') . '. Для каждой копии сохраняется контрольная сумма SHA-256. Автоматическое создание по расписанию: <code>php tools/backup.php --keep=5</code>; проверка восстановления: <code>php tools/backup-verify.php</code>; ротация ключа: <code>php tools/backup-rotate-key.php --old=… --new=…</code>.</p>'
            . '<button class="secondary-button" type="submit">Сохранить политику</button></form>';
    } else {
        $content .= '<p class="field-help">Хранить копий: ' . (int) ($backupSettings['backup_keep'] ?? BACKUP_KEEP_COUNT)
            . '. Шифрование: ' . (!empty($backupSettings['backup_encrypt']) ? 'включено' : 'выключено') . '.</p>';
    }
    $content .= '</section>'
        . '<section class="backup-section"><h2>Резервная копия</h2>'
        . ($zipAvailable
            ? '<p>Скачайте ZIP-архив со статьями, вложениями, историей, настройками и учётными записями или создайте копию на сервере.</p>'
            : '<p>Модуль ZIP в PHP не включён, поэтому будет скачан JSON со статьями, настройками, историей отзывов и списком вложений. Сами файлы вложений нужно копировать с сервера отдельно.</p>')
        . '<div class="backup-actions">';
    if (!$readOnly) {
        $content .= '<a class="primary-button" href="?action=backup">Скачать ' . ($zipAvailable ? 'ZIP-архив' : 'JSON-копию') . '</a>';
    }
    if ($zipAvailable) {
        if (!$readOnly) {
            $content .= '<form method="post" action="?action=create-backup" class="inline-form">' . csrfField()
                . '<button class="secondary-button" type="submit">Создать копию на сервере</button></form>'
                . '<form method="post" action="?action=verify-backup" class="inline-form">' . csrfField()
                . '<button class="secondary-button" type="submit">Проверить восстановление</button></form>';
        }
    }
    $content .= '</div>';
    if ($zipAvailable) {
        $content .= '<h3>Серверные копии</h3>';
        if ($serverCopies === []) {
            $content .= '<p class="empty-note">Серверных копий пока нет.</p>';
        } else {
            $content .= '<ul class="backup-list">';
            foreach ($serverCopies as $copy) {
                $badges = [];
                if (!empty($copy['encrypted'])) {
                    $badges[] = 'зашифрована';
                }
                if (!empty($copy['checksum_ok'])) {
                    $badges[] = 'SHA-256 подтверждена';
                } elseif (is_file(BACKUP_DIR . '/' . $copy['name'] . '.sha256')) {
                    $badges[] = 'контрольная сумма не совпадает';
                }
                $content .= '<li>' . ($readOnly
                    ? '<strong>' . h($copy['name']) . '</strong>'
                    : '<a href="?action=download-backup&amp;name=' . rawurlencode($copy['name']) . '">' . h($copy['name']) . '</a>')
                    . '<span>' . h(formatByteSize($copy['size'])) . ' · ' . h(formatDateTime($copy['time']))
                    . ($badges !== [] ? ' · ' . h(implode(', ', $badges)) : '') . '</span></li>';
            }
            $content .= '</ul>';
        }
        if (!$readOnly) {
        $content .= '<details class="backup-restore"><summary>Восстановить из ZIP-архива</summary>'
            . '<p class="field-help">Восстановление заменит статьи, настройки, учётные записи и журналы данными из архива. Перед заменой автоматически создаётся копия текущих данных в data/backup. Поддерживаются только архивы, созданные этим приложением.</p>'
            . '<form method="post" action="?action=restore-backup" enctype="multipart/form-data" class="stack-form" data-confirm="Восстановить данные из архива? Текущие данные будут заменены.">' . csrfField()
            . '<label>ZIP-архив<input type="file" name="archive" accept=".zip,.enc,application/zip,application/octet-stream" required></label>'
            . '<label class="checkbox-label"><input type="checkbox" name="confirm" value="1" required> Понимаю, что текущие данные будут заменены</label>'
            . '<button class="danger-button" type="submit">Восстановить данные</button></form>'
            . '<p class="fine-print">Для больших архивов или восстановления без браузера используйте CLI: <code>php tools/restore-backup.php archive.zip</code>.</p></details>';
        }
    }
    $content .= '</section>';
    renderPageShell('Состояние системы', $pages, $user, $content);
}

function renderSearchInsights(array $pages): void
{
    $user = requireAdminRead();
    $entries = searchLogEntries();
    $queries = [];
    $zero = [];
    foreach ($entries as $entry) {
        $query = trim(lowerText((string) ($entry['query'] ?? '')));
        if ($query === '') {
            continue;
        }
        $queries[$query] = ($queries[$query] ?? 0) + 1;
        if ((int) ($entry['results'] ?? 0) === 0) {
            $zero[$query] = ($zero[$query] ?? 0) + 1;
        }
    }
    arsort($queries);
    arsort($zero);
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Поисковые запросы</h1><p>Что ищут сотрудники и по каким темам ничего не находится.</p></div>';
    $content .= '<div class="insight-columns"><section><h2>Без результатов</h2>';
    if ($zero === []) {
        $content .= '<p class="empty-note">Запросов без результатов пока нет.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($zero, 0, 30, true) as $query => $count) {
            $content .= '<li><span>' . h($query) . '</span><strong>' . $count . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section><section><h2>Частые запросы</h2>';
    if ($queries === []) {
        $content .= '<p class="empty-note">Статистика появится после первых поисков.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($queries, 0, 30, true) as $query => $count) {
            $content .= '<li><span>' . h($query) . '</span><strong>' . $count . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section></div>'
        . '<section class="management-section synonyms-section"><h2>Синонимы для поиска</h2>'
        . '<p class="fine-print">Укажите группы слов через запятую: запрос по любому слову группы найдёт статьи с остальными. Например: принтер, печать, мфу.</p>'
        . '<form method="post" action="?action=save-synonyms" class="stack-form">' . csrfField()
        . '<label>Группы синонимов<textarea name="synonyms" rows="6" spellcheck="false">' . h(implode("\n", array_map(static fn(array $group): string => implode(', ', $group), readSynonyms()))) . '</textarea></label>'
        . '<button class="primary-button" type="submit">Сохранить синонимы</button></form></section>';
    renderPageShell('Поисковые запросы', $pages, $user, $content);
}

function renderAccountPage(array $pages, string $flash = '', string $flashKind = 'success'): void
{
    $user = requireAuthenticated();
    $client = describeUserAgent();
    $loginInfo = $_SESSION['login_info'] ?? null;
    $currentUa = is_array($loginInfo) && isset($loginInfo['ua']) ? (string) $loginInfo['ua'] : $client['label'];
    $loginAt = is_array($loginInfo) ? (int) ($loginInfo['at'] ?? 0) : 0;
    $prevAt = is_array($loginInfo) ? (int) ($loginInfo['prev_at'] ?? 0) : 0;
    $prevUa = is_array($loginInfo) ? (string) ($loginInfo['prev_ua'] ?? '') : '';
    $uaChanged = is_array($loginInfo) && !empty($loginInfo['ua_changed']);
    $sessionSection = '<section class="management-section account-section account-session"><h2>Последний вход</h2>'
        . '<dl class="session-facts">'
        . '<div><dt>Текущий сеанс</dt><dd>' . h($currentUa) . ($loginAt > 0 ? ' · ' . h(formatDateTime($loginAt)) : '') . '</dd></div>'
        . '<div><dt>Предыдущий вход</dt><dd>' . ($prevAt > 0 ? h(formatDateTime($prevAt)) . ($prevUa !== '' ? ' · ' . h($prevUa) : '') : 'Данных пока нет') . '</dd></div>'
        . '</dl>';
    if ($uaChanged) {
        $sessionSection .= '<p class="session-warning" role="status">Вход выполнен с другого браузера или устройства. Если это были не вы, смените пароль.</p>';
    }
    $sessionSection .= '<p class="fine-print">Браузер, ОС и тип устройства определяются приблизительно по заголовку User-Agent. IP-адрес в учётной записи не хранится; для сравнения используется короткий хеш браузера.</p>';
    $currentSid = (string) ($_SESSION['sid'] ?? '');
    $activeSessions = [];
    foreach (readActiveSessions() as $sid => $entry) {
        if (is_array($entry) && (string) ($entry['username'] ?? '') === (string) $user['username']) {
            $activeSessions[$sid] = $entry;
        }
    }
    uasort($activeSessions, static fn(array $a, array $b): int => (int) ($b['last_seen'] ?? 0) <=> (int) ($a['last_seen'] ?? 0));
    $sessionSection .= '<h3>Активные сеансы</h3>';
    if ($activeSessions === []) {
        $sessionSection .= '<p class="empty-note">Список сеансов пока пуст — он заполняется при следующем входе.</p>';
    } else {
        $sessionSection .= '<ul class="session-list">';
        foreach ($activeSessions as $sid => $entry) {
            $isCurrent = $sid === $currentSid;
            $sessionSection .= '<li class="session-item' . ($isCurrent ? ' is-current' : '') . '"><div><strong>' . h((string) ($entry['ua'] ?? 'Браузер')) . '</strong>'
                . '<span class="field-help">Вход: ' . h(formatDateTime((int) ($entry['created'] ?? 0))) . ' · активность: ' . h(formatDateTime((int) ($entry['last_seen'] ?? 0)))
                . (!empty($entry['ip']) ? ' · ' . h((string) $entry['ip']) : '') . '</span></div>';
            if ($isCurrent) {
                $sessionSection .= '<span class="session-current">Текущий сеанс</span>';
            } else {
                $sessionSection .= '<form method="post" action="?action=revoke-session" class="inline-form" data-confirm="Завершить этот сеанс?">' . csrfField()
                    . '<input type="hidden" name="sid" value="' . h((string) $sid) . '">'
                    . '<button class="tool-button" type="submit">Завершить</button></form>';
            }
            $sessionSection .= '</li>';
        }
        $sessionSection .= '</ul>';
    }
    $sessionSection .= '</section>';
    $content = $flash !== '' ? renderMessage($flash, $flashKind) : '';
    $newBackupCodes = is_array($_SESSION['new_backup_codes'] ?? null) ? $_SESSION['new_backup_codes'] : [];
    unset($_SESSION['new_backup_codes']);
    if ($newBackupCodes !== []) {
        $content .= '<section class="management-section backup-codes-reveal"><h2>Резервные коды 2FA</h2>'
            . '<p class="field-help">Сохраните коды в надёжном месте. Каждый код можно использовать один раз; повторно они не показываются.</p>'
            . '<ul class="backup-codes-list">';
        foreach ($newBackupCodes as $backupCode) {
            $content .= '<li><code>' . h((string) $backupCode) . '</code></li>';
        }
        $content .= '</ul></section>';
    }
    $accountRecord = [];
    foreach (readUsers() as $candidate) {
        if (is_array($candidate) && isset($candidate['username']) && hash_equals((string) $candidate['username'], (string) $user['username'])) {
            $accountRecord = $candidate;
            break;
        }
    }
    $totpEnabled = !empty($accountRecord['totp_enabled']) && trim((string) ($accountRecord['totp_secret'] ?? '')) !== '';
    if ($totpEnabled) {
        $twoFactorSection = '<section class="management-section account-section account-2fa"><h2>Двухфакторная аутентификация</h2>'
            . '<p class="field-help">Включена. При входе потребуется шестизначный код из приложения-аутентификатора или резервный код. Осталось резервных кодов: ' . count((array) ($accountRecord['backup_codes'] ?? [])) . '.</p>'
            . '<form method="post" action="?action=regenerate-backup-codes" class="inline-form" data-confirm="Создать новые резервные коды? Прежние перестанут работать.">' . csrfField()
            . '<button class="secondary-button" type="submit">Пересоздать резервные коды</button></form>'
            . '<form method="post" action="?action=disable-2fa" class="stack-form">' . csrfField()
            . '<label>Текущий пароль<input type="password" name="current_password" required autocomplete="current-password"></label>'
            . '<label>Код из приложения<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" placeholder="123456"></label>'
            . '<button class="secondary-button" type="submit">Отключить 2FA</button></form></section>';
    } else {
        $setupSecret = (string) ($_SESSION['totp_setup_secret'] ?? '');
        if ($setupSecret === '') {
            $setupSecret = base32Encode(random_bytes(20));
            $_SESSION['totp_setup_secret'] = $setupSecret;
        }
        $secretGroups = trim(chunk_split($setupSecret, 4, ' '));
        $provisioningUri = totpProvisioningUri($setupSecret, (string) $user['username']);
        $twoFactorSection = '<section class="management-section account-section account-2fa"><h2>Двухфакторная аутентификация</h2>'
            . '<p class="field-help">Защитите административную учётную запись кодом из приложения-аутентификатора (Google Authenticator, Microsoft Authenticator, 1Password и др.).</p>'
            . '<ol class="two-factor-steps"><li>Добавьте ключ в приложение вручную или откройте ссылку <a href="' . h($provisioningUri) . '">otpauth://…</a>.</li>'
            . '<li>Ключ: <code class="totp-secret">' . h($secretGroups) . '</code></li>'
            . '<li>Введите шестизначный код из приложения и подтвердите.</li></ol>'
            . '<form method="post" action="?action=enable-2fa" class="stack-form">' . csrfField()
            . '<label>Код из приложения<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" required placeholder="123456"></label>'
            . '<button class="primary-button" type="submit">Включить 2FA</button></form></section>';
    }
    $content .= '<div class="editor-heading"><a class="back-link" href="./">← К статьям</a><h1>Учётная запись</h1>'
        . '<p>Вы вошли как <strong>' . h((string) $user['username']) . '</strong>. Здесь можно сменить пароль и завершить сеансы на других устройствах.</p></div>'
        . $sessionSection
        . '<section class="management-section account-section"><h2>Смена пароля</h2>'
        . '<form method="post" action="?action=change-password" class="stack-form">' . csrfField()
        . '<label>Текущий пароль<input type="password" name="current_password" required autocomplete="current-password"></label>'
        . '<label>Новый пароль<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>'
        . '<label>Повторите новый пароль<input type="password" name="password_confirmation" required minlength="12" autocomplete="new-password"></label>'
        . '<button class="primary-button" type="submit">Сменить пароль</button>'
        . '</form><p class="fine-print">После смены пароля все другие сеансы этой учётной записи завершатся.</p></section>'
        . $twoFactorSection
        . '<section class="management-section account-section"><h2>Завершить другие сеансы</h2>'
        . '<p class="fine-print">Текущий сеанс останется активным. Остальные устройства потребуют повторного входа.</p>'
        . '<form method="post" action="?action=logout-all" data-confirm="Завершить все другие сеансы этой учётной записи?">' . csrfField()
        . '<button class="secondary-button" type="submit">Выйти на всех устройствах</button></form></section>';
    $passkeys = is_array($accountRecord['webauthn'] ?? null) ? array_values($accountRecord['webauthn']) : [];
    $passkeySection = '<section class="management-section account-section account-passkeys"><h2>Passkeys (WebAuthn)</h2>'
        . '<p class="field-help">Passkey позволяет входить с отпечатком пальца, лицом или PIN устройства без пароля. TOTP при этом можно оставить как резервный способ.</p>';
    if ($passkeys === []) {
        $passkeySection .= '<p class="empty-note">Passkeys пока не добавлены.</p>';
    } else {
        $passkeySection .= '<ul class="management-list passkey-list">';
        foreach ($passkeys as $passkey) {
            $passkeyId = (string) ($passkey['id'] ?? '');
            $passkeySection .= '<li><div><strong>' . h((string) ($passkey['name'] ?? 'Passkey')) . '</strong>'
                . '<span class="field-help">Добавлен ' . h(formatDateTime((int) ($passkey['created_at'] ?? 0)))
                . (!empty($passkey['last_used_at']) ? ' · использован ' . h(formatDateTime((int) $passkey['last_used_at'])) : '')
                . '</span></div>'
                . '<form method="post" action="?action=webauthn-remove" class="inline-form" data-confirm="Удалить этот passkey?">' . csrfField()
                . '<input type="hidden" name="credential" value="' . h($passkeyId) . '">'
                . '<button class="danger-button" type="submit">Удалить</button></form></li>';
        }
        $passkeySection .= '</ul>';
    }
    $passkeySection .= '<form class="stack-form" data-passkey-register-form>' . csrfField()
        . '<label>Название устройства<input name="passkey_name" maxlength="60" placeholder="Ноутбук, телефон…"></label>'
        . '<p class="field-help" data-passkey-status role="status" aria-live="polite"></p>'
        . '<button class="primary-button" type="button" data-passkey-register>Добавить passkey</button></form></section>';
    $content .= $passkeySection;
    renderPageShell('Учётная запись', $pages, $user, $content);
}

function renderLinkCheckPage(array $pages): void
{
    $user = requireAdminRead();
    $readOnly = ($user['role'] ?? '') === 'observer';
    $broken = brokenInternalLinks($pages);
    $titles = [];
    foreach ($pages as $page) {
        $titles[$page['slug']] = $page['title'];
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Битые ссылки</h1>'
        . '<p>Внутренние ссылки вида <code>[[адрес]]</code>, которые ведут на несуществующие статьи.</p></div>';
    if ($broken === []) {
        $content .= '<p class="empty-note">Битых внутренних ссылок нет. Все переходы между статьями работают.</p>';
    } else {
        $content .= '<ul class="link-check-list">';
        foreach ($broken as $slug => $missing) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($slug) . '">' . h($titles[$slug] ?? $slug) . '</a>'
                . '<span class="link-check-slug">' . h($slug) . '</span></div><ul>';
            foreach ($missing as $target) {
                $content .= '<li><code>[[' . h($target) . ']]</code><span>статья не найдена</span></li>';
            }
            $content .= '</ul>' . ($readOnly ? '' : '<a class="tool-button" href="?action=edit&amp;page=' . rawurlencode($slug) . '">Исправить</a>') . '</li>';
        }
        $content .= '</ul>';
    }
    $external = readExternalLinkResults();
    $content .= '<section class="management-section external-links"><h2>Внешние ссылки</h2>'
        . '<p class="field-help">Проверка отправляет HTTP-запрос к внешним адресам из статей (с таймаутом, без проверки локальных и служебных адресов). Результат сохраняется до следующей проверки.</p>'
        . ($readOnly ? '' : '<form method="post" action="?action=check-external-links" class="inline-form">' . csrfField()
        . '<button class="secondary-button" type="submit">Проверить внешние ссылки</button></form>');
    if ($external === []) {
        $content .= '<p class="empty-note">Внешние ссылки ещё не проверялись.</p>';
    } elseif (empty($external['results'])) {
        $content .= '<p class="empty-note">В статьях нет внешних ссылок.</p>';
    } else {
        $content .= '<p class="field-help">Проверено: ' . h(formatDateTime((int) ($external['checked_at'] ?? 0))) . '</p><ul class="link-check-list">';
        foreach ($external['results'] as $item) {
            $isOk = !empty($item['ok']);
            $content .= '<li class="link-check-item ' . ($isOk ? 'is-ok' : 'is-bad') . '"><div><a href="' . h((string) $item['url']) . '" target="_blank" rel="noopener noreferrer">' . h((string) $item['url']) . '</a>'
                . '<span class="link-check-status">' . ($isOk ? 'доступна' : 'недоступна') . ' · ' . h((string) ($item['note'] ?? '')) . '</span></div><span class="field-help">В статьях: ';
            $sources = [];
            foreach ((array) ($item['sources'] ?? []) as $source) {
                $sources[] = '<a href="?page=' . rawurlencode((string) ($source['slug'] ?? '')) . '">' . h((string) ($source['title'] ?? ($source['slug'] ?? ''))) . '</a>';
            }
            $content .= implode(', ', $sources) . '</span></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';
    renderPageShell('Битые ссылки', $pages, $user, $content);
}

function renderReadingInsights(array $pages): void
{
    $user = requireAdminRead();
    $views = readPageViews();
    $deviceTotals = [];
    $browserTotals = [];
    foreach ($views as $viewEntry) {
        if (!is_array($viewEntry)) {
            continue;
        }
        foreach ((is_array($viewEntry['devices'] ?? null) ? $viewEntry['devices'] : []) as $name => $count) {
            if (is_string($name) && $name !== '') {
                $deviceTotals[$name] = ($deviceTotals[$name] ?? 0) + (int) $count;
            }
        }
        foreach ((is_array($viewEntry['browsers'] ?? null) ? $viewEntry['browsers'] : []) as $name => $count) {
            if (is_string($name) && $name !== '') {
                $browserTotals[$name] = ($browserTotals[$name] ?? 0) + (int) $count;
            }
        }
    }
    arsort($deviceTotals);
    arsort($browserTotals);
    $rows = [];
    foreach ($pages as $page) {
        $entry = $views[$page['slug']] ?? [];
        $rows[] = $page + [
            'views' => (int) ($entry['views'] ?? 0),
            'last_viewed' => (int) ($entry['last_viewed'] ?? 0),
        ];
    }
    $popular = $rows;
    usort($popular, static fn(array $a, array $b): int => $b['views'] <=> $a['views']);
    $forgotten = array_values(array_filter($rows, static fn(array $row): bool => $row['views'] === 0));
    usort($forgotten, static fn(array $a, array $b): int => strcasecmp($a['title'], $b['title']));
    $recent = array_values(array_filter($rows, static fn(array $row): bool => $row['last_viewed'] > 0));
    usort($recent, static fn(array $a, array $b): int => $b['last_viewed'] <=> $a['last_viewed']);
    $total = 0;
    foreach ($rows as $row) {
        $total += $row['views'];
    }
    $content = '<div class="editor-heading"><a class="back-link" href="?action=admin">← В админку</a><h1>Статистика чтения</h1>'
        . '<p>Просмотры статей считаются локально, без внешних сервисов. Повторное открытие одной статьи в течение 30 минут и заходы ботов не учитываются.</p>'
        . '<p><a class="secondary-button" href="?action=export-reading-csv">Экспорт статистики в CSV</a></p></div>'
        . '<div class="status-summary"><span>Всего просмотров: ' . $total . '</span><span>Статей: ' . count($rows) . '</span>'
        . '<span>Без просмотров: ' . count($forgotten) . '</span></div>'
        . '<div class="insight-columns"><section><h2>Популярные статьи</h2>';
    if ($popular === [] || $total === 0) {
        $content .= '<p class="empty-note">Статистика появится после первых просмотров.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($popular, 0, 20) as $row) {
            $content .= '<li><span><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a></span><strong>' . $row['views'] . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section><section><h2>Недавно открывали</h2>';
    if ($recent === []) {
        $content .= '<p class="empty-note">Пока нет данных о просмотрах.</p>';
    } else {
        $content .= '<ol class="insight-list">';
        foreach (array_slice($recent, 0, 20) as $row) {
            $content .= '<li><span><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a></span><strong>' . h(formatDateTime($row['last_viewed'])) . '</strong></li>';
        }
        $content .= '</ol>';
    }
    $content .= '</section></div><section class="management-section forgotten-section"><h2>Статьи без просмотров</h2>';
    if ($forgotten === []) {
        $content .= '<p class="empty-note">У всех статей уже есть просмотры.</p>';
    } else {
        $content .= '<ul class="link-check-list compact">';
        foreach ($forgotten as $row) {
            $content .= '<li class="link-check-item"><div><a href="?page=' . rawurlencode($row['slug']) . '">' . h($row['title']) . '</a>'
                . '<span class="link-check-slug">' . h((string) $row['category']) . '</span></div></li>';
        }
        $content .= '</ul>';
    }
    $content .= '</section>';
    $deviceNames = ['компьютер' => 'Компьютер', 'смартфон' => 'Смартфон', 'планшет' => 'Планшет', 'бот' => 'Бот'];
    $renderBreakdown = static function (array $totals, array $labels = []): string {
        $sum = array_sum($totals);
        if ($sum <= 0) {
            return '<p class="empty-note">Данных пока нет — они появятся после первых просмотров.</p>';
        }
        $html = '<ol class="insight-list">';
        foreach ($totals as $name => $count) {
            $label = $labels[(string) $name] ?? (string) $name;
            $percent = (int) round(((int) $count / $sum) * 100);
            $html .= '<li><span>' . h($label) . '</span><strong>' . (int) $count . ' · ' . $percent . '%</strong></li>';
        }
        return $html . '</ol>';
    };
    $content .= '<section class="management-section reader-clients"><h2>Устройства и браузеры читателей</h2>'
        . '<p class="fine-print">Определяются приблизительно по заголовку User-Agent. Учитываются только просмотры, записанные после появления разбора; боты и краулеры в статистику не попадают.</p>'
        . '<div class="insight-columns"><section><h2>Устройства</h2>' . $renderBreakdown($deviceTotals, $deviceNames) . '</section>'
        . '<section><h2>Браузеры</h2>' . $renderBreakdown($browserTotals) . '</section></div></section>';
    renderPageShell('Статистика чтения', $pages, $user, $content);
}

function renderArticleFeedback(string $slug): string
{
    $stats = feedbackStatsFor($slug);
    $myVote = feedbackVoteFor($slug, feedbackVoterId(true));
    $myHelpful = $myVote !== null ? !empty($myVote['helpful']) : null;
    $myComment = $myVote !== null ? (string) ($myVote['comment'] ?? '') : '';
    $voteNote = '';
    if ($myVote !== null) {
        $voteNote = '<p class="feedback-your-vote" data-feedback-your-vote>Ваш голос: <strong>'
            . ($myHelpful ? '«Да, помогла»' : '«Нет, нужна доработка»')
            . '</strong>. Можно выбрать другой вариант — прежний голос заменится, а счётчики обновятся.</p>';
    }
    $choice = static function (bool $value) use ($myHelpful): string {
        $selected = $myHelpful === $value;
        return '<button class="feedback-choice' . ($selected ? ' is-selected' : '') . '" type="submit" name="helpful" value="' . ($value ? '1' : '0') . '">'
            . ($value ? 'Да, помогла' : 'Нет, нужна доработка')
            . ($selected ? '<span class="visually-hidden"> — ваш выбор</span>' : '')
            . '</button>';
    };
    $html = '<section class="article-feedback" aria-labelledby="feedback-title" data-feedback-slug="' . h($slug) . '">'
        . '<div class="article-feedback-head"><h2 id="feedback-title">Статья помогла?</h2>'
        . '<p class="feedback-totals" aria-label="Статистика отзывов">'
        . '<span class="feedback-total feedback-total-positive" title="Отметили «помогла»"><span aria-hidden="true">👍</span> Плюсы: <strong data-feedback-helpful>' . (int) $stats['helpful'] . '</strong></span>'
        . '<span class="feedback-total feedback-total-negative" title="Отметили «нужна доработка»"><span aria-hidden="true">👎</span> Минусы: <strong data-feedback-unhelpful>' . (int) $stats['unhelpful'] . '</strong></span>'
        . '</p></div>'
        . $voteNote
        . '<form method="post" action="?action=feedback" class="feedback-form" data-feedback-form>' . csrfField()
        . '<input type="hidden" name="slug" value="' . h($slug) . '">'
        . '<div class="feedback-choices">'
        . $choice(true)
        . $choice(false)
        . '</div>'
        . '<label class="feedback-comment-field">Комментарий (необязательно)<textarea name="comment" rows="2" maxlength="800" placeholder="Что оказалось непонятным или устарело?">' . h($myComment) . '</textarea></label>'
        . '</form>';
    $user = currentUser();
    if ($user !== null && ($user['role'] ?? '') === 'admin') {
        $html .= '<details class="feedback-manual"><summary>Изменить статистику вручную</summary>'
            . feedbackStatsForm($slug, $stats, 'page')
            . '</details>';
    }
    return $html . '</section>';
}


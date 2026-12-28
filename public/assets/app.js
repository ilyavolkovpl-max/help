(() => {
  const search = document.querySelector('#page-search');
  const pageLinks = document.querySelector('#page-links');
  const results = document.querySelector('#search-results');
  const count = document.querySelector('#search-count');
  const empty = document.querySelector('#search-empty');
  const status = document.querySelector('#search-status');

  if (search && pageLinks && results && count && empty && status) {
    const links = [...pageLinks.querySelectorAll('.page-link')];
    const normalize = (value) => value.toLocaleLowerCase('ru').replace(/ё/g, 'е').replace(/\s+/g, ' ').trim();
    const ruStem = (word) => {
      if (!word || /^[a-z0-9]+$/.test(word)) return word;
      if (word.length < 4) return word;
      const perfective = ['ироваться', 'ировать', 'ываться', 'ывать', 'оваться', 'овать', 'еваться', 'евать', 'аться', 'яться', 'иться', 'еться', 'ться'];
      for (const suffix of perfective) {
        if (word.endsWith(suffix) && word.length - suffix.length >= 3) return word.slice(0, -suffix.length);
      }
      const suffixes = ['иями', 'ями', 'ами', 'ией', 'иям', 'ием', 'иях', 'ев', 'ов', 'ие', 'ье', 'еи', 'ии', 'ей', 'ой', 'ий', 'ый', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие', 'ую', 'юю', 'ах', 'ях', 'ом', 'ем', 'ам', 'ям', 'у', 'ю', 'а', 'я', 'о', 'е', 'ы', 'и', 'ь'];
      for (const suffix of suffixes) {
        if (word.endsWith(suffix) && word.length - suffix.length >= 3) return word.slice(0, -suffix.length);
      }
      return word;
    };
    const synonymGroups = [];
    try {
      const node = document.querySelector('[data-search-synonyms]');
      const parsed = node ? JSON.parse(node.textContent || '[]') : [];
      if (Array.isArray(parsed)) {
        for (const group of parsed) {
          if (Array.isArray(group) && group.length >= 2) {
            synonymGroups.push(group.map((word) => normalize(String(word))).filter(Boolean));
          }
        }
      }
    } catch {
      // Synonyms are optional.
    }
    const tokenVariants = (token) => {
      const variants = new Set([token]);
      for (const group of synonymGroups) {
        if (group.some((word) => word === token || word.includes(token) || token.includes(word))) {
          for (const word of group) variants.add(word);
        }
      }
      return [...variants];
    };
    const tokenMatches = (text, token, stemsText = '') => tokenVariants(token).some((variant) => {
      if (text.includes(variant) || stemsText.includes(variant)) return true;
      const stem = ruStem(variant);
      return stem.length >= 3 && (text.includes(stem) || stemsText.includes(stem));
    });
    const logSearch = (() => {
      let timer = null;
      let lastLogged = '';
      const csrf = document.querySelector('meta[name="csrf"]')?.content || '';
      return (query, matches) => {
        if (timer !== null) window.clearTimeout(timer);
        if (query.length < 2 || query === lastLogged) return;
        timer = window.setTimeout(async () => {
          timer = null;
          lastLogged = query;
          try {
            const data = new FormData();
            data.append('csrf', csrf);
            data.append('query', query);
            data.append('results', String(matches));
            await fetch('?action=mark-search', { method: 'POST', body: data, credentials: 'same-origin' });
          } catch {
            // Search analytics are best-effort.
          }
        }, 1400);
      };
    })();

    const matchRange = (text, tokens) => {
      const lowered = normalize(text);
      const occurrences = tokens.map((token) => {
        const positions = [];
        let position = lowered.indexOf(token);
        while (position >= 0) {
          positions.push(position);
          position = lowered.indexOf(token, position + token.length);
        }
        return positions;
      });

      let bestRange = null;
      for (const anchorPositions of occurrences) {
        for (const anchor of anchorPositions) {
          const nearest = occurrences.map((positions) => positions.reduce(
            (closest, position) => Math.abs(position - anchor) < Math.abs(closest - anchor) ? position : closest,
            positions[0],
          ));
          const start = Math.min(...nearest);
          const end = Math.max(...nearest.map((position, index) => position + tokens[index].length));
          if (bestRange === null || end - start < bestRange.end - bestRange.start) {
            bestRange = { start, end };
          }
        }
      }
      return bestRange;
    };

    const makeSnippet = (text, tokens) => {
      const range = matchRange(text, tokens);
      const start = range === null ? 0 : Math.max(0, range.start - 48);
      const end = Math.min(text.length, Math.max(start + 156, (range?.end || start) + 52));
      return `${start > 0 ? '…' : ''}${text.slice(start, end).trim()}${end < text.length ? '…' : ''}`;
    };

    const appendHighlighted = (element, text, tokens) => {
      const lowered = normalize(text);
      const matches = [];
      for (const token of tokens) {
        let position = lowered.indexOf(token);
        while (position >= 0) {
          matches.push({ token, position });
          position = lowered.indexOf(token, position + token.length);
        }
      }
      matches.sort((left, right) => left.position - right.position);

      if (matches.length === 0) {
        element.textContent = text;
        return;
      }

      let cursor = 0;
      for (const match of matches) {
        if (match.position < cursor) continue;
        element.append(document.createTextNode(text.slice(cursor, match.position)));
        const highlight = document.createElement('mark');
        highlight.textContent = text.slice(match.position, match.position + match.token.length);
        element.append(highlight);
        cursor = match.position + match.token.length;
      }
      element.append(document.createTextNode(text.slice(cursor)));
    };

    const renderServerResults = (items, query) => {
      const tokens = normalize(query).split(' ').filter(Boolean);
      results.replaceChildren();
      for (const item of items) {
        const result = document.createElement('a');
        result.className = 'search-result';
        result.href = `?page=${encodeURIComponent(item.slug)}`;
        const title = document.createElement('span');
        title.className = 'search-result-title';
        title.innerHTML = item.titleHtml || '';
        const context = document.createElement('span');
        context.className = 'search-result-context';
        context.innerHTML = item.snippetHtml || '';
        const meta = document.createElement('span');
        meta.className = 'search-result-meta';
        meta.textContent = [item.category, item.typeLabel, ...(Array.isArray(item.tags) ? item.tags.map((tag) => `#${tag}`) : [])]
          .filter(Boolean)
          .join(' · ');
        result.append(title, meta, context);
        results.append(result);
      }
      if (items.length === 0) {
        const suggestions = [];
        const prefixes = tokens.map((token) => token.slice(0, 3)).filter((prefix) => prefix.length >= 2);
        for (const link of links) {
          const titleText = normalize(link.dataset.title || link.textContent || '');
          if (prefixes.some((prefix) => titleText.includes(prefix))) suggestions.push(link);
          if (suggestions.length >= 3) break;
        }
        if (suggestions.length > 0) {
          const box = document.createElement('div');
          box.className = 'search-suggestions';
          const heading = document.createElement('p');
          heading.className = 'search-suggestions-title';
          heading.textContent = 'Возможно, вы искали';
          box.append(heading);
          for (const link of suggestions) {
            const suggestion = document.createElement('a');
            suggestion.className = 'search-result';
            suggestion.href = link.href;
            const title = document.createElement('span');
            title.className = 'search-result-title';
            title.textContent = link.dataset.title || link.textContent || '';
            suggestion.append(title);
            box.append(suggestion);
          }
          results.append(box);
        }
      }
      count.textContent = `Найдено: ${items.length}`;
      empty.hidden = items.length > 0 || results.querySelector('.search-suggestions') !== null;
      status.textContent = items.length === 0 ? 'По запросу ничего не найдено.' : `Найдено статей: ${items.length}.`;
      logSearch(normalize(query), items.length);
    };

    let serverRequest = 0;
    let serverTimer = null;
    const filterPagesLocal = () => {
      const query = search.value.trim();
      const tokens = normalize(query).split(' ').filter(Boolean);
      const searching = tokens.length > 0;
      pageLinks.hidden = searching;
      results.hidden = !searching;
      count.hidden = !searching;
      empty.hidden = true;
      results.replaceChildren();
      search.setAttribute('aria-expanded', String(searching));

      if (!searching) {
        status.textContent = '';
        return;
      }

      const scored = [];
      for (const link of links) {
        const text = normalize(link.dataset.search || link.textContent || '');
        const stemsText = normalize(link.dataset.searchStems || '');
        if (!tokens.every((token) => tokenMatches(text, token, stemsText))) continue;
        const titleText = normalize(link.dataset.title || '');
        let score = 0;
        for (const token of tokens) {
          const stem = ruStem(token);
          if (titleText.includes(token) || (stem.length >= 3 && titleText.includes(stem))) score += 12;
          else if (titleText.includes(token.slice(0, 4))) score += 5;
          const occurrences = text.split(token).length - 1;
          score += Math.min(occurrences, 5);
          if (tokenMatches(titleText, token, '')) score += 4;
        }
        scored.push({ link, score });
      }
      scored.sort((left, right) => right.score - left.score
        || (left.link.dataset.title || '').localeCompare(right.link.dataset.title || '', 'ru'));
      const matches = scored.map((entry) => entry.link);

      for (const link of matches) {
        const result = document.createElement('a');
        result.className = 'search-result';
        result.href = link.href;

        const title = document.createElement('span');
        title.className = 'search-result-title';
        title.textContent = link.dataset.title || link.textContent || '';

        const context = document.createElement('span');
        context.className = 'search-result-context';
        appendHighlighted(context, makeSnippet(link.dataset.search || '', tokens), tokens);

        result.append(title, context);
        results.append(result);
      }

      if (matches.length === 0) {
        const suggestions = [];
        const prefixes = tokens.map((token) => token.slice(0, 3)).filter((prefix) => prefix.length >= 2);
        for (const link of links) {
          const titleText = normalize(link.dataset.title || link.textContent || '');
          if (prefixes.some((prefix) => titleText.includes(prefix))) {
            suggestions.push(link);
          }
          if (suggestions.length >= 3) break;
        }
        if (suggestions.length > 0) {
          const box = document.createElement('div');
          box.className = 'search-suggestions';
          const heading = document.createElement('p');
          heading.className = 'search-suggestions-title';
          heading.textContent = 'Возможно, вы искали';
          box.append(heading);
          for (const link of suggestions) {
            const suggestion = document.createElement('a');
            suggestion.className = 'search-result';
            suggestion.href = link.href;
            const title = document.createElement('span');
            title.className = 'search-result-title';
            title.textContent = link.dataset.title || link.textContent || '';
            suggestion.append(title);
            box.append(suggestion);
          }
          results.append(box);
        }
      }

      count.textContent = `Найдено: ${matches.length}`;
      empty.hidden = matches.length > 0 || results.querySelector('.search-suggestions') !== null;
      status.textContent = matches.length === 0
        ? 'По запросу ничего не найдено.'
        : `Найдено статей: ${matches.length}.`;
      logSearch(normalize(query), matches.length);
    };

    const filterPages = () => {
      const query = search.value.trim();
      const searching = query.length > 0;
      pageLinks.hidden = searching;
      results.hidden = !searching;
      count.hidden = !searching;
      empty.hidden = true;
      search.setAttribute('aria-expanded', String(searching));
      if (!searching) {
        results.replaceChildren();
        status.textContent = '';
        return;
      }
      const requestId = ++serverRequest;
      if (serverTimer !== null) window.clearTimeout(serverTimer);
      serverTimer = window.setTimeout(async () => {
        serverTimer = null;
        try {
          const response = await fetch(`?action=search-api&q=${encodeURIComponent(query)}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
          });
          if (!response.ok) throw new Error('search unavailable');
          const payload = await response.json();
          if (requestId !== serverRequest || search.value.trim() !== query) return;
          if (!payload || !Array.isArray(payload.results)) throw new Error('bad payload');
          renderServerResults(payload.results, query);
        } catch {
          if (requestId !== serverRequest) return;
          filterPagesLocal();
        }
      }, 160);
    };

    search.addEventListener('input', filterPages);
    results.addEventListener('click', () => {});
  }

  try {
    const submittedDraftKey = window.localStorage.getItem('help-editor-draft:submitted');
    if (submittedDraftKey) {
      window.localStorage.removeItem('help-editor-draft:submitted');
      if (!document.querySelector('#editor-form')) {
        window.localStorage.removeItem(submittedDraftKey);
      }
    }
  } catch {
    // Drafts are optional; ignore browsers without localStorage.
  }

  const editorForm = document.querySelector('#editor-form');
  if (editorForm) {
    const uploadInput = editorForm.querySelector('[data-attachment-upload]');
    const attachmentList = editorForm.querySelector('#attachment-list');
    const textarea = editorForm.querySelector('#editor-content');
    const titleInput = editorForm.querySelector('input[name="title"]');
    const slugInput = editorForm.querySelector('input[name="slug"]');
    const attachmentStatus = editorForm.querySelector('#attachment-status');
    const uploadProgress = editorForm.querySelector('[data-upload-progress]');
    const editorState = editorForm.querySelector('[data-editor-state]');
    const csrf = editorForm.querySelector('input[name="csrf"]')?.value || '';
    const draftBar = editorForm.querySelector('[data-draft-bar]');
    const draftStatus = editorForm.querySelector('[data-draft-status]');
    const discardDraftButton = editorForm.querySelector('[data-discard-draft]');
    const linkComposer = editorForm.querySelector('[data-link-composer]');
    const linkTitle = linkComposer?.querySelector('[data-link-title]');
    const linkPageField = linkComposer?.querySelector('[data-link-page-field]');
    const linkUrlField = linkComposer?.querySelector('[data-link-url-field]');
    const linkPage = linkComposer?.querySelector('[data-link-page]');
    const linkUrl = linkComposer?.querySelector('[data-link-url]');
    const linkText = linkComposer?.querySelector('[data-link-text]');
    const linkError = linkComposer?.querySelector('[data-link-error]');
    const linkPreview = linkComposer?.querySelector('[data-link-preview]');
    const insertLinkButton = linkComposer?.querySelector('[data-insert-link]');
    const iconComposer = editorForm.querySelector('[data-icon-composer]');
    const mediaPanel = editorForm.querySelector('[data-media-scale]');
    const mediaList = editorForm.querySelector('[data-media-list]');
    const uploadPage = editorForm.dataset.uploadPage || '';
    const uploadStage = editorForm.dataset.uploadStage || '';
    const previewToggle = editorForm.querySelector('[data-preview-toggle]');
    const previewPanel = editorForm.querySelector('[data-preview-panel]');
    const previewContent = editorForm.querySelector('[data-preview-content]');
    const baselineUpdated = Number(editorForm.dataset.editorUpdated) || 0;
    const isNewPage = editorForm.querySelector('input[name="is_new"]')?.value === '1';
    const ignoreDrafts = editorForm.dataset.ignoreDrafts === '1';
    const originSlug = editorForm.querySelector('input[name="origin_slug"]')?.value || '';
    const editorUser = document.querySelector('.account-name')?.textContent?.trim() || 'editor';
    const draftKey = `help-editor-draft:${editorUser}:${isNewPage ? 'new' : `page:${originSlug}`}`;
    let baseline = {
      title: titleInput?.value || '',
      slug: slugInput?.value || '',
      content: textarea?.value || '',
    };
    const baselineNode = editorForm.querySelector('[data-editor-baseline]');
    if (baselineNode) {
      try {
        const parsed = JSON.parse(baselineNode.textContent || '{}');
        if (parsed && typeof parsed === 'object') {
          baseline = {
            title: typeof parsed.title === 'string' ? parsed.title : baseline.title,
            slug: typeof parsed.slug === 'string' ? parsed.slug : baseline.slug,
            content: typeof parsed.content === 'string' ? parsed.content : baseline.content,
          };
        }
      } catch {
        // Fall back to the values rendered in the form.
      }
    }
    let uploadPending = false;
    let removalPending = 0;
    let draftTimer = null;
    let draftWritesEnabled = true;
    let linkMode = 'page';

    const setAttachmentStatus = (message, kind = '') => {
      if (!attachmentStatus) return;
      attachmentStatus.textContent = message;
      attachmentStatus.classList.toggle('is-error', kind === 'error');
      attachmentStatus.classList.toggle('is-success', kind === 'success');
    };

    const insertMarkdown = (markdown) => {
      if (!textarea) return;
      const start = textarea.selectionStart;
      const end = textarea.selectionEnd;
      const before = textarea.value.slice(0, start);
      const after = textarea.value.slice(end);
      const prefix = before !== '' && !before.endsWith('\n') ? '\n\n' : '';
      const suffix = after !== '' && !after.startsWith('\n') ? '\n\n' : '';
      textarea.setRangeText(`${prefix}${markdown}${suffix}`, start, end, 'end');
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const insertInline = (markdown) => {
      if (!textarea) return;
      textarea.setRangeText(markdown, textarea.selectionStart, textarea.selectionEnd, 'end');
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
      textarea.focus();
    };

    const appendUploadScope = (data) => {
      if (uploadPage !== '') {
        data.append('page', uploadPage);
      } else if (uploadStage !== '') {
        data.append('stage', uploadStage);
      }
    };

    const parseFileQuery = (query) => {
      const params = {};
      for (const part of String(query || '').replace(/&amp;/g, '&').split('&')) {
        if (part === '') continue;
        const eq = part.indexOf('=');
        if (eq === -1) continue;
        const key = part.slice(0, eq);
        if (!(key in params)) params[key] = part.slice(eq + 1);
      }
      return params;
    };

    // Any local attachment link: ?action=file&page=<slug>&name=<name> (or stage= / legacy without scope),
    // optionally followed by &width=25|50|75|100 for image, video and presentation media.
    const attachmentUrlPattern = '\\?action=file((?:&(?:amp;)?[a-z]+=[a-z0-9.-]+)+)';
    const attachmentNamePattern = /^[a-f0-9]{16}\.[a-z0-9]{2,8}$/;
    const attachmentPattern = new RegExp(`!?\\[([^\\]]*)\\]\\(${attachmentUrlPattern}\\)`, 'g');
    const collectAttachments = (markdown) => {
      const found = new Map();
      for (const match of markdown.matchAll(attachmentPattern)) {
        const params = parseFileQuery(match[2]);
        if (!params.name || !attachmentNamePattern.test(params.name)) continue;
        if (!found.has(params.name)) {
          found.set(params.name, match[1] || params.name);
        }
      }
      return found;
    };
    const initialAttachments = collectAttachments(baseline.content);

    const addAttachment = (attachment, isNew = true) => {
      if (!attachmentList) return;
      editorForm.querySelector('#attachment-empty')?.remove();

      const item = document.createElement('div');
      item.className = 'attachment-item';
      item.dataset.attachmentName = attachment.name;
      item.dataset.newUpload = isNew ? 'true' : 'false';

      const name = document.createElement('span');
      name.className = 'attachment-name';
      name.textContent = attachment.label;

      const remove = document.createElement('button');
      remove.className = 'attachment-remove';
      remove.type = 'button';
      remove.dataset.removeAttachment = '';
      remove.textContent = 'Убрать из статьи';

      item.append(name, remove);
      attachmentList.append(item);
    };

    const rebuildAttachmentList = (markdown) => {
      if (!attachmentList) return;
      const references = collectAttachments(markdown);
      attachmentList.replaceChildren();
      if (references.size === 0) {
        const emptyNote = document.createElement('p');
        emptyNote.className = 'attachment-empty';
        emptyNote.id = 'attachment-empty';
        emptyNote.textContent = 'Вложений пока нет.';
        attachmentList.append(emptyNote);
        return;
      }
      for (const [name, label] of references) {
        addAttachment({ name, label }, !initialAttachments.has(name));
      }
    };

    const readResponse = async (response) => {
      const contentType = response.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) {
        const message = (await response.text()).trim();
        return {
          error: message !== '' && message.length <= 240 && !message.includes('<')
            ? message
            : 'Сессия завершилась или сервер вернул неожиданный ответ. Обновите страницу и войдите снова.',
        };
      }
      try {
        return await response.json();
      } catch {
        return { error: 'Сервер вернул некорректный ответ.' };
      }
    };

    const postAttachmentAction = async (action, name) => {
      const data = new FormData();
      data.append('csrf', csrf);
      data.append('name', name);
      appendUploadScope(data);
      const response = await fetch(`?action=${action}`, {
        method: 'POST',
        body: data,
        credentials: 'same-origin',
      });
      const payload = await readResponse(response);
      return { response, payload };
    };

    const readDraft = () => {
      try {
        const raw = window.localStorage.getItem(draftKey);
        if (!raw) return null;
        const draft = JSON.parse(raw);
        if (!draft || typeof draft.content !== 'string') return null;
        return {
          title: typeof draft.title === 'string' ? draft.title : baseline.title,
          slug: typeof draft.slug === 'string' ? draft.slug : baseline.slug,
          content: draft.content,
          updatedAt: Number(draft.updatedAt) || 0,
        };
      } catch {
        return null;
      }
    };

    const writeDraft = (draft) => {
      try {
        window.localStorage.setItem(draftKey, JSON.stringify(draft));
        return true;
      } catch {
        return false;
      }
    };

    const removeDraft = () => {
      try {
        window.localStorage.removeItem(draftKey);
      } catch {
        // Nothing else to do when storage is unavailable.
      }
    };

    const formatDraftTime = (timestamp) => new Intl.DateTimeFormat('ru-RU', {
      day: '2-digit',
      month: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
    }).format(new Date(timestamp));

    const setDraftBarVisible = (visible) => {
      if (draftBar) draftBar.hidden = !visible;
    };

    const setDraftStatus = (message) => {
      if (draftStatus) draftStatus.textContent = message;
    };

    const hasDraftChanges = () => (titleInput?.value || '') !== baseline.title
      || (slugInput?.value || '') !== baseline.slug
      || (textarea?.value || '') !== baseline.content;

    const refreshEditorState = () => {
      if (!editorState) return;
      const changed = hasDraftChanges();
      editorState.textContent = changed ? 'Есть несохранённые изменения' : 'Все изменения сохранены';
      editorState.classList.toggle('is-changed', changed);
    };

    const saveDraft = () => {
      draftTimer = null;
      if (!draftWritesEnabled) return;
      if (!hasDraftChanges()) {
        removeDraft();
        setDraftBarVisible(false);
        removeServerDraft();
        return;
      }
      const draft = {
        title: titleInput?.value || '',
        slug: slugInput?.value || '',
        content: textarea?.value || '',
        updatedAt: Date.now(),
      };
      if (writeDraft(draft)) {
        setDraftBarVisible(true);
        setDraftStatus(`Черновик сохранён в ${formatDraftTime(draft.updatedAt)}.`);
      } else {
        setDraftBarVisible(true);
        setDraftStatus('Не удалось сохранить черновик: браузер запретил локальное хранилище.');
      }
      scheduleServerDraft();
    };

    const scheduleDraftSave = () => {
      if (!draftWritesEnabled) return;
      if (draftTimer !== null) window.clearTimeout(draftTimer);
      setDraftBarVisible(true);
      setDraftStatus('Сохраняем черновик…');
      draftTimer = window.setTimeout(saveDraft, 450);
    };

    const flushDraft = () => {
      if (!draftWritesEnabled || draftTimer === null) return;
      window.clearTimeout(draftTimer);
      saveDraft();
    };

    let serverDraftTimer = null;
    const draftFormData = () => {
      const data = new FormData();
      data.append('csrf', csrf);
      data.append('is_new', isNewPage ? '1' : '0');
      data.append('slug', slugInput?.value || (isNewPage ? '' : originSlug));
      data.append('title', titleInput?.value || '');
      data.append('content', textarea?.value || '');
      return data;
    };
    const writeServerDraft = async (useBeacon = false) => {
      if (serverDraftTimer !== null) {
        window.clearTimeout(serverDraftTimer);
        serverDraftTimer = null;
      }
      if (!draftWritesEnabled || !hasDraftChanges()) return;
      try {
        if (useBeacon && navigator.sendBeacon) {
          navigator.sendBeacon('?action=save-draft', draftFormData());
          return;
        }
        await fetch('?action=save-draft', {
          method: 'POST',
          body: draftFormData(),
          credentials: 'same-origin',
          keepalive: true,
        });
      } catch {
        // The local draft remains the primary copy.
      }
    };
    const scheduleServerDraft = () => {
      if (!draftWritesEnabled) return;
      if (serverDraftTimer !== null) window.clearTimeout(serverDraftTimer);
      serverDraftTimer = window.setTimeout(writeServerDraft, 1100);
    };
    const removeServerDraft = async () => {
      if (serverDraftTimer !== null) {
        window.clearTimeout(serverDraftTimer);
        serverDraftTimer = null;
      }
      try {
        const data = draftFormData();
        data.append('ajax', '1');
        await fetch('?action=delete-draft', { method: 'POST', body: data, credentials: 'same-origin' });
      } catch {
        // Best-effort cleanup.
      }
    };
    const restoreServerDraft = async () => {
      if (storedDraft) return;
      try {
        const params = new URLSearchParams({
          action: 'draft',
          is_new: isNewPage ? '1' : '0',
          slug: isNewPage ? '' : originSlug,
        });
        const response = await fetch(`?${params.toString()}`, { credentials: 'same-origin' });
        const payload = await readResponse(response);
        const draft = payload.draft;
        if (!response.ok || !draft || typeof draft.content !== 'string') return;
        if (Number(draft.updated_at) <= baselineUpdated) return;
        const differs = draft.title !== baseline.title
          || (isNewPage && draft.slug !== baseline.slug)
          || draft.content !== baseline.content;
        if (!differs) {
          removeServerDraft();
          return;
        }
        if (titleInput && typeof draft.title === 'string') titleInput.value = draft.title;
        if (isNewPage && slugInput && typeof draft.slug === 'string') slugInput.value = draft.slug;
        if (textarea) textarea.value = draft.content;
        rebuildAttachmentList(draft.content);
        setDraftBarVisible(true);
        setDraftStatus(`Восстановлен черновик с другого устройства${draft.updated_at ? ` от ${formatDraftTime(Number(draft.updated_at) * 1000)}` : ''}.`);
        refreshEditorState();
      } catch {
        // Server drafts are optional.
      }
    };

    // After a conflict merge the server-rendered text already contains the
    // editor's work; stale local/server drafts must not overwrite it.
    const storedDraft = ignoreDrafts ? null : readDraft();
    if (ignoreDrafts) removeDraft();
    if (storedDraft) {
      const draftDiffers = storedDraft.title !== baseline.title
        || storedDraft.slug !== baseline.slug
        || storedDraft.content !== baseline.content;
      if (draftDiffers) {
        if (titleInput) titleInput.value = storedDraft.title;
        if (isNewPage && slugInput) slugInput.value = storedDraft.slug;
        if (textarea) textarea.value = storedDraft.content;
        rebuildAttachmentList(storedDraft.content);
        setDraftBarVisible(true);
        const when = storedDraft.updatedAt > 0 ? ` от ${formatDraftTime(storedDraft.updatedAt)}` : '';
        setDraftStatus(`Восстановлен несохранённый черновик${when}.`);
      } else {
        removeDraft();
      }
    }
    if (ignoreDrafts) {
      removeServerDraft();
    } else {
      restoreServerDraft();
    }
    refreshEditorState();

    for (const field of [titleInput, slugInput, textarea]) {
      field?.addEventListener('input', scheduleDraftSave);
      field?.addEventListener('input', refreshEditorState);
    }
    window.addEventListener('pagehide', () => {
      flushDraft();
      writeServerDraft(true);
    });
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') {
        flushDraft();
        writeServerDraft(true);
      }
    });

    const formatFileSize = (bytes) => {
      if (bytes >= 1073741824) return `${(bytes / 1073741824).toFixed(1)} ГБ`;
      if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1)} МБ`;
      if (bytes >= 1024) return `${Math.round(bytes / 1024)} КБ`;
      return `${bytes} Б`;
    };

    const uploadFile = async (file) => {
      if (!file) return;
      if (uploadPending) {
        setAttachmentStatus('Дождитесь завершения текущей загрузки файла.', 'error');
        return;
      }

      const data = new FormData();
      data.append('csrf', csrf);
      data.append('attachment', file);
      appendUploadScope(data);
      uploadPending = true;
      if (uploadInput) uploadInput.disabled = true;
      if (uploadProgress) {
        uploadProgress.hidden = false;
        uploadProgress.value = 0;
      }
      setAttachmentStatus(`Загружается ${file.name} · ${formatFileSize(file.size)}`);
      try {
        const payload = await new Promise((resolve, reject) => {
          const xhr = new XMLHttpRequest();
          xhr.open('POST', '?action=upload');
          xhr.upload.addEventListener('progress', (event) => {
            if (!event.lengthComputable) return;
            const percent = Math.round((event.loaded / event.total) * 100);
            if (uploadProgress) uploadProgress.value = percent;
            setAttachmentStatus(`Загрузка ${file.name}: ${percent}% из ${formatFileSize(file.size)}`);
          });
          xhr.addEventListener('load', () => {
            let parsed = null;
            try {
              parsed = JSON.parse(xhr.responseText || '{}');
            } catch {
              parsed = null;
            }
            if (xhr.status >= 200 && xhr.status < 300 && parsed) {
              resolve(parsed);
            } else {
              reject(new Error(parsed?.error || 'Сессия завершилась или сервер вернул неожиданный ответ. Обновите страницу и войдите снова.'));
            }
          });
          xhr.addEventListener('error', () => reject(new Error('Сеть недоступна. Не удалось загрузить файл.')));
          xhr.send(data);
        });
        insertMarkdown(payload.markdown);
        const attachments = Array.isArray(payload.attachments) ? payload.attachments : [payload];
        for (const attachment of attachments) {
          addAttachment(attachment);
        }
        setAttachmentStatus(`Файл загружен и добавлен в текст: ${payload.label}`, 'success');
      } catch (error) {
        setAttachmentStatus(error instanceof Error ? error.message : 'Не удалось загрузить файл.', 'error');
      } finally {
        uploadPending = false;
        if (uploadProgress) {
          uploadProgress.hidden = true;
          uploadProgress.value = 0;
        }
        if (uploadInput) {
          uploadInput.disabled = false;
          uploadInput.value = '';
        }
      }
    };

    if (uploadInput) {
      uploadInput.addEventListener('change', () => {
        const file = uploadInput.files?.[0];
        if (file) uploadFile(file);
      });
    }

    // External images left in the text (after import beyond the 30-image limit,
    // failed downloads or manual links) can be downloaded into the article.
    const externalBar = editorForm.querySelector('[data-external-images-bar]');
    const externalNote = externalBar?.querySelector('[data-external-images-note]');
    const externalButton = externalBar?.querySelector('[data-fetch-external-images]');
    const externalImagePattern = /!\[[^\]]*\]\(https?:\/\/[^)\s]+\)/g;
    const countExternalImages = (markdown) => (String(markdown || '').match(externalImagePattern) || []).length;
    const refreshExternalImagesBar = () => {
      if (!externalBar) return;
      const count = countExternalImages(textarea?.value || '');
      externalBar.hidden = count === 0;
      if (externalNote && count > 0) {
        externalNote.textContent = `Внешних изображений в тексте: ${count}. Их можно скачать в папку ${isNewPage ? 'новой статьи' : 'статьи'} и заменить локальными ссылками.`;
      }
    };
    textarea?.addEventListener('input', refreshExternalImagesBar);
    refreshExternalImagesBar();

    externalButton?.addEventListener('click', async () => {
      if (!textarea || !externalBar || uploadPending) return;
      if (countExternalImages(textarea.value) === 0) {
        refreshExternalImagesBar();
        return;
      }
      const data = new FormData();
      data.append('csrf', csrf);
      data.append('slug', isNewPage ? '' : originSlug);
      data.append('stage', uploadStage);
      data.append('is_new', isNewPage ? '1' : '0');
      data.append('content', textarea.value);
      uploadPending = true;
      externalButton.disabled = true;
      if (externalNote) externalNote.textContent = 'Скачиваем внешние изображения…';
      try {
        const response = await fetch('?action=fetch-external-images', {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
        });
        const payload = await readResponse(response);
        if (!response.ok || typeof payload.markdown !== 'string') {
          throw new Error(payload.error || 'Не удалось догрузить внешние изображения.');
        }
        textarea.value = payload.markdown;
        rebuildAttachmentList(payload.markdown);
        const downloaded = Number(payload.downloaded) || 0;
        const failed = Number(payload.failed) || 0;
        const remaining = Number(payload.remaining) || 0;
        let message = `Скачано изображений: ${downloaded}.`;
        if (failed > 0) message += ` Не удалось: ${failed}.`;
        message += remaining > 0
          ? ` Осталось внешними: ${remaining}. Нажмите кнопку ещё раз, чтобы догрузить следующую порцию.`
          : ' Внешних изображений в тексте не осталось.';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        setAttachmentStatus(message, failed > 0 || remaining > 0 ? 'error' : 'success');
        if (remaining > 0 && externalNote) externalNote.textContent = message;
      } catch (error) {
        refreshExternalImagesBar();
        setAttachmentStatus(error instanceof Error ? error.message : 'Не удалось догрузить внешние изображения.', 'error');
      } finally {
        uploadPending = false;
        externalButton.disabled = false;
      }
    });

    const carriesFiles = (event) => Array.from(event.dataTransfer?.types || []).includes('Files');
    let fileDragDepth = 0;
    const setFileDragState = (active) => {
      editorForm.classList.toggle('is-file-dragover', active);
    };
    const acceptDroppedFiles = (event) => {
      if (!carriesFiles(event)) return;
      event.preventDefault();
      fileDragDepth = 0;
      setFileDragState(false);
      const files = event.dataTransfer?.files;
      if (!files || files.length === 0) return;
      if (files.length > 1) {
        setAttachmentStatus('За один раз можно загрузить только один файл.', 'error');
        return;
      }
      uploadFile(files[0]);
    };

    editorForm.addEventListener('dragenter', (event) => {
      if (!carriesFiles(event)) return;
      event.preventDefault();
      fileDragDepth += 1;
      setFileDragState(true);
    });
    editorForm.addEventListener('dragover', (event) => {
      if (!carriesFiles(event)) return;
      event.preventDefault();
      if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
    });
    editorForm.addEventListener('dragleave', (event) => {
      if (!carriesFiles(event)) return;
      fileDragDepth = Math.max(0, fileDragDepth - 1);
      if (fileDragDepth === 0) setFileDragState(false);
    });
    editorForm.addEventListener('drop', acceptDroppedFiles);

    // Prevent Firefox/Chrome from trying to navigate to the dropped file:// URL
    // when the file is released outside the editor form.
    document.addEventListener('dragover', (event) => {
      if (carriesFiles(event)) event.preventDefault();
    });
    document.addEventListener('drop', (event) => {
      if (!carriesFiles(event)) return;
      event.preventDefault();
      if (!editorForm.contains(event.target)) {
        setAttachmentStatus('Перетащите файл в область формы, чтобы прикрепить его.', 'error');
      }
    });

    if (attachmentList && textarea) {
      attachmentList.addEventListener('click', async (event) => {
        const button = event.target instanceof Element
          ? event.target.closest('[data-remove-attachment]')
          : null;
        const item = button?.closest('.attachment-item');
        const name = item?.dataset.attachmentName;
        if (!(button instanceof HTMLButtonElement) || !item || !name) return;

        button.disabled = true;
        if (item.dataset.newUpload === 'true') {
          removalPending += 1;
          setAttachmentStatus(`Проверяется файл ${name}…`);
          try {
            const { response, payload } = await postAttachmentAction('delete-upload', name);
            if (!response.ok && response.status !== 409) {
              throw new Error(payload.error || 'Не удалось удалить файл.');
            }
            if (response.status === 409) {
              setAttachmentStatus('Ссылка убрана из черновика. Файл сохранён, поскольку используется в сохранённой статье.');
            } else {
              setAttachmentStatus('Файл удалён и убран из черновика.', 'success');
            }
          } catch (error) {
            button.disabled = false;
            setAttachmentStatus(error instanceof Error ? error.message : 'Не удалось удалить файл.', 'error');
            return;
          } finally {
            removalPending -= 1;
          }
        } else {
          setAttachmentStatus('Ссылка убрана из черновика. Сохраните статью, чтобы удалить файл, если он больше нигде не используется.');
        }

        const referencePattern = new RegExp(`!?\\[[^\\]]*\\]\\(${attachmentUrlPattern}\\)`, 'g');
        textarea.value = textarea.value
          .replace(referencePattern, (match, query) => (parseFileQuery(query).name === name ? '' : match))
          .replace(/[ \t]+\n/g, '\n')
          .replace(/\n{3,}/g, '\n\n');
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        item.remove();
        if (attachmentList && !attachmentList.querySelector('.attachment-item')) {
          const emptyNote = document.createElement('p');
          emptyNote.className = 'attachment-empty';
          emptyNote.id = 'attachment-empty';
          emptyNote.textContent = 'Вложений пока нет.';
          attachmentList.append(emptyNote);
        }
      });
    }

    const updateAttachmentLabel = (name, label) => {
      if (!textarea) return;
      const pattern = new RegExp(`(!?)\\[((?:video|slides):)?([^\\]]*)\\]\\(${attachmentUrlPattern}\\)`, 'g');
      let changed = false;
      textarea.value = textarea.value.replace(pattern, (match, imagePrefix, mediaPrefix, oldLabel, query) => {
        if (parseFileQuery(query).name !== name) return match;
        changed = true;
        return `${imagePrefix}[${mediaPrefix || ''}${label}](?action=file${query})`;
      });
      if (changed) textarea.dispatchEvent(new Event('input', { bubbles: true }));
    };

    attachmentList?.addEventListener('input', (event) => {
      const input = event.target instanceof Element ? event.target.closest('[data-attachment-label]') : null;
      const item = input?.closest('.attachment-item');
      const name = item?.dataset.attachmentName;
      if (!(input instanceof HTMLInputElement) || !item || !name) return;
      const label = input.value.replace(/[\[\]\r\n]/g, ' ').replace(/\s+/g, ' ').trim() || name;
      const nameNode = item.querySelector('.attachment-name');
      if (nameNode) nameNode.textContent = label;
      updateAttachmentLabel(name, label);
    });

    let replaceTarget = '';
    const replaceInput = editorForm.querySelector('[data-replace-upload]');
    attachmentList?.addEventListener('click', (event) => {
      const button = event.target instanceof Element ? event.target.closest('[data-replace-attachment]') : null;
      const item = button?.closest('.attachment-item');
      if (!(button instanceof HTMLButtonElement) || !item || !replaceInput) return;
      replaceTarget = item.dataset.attachmentName || '';
      const type = item.dataset.attachmentType || '';
      replaceInput.accept = type ? `.${type}` : '';
      replaceInput.value = '';
      replaceInput.click();
    });
    replaceInput?.addEventListener('change', async () => {
      const file = replaceInput.files?.[0];
      if (!file || replaceTarget === '') return;
      const item = attachmentList?.querySelector(`.attachment-item[data-attachment-name="${replaceTarget}"]`);
      const expected = item?.dataset.attachmentType || '';
      const extension = (file.name.split('.').pop() || '').toLowerCase();
      if (expected && extension !== expected) {
        setAttachmentStatus(`Для замены нужен файл с расширением .${expected}.`, 'error');
        replaceInput.value = '';
        return;
      }
      const data = new FormData();
      data.append('csrf', csrf);
      data.append('name', replaceTarget);
      data.append('replacement', file);
      appendUploadScope(data);
      setAttachmentStatus(`Заменяется ${replaceTarget} на ${file.name}…`);
      replaceInput.disabled = true;
      try {
        const response = await fetch('?action=replace-upload', { method: 'POST', body: data, credentials: 'same-origin' });
        const payload = await readResponse(response);
        if (!response.ok) throw new Error(payload.error || 'Не удалось заменить файл.');
        if (item) {
          const meta = item.querySelector('.attachment-meta');
          if (meta) meta.textContent = `${expected.toUpperCase()} · ${payload.sizeLabel || ''}`.trim();
        }
        setAttachmentStatus(`Файл заменён: ${payload.original || file.name}. Адрес и ссылки в статье сохранены.`, 'success');
      } catch (error) {
        setAttachmentStatus(error instanceof Error ? error.message : 'Не удалось заменить файл.', 'error');
      } finally {
        replaceInput.disabled = false;
        replaceInput.value = '';
        replaceTarget = '';
      }
    });

    const sanitizeLinkLabel = (value) => value.replace(/[\[\]|]/g, ' ').replace(/\s+/g, ' ').trim();
    const normalizeLinkUrl = (value) => {
      const raw = value.trim();
      if (raw === '' || raw.startsWith('#')) return raw;
      if (/^(https?|mailto|tel):/i.test(raw)) return raw;
      if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(raw)) return `mailto:${raw}`;
      if (raw.startsWith('//')) return `https:${raw}`;
      return `https://${raw}`;
    };
    const isSafeLinkUrl = (value) => {
      if (/^#[-a-zA-Z0-9_]+$/.test(value)) return true;
      try {
        const parsed = new URL(value);
        return ['http:', 'https:', 'mailto:', 'tel:'].includes(parsed.protocol);
      } catch {
        return false;
      }
    };
    const selectedPageTitle = () => linkPage?.selectedOptions?.[0]?.dataset.title || '';
    const updateLinkPreview = () => {
      if (!linkComposer) return;
      const label = sanitizeLinkLabel(linkText?.value || '');
      let markdown = '';
      if (linkMode === 'page') {
        const slug = linkPage?.value || '';
        if (slug !== '') {
          markdown = `[[${slug}|${label || sanitizeLinkLabel(selectedPageTitle()) || slug}]]`;
        }
      } else {
        const rawUrl = (linkUrl?.value || '').trim();
        const url = normalizeLinkUrl(rawUrl);
        if (url !== '') {
          const linkLabel = label || sanitizeLinkLabel(rawUrl) || url;
          markdown = `[${linkLabel}](${url.replace(/\)/g, '%29').replace(/\s/g, '%20')})`;
        }
      }
      if (linkPreview) linkPreview.textContent = markdown || 'Заполните поля';
    };
    const openLinkComposer = (mode) => {
      if (!linkComposer) return;
      linkMode = mode === 'external' ? 'external' : 'page';
      if (linkTitle) linkTitle.textContent = linkMode === 'page' ? 'Ссылка на статью' : 'Внешняя ссылка';
      if (linkPageField) linkPageField.hidden = linkMode !== 'page';
      if (linkUrlField) linkUrlField.hidden = linkMode !== 'external';
      if (iconComposer) iconComposer.hidden = true;
      if (linkError) linkError.textContent = '';
      const selected = textarea ? textarea.value.slice(textarea.selectionStart, textarea.selectionEnd).trim() : '';
      if (linkText) linkText.value = selected;
      if (linkMode === 'page') {
        if (linkPage) linkPage.value = '';
        linkPage?.focus();
      } else {
        if (linkUrl) linkUrl.value = '';
        linkUrl?.focus();
      }
      linkComposer.hidden = false;
      updateLinkPreview();
    };
    const closeLinkComposer = () => {
      if (!linkComposer) return;
      linkComposer.hidden = true;
      if (linkError) linkError.textContent = '';
      textarea?.focus();
    };
    const insertComposerLink = () => {
      const label = sanitizeLinkLabel(linkText?.value || '');
      if (linkMode === 'page') {
        const slug = linkPage?.value || '';
        if (slug === '') {
          if (linkError) linkError.textContent = 'Выберите статью для ссылки.';
          linkPage?.focus();
          return;
        }
        insertInline(`[[${slug}|${label || sanitizeLinkLabel(selectedPageTitle()) || slug}]]`);
      } else {
        const rawUrl = (linkUrl?.value || '').trim();
        const url = normalizeLinkUrl(rawUrl);
        if (!isSafeLinkUrl(url)) {
          if (linkError) linkError.textContent = 'Укажите корректный адрес: https://, http://, mailto: или tel:.';
          linkUrl?.focus();
          return;
        }
        const text = label || sanitizeLinkLabel(rawUrl) || url;
        insertInline(`[${text}](${url.replace(/\)/g, '%29').replace(/\s/g, '%20')})`);
      }
      closeLinkComposer();
    };

    editorForm.querySelectorAll('[data-open-link]').forEach((button) => {
      button.addEventListener('click', () => openLinkComposer(button.dataset.openLink || 'page'));
    });
    linkComposer?.querySelectorAll('[data-close-link]').forEach((button) => {
      button.addEventListener('click', closeLinkComposer);
    });
    linkPage?.addEventListener('change', updateLinkPreview);
    linkUrl?.addEventListener('input', updateLinkPreview);
    linkText?.addEventListener('input', updateLinkPreview);
    insertLinkButton?.addEventListener('click', insertComposerLink);
    linkComposer?.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        closeLinkComposer();
        return;
      }
      if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        insertComposerLink();
      }
    });
    textarea?.addEventListener('keydown', (event) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        openLinkComposer('external');
      }
    });

    const closeIconComposer = () => {
      if (!iconComposer) return;
      iconComposer.hidden = true;
    };
    const openIconComposer = () => {
      if (!iconComposer) return;
      closeLinkComposer();
      iconComposer.hidden = false;
      iconComposer.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };
    editorForm.querySelectorAll('[data-open-icons]').forEach((button) => {
      button.addEventListener('click', openIconComposer);
    });
    iconComposer?.querySelectorAll('[data-close-icons]').forEach((button) => {
      button.addEventListener('click', closeIconComposer);
    });
    iconComposer?.addEventListener('click', (event) => {
      const choice = event.target instanceof Element ? event.target.closest('[data-insert-icon]') : null;
      if (!(choice instanceof HTMLButtonElement)) return;
      const markdown = choice.dataset.insertIcon || '';
      if (markdown === '') return;
      insertInline(markdown);
    });
    iconComposer?.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        closeIconComposer();
      }
    });

    let previewTimer = null;
    const refreshPreview = async () => {
      if (!previewPanel || !previewContent) return;
      try {
        const response = await fetch('?action=preview', {
          method: 'POST',
          body: (() => {
            const data = new FormData();
            data.append('csrf', csrf);
            data.append('content', textarea?.value || '');
            return data;
          })(),
          credentials: 'same-origin',
        });
        const payload = await readResponse(response);
        if (!response.ok) throw new Error(payload.error || 'Не удалось построить предпросмотр.');
        previewContent.innerHTML = payload.html || '<p class="empty-note">В статье пока нет текста.</p>';
      } catch (error) {
        previewContent.textContent = error instanceof Error ? error.message : 'Не удалось построить предпросмотр.';
      }
    };
    const setPreviewOpen = (open) => {
      if (!previewPanel || !previewToggle) return;
      previewPanel.hidden = !open;
      previewToggle.setAttribute('aria-expanded', String(open));
      if (open) refreshPreview();
    };
    previewToggle?.addEventListener('click', () => {
      setPreviewOpen(previewPanel?.hidden !== false);
    });
    textarea?.addEventListener('input', () => {
      if (!previewPanel || previewPanel.hidden) return;
      if (previewTimer !== null) window.clearTimeout(previewTimer);
      previewTimer = window.setTimeout(refreshPreview, 500);
    });

    // Per-media width: stored in the article markdown as &width=25|50|75|100 for each media link.
    const mediaWidths = ['25', '50', '75', '100'];
    const mediaPattern = new RegExp(`(!?)\\[((?:video|slides):)?([^\\]]*)\\]\\(${attachmentUrlPattern}\\)`, 'g');
    const mediaKindLabels = { image: 'Изображение', video: 'Видео', slides: 'Презентация' };
    const collectMedia = (markdown) => {
      const items = [];
      for (const match of markdown.matchAll(mediaPattern)) {
        const query = match[4];
        const params = parseFileQuery(query);
        if (!params.name || !attachmentNamePattern.test(params.name)) continue;
        let kind = '';
        if (match[1] === '!') {
          kind = 'image';
        } else if (/^video:$/i.test(match[2] || '')) {
          kind = 'video';
        } else if (/^slides:$/i.test(match[2] || '')) {
          kind = 'slides';
        }
        if (kind === '') continue;
        const width = mediaWidths.includes(params.width) ? params.width : '100';
        items.push({
          kind,
          query,
          width,
          name: params.name,
          label: (match[3] || '').trim(),
          queryStart: match.index + match[0].length - 1 - query.length,
        });
      }
      return items;
    };
    const queryWithMediaWidth = (query, width) => {
      const separator = query.includes('&amp;') ? '&amp;' : '&';
      const parts = query
        .replace(/&amp;/g, '&')
        .split('&')
        .filter((part) => part !== '' && !part.startsWith('width='));
      if (width !== '100') parts.push(`width=${width}`);
      return `${separator}${parts.join(separator)}`;
    };
    const applyMediaWidth = (index, width) => {
      if (!textarea || !mediaWidths.includes(width)) return false;
      const item = collectMedia(textarea.value)[index];
      if (!item) return false;
      const nextQuery = queryWithMediaWidth(item.query, width);
      if (nextQuery === item.query) return false;
      textarea.setRangeText(nextQuery, item.queryStart, item.queryStart + item.query.length, 'preserve');
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
      return true;
    };
    const renderMediaScale = () => {
      if (!mediaList || !textarea) return;
      const items = collectMedia(textarea.value);
      if (items.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'media-scale-empty';
        empty.textContent = 'В статье пока нет изображений, видео или презентаций. Вставьте файл — он появится в этом списке.';
        mediaList.replaceChildren(empty);
        return;
      }
      const fragment = document.createDocumentFragment();
      items.forEach((item, index) => {
        const row = document.createElement('div');
        row.className = 'media-scale-item';
        row.dataset.mediaIndex = String(index);

        const thumb = document.createElement('div');
        thumb.className = 'media-scale-thumb';
        if (item.kind === 'image') {
          const image = document.createElement('img');
          image.src = `?action=file${item.query.replace(/&amp;/g, '&')}`;
          image.alt = '';
          image.loading = 'lazy';
          thumb.append(image);
        } else {
          thumb.textContent = item.kind === 'video' ? '▶ Видео' : 'PDF';
        }

        const info = document.createElement('div');
        info.className = 'media-scale-info';
        const title = document.createElement('strong');
        title.textContent = item.label || (item.kind === 'image' ? 'Изображение' : item.name);
        const meta = document.createElement('small');
        meta.textContent = `${mediaKindLabels[item.kind]} · ширина ${item.width}%`;
        info.append(title, meta);

        const buttons = document.createElement('div');
        buttons.className = 'media-scale-buttons';
        buttons.setAttribute('role', 'group');
        buttons.setAttribute('aria-label', `Ширина: ${item.label || item.name}`);
        for (const width of mediaWidths) {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'image-scale-button';
          button.dataset.mediaWidth = width;
          button.textContent = `${width}%`;
          button.setAttribute('aria-pressed', String(item.width === width));
          buttons.append(button);
        }

        row.append(thumb, info, buttons);
        fragment.append(row);
      });
      mediaList.replaceChildren(fragment);
    };
    mediaList?.addEventListener('click', (event) => {
      const button = event.target instanceof Element ? event.target.closest('[data-media-width]') : null;
      const row = button?.closest('[data-media-index]');
      if (!(button instanceof HTMLButtonElement) || !row) return;
      applyMediaWidth(Number(row.dataset.mediaIndex), button.dataset.mediaWidth || '100');
      renderMediaScale();
    });
    previewContent?.addEventListener('click', (event) => {
      const button = event.target instanceof Element ? event.target.closest('[data-image-scale]') : null;
      const figure = button?.closest('.article-image-figure, .article-video, .article-slides');
      if (!(button instanceof HTMLButtonElement) || !figure) return;
      const figures = [...previewContent.querySelectorAll('.article-image-figure, .article-video, .article-slides')];
      const index = figures.indexOf(figure);
      const width = button.dataset.imageScale || '';
      if (index < 0 || !mediaWidths.includes(width)) return;
      applyMediaWidth(index, width);
      renderMediaScale();
    });
    let mediaTimer = null;
    textarea?.addEventListener('input', () => {
      if (mediaTimer !== null) window.clearTimeout(mediaTimer);
      mediaTimer = window.setTimeout(renderMediaScale, 250);
    });
    if (mediaPanel) renderMediaScale();

    const templates = {
      instruction: `## Когда пригодится\nОпишите, в какой ситуации понадобится инструкция.\n\n## Что понадобится\n- Доступ к сервису\n- Телефон или почта для связи\n\n## Шаги\n1. Откройте нужный сервис.\n2. Выполните первое действие.\n3. Проверьте результат.\n\n## Если не помогло\nНапишите в службу поддержки: help@example.com и укажите ФИО, телефон и кабинет.`,
      problem: `## Симптом\nЧто именно происходит и как это заметить.\n\n## Что проверить\n- Питание и подключение\n- Запущена ли нужная программа\n- Повторяется ли проблема на другом устройстве\n\n## Что сделать\n1. Первый шаг.\n2. Второй шаг.\n3. Проверьте результат.\n\n## Куда обратиться\nЕсли проблема осталась, напишите в службу поддержки: help@example.com.`,
      service: `## Что это\nКоротко опишите сервис и для чего он нужен.\n\n## Как получить доступ\n1. Оставьте заявку.\n2. Дождитесь подтверждения.\n3. Войдите под своей учётной записью.\n\n## Возможности\n- Основная функция\n- Дополнительная функция\n\n## Поддержка\nВопросы направляйте в службу поддержки: help@example.com.`,
    };
    editorForm.querySelectorAll('[data-template]').forEach((button) => {
      button.addEventListener('click', () => {
        const template = templates[button.dataset.template || ''];
        if (!template || !textarea) return;
        if (textarea.value.trim() !== '' && !window.confirm('Заменить текущий текст шаблоном?')) return;
        textarea.value = template;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        textarea.focus();
      });
    });

    const markdownButtons = editorForm.querySelectorAll('[data-md-format]');
    const replaceSelection = (before, after, placeholder = 'текст') => {
      if (!textarea) return;
      const start = textarea.selectionStart;
      const end = textarea.selectionEnd;
      const selected = textarea.value.slice(start, end);
      const content = selected || placeholder;
      textarea.setRangeText(`${before}${content}${after}`, start, end, 'end');
      if (selected === '') {
        textarea.setSelectionRange(start + before.length, start + before.length + placeholder.length);
      }
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
      textarea.focus();
    };
    const prefixSelectedLines = (prefix) => {
      if (!textarea) return;
      const start = textarea.selectionStart;
      const end = textarea.selectionEnd;
      const lineStart = textarea.value.lastIndexOf('\n', start - 1) + 1;
      const lineEnd = textarea.value.indexOf('\n', end);
      const stop = lineEnd === -1 ? textarea.value.length : lineEnd;
      const block = textarea.value.slice(lineStart, stop);
      const changed = block.split('\n').map((line) => `${prefix}${line}`).join('\n');
      textarea.setRangeText(changed, lineStart, stop, 'select');
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
      textarea.focus();
    };
    markdownButtons.forEach((button) => {
      button.addEventListener('click', () => {
        const format = button.dataset.mdFormat;
        if (format === 'bold') {
          replaceSelection('**', '**', 'важно');
        } else if (format === 'italic') {
          replaceSelection('*', '*', 'курсив');
        } else if (format === 'heading') {
          prefixSelectedLines('## ');
        } else if (format === 'list') {
          prefixSelectedLines('- ');
        } else if (format === 'table') {
          insertMarkdown('| Колонка 1 | Колонка 2 |\n| --- | --- |\n| Значение | Значение |');
        } else if (format === 'code') {
          if (textarea && textarea.value.slice(textarea.selectionStart, textarea.selectionEnd).includes('\n')) {
            replaceSelection('```\n', '\n```', 'код');
          } else {
            replaceSelection('`', '`', 'код');
          }
        }
      });
    });

    const sectionSorter = editorForm.querySelector('[data-section-sorter]');
    const sectionList = sectionSorter?.querySelector('[data-section-list]');
    let sectionsState = null;
    let sectionTimer = null;
    let sectionDragFrom = null;
    let sectionDragging = false;
    const parseSections = (text) => {
      const lines = text.split('\n');
      const intro = [];
      const sections = [];
      let current = null;
      for (const line of lines) {
        if (/^##\s+/.test(line)) {
          if (current) sections.push(current);
          current = { title: line.replace(/^##\s+/, '').trim(), lines: [line] };
        } else if (current) {
          current.lines.push(line);
        } else {
          intro.push(line);
        }
      }
      if (current) sections.push(current);
      return { intro, sections };
    };
    const rebuildFromSections = (state) => {
      if (!textarea) return;
      const lines = [...state.intro];
      for (const section of state.sections) lines.push(...section.lines);
      textarea.value = lines.join('\n');
      textarea.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const moveSection = (from, to) => {
      if (!sectionsState || from === to || to < 0 || to >= sectionsState.sections.length) return;
      const [section] = sectionsState.sections.splice(from, 1);
      sectionsState.sections.splice(to, 0, section);
      rebuildFromSections(sectionsState);
      renderSections();
    };
    const renderSections = () => {
      if (!sectionList || !textarea) return;
      sectionsState = parseSections(textarea.value);
      sectionList.replaceChildren();
      if (sectionsState.sections.length === 0) {
        const empty = document.createElement('li');
        empty.className = 'section-empty';
        empty.textContent = 'Разделов с заголовками ## пока нет.';
        sectionList.append(empty);
        return;
      }
      sectionsState.sections.forEach((section, index) => {
        const item = document.createElement('li');
        item.className = 'section-item';
        item.draggable = true;
        item.dataset.sectionIndex = String(index);

        const handle = document.createElement('span');
        handle.className = 'section-drag';
        handle.textContent = '⋮⋮';
        handle.setAttribute('aria-hidden', 'true');

        const title = document.createElement('span');
        title.className = 'section-title';
        title.textContent = section.title || 'Без названия';

        const actions = document.createElement('span');
        actions.className = 'section-actions';
        const up = document.createElement('button');
        up.type = 'button';
        up.className = 'tool-button';
        up.textContent = '↑';
        up.title = 'Выше';
        up.setAttribute('aria-label', `Поднять раздел «${title.textContent}»`);
        up.dataset.sectionMove = '-1';
        const down = document.createElement('button');
        down.type = 'button';
        down.className = 'tool-button';
        down.textContent = '↓';
        down.title = 'Ниже';
        down.setAttribute('aria-label', `Опустить раздел «${title.textContent}»`);
        down.dataset.sectionMove = '1';
        actions.append(up, down);

        item.append(handle, title, actions);
        sectionList.append(item);
      });
    };
    sectionList?.addEventListener('click', (event) => {
      const button = event.target instanceof Element ? event.target.closest('[data-section-move]') : null;
      const item = button?.closest('[data-section-index]');
      if (!(button instanceof HTMLButtonElement) || !item) return;
      const index = Number(item.dataset.sectionIndex);
      moveSection(index, index + Number(button.dataset.sectionMove || 0));
    });
    sectionList?.addEventListener('dragstart', (event) => {
      const item = event.target instanceof Element ? event.target.closest('[data-section-index]') : null;
      if (!item) return;
      sectionDragFrom = Number(item.dataset.sectionIndex);
      sectionDragging = true;
      item.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', String(sectionDragFrom));
      }
    });
    sectionList?.addEventListener('dragend', () => {
      sectionDragging = false;
      sectionList.querySelectorAll('.is-dragging, .is-drop-target').forEach((node) => node.classList.remove('is-dragging', 'is-drop-target'));
    });
    sectionList?.addEventListener('dragover', (event) => {
      const item = event.target instanceof Element ? event.target.closest('[data-section-index]') : null;
      if (!item || sectionDragFrom === null) return;
      event.preventDefault();
      sectionList.querySelectorAll('.is-drop-target').forEach((node) => node.classList.remove('is-drop-target'));
      item.classList.add('is-drop-target');
    });
    sectionList?.addEventListener('drop', (event) => {
      const item = event.target instanceof Element ? event.target.closest('[data-section-index]') : null;
      if (!item || sectionDragFrom === null) return;
      event.preventDefault();
      const to = Number(item.dataset.sectionIndex);
      const from = sectionDragFrom;
      sectionDragFrom = null;
      moveSection(from, to);
    });
    textarea?.addEventListener('input', () => {
      if (sectionDragging) return;
      if (sectionTimer !== null) window.clearTimeout(sectionTimer);
      sectionTimer = window.setTimeout(renderSections, 350);
    });
    renderSections();

    editorForm.querySelectorAll('[data-insert-upload]').forEach((button) => {
      button.addEventListener('click', () => {
        const markdown = button.dataset.insertUpload || '';
        if (markdown !== '') {
          insertMarkdown(markdown);
          setAttachmentStatus('Файл из библиотеки добавлен в текст.', 'success');
        }
      });
    });

    textarea?.addEventListener('paste', (event) => {
      const items = event.clipboardData?.items;
      if (!items) return;
      for (const item of items) {
        if (item.kind !== 'file') continue;
        const file = item.getAsFile();
        if (!file || !file.type.startsWith('image/')) continue;
        event.preventDefault();
        uploadFile(file);
        return;
      }
    });

    let editorLeaving = false;
    window.addEventListener('beforeunload', (event) => {
      if (editorLeaving || !hasDraftChanges()) return;
      event.preventDefault();
      event.returnValue = '';
    });

    editorForm.dataset.draftKey = draftKey;
    editorForm.addEventListener('submit', (event) => {
      if (uploadPending || removalPending > 0) {
        event.preventDefault();
        setAttachmentStatus('Дождитесь завершения операции с вложением перед сохранением статьи.', 'error');
        return;
      }
      const submitter = event.submitter;
      if (submitter instanceof HTMLElement && (submitter.getAttribute('formaction') || '').includes('action=delete-page')) {
        // The confirmation dialog runs after this handler; the draft is cleared
        // in the document-level submit handler only if the user confirms.
        return;
      }
      editorLeaving = true;
      window.setTimeout(() => { editorLeaving = false; }, 0);
      flushDraft();
    });

    discardDraftButton?.addEventListener('click', async () => {
      if (uploadPending || removalPending > 0) {
        setAttachmentStatus('Дождитесь завершения операции с вложением перед удалением черновика.', 'error');
        return;
      }
      const question = isNewPage
        ? 'Удалить черновик новой статьи и очистить форму?'
        : 'Удалить черновик и вернуться к сохранённой версии статьи?';
      if (!window.confirm(question)) return;

      discardDraftButton.disabled = true;
      let failed = false;
      const newAttachments = attachmentList
        ? [...attachmentList.querySelectorAll('.attachment-item[data-new-upload="true"]')]
        : [];
      for (const item of newAttachments) {
        try {
          const { response } = await postAttachmentAction('delete-upload', item.dataset.attachmentName || '');
          if (!response.ok && response.status !== 404 && response.status !== 409) {
            failed = true;
          }
        } catch {
          failed = true;
        }
      }
      if (failed && !window.confirm('Не все загруженные файлы удалось удалить. Всё равно удалить черновик?')) {
        discardDraftButton.disabled = false;
        setAttachmentStatus('Черновик не удалён: не удалось очистить некоторые вложения.', 'error');
        return;
      }
      draftWritesEnabled = false;
      if (draftTimer !== null) {
        window.clearTimeout(draftTimer);
        draftTimer = null;
      }
      removeDraft();
      await removeServerDraft();
      window.location.assign(editorForm.dataset.editorUrl || window.location.href);
    });

    document.addEventListener('click', (event) => {
      const link = event.target instanceof Element
        ? event.target.closest('[data-cancel-editor]')
        : null;
      if (!(link instanceof HTMLAnchorElement)) return;
      if (uploadPending || removalPending > 0) {
        event.preventDefault();
        setAttachmentStatus('Дождитесь завершения операции с вложением перед выходом из редактора.', 'error');
        return;
      }
      flushDraft();
    });
  }

  document.addEventListener('submit', (event) => {
    const form = event.target instanceof HTMLFormElement ? event.target : null;
    if (event.defaultPrevented) return;
    const confirmation = event.submitter instanceof HTMLElement
      ? event.submitter.dataset.confirm || form?.dataset.confirm
      : form?.dataset.confirm;
    if (confirmation && !window.confirm(confirmation)) {
      event.preventDefault();
    }
    if (event.defaultPrevented) return;
    const draftKey = form?.dataset.draftKey;
    if (draftKey) {
      try {
        window.localStorage.setItem('help-editor-draft:submitted', draftKey);
      } catch {
        // The draft will be cleaned up on the next successful visit if storage is available.
      }
    }
    const submitter = event.submitter;
    if (submitter instanceof HTMLElement && (submitter.getAttribute('formaction') || '').includes('action=delete-page')) {
      draftWritesEnabled = false;
      if (draftTimer !== null) window.clearTimeout(draftTimer);
      if (serverDraftTimer !== null) window.clearTimeout(serverDraftTimer);
      removeDraft();
    }
  });

  document.addEventListener('click', (event) => {
    const button = event.target instanceof Element
      ? event.target.closest('[data-image-scale]')
      : null;
    if (!(button instanceof HTMLButtonElement)) return;
    const figure = button.closest('.article-image-figure, .article-video, .article-slides');
    const scale = button.dataset.imageScale;
    if (!figure || !['25', '50', '75', '100'].includes(scale || '')) return;

    figure.dataset.scale = scale;
    for (const sibling of figure.querySelectorAll('[data-image-scale]')) {
      sibling.setAttribute('aria-pressed', String(sibling === button));
    }
  });

  document.addEventListener('click', (event) => {
    const printButton = event.target instanceof Element
      ? event.target.closest('[data-print-page]')
      : null;
    if (printButton) {
      window.print();
      return;
    }
    const copyButton = event.target instanceof Element
      ? event.target.closest('[data-copy-link]')
      : null;
    if (!(copyButton instanceof HTMLButtonElement)) return;
    const original = copyButton.textContent;
    const done = () => {
      copyButton.textContent = 'Ссылка скопирована';
      window.setTimeout(() => {
        copyButton.textContent = original;
      }, 1800);
    };
    if (navigator.clipboard?.writeText) {
      navigator.clipboard.writeText(window.location.href).then(done).catch(() => window.prompt('Скопируйте ссылку:', window.location.href));
    } else {
      window.prompt('Скопируйте ссылку:', window.location.href);
    }
  });

  document.addEventListener('click', (event) => {
    const anchor = event.target instanceof Element ? event.target.closest('.heading-anchor') : null;
    if (!(anchor instanceof HTMLAnchorElement)) return;
    const id = anchor.getAttribute('href') || '';
    if (!id.startsWith('#')) return;
    const url = `${window.location.href.split('#')[0]}${id}`;
    if (!navigator.clipboard?.writeText) return;
    navigator.clipboard.writeText(url).then(() => {
      const original = anchor.textContent;
      anchor.textContent = '✓';
      anchor.classList.add('is-copied');
      window.setTimeout(() => {
        anchor.textContent = original;
        anchor.classList.remove('is-copied');
      }, 1600);
    }).catch(() => {});
  });

  document.addEventListener('keydown', (event) => {
    if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
    const target = event.target;
    if (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA'].includes(target.tagName))) return;
    const search = document.querySelector('#page-search');
    if (!search) return;
    event.preventDefault();
    search.focus();
  });

  const widthToggle = document.querySelector('[data-width-toggle]');
  if (widthToggle) {
    const storageKey = 'help-reading-width';
    const applyWidth = (narrow) => {
      document.body.classList.toggle('reading-narrow', narrow);
      widthToggle.setAttribute('aria-pressed', String(narrow));
      widthToggle.textContent = narrow ? 'Весь экран' : 'Комфортная ширина';
    };
    let narrow = false;
    try {
      narrow = window.localStorage.getItem(storageKey) === 'narrow';
    } catch {
      // Preference is optional.
    }
    applyWidth(narrow);
    widthToggle.addEventListener('click', () => {
      narrow = !narrow;
      applyWidth(narrow);
      try {
        window.localStorage.setItem(storageKey, narrow ? 'narrow' : 'wide');
      } catch {
        // Preference is optional.
      }
    });
  }

  const progressRoot = document.querySelector('[data-reading-progress]');
  const progressBar = progressRoot?.querySelector('span');
  const backToTop = document.querySelector('[data-back-to-top]');
  const updateScrollUi = () => {
    const top = window.scrollY || document.documentElement.scrollTop || 0;
    const max = document.documentElement.scrollHeight - document.documentElement.clientHeight;
    if (progressRoot && progressBar) {
      progressRoot.hidden = top <= 0;
      progressBar.style.width = `${max > 0 ? Math.min(100, Math.max(0, (top / max) * 100)) : 0}%`;
    }
    if (backToTop) backToTop.hidden = top < 480;
  };
  if (progressRoot || backToTop) {
    window.addEventListener('scroll', updateScrollUi, { passive: true });
    window.addEventListener('resize', updateScrollUi);
    updateScrollUi();
  }
  backToTop?.addEventListener('click', () => {
    window.scrollTo({ top: 0, behavior: 'smooth' });
  });

  const tocLinks = [...document.querySelectorAll('.toc a[href^="#"]')];
  const tocHeadings = tocLinks
    .map((link) => document.getElementById(decodeURIComponent(link.getAttribute('href')?.slice(1) || '')))
    .filter(Boolean);
  if (tocLinks.length > 0 && tocHeadings.length > 0 && 'IntersectionObserver' in window) {
    const linkById = new Map(tocLinks.map((link) => [decodeURIComponent(link.getAttribute('href')?.slice(1) || ''), link]));
    const setActiveToc = (id) => {
      for (const link of tocLinks) link.classList.remove('is-active');
      const active = linkById.get(id);
      if (active) {
        active.classList.add('is-active');
        active.setAttribute('aria-current', 'location');
      }
      for (const link of tocLinks) {
        if (link !== active) link.removeAttribute('aria-current');
      }
    };
    const observer = new IntersectionObserver((entries) => {
      const visible = entries
        .filter((entry) => entry.isIntersecting)
        .sort((left, right) => left.boundingClientRect.top - right.boundingClientRect.top);
      if (visible[0]?.target?.id) setActiveToc(visible[0].target.id);
    }, { rootMargin: '-15% 0px -70% 0px', threshold: [0, 1] });
    tocHeadings.forEach((heading) => observer.observe(heading));
  }

  let lightbox = null;
  let lightboxReturnFocus = null;
  const closeLightbox = () => {
    if (!lightbox) return;
    lightbox.classList.remove('is-open');
    document.body.classList.remove('lightbox-open');
    lightbox.hidden = true;
    if (lightboxReturnFocus instanceof HTMLElement) lightboxReturnFocus.focus();
  };
  const openLightbox = (image) => {
    if (!(image instanceof HTMLImageElement)) return;
    if (!lightbox) {
      lightbox = document.createElement('div');
      lightbox.className = 'lightbox';
      lightbox.hidden = true;
      lightbox.setAttribute('role', 'dialog');
      lightbox.setAttribute('aria-modal', 'true');
      lightbox.setAttribute('aria-label', 'Просмотр изображения');

      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'lightbox-close';
      close.setAttribute('aria-label', 'Закрыть просмотр');
      close.textContent = '✕';

      const figure = document.createElement('figure');
      const large = document.createElement('img');
      large.className = 'lightbox-image';
      large.alt = '';
      const caption = document.createElement('figcaption');
      figure.append(large, caption);

      lightbox.append(close, figure);
      document.body.append(lightbox);
      close.addEventListener('click', closeLightbox);
      lightbox.addEventListener('click', (event) => {
        if (event.target === lightbox) closeLightbox();
      });
    }
    const large = lightbox.querySelector('.lightbox-image');
    const caption = lightbox.querySelector('figcaption');
    if (large instanceof HTMLImageElement) {
      large.src = image.dataset.full || image.currentSrc || image.src;
      large.alt = image.alt || '';
    }
    if (caption) caption.textContent = image.alt || '';
    lightboxReturnFocus = image;
    lightbox.hidden = false;
    lightbox.classList.add('is-open');
    document.body.classList.add('lightbox-open');
    lightbox.querySelector('.lightbox-close')?.focus();
  };

  document.addEventListener('click', (event) => {
    const image = event.target instanceof Element ? event.target.closest('.article-image[data-lightbox]') : null;
    if (image) openLightbox(image);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && lightbox?.classList.contains('is-open')) {
      event.preventDefault();
      closeLightbox();
      return;
    }
    const image = event.target instanceof Element ? event.target.closest('.article-image[data-lightbox]') : null;
    if (image && (event.key === 'Enter' || event.key === ' ')) {
      event.preventDefault();
      openLightbox(image);
    }
  });

  const sortableLinks = document.querySelector('[data-sortable-links]');
  if (sortableLinks) {
    const status = document.querySelector('[data-links-status]');
    let draggedLink = null;
    let savingOrder = false;
    const showLinkStatus = (message, isError = false) => {
      if (!status) return;
      status.hidden = false;
      status.textContent = message;
      status.classList.toggle('is-error', isError);
    };
    const clearLinkMarkers = () => {
      sortableLinks.querySelectorAll('.is-dragging, .is-drop-target').forEach((node) => {
        node.classList.remove('is-dragging', 'is-drop-target');
      });
    };
    const saveLinkOrder = async () => {
      if (savingOrder) return;
      savingOrder = true;
      const ids = [...sortableLinks.querySelectorAll('[data-link-id]')]
        .map((item) => item.getAttribute('data-link-id') || '')
        .filter(Boolean);
      const csrf = document.querySelector('meta[name="csrf"]')?.getAttribute('content') || '';
      const data = new URLSearchParams();
      data.append('csrf', csrf);
      for (const id of ids) data.append('order[]', id);
      showLinkStatus('Сохраняется новый порядок…');
      try {
        const response = await fetch('?action=reorder-site-links', {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
          throw new Error(payload.error || 'Не удалось сохранить порядок ссылок.');
        }
        window.location.reload();
      } catch (error) {
        savingOrder = false;
        showLinkStatus(error instanceof Error ? error.message : 'Не удалось сохранить порядок ссылок.', true);
      }
    };
    sortableLinks.addEventListener('dragstart', (event) => {
      const handle = event.target instanceof Element ? event.target.closest('[data-link-drag]') : null;
      const item = handle?.closest('[data-link-id]');
      if (!handle || !item) {
        event.preventDefault();
        return;
      }
      draggedLink = item;
      item.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.getAttribute('data-link-id') || '');
      }
    });
    sortableLinks.addEventListener('dragend', () => {
      draggedLink = null;
      clearLinkMarkers();
    });
    sortableLinks.addEventListener('dragover', (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-link-id]') : null;
      if (!target || !draggedLink) return;
      event.preventDefault();
      sortableLinks.querySelectorAll('.is-drop-target').forEach((node) => node.classList.remove('is-drop-target'));
      if (target !== draggedLink) target.classList.add('is-drop-target');
    });
    sortableLinks.addEventListener('drop', (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-link-id]') : null;
      if (!target || !draggedLink || target === draggedLink) return;
      event.preventDefault();
      const rect = target.getBoundingClientRect();
      const insertAfter = (event.clientY - rect.top) > rect.height / 2;
      target.parentNode.insertBefore(draggedLink, insertAfter ? target.nextSibling : target);
      draggedLink = null;
      clearLinkMarkers();
      saveLinkOrder();
    });
  }

  const sortableSections = document.querySelector('[data-sortable-sections]');
  if (sortableSections) {
    const status = document.querySelector('[data-sections-status]');
    let draggedSection = null;
    let savingSectionOrder = false;
    const showSectionStatus = (message, isError = false) => {
      if (!status) return;
      status.hidden = false;
      status.textContent = message;
      status.classList.toggle('is-error', isError);
    };
    const clearSectionMarkers = () => {
      sortableSections.querySelectorAll('.is-dragging, .is-drop-target').forEach((node) => {
        node.classList.remove('is-dragging', 'is-drop-target');
      });
    };
    const saveSectionOrder = async () => {
      if (savingSectionOrder) return;
      savingSectionOrder = true;
      const names = [...sortableSections.querySelectorAll('[data-section-name]')]
        .map((item) => item.getAttribute('data-section-name') || '')
        .filter(Boolean);
      const csrf = document.querySelector('meta[name="csrf"]')?.getAttribute('content') || '';
      const data = new URLSearchParams();
      data.append('csrf', csrf);
      for (const name of names) data.append('order[]', name);
      showSectionStatus('Сохраняется новый порядок разделов…');
      try {
        const response = await fetch('?action=reorder-sections', {
          method: 'POST',
          body: data,
          credentials: 'same-origin',
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
          throw new Error(payload.error || 'Не удалось сохранить порядок разделов.');
        }
        window.location.reload();
      } catch (error) {
        savingSectionOrder = false;
        showSectionStatus(error instanceof Error ? error.message : 'Не удалось сохранить порядок разделов.', true);
      }
    };
    sortableSections.addEventListener('dragstart', (event) => {
      const handle = event.target instanceof Element ? event.target.closest('[data-section-drag]') : null;
      const item = handle?.closest('[data-section-name]');
      if (!handle || !item) {
        event.preventDefault();
        return;
      }
      draggedSection = item;
      item.classList.add('is-dragging');
      if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.getAttribute('data-section-name') || '');
      }
    });
    sortableSections.addEventListener('dragend', () => {
      draggedSection = null;
      clearSectionMarkers();
    });
    sortableSections.addEventListener('dragover', (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-section-name]') : null;
      if (!target || !draggedSection) return;
      event.preventDefault();
      sortableSections.querySelectorAll('.is-drop-target').forEach((node) => node.classList.remove('is-drop-target'));
      if (target !== draggedSection) target.classList.add('is-drop-target');
    });
    sortableSections.addEventListener('drop', (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-section-name]') : null;
      if (!target || !draggedSection || target === draggedSection) return;
      event.preventDefault();
      const rect = target.getBoundingClientRect();
      const insertAfter = (event.clientY - rect.top) > rect.height / 2;
      target.parentNode.insertBefore(draggedSection, insertAfter ? target.nextSibling : target);
      draggedSection = null;
      clearSectionMarkers();
      saveSectionOrder();
    });
  }
})();

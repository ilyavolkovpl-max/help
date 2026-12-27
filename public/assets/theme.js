(() => {
  const storageKey = 'help-theme';
  const root = document.documentElement;
  const meta = document.querySelector('meta[name="theme-default"]');
  const defaultTheme = meta?.content || 'auto';
  const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  const storedTheme = () => {
    try {
      const value = window.localStorage.getItem(storageKey);
      return value === 'light' || value === 'dark' ? value : '';
    } catch {
      return '';
    }
  };

  const resolveTheme = (preference) => {
    if (preference === 'light' || preference === 'dark') return preference;
    return media?.matches ? 'dark' : 'light';
  };

  const applyTheme = (preference) => {
    const resolved = resolveTheme(preference);
    root.dataset.theme = resolved;
    root.dataset.themePreference = preference;
    const button = document.querySelector('[data-theme-toggle]');
    if (button) {
      button.setAttribute('aria-label', resolved === 'dark' ? 'Включить светлую тему' : 'Включить тёмную тему');
      button.setAttribute('title', resolved === 'dark' ? 'Светлая тема' : 'Тёмная тема');
      button.setAttribute('aria-pressed', String(resolved === 'dark'));
      const label = button.querySelector('.theme-toggle-label');
      if (label) label.textContent = resolved === 'dark' ? 'Светлая' : 'Тёмная';
    }
  };

  applyTheme(storedTheme() || defaultTheme);

  media?.addEventListener?.('change', () => {
    if (!storedTheme()) applyTheme(defaultTheme);
  });

  document.addEventListener('DOMContentLoaded', () => {
    applyTheme(storedTheme() || defaultTheme);
    const button = document.querySelector('[data-theme-toggle]');
    button?.addEventListener('click', () => {
      const next = root.dataset.theme === 'dark' ? 'light' : 'dark';
      try {
        window.localStorage.setItem(storageKey, next);
      } catch {
        // Preference is optional.
      }
      applyTheme(next);
    });
  });

  // Restore "recently read" list in the sidebar from localStorage.
  const renderRecent = () => {
    const container = document.querySelector('#recent-page-links');
    const section = document.querySelector('#recent-pages');
    if (!container || !section) return;
    const links = [...document.querySelectorAll('#page-links .page-link')];
    const bySlug = new Map(links.map((link) => [link.dataset.slug || '', link]));
    let recent = [];
    try {
      const parsed = JSON.parse(window.localStorage.getItem('help-recent-read') || '[]');
      if (Array.isArray(parsed)) {
        recent = parsed.filter((entry) => entry && typeof entry.slug === 'string').slice(0, 5);
      }
    } catch {
      recent = [];
    }
    const available = recent.filter((entry) => bySlug.has(entry.slug));
    container.replaceChildren();
    if (available.length === 0) {
      section.hidden = true;
      return;
    }
    for (const entry of available) {
      const source = bySlug.get(entry.slug);
      const link = document.createElement('a');
      link.className = 'recent-page-link';
      link.href = source.href;
      link.textContent = source.dataset.title || source.textContent || entry.slug;
      if (source.classList.contains('is-active')) link.classList.add('is-active');
      container.append(link);
    }
    section.hidden = false;
  };

  const rememberCurrentPage = () => {
    const active = document.querySelector('#page-links .page-link.is-active');
    const title = document.querySelector('.article-header h1')?.textContent?.trim();
    if (!active || !title) return;
    const slug = active.dataset.slug || '';
    if (!slug) return;
    let recent = [];
    try {
      const parsed = JSON.parse(window.localStorage.getItem('help-recent-read') || '[]');
      if (Array.isArray(parsed)) recent = parsed;
    } catch {
      recent = [];
    }
    recent = [{ slug, title, at: Date.now() }, ...recent.filter((entry) => entry && entry.slug !== slug)].slice(0, 8);
    try {
      window.localStorage.setItem('help-recent-read', JSON.stringify(recent));
    } catch {
      // Ignore storage quota errors.
    }
  };

  document.addEventListener('DOMContentLoaded', () => {
    rememberCurrentPage();
    renderRecent();
  });
})();

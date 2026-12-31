/* Zachowanie ram panelu i list. Działa na zwykłych tabelach, więc moduły klientów nie wymagają zmian. */
(() => {
  'use strict';
  const all = (selector, root = document) => Array.from(root.querySelectorAll(selector));
  const one = (selector, root = document) => root.querySelector(selector);
  const client = document.body.dataset.editorMode === 'client';
  const content = one('.content');
  const words = node => node.textContent.replace(/\s+/g, ' ').trim();
  if (!content) return;

  // Menu na telefonie
  const toggle = one('.sidebar-toggle');
  toggle?.addEventListener('click', () => {
    const open = toggle.closest('.sidebar').classList.toggle('is-open');
    toggle.setAttribute('aria-expanded', String(open));
    toggle.textContent = open ? 'Zamknij' : 'Menu';
  });
  one('.sidebar nav [aria-current="page"]')?.scrollIntoView({ block: 'nearest' });

  // Tytuł ekranu jest w nagłówku. Powtórzony w treści znika, a główny przycisk wędruje obok tytułu.
  const title = one('.topbar h1');
  for (const heading of all('h1, h2', content).slice(0, 2)) {
    if (words(heading).toLowerCase() === words(title).toLowerCase()) heading.hidden = true;
  }
  const bar = one('.topbar-actions');
  const lead = one('.system-hero:not(.update-hero), .page-editor__head', content);
  if (lead && !lead.closest('form') && content.querySelector('table, .metric, .rkv-cards')?.compareDocumentPosition(lead) & Node.DOCUMENT_POSITION_PRECEDING) {
    all('a.button', lead).forEach(link => bar.append(link));
    all('.actions', lead).forEach(box => { if (!box.childElementCount) box.remove(); });
    if (!all('h1, h2, p, form, button', lead).some(node => !node.hidden && getComputedStyle(node).display !== 'none')) lead.hidden = true;
  }

  // Listy
  const states = { opublikowany: 'published', opublikowana: 'published', opublikowane: 'published', opublikowano: 'published', published: 'published', aktywny: 'published', aktywna: 'published', szkic: 'draft', draft: 'draft', archiwum: 'archived', archived: 'archived' };
  const names = { published: 'Opublikowany', draft: 'Szkic', archived: 'Archiwum' };
  const isEdit = node => node.matches('a[href]') && /^(edytuj|otwórz|zmień)$/i.test(words(node));

  function rowMenu(items) {
    const menu = document.createElement('details');
    menu.className = 'row-menu';
    const summary = document.createElement('summary');
    summary.setAttribute('aria-label', 'Więcej działań');
    summary.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>';
    const box = document.createElement('div');
    for (const item of items) {
      const control = item.matches('form') ? one('button', item) : item;
      if (control && /^(usuń|skasuj)/i.test(words(control))) control.classList.add('danger');
      box.append(item);
    }
    menu.append(summary, box);
    menu.addEventListener('toggle', () => {
      if (!menu.open) return;
      all('.row-menu[open]').forEach(other => { if (other !== menu) other.open = false; });
      menu.classList.remove('up');
      menu.classList.toggle('up', box.getBoundingClientRect().bottom > innerHeight);
    });
    return menu;
  }

  for (const table of all('table', content)) {
    if (table.matches('.installations-table')) continue;
    const captions = all('thead th', table).map(words);
    const rows = all('tbody tr', table);
    if (rows.length === 1 && rows[0].cells.length === 1 && captions.length > 1) {
      if (table.tHead) table.tHead.hidden = true; // pusta lista: sam komunikat
      continue;
    }
    if (!captions.length || rows.some(row => one('select, textarea, input:not([type="hidden"], [role="switch"])', row))) {
      table.classList.add('is-stack');
      for (const row of rows) Array.from(row.cells).forEach((cell, i) => { if (captions[i] && row.cells.length === captions.length) cell.dataset.caption = captions[i]; });
      continue;
    }
    let isList = false;
    for (const row of rows) {
      if (row.cells.length !== captions.length) continue;
      const last = row.cells[row.cells.length - 1];
      const items = all('a[href], form', last).filter(node => !node.parentElement.closest('form'));
      const edit = items.find(isEdit);
      const plain = items.every(node => node.matches('a') || (all('button', node).length === 1 && !one('details', node)));
      Array.from(row.cells).forEach((cell, i) => {
        const state = !cell.childElementCount && states[words(cell).toLowerCase()];
        if (state) {
          const pill = document.createElement('span');
          pill.className = 'status-pill status-pill--' + state;
          pill.textContent = /^[a-z]/.test(words(cell)) ? names[state] : words(cell);
          cell.replaceChildren(pill);
        }
        if (/^id$/i.test(captions[i])) cell.classList.add('col-id');
      });
      if (!edit || !plain) continue;
      isList = true;
      const rest = items.filter(node => node !== edit);
      const box = document.createElement('div');
      box.className = 'row-actions';
      edit.classList.add('button', 'secondary');
      box.append(edit);
      if (rest.length) box.append(rowMenu(rest));
      last.replaceChildren(box);
      edit.setAttribute('aria-label', 'Edytuj: ' + words(row.cells[/^id$/i.test(captions[0]) || !words(row.cells[0]) ? 1 : 0]).slice(0, 80));
      row.classList.add('opens');
      row.addEventListener('click', event => {
        if (event.defaultPrevented || event.target.closest('a, button, summary, details, input, label') || String(getSelection())) return;
        if (event.ctrlKey || event.metaKey) window.open(edit.href, '_blank', 'noopener'); else location.assign(edit.href);
      });
    }
    all('thead th', table).forEach((cell, i) => {
      if (/^id$/i.test(captions[i])) cell.classList.add('col-id');
      if (isList && i === captions.length - 1) cell.textContent = '';
    });
    if (isList) table.classList.add('is-list');
    else {
      const scroll = document.createElement('div');
      scroll.className = 'table-scroll';
      table.before(scroll);
      scroll.append(table);
    }
  }
  document.addEventListener('click', event => {
    all('.row-menu[open]').forEach(menu => { if (!menu.contains(event.target)) menu.open = false; });
  });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    const menu = one('.row-menu[open]');
    if (menu) { menu.open = false; one('summary', menu).focus(); }
  });

  all('table.is-list td > img', content).forEach(image => image.classList.add('thumb'));
  // Listy modułów bez miniatur dostają ikonę swojego rodzaju treści z menu.
  const section = one('.sidebar nav a[aria-current="page"]');
  if (section && one('svg', section)) for (const row of all('table.is-list tbody tr.opens', content)) {
    const cell = Array.from(row.cells).find(item => !item.classList.contains('col-id'));
    if (!cell || one('img, .thumb', cell)) continue;
    const icon = document.createElement('i');
    icon.className = 'thumb ' + (section.className.match(/tone-\w+/)?.[0] || '');
    icon.setAttribute('aria-hidden', 'true');
    icon.append(one('svg', section).cloneNode(true));
    cell.prepend(icon);
  }
  all('table.is-list td:has(> .thumb)', content).forEach(cell => {
    if (/^[–—-]?$/.test(cell.textContent.trim())) {
      cell.replaceChildren(one('.thumb', cell));
      cell.classList.add('has-thumb--only');
    }
    cell.classList.add('has-thumb');
  });
  const actions = one('.topbar-actions');
  if (actions && !actions.childElementCount) actions.hidden = true;

  // Przełącznik „W menu” na liście podstron zapisuje się od razu.
  let toast, toastTimer;
  const say = (text, bad) => {
    if (!toast) {
      toast = document.createElement('p');
      toast.className = 'toast';
      toast.setAttribute('role', 'status');
    }
    // Otwarte okno zasłania resztę strony, więc komunikat musi być w nim.
    (all('dialog[open]').pop() || document.body).append(toast);
    toast.offsetWidth;
    clearTimeout(toastTimer);
    toast.textContent = text;
    toast.classList.toggle('is-bad', !!bad);
    toast.classList.add('is-on');
    toastTimer = setTimeout(() => toast.classList.remove('is-on'), bad ? 7000 : 3000);
  };
  window.rkvSay = say;
  for (const input of all('[data-menu-url]', content)) input.addEventListener('change', async () => {
    if (input.dataset.busy) { input.checked = !input.checked; return; }
    const wanted = input.checked;
    input.dataset.busy = '1';
    try {
      const response = await fetch('/admin/pages', { method: 'POST', body: new URLSearchParams({
        action: 'menu', url: input.dataset.menuUrl, visible: wanted ? '1' : '0', _csrf: input.closest('table').dataset.csrf,
      }) });
      if (response.redirected) throw new Error('Sesja wygasła. Zaloguj się ponownie.');
      const result = await response.json().catch(() => ({}));
      if (!response.ok || !result.message) throw new Error(result.error || 'Nie udało się zapisać. Spróbuj ponownie.');
      say(result.message);
    } catch (error) {
      input.checked = !wanted;
      say(error instanceof TypeError ? 'Brak połączenia. Nic nie zmieniono.' : error.message, true);
    }
    delete input.dataset.busy;
  });

  // Podgląd witryny na ekranie Start: pełna szerokość komputera pomniejszona do ramki.
  const preview = one('[data-site-preview]');
  if (preview) {
    const fit = () => preview.style.setProperty('--zoom', preview.parentElement.clientWidth / 1280);
    // Pasek „Edytuj tę stronę” w podglądzie tylko zasłania stronę.
    const tidy = () => preview.contentDocument?.getElementById('rkv-editor-bar')?.remove();
    preview.addEventListener('load', tidy);
    tidy();
    new ResizeObserver(fit).observe(preview.parentElement);
    fit();
  }

  // Filtr z listy rozwijanej działa od razu
  all('form.filters select').forEach(select => select.addEventListener('change', () => select.form.requestSubmit()));

  // Start: wyniki w trakcie pisania
  const find = one('[data-find]');
  if (find) {
    const input = one('input', find), box = one('[data-found]');
    let timer, request = 0;
    const load = async () => {
      const current = ++request, query = input.value.trim();
      if (query.length < 2) { box.replaceChildren(); return; }
      try {
        const response = await fetch('/admin?format=json&q=' + encodeURIComponent(query));
        const data = await response.json();
        if (current === request) box.innerHTML = data.html;
      } catch {
        if (current === request) box.textContent = 'Nie udało się wyszukać. Odśwież stronę i spróbuj ponownie.';
      }
    };
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
    find.addEventListener('submit', event => { event.preventDefault(); clearTimeout(timer); load(); });
    if (client && innerWidth > 900) input.focus({ preventScroll: true });
  }
})();

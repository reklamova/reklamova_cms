/* Wspólny ekran zdjęć: edycja, widoczność, kolejność i wgrywanie bez przeładowania strony. */
(() => {
  'use strict';
  const box = document.querySelector('[data-gallery]');
  if (!box) return;
  const one = (selector, root = document) => root.querySelector(selector);
  const grid = one('.shots-grid', box);
  const say = (text, bad) => window.rkvSay?.(text, bad);
  const cards = () => Array.from(grid.children);
  const make = (tag, text = '', cls = '') => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    if (cls) node.className = cls;
    return node;
  };

  async function send(action, values = {}) {
    const data = new FormData();
    data.set('gallery_action', action);
    data.set('_csrf', box.dataset.csrf);
    for (const [key, value] of Object.entries(values)) {
      if (Array.isArray(value)) value.forEach(item => data.append(key + '[]', item));
      else data.set(key, value);
    }
    let response;
    try {
      response = await fetch(location.pathname, { method: 'POST', body: data });
    } catch {
      throw new Error('Brak połączenia. Nic nie zmieniono.');
    }
    if (response.redirected) throw new Error('Sesja wygasła. Zaloguj się ponownie.');
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result.message) throw new Error(result.error || 'Nie udało się zapisać. Spróbuj ponownie.');
    return result;
  }
  const build = html => {
    const holder = document.createElement('template');
    holder.innerHTML = html;
    return holder.content.firstElementChild;
  };
  const swap = (card, html) => {
    const fresh = build(html);
    // Ta sama fotografia nie mruga przy zmianie opisu.
    const before = one('.shot-open img', card), after = one('.shot-open img', fresh);
    if (before && after && before.getAttribute('src') === after.getAttribute('src')) after.replaceWith(before);
    card.replaceWith(fresh);
    return fresh;
  };
  const count = () => {
    one('[data-count]', box).textContent = grid.childElementCount;
    one('.shots-empty', box).hidden = grid.childElementCount > 0;
  };

  /* Kolejność */
  const ids = () => cards().map(card => card.dataset.id);
  let saved = ids(), saving = Promise.resolve();
  function saveOrder() {
    const wanted = ids();
    if (wanted.join() === saved.join()) return;
    saving = saving.then(async () => {
      try {
        say((await send('order', { ids: wanted })).message);
        saved = wanted;
      } catch (error) {
        const byId = new Map(cards().map(card => [card.dataset.id, card]));
        saved.forEach(id => byId.has(id) && grid.append(byId.get(id)));
        say(error.message, true);
      }
    });
  }

  let drag = null, justDragged = false;
  grid.addEventListener('pointerdown', event => {
    const grip = event.target.closest('.shot-grip');
    const photo = event.target.closest('.shot-photo');
    // Dotykiem przeciąga się tylko uchwytem, żeby dało się przewijać stronę.
    if (event.button || !photo || (!grip && event.pointerType !== 'mouse') || !one('.shot-grip', photo)) return;
    drag = { card: photo.closest('.shot'), id: event.pointerId, x: event.clientX, y: event.clientY, photo };
  });
  const place = () => {
    drag.ghost.style.transform = `translate(${drag.nowX - drag.width / 2}px, ${drag.nowY - drag.height / 2}px) rotate(2deg)`;
    const over = document.elementFromPoint(drag.nowX, drag.nowY)?.closest('.shot');
    if (!over || over === drag.card || over.parentElement !== grid) return;
    const rect = over.getBoundingClientRect();
    // Dopiero środek kafelka zmienia miejsce, dzięki temu kafelki nie skaczą na granicy.
    if (Math.abs(drag.nowX - rect.left - rect.width / 2) > rect.width * .35) return;
    const list = cards();
    if (list.indexOf(over) > list.indexOf(drag.card)) over.after(drag.card); else over.before(drag.card);
  };
  const glide = () => {
    if (!drag?.ghost) return;
    const edge = 90, speed = drag.nowY < edge ? drag.nowY - edge : drag.nowY > innerHeight - edge ? drag.nowY - innerHeight + edge : 0;
    if (speed) { scrollBy(0, speed / 5); place(); }
    requestAnimationFrame(glide);
  };
  addEventListener('pointermove', event => {
    if (!drag || event.pointerId !== drag.id) return;
    drag.nowX = event.clientX;
    drag.nowY = event.clientY;
    if (!drag.ghost) {
      if (Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 7) return;
      drag.from = ids();
      drag.width = Math.min(200, drag.photo.clientWidth);
      drag.height = drag.width * .75;
      drag.ghost = make('div', '', 'shot-ghost');
      drag.ghost.style.width = drag.width + 'px';
      drag.ghost.style.height = drag.height + 'px';
      const image = one('.shot-open img', drag.card);
      if (image) drag.ghost.append(image.cloneNode());
      document.body.append(drag.ghost);
      document.body.classList.add('is-dragging');
      drag.card.classList.add('is-dragged');
      requestAnimationFrame(glide);
    }
    event.preventDefault();
    place();
  });
  function drop(keep) {
    if (!drag) return;
    const { ghost, card, from } = drag;
    drag = null;
    if (!ghost) return;
    ghost.remove();
    document.body.classList.remove('is-dragging');
    card.classList.remove('is-dragged');
    justDragged = true;
    setTimeout(() => { justDragged = false; }, 50);
    if (keep) saveOrder();
    else {
      const byId = new Map(cards().map(item => [item.dataset.id, item]));
      from.forEach(id => byId.has(id) && grid.append(byId.get(id)));
    }
  }
  addEventListener('pointerup', event => { if (event.pointerId === drag?.id) drop(true); });
  addEventListener('pointercancel', event => { if (event.pointerId === drag?.id) drop(false); });
  addEventListener('keydown', event => { if (event.key === 'Escape' && drag?.ghost) drop(false); });
  grid.addEventListener('dragstart', event => event.preventDefault());
  grid.addEventListener('click', event => {
    if (justDragged) { event.preventDefault(); event.stopPropagation(); }
  }, true);
  grid.addEventListener('keydown', event => {
    const grip = event.target.closest('.shot-grip');
    const step = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[event.key];
    if (!grip || !step) return;
    event.preventDefault();
    const card = grip.closest('.shot');
    if (step < 0) card.previousElementSibling?.before(card); else card.nextElementSibling?.after(card);
    grip.focus();
    clearTimeout(grid.timer);
    grid.timer = setTimeout(saveOrder, 600);
  });

  /* Okna */
  function dialog(title, cls = '') {
    const window = make('dialog', '', 'rkv-dialog shot-dialog ' + cls);
    const header = make('header'), close = make('button', 'Zamknij', 'secondary');
    close.type = 'button';
    close.addEventListener('click', () => window.close());
    header.append(make('h2', title), close);
    window.append(header);
    window.addEventListener('close', () => window.remove());
    document.body.append(window);
    return window;
  }
  const button = (text, cls, action) => {
    const node = make('button', text, cls);
    node.type = 'button';
    node.addEventListener('click', action);
    return node;
  };
  function askDelete(card, done) {
    const window = dialog('Usunąć to zdjęcie?', 'shot-dialog--ask');
    const foot = make('footer');
    const yes = button('Usuń na stałe', 'secondary danger', async () => {
      yes.disabled = true;
      try {
        const result = await send('delete', { id: card.dataset.id });
        card.remove();
        saved = saved.filter(id => id !== card.dataset.id);
        count();
        window.close();
        done?.();
        say(result.message);
      } catch (error) {
        yes.disabled = false;
        say(error.message, true);
      }
    });
    foot.append(button('Zostaw', '', () => window.close()), yes);
    window.append(make('p', (card.dataset.title ? '„' + card.dataset.title + '” zniknie' : 'Zniknie') + ' z panelu i ze strony. Jeśli chcesz tylko schować, wyłącz „Na stronie”.'), foot);
    window.showModal();
  }
  function edit(card) {
    const window = dialog('Edytuj zdjęcie');
    const form = make('form'), figure = make('figure'), image = make('img'), fields = make('div', '', 'shot-fields');
    form.className = 'shot-edit';
    form.id = 'shot-form';
    image.alt = '';
    image.src = card.dataset.large;
    figure.append(image);
    if ('canPhoto' in box.dataset) {
      const label = make('label', 'Zmień zdjęcie', 'button secondary shots-add'), input = make('input');
      input.type = 'file';
      input.accept = 'image/*';
      input.addEventListener('change', async () => {
        if (!input.files.length) return;
        label.classList.add('is-busy');
        try {
          const result = await send('photo', { id: card.dataset.id, photo: await shrink(input.files[0]) });
          card = swap(card, result.html);
          image.src = card.dataset.large;
          say(result.message);
        } catch (error) { say(error.message, true); }
        input.value = '';
        label.classList.remove('is-busy');
      });
      label.append(input);
      const wrap = make('div', '', 'shots');
      wrap.append(label);
      figure.append(wrap);
    }
    const field = (text, node, value, max) => {
      const label = make('label', text, 'field');
      node.value = value;
      node.maxLength = max;
      label.append(node);
      fields.append(label);
      return node;
    };
    const title = field('Tytuł', make('input'), card.dataset.title, 190);
    const text = field(box.dataset.textLabel, make('textarea'), card.dataset.text, 2000);
    form.append(figure, fields);
    const foot = make('footer'), save = make('button', 'Zapisz');
    save.setAttribute('form', form.id);
    foot.append(save);
    if ('canDelete' in box.dataset) foot.append(button('Usuń zdjęcie', 'secondary danger', () => askDelete(card, () => { clean = true; window.close(); })));
    let clean = false;
    const changed = () => title.value !== card.dataset.title || text.value !== card.dataset.text;
    form.addEventListener('submit', async event => {
      event.preventDefault();
      save.disabled = true;
      try {
        const result = await send('save', { id: card.dataset.id, title: title.value, text: text.value });
        card = swap(card, result.html);
        clean = true;
        window.close();
        one('.shot-open', card).focus({ preventScroll: true });
        say(result.message);
      } catch (error) {
        save.disabled = false;
        say(error.message, true);
      }
    });
    // Zamknięcie nie gubi wpisanego tekstu bez ostrzeżenia.
    window.addEventListener('close', () => {
      if (clean || !changed()) return;
      const kept = { title: title.value, text: text.value };
      const ask = dialog('Zapisać zmiany?', 'shot-dialog--ask'), askFoot = make('footer');
      askFoot.append(button('Zapisz', '', async () => {
        try {
          const result = await send('save', { id: card.dataset.id, ...kept });
          card = swap(card, result.html);
          ask.close();
          say(result.message);
        } catch (error) { say(error.message, true); }
      }), button('Nie zapisuj', 'secondary', () => ask.close()));
      ask.append(make('p', 'Tytuł lub opis został zmieniony.'), askFoot);
      ask.showModal();
    });
    window.append(form, foot);
    window.showModal();
    // Na telefonie klawiatura zasłoniłaby zdjęcie, zanim ktoś je zobaczy.
    if (matchMedia('(pointer: fine)').matches) { title.focus(); title.setSelectionRange(0, 0); title.scrollLeft = 0; } else one('header button', window).focus();
  }

  /* Działania na kafelku */
  grid.addEventListener('click', event => {
    const action = event.target.closest('[data-do]')?.dataset.do;
    const card = event.target.closest('.shot');
    if (!action || action === 'visible') return;
    const menu = event.target.closest('.row-menu');
    if (menu) menu.open = false;
    if (action === 'edit') edit(card);
    if (action === 'delete') askDelete(card);
    if (action === 'first') grid.prepend(card);
    if (action === 'last') grid.append(card);
    if (action === 'first' || action === 'last') {
      card.scrollIntoView({ block: 'center' });
      saveOrder();
    }
  });
  grid.addEventListener('change', async event => {
    const input = event.target.closest('[data-do="visible"]');
    if (!input) return;
    const card = input.closest('.shot'), wanted = input.checked;
    input.disabled = true;
    card.classList.toggle('is-hidden', !wanted);
    try {
      const result = await send('visible', { id: card.dataset.id, visible: wanted ? '1' : '0' });
      one('[data-do="visible"]', swap(card, result.html)).focus({ preventScroll: true });
      say(result.message);
    } catch (error) {
      input.checked = !wanted;
      input.disabled = false;
      card.classList.toggle('is-hidden', wanted);
      say(error.message, true);
    }
  });

  /* Wgrywanie */
  const adder = one('[data-add]', box);
  const max = Number(box.dataset.max);
  // Zdjęcie z aparatu zmniejszamy przed wysłaniem: szybciej się wgra i nie spowolni strony.
  async function shrink(file) {
    const ready = /^image\/(jpeg|png|webp|gif|avif)$/.test(file.type);
    if (ready && !/jpeg|webp/.test(file.type) && file.size <= max) return file;
    if (ready && file.size < 900000) return file;
    let bitmap;
    try {
      bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
      if (!ready) throw new Error('Tego formatu nie da się użyć. Zapisz zdjęcie jako JPG.');
      if (file.size > max) throw new Error('Plik jest za duży. Limit to ' + Math.round(max / 1048576) + ' MB.');
      return file;
    }
    const scale = Math.min(1, 2400 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    const paint = canvas.getContext('2d');
    paint.fillStyle = '#fff';
    paint.fillRect(0, 0, canvas.width, canvas.height);
    paint.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', .86));
    if (!blob || (ready && scale === 1 && blob.size >= file.size)) return file;
    return new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' });
  }
  // Nazwa z aparatu (IMG_2034) nic nie mówi, więc nie trafia na stronę jako tytuł.
  const titleFrom = name => {
    const title = name.replace(/\.[^.]*$/, '').replace(/[_\s]+/g, ' ').trim();
    return /^(img|dsc[fn]?|dscn|pxl|image|photo|zdj[eę]cie|screenshot|whatsapp image|received|fb img|p)?[\s\-_.()\d]*(at [\d. ]+|wa\d+|mp|~\d+)?$/i.test(title) || /^[0-9a-f-]{16,}$/i.test(title) ? '' : title.slice(0, 190);
  };
  let busy = false;
  async function add(files) {
    if (busy || !files.length) return;
    busy = true;
    const label = adder.closest('label'), progress = one('.shots-progress', box), problems = one('.shots-problems', box), fresh = [];
    label.classList.add('is-busy');
    adder.disabled = true;
    problems.replaceChildren();
    problems.hidden = true;
    progress.hidden = false;
    for (const [index, file] of files.entries()) {
      one('span', progress).textContent = files.length > 1 ? 'Dodaję zdjęcie ' + (index + 1) + ' z ' + files.length : 'Dodaję zdjęcie';
      one('i b', progress).style.width = (index + .5) / files.length * 100 + '%';
      try {
        const result = await send('add', { title: titleFrom(file.name), photo: await shrink(file) });
        const card = build(result.html);
        card.classList.add('is-new');
        grid.append(card);
        saved.push(card.dataset.id);
        fresh.push(card);
        count();
      } catch (error) {
        problems.append(make('li', file.name + ': ' + error.message));
        problems.hidden = false;
      }
    }
    progress.hidden = true;
    adder.value = '';
    adder.disabled = false;
    label.classList.remove('is-busy');
    busy = false;
    if (!fresh.length) return;
    fresh[0].scrollIntoView({ block: 'center' });
    say(fresh.length === 1 ? 'Dodano zdjęcie. Kliknij je, aby dodać opis.' : 'Dodano zdjęcia: ' + fresh.length + '. Kliknij zdjęcie, aby dodać opis.');
    if (fresh.length === 1 && files.length === 1) edit(fresh[0]);
  }
  if (adder) {
    adder.addEventListener('change', () => add(Array.from(adder.files)));
    let depth = 0;
    const carries = event => event.dataTransfer?.types.includes('Files');
    addEventListener('dragenter', event => { if (carries(event) && !one('dialog[open]')) { depth++; box.classList.add('is-over'); } });
    addEventListener('dragleave', event => { if (carries(event) && --depth <= 0) { depth = 0; box.classList.remove('is-over'); } });
    addEventListener('dragover', event => { if (carries(event)) event.preventDefault(); });
    addEventListener('drop', event => {
      if (!carries(event)) return;
      event.preventDefault();
      depth = 0;
      box.classList.remove('is-over');
      if (!one('dialog[open]')) add(Array.from(event.dataTransfer.files));
    });
  }
  addEventListener('beforeunload', event => { if (busy) event.preventDefault(); });
})();

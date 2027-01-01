/** WSS Search — accessible suggestions, grouped categories, full results page. */
(() => {
  'use strict';
  const widgets = document.querySelectorAll('[data-wss-woo-search]');
  if (!widgets.length) return;
  const length = value => [...String(value || '')].length;
  const highlight = (target, value, term) => {
    const text = String(value || ''), needle = String(term || '');
    const offset = text.toLocaleLowerCase().indexOf(needle.toLocaleLowerCase());
    if (!needle || offset < 0) { target.textContent = text; return; }
    target.append(document.createTextNode(text.slice(0, offset)));
    const strong = document.createElement('strong');
    strong.textContent = text.slice(offset, offset + needle.length);
    target.append(strong, document.createTextNode(text.slice(offset + needle.length)));
  };
  widgets.forEach(root => {
    const form = root.querySelector('.wss-woo-search__form');
    const input = root.querySelector('.wss-woo-search__input');
    const clear = root.querySelector('.wss-woo-search__clear');
    const dropdown = root.querySelector('.wss-woo-search__dropdown');
    const list = root.querySelector('.wss-woo-search__list');
    const categoryList = root.querySelector('.wss-woo-search__categories');
    const status = root.querySelector('.wss-woo-search__status');
    const all = root.querySelector('.wss-woo-search__all');
    const endpoint = root.dataset.endpoint;
    if (!form || !input || !clear || !dropdown || !list || !categoryList || !status || !all || !endpoint) return;
    const profile = root.dataset.profile || 'default';
    const min = Math.max(1, parseInt(root.dataset.minLength || '2', 10));
    const delay = Math.max(100, parseInt(root.dataset.delay || '250', 10));
    const emptyText = root.dataset.emptyText || 'No results found';
    const loadingText = root.dataset.loadingText || 'Searching…';
    const cache = new Map();
    let controller = null, timer = 0, sequence = 0;
    const searchUrl = term => {
      const url = new URL(root.dataset.resultsBase || form.action, window.location.href);
      if (input.name === 's') {
        url.searchParams.set('post_type', 'product');
        url.searchParams.set('s', term);
        return url.toString();
      }
      url.searchParams.set('wss_results', '1');
      url.searchParams.set('wss_profile', profile);
      url.searchParams.set('wss_q', term);
      return url.toString();
    };
    const open = () => {
      dropdown.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      root.classList.add('is-open');
      if (root.dataset.mobileFullscreen === '1') root.classList.add('is-fullscreen-ready');
    };
    const close = () => {
      dropdown.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      root.classList.remove('is-open');
    };
    const reset = () => {
      list.replaceChildren(); categoryList.replaceChildren();
      status.textContent = ''; all.hidden = true;
    };
    const message = text => { reset(); status.textContent = text; open(); };
    const cancel = () => {
      window.clearTimeout(timer);
      if (controller) controller.abort();
      controller = null;
      sequence += 1;
    };
    const addResult = (item, term) => {
      if (!item || typeof item.name !== 'string' || typeof item.url !== 'string') return;
      const link = document.createElement('a');
      link.className = 'wss-woo-search__item'; link.href = item.url;
      link.dataset.wssResultId = String(item.id || '');
      if (item.image) {
        const img = document.createElement('img');
        img.className = 'wss-woo-search__image'; img.alt = '';
        img.src = item.image; img.width = 46; img.height = 46;
        img.loading = 'lazy'; img.onerror = () => { img.hidden = true; };
        link.append(img);
      }
      const body = document.createElement('span'); body.className = 'wss-woo-search__item-body';
      if (item.type) { const type = document.createElement('small'); type.className = 'wss-woo-search__type'; type.textContent = item.type; body.append(type); }
      const title = document.createElement('span'); title.className = 'wss-woo-search__name';
      highlight(title, item.name, term); body.append(title);
      if (item.price) { const price = document.createElement('span'); price.className = 'wss-woo-search__price'; price.textContent = item.price; body.append(price); }
      if (item.excerpt) { const excerpt = document.createElement('span'); excerpt.className = 'wss-woo-search__excerpt'; excerpt.textContent = item.excerpt; body.append(excerpt); }
      link.append(body); list.append(link);
    };
    const render = (data, term) => {
      reset();
      const items = Array.isArray(data?.items) ? data.items : [];
      items.forEach(item => addResult(item, term));
      const cats = Array.isArray(data?.categories) ? data.categories : [];
      if (cats.length) {
        const heading = document.createElement('div'); heading.className = 'wss-woo-search__group-heading'; heading.textContent = root.dataset.heading || 'Categories'; categoryList.append(heading);
        cats.forEach(cat => {
          if (!cat.url || !cat.name) return;
          const link = document.createElement('a');link.className = 'wss-woo-search__category';
          link.href = cat.url;link.textContent = cat.name;categoryList.append(link);
        });
      }
      if (!items.length && !cats.length) status.textContent = emptyText;
      if (data?.suggestion) {
        const link = document.createElement('a');link.className = 'wss-woo-search__suggestion';
        link.href = searchUrl(data.suggestion);link.textContent = (root.dataset.suggestion || 'Did you mean %s?').replace('%s', () => data.suggestion);
        categoryList.append(link);
      }
      all.href = searchUrl(term);all.hidden = false;
      open();
    };
    const search = async (term, token) => {
      const key = term.toLocaleLowerCase();
      if (cache.has(key)) { if (token === sequence) render(cache.get(key), term); return; }
      const requestController = new AbortController();
      controller = requestController;
      message(loadingText);
      try {
        const url = new URL(endpoint, location.href);
        url.searchParams.set('term', term);url.searchParams.set('profile', profile);
        const res = await fetch(url.toString(), { credentials:'same-origin', headers:{Accept:'application/json'},signal:requestController.signal });
        if (!res.ok) throw new Error(String(res.status));
        const data = await res.json();
        if (token !== sequence || input.value.trim() !== term) return;
        if (cache.size >= 30) cache.delete(cache.keys().next().value);
        cache.set(key, data);render(data, term);
      } catch (e) {
        if (e?.name !== 'AbortError' && token === sequence) message(root.dataset.unavailable || 'Search temporarily unavailable');
      } finally { if (controller === requestController) controller = null; }
    };
    const onInput = () => {
      cancel(); clear.hidden = !input.value;
      const term = input.value.trim();
      reset(); close();
      if (length(term) < min) return;
      const token = sequence;
      timer = window.setTimeout(() => search(term, token), delay);
    };
    // Reopen suggestions for a prefilled query on focus or a repeated click.
    // The input event alone does not fire when the text is unchanged.
    const onActivate = () => {
      clear.hidden = !input.value;
      const term = input.value.trim();
      if (length(term) < min || !dropdown.hidden) return;
      cancel();
      // Cached suggestions render immediately; otherwise fetch without the
      // typing debounce because the user explicitly requested the list.
      search(term, sequence);
    };
    input.addEventListener('input', onInput);
    input.addEventListener('focus', onActivate);
    input.addEventListener('click', onActivate);
    input.addEventListener('keydown', e => {
      if (e.key === 'Escape') { e.preventDefault();cancel();close(); }
      if (e.key === 'ArrowDown' && !dropdown.hidden) {
        const first = dropdown.querySelector('.wss-woo-search__item,.wss-woo-search__category,.wss-woo-search__all');
        if (first) { e.preventDefault();first.focus(); }
      }
    });
    dropdown.addEventListener('keydown', e => {
      const links = [...dropdown.querySelectorAll('.wss-woo-search__item,.wss-woo-search__category,.wss-woo-search__suggestion,.wss-woo-search__all:not([hidden])')];
      const selected = links.indexOf(document.activeElement);
      if (e.key === 'Escape') {e.preventDefault();cancel();input.focus();close();}
      else if (e.key === 'ArrowDown' && links.length) {e.preventDefault();links[(selected+1)%links.length].focus();}
      else if (e.key === 'ArrowUp' && links.length) {e.preventDefault();if (selected<=0) input.focus();else links[selected-1].focus();}
    });
    clear.addEventListener('click', () => {
      cancel(); input.value = ''; clear.hidden = true; reset(); close(); input.focus();
      if (root.closest('.wss-search-page__heading')) {
        root.dispatchEvent(new CustomEvent('wss:clear-search',{bubbles:true}));
      }
    });
    // Leaving a widget also aborts any pending response, so an old request
    // cannot reopen suggestions over a different search form.
    const closeWhenOutside = e => {
      if (!root.contains(e.target)) { cancel(); close(); }
    };
    document.addEventListener('pointerdown', closeWhenOutside);
    document.addEventListener('focusin', closeWhenOutside);
    form.addEventListener('submit',e=>{
      cancel();
      const term=input.value.trim();
      if (length(term)<min) {e.preventDefault();message((root.dataset.short || 'Minimum characters: %d').replace('%d', String(min)));input.focus();return;}
      // Enter and magnifier both open the same results URL as the form.
      e.preventDefault();window.location.assign(searchUrl(term));
    });
    list.addEventListener('click',e=>{
      const link=e.target.closest('[data-wss-result-id]');
      if (!link || !root.dataset.clickEndpoint || root.dataset.analytics !== '1') return;
      // Optional click aggregate; it cannot block navigation.
      const data=JSON.stringify({id:Number(link.dataset.wssResultId),profile,term:input.value.trim()});
      fetch(root.dataset.clickEndpoint,{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/json'},body:data}).catch(()=>{});
    });
    clear.hidden = !input.value;
  });
})();

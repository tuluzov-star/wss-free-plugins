/** Progressive enhancement: facet updates, sort, pagination, history with GET fallback. */
(() => {
  'use strict';
  const region = document.querySelector('[data-wss-results-region]');
  if (!region || !region.dataset.endpoint) return;
  const main = region.closest('.wss-search-page');
  // A fixed mobile header can cover the search heading when
  // the WordPress homepage class hides its breadcrumb spacer. Measure rather
  // than hard-code the header height; never touch unrelated pages or themes.
  if (main && document.body.classList.contains('wss-search-fixed-header') &&
      document.body.classList.contains('wss-search-results-page')) {
    const masthead = document.getElementById('masthead');
    if (masthead) {
      const syncHeaderHeight = () => {
        if (window.matchMedia('(max-width: 767px)').matches &&
            window.getComputedStyle(masthead).position === 'fixed') {
          main.style.setProperty('--wss-mobile-header-height',
            `${Math.ceil(masthead.getBoundingClientRect().height)}px`);
        } else {
          main.style.removeProperty('--wss-mobile-header-height');
        }
      };
      syncHeaderHeight();
      window.addEventListener('resize', syncHeaderHeight, {passive:true});
      if (typeof ResizeObserver === 'function') {
        const headerObserver = new ResizeObserver(syncHeaderHeight);
        headerObserver.observe(masthead);
      }
    }
  }
  let controller = null;
  let latest = 0;

  const setupPriceSliders = (scope) => {
    for (const slider of scope.querySelectorAll('[data-wss-price-slider]')) {
      const form = slider.closest('.wss-search-page__filter-form');
      const low = slider.querySelector('[data-wss-price-low]');
      const high = slider.querySelector('[data-wss-price-high]');
      const lowField = form?.querySelector('[name="wss_min_price"]');
      const highField = form?.querySelector('[name="wss_max_price"]');
      if (!form || !low || !high || !lowField || !highField) continue;
      const boundMin = Number(slider.dataset.boundMin);
      const boundMax = Number(slider.dataset.boundMax);
      if (!Number.isFinite(boundMin) || !Number.isFinite(boundMax) || boundMax <= boundMin) continue;
      const clamp = value => Math.max(boundMin,Math.min(boundMax,value));
      const repaint = () => {
        let min = Number(low.value), max = Number(high.value);
        if (min > max) min = max;
        const span = boundMax - boundMin;
        slider.style.setProperty('--wss-range-start',`${100*(min-boundMin)/span}%`);
        slider.style.setProperty('--wss-range-end',`${100*(max-boundMin)/span}%`);
        // A handle near the right edge must remain reachable behind the other.
        low.style.zIndex = min >= boundMax - span*.04 ? '4' : '2';
      };
      const fromSliders = changed => {
        if (Number(low.value) > Number(high.value)) {
          if (changed === low) low.value = high.value;
          else high.value = low.value;
        }
        lowField.value = Number(low.value) <= boundMin ? '' : low.value;
        highField.value = Number(high.value) >= boundMax ? '' : high.value;
        repaint();
      };
      const fromFields = changed => {
        const lowNumber = lowField.value === '' ? boundMin : Number(lowField.value);
        const highNumber = highField.value === '' ? boundMax : Number(highField.value);
        let a = clamp(Number.isFinite(lowNumber) ? lowNumber : boundMin);
        let b = clamp(Number.isFinite(highNumber) ? highNumber : boundMax);
        if (a > b) {
          if (changed === lowField) b=a;
          else a=b;
          lowField.value = a <= boundMin ? '' : String(a);
          highField.value = b >= boundMax ? '' : String(b);
        }
        // Normalize out-of-range manual entries before applying the filter.
        if (lowField.value !== '' && a !== lowNumber) lowField.value = a <= boundMin ? '' : String(a);
        if (highField.value !== '' && b !== highNumber) highField.value = b >= boundMax ? '' : String(b);
        low.value=String(a);
        high.value=String(b);
        repaint();
      };
      for (const input of [low,high]) {
        input.addEventListener('input',()=>fromSliders(input));
        input.addEventListener('change',()=>{fromSliders(input);form.requestSubmit();});
      }
      for (const input of [lowField,highField]) {
        input.addEventListener('change',()=>{fromFields(input);form.requestSubmit();});
      }
      repaint();
      slider.classList.add('is-ready');
    }
  };
  const setupMobileFilters = (scope) => {
    const panel = scope.querySelector('.wss-search-page__filters');
    const toggle = panel?.querySelector('.wss-search-page__mobile-toggle');
    const form = panel?.querySelector('.wss-search-page__filter-form');
    if (!panel || !toggle || !form) return;
    // Without JS the toggle is hidden and the form remains visible.
    panel.classList.remove('is-open');
    toggle.hidden = false;
    toggle.setAttribute('aria-expanded', 'false');
    scope.classList.add('wss-search-page__enhanced');
    toggle.addEventListener('click', () => {
      const isOpen = panel.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
  };
  setupPriceSliders(region);
  setupMobileFilters(region);

  const navigate = async (href, push = true) => {
    const target = new URL(href, location.href);
    if (target.origin !== location.origin || target.searchParams.get('wss_results') !== '1') {
      location.assign(target.toString()); return;
    }
    controller?.abort();
    controller = new AbortController();
    const token = ++latest;
    region.setAttribute('aria-busy','true');
    main?.classList.add('is-filtering');
    try {
      const request = new URL(region.dataset.endpoint, location.href);
      for (const [key, value] of target.searchParams.entries()) {
        if (key.startsWith('wss_')) request.searchParams.append(key,value);
      }
      const response = await fetch(request.toString(),{
        headers:{Accept:'application/json'},credentials:'same-origin',signal:controller.signal
      });
      if (!response.ok) throw new Error(`Search HTTP ${response.status}`);
      const payload = await response.json();
      if (token !== latest || typeof payload?.html !== 'string') return;
      region.innerHTML = payload.html;
      setupPriceSliders(region);
      setupMobileFilters(region);
      if (push) history.pushState({wss:true},'',target.toString());
      const term = target.searchParams.get('wss_q') || '';
      const heading = main?.querySelector('.wss-search-page__heading h1');
      if (heading) heading.textContent = term ? (main?.dataset.wssResultsTitle || 'Search results for “%s”').replace('%s', () => term) : (main?.dataset.wssEmptyTitle || 'Product search');
      const field = main?.querySelector('.wss-woo-search__input');
      if (field && field.value !== term) field.value = term;
      const clear = main?.querySelector('.wss-woo-search__clear');
      if (clear) clear.hidden = !term;
      // Integrators may reinitialize their theme's quick-view on replaced cards.
      document.dispatchEvent(new CustomEvent('wss:results-updated',{detail:{region,total:payload.total,url:target.toString()}}));
      if (window.jQuery) window.jQuery(document.body).trigger('wss_results_updated',[region]);
      const count = region.querySelector('.wss-search-page__summary');
      count?.setAttribute('tabindex','-1');
      count?.focus({preventScroll:true});
    } catch (err) {
      if (err?.name !== 'AbortError' && token === latest) location.assign(target.toString());
    } finally {
      if (token === latest) {
        region.removeAttribute('aria-busy');
        main?.classList.remove('is-filtering');
      }
    }
  };

  main?.addEventListener('wss:clear-search',() => {
    const target = new URL(location.href);
    for (const key of Array.from(target.searchParams.keys())) {
      if (key.startsWith('wss_') && key !== 'wss_results' && key !== 'wss_profile') target.searchParams.delete(key);
    }
    target.searchParams.set('wss_results','1');
    target.searchParams.set('wss_q','');
    navigate(target.toString());
  });

  region.addEventListener('submit',(event) => {
    const form=event.target.closest('.wss-search-page__filter-form,.wss-search-page__toolbar-sort');
    if (!form) return;
    event.preventDefault();
    const url=new URL(form.action,location.href);
    const data=new FormData(form);
    for (const [key,value] of data.entries()) {
      if (typeof value === 'string' && value !== '') url.searchParams.append(key,value);
    }
    navigate(url.toString());
  });
  region.addEventListener('change',(event) => {
    if (event.target.matches('select, input[type="checkbox"]')) {
      const form=event.target.closest('.wss-search-page__filter-form,.wss-search-page__toolbar-sort');
      form?.requestSubmit();
    }
  });
  region.addEventListener('click',(event) => {
    const link=event.target.closest('.wss-search-page__reset,.wss-search-page__pagination a');
    if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    navigate(link.href);
  });
  window.addEventListener('popstate',() => {
    if (new URL(location.href).searchParams.get('wss_results') === '1') navigate(location.href,false);
  });
})();

(() => {
    'use strict';
    const root = document.getElementById('wssca');
    if (!root) return;
    let state = JSON.parse(root.dataset.state);
    let running = false;
    let stop = false;
    const get = name => root.querySelector('#ca-' + name);
    const go = get('go'), pause = get('pause'), clear = get('clear');
    const sales = root.dataset.mode === 'commerce';
    const background = get('background');
    if (background && typeof background.addEventListener === 'function') {
        background.addEventListener('submit', event => {
            if (state.phase === 'done' && !window.confirm('Заменить общий отчёт по каталогу?')) event.preventDefault();
        });
    }
    if (!go) return;
    const library = root.dataset.mode === 'library';
    const active = () => ['scan', 'images', 'match', 'seo', 'seo_match', 'attributes', 'content', 'history', 'library', 'links', 'sales', 'priorities'].includes(state.phase);
    function paint() {
        go.disabled = running;
        if (sales) get('days').disabled = running || active();
        if (library) get('params').disabled = running || active();
        if (get('live')) get('live').disabled = running || active();
        if (clear) clear.disabled = running;
        pause.hidden = !running;
        pause.disabled = stop;
        if (active()) go.textContent = running ? 'Проверяем…' : 'Продолжить';
        const bar = get('progress');
        bar.hidden = !active();
        if (!active()) return;
        if (sales) {
            const orders = state.phase === 'sales';
            const total = orders ? state.order_total : state.total;
            const count = orders ? state.seen : state.checked;
            bar.max = Math.max(1, total || 1);
            bar.value = count;
            get('status').textContent = (running ? '' : 'Приостановлено. ') +
                (orders ? '1/2 · Заказы' : '2/2 · Карточки') + ' · ' + count + (total == null ? '' : ' из ' + total);
            return;
        }
        if (library) {
            const links = state.phase === 'links';
            const count = links ? state.cursor : state.seen;
            const total = links ? state.max_id : state.total;
            bar.max = Math.max(1, total);
            bar.value = count;
            get('status').textContent = (running ? '' : 'Приостановлено. ') +
                (links ? '2/2 · Проверка связей · ID ' : '1/2 · Изображения · ') + count + ' из ' + total;
            return;
        }
        if (state.phase === 'history') {
            bar.max = Math.max(1, state.history.total);
            bar.value = state.history.saved;
            get('status').textContent = (running ? '' : 'Приостановлено. ') + '8/8 · История · ' + bar.value + ' из ' + state.history.total;
            return;
        }
        if (state.phase === 'content') {
            bar.max = Math.max(1, state.seen - state.variations);
            bar.value = state.content.checked;
            get('status').textContent = (running ? '' : 'Приостановлено. ') + '7/8 · Контент и дубли · ' + bar.value + ' из ' + (state.seen - state.variations);
            return;
        }
        if (state.phase === 'attributes') {
            bar.max = Math.max(1, state.seen);
            bar.value = state.attrs.checked;
            get('status').textContent = (running ? '' : 'Приостановлено. ') + (state.content ? '6/8' : '6/6') + ' · Характеристики · ' + bar.value + ' из ' + state.seen;
            return;
        }
        if (state.phase === 'seo' || state.phase === 'seo_match') {
            const compare = state.phase === 'seo_match';
            bar.max = Math.max(1, compare ? state.seo.seen : state.seo.total);
            bar.value = compare ? state.seo.matched : state.seo.seen;
            get('status').textContent = (running ? '' : 'Приостановлено. ') +
                (compare ? '5' : '4') + (state.content ? '/8' : state.attrs ? '/6' : '/5') +
                (compare ? ' · Дубли SEO' : ' · SEO' + (state.seo.live ? ' и HTML' : '')) +
                ' · ' + bar.value + ' из ' + bar.max;
            return;
        }
        const matching = state.phase === 'match';
        const images = state.phase === "images";
        const total = images ? state.attachments : matching ? state.seen : state.total;
        const count = images ? state.checked : matching ? state.matched : state.seen;
        bar.max = Math.max(1, total);
        bar.value = count;
        get('status').textContent = (running ? '' : 'Приостановлено. ') +
            (images ? '2' : matching ? '3' : '1') + (state.content ? '/8' : state.attrs ? '/6' : state.seo ? '/5' : '/3') +
            (images ? ' · Проверка изображений' : matching ? ' · Поиск дублей' : ' · Чтение каталога') + ' · ' + count + ' из ' + total;
    }
    async function send(op) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 45000);
        try {
            const body = new URLSearchParams({action: 'wss_catalog_audit', nonce: root.dataset.nonce, op, token: state.token});
            if (op === 'start' && !library && get('live')?.checked) body.set('live', '1');
            if (sales) {
                body.set('mode', 'commerce');
                body.set('days', get('days').value);
            }
            if (library) {
                body.set('mode', 'library');
                if (op === 'start') {
                    for (const key of ['kib', 'pixels', 'quality']) body.set(key, get(key).value);
                    body.set('trial', get('trial').checked ? '1' : '0');
                }
            }
            const response = await fetch(window.ajaxurl, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                body
            });
            const json = await response.json();
            if (!json.success) throw new Error(typeof json.data === 'string' ? json.data : 'Обновите страницу для проверки прав.');
            state = json.data;
        } finally {
            clearTimeout(timer);
        }
    }
    async function run(op) {
        if (running) return;
        if (library && op === 'start' && !get('settings').reportValidity()) return;
        if ((op === 'clear' || (op === 'start' && state.phase === 'done')) &&
            !window.confirm(sales && op === 'clear' ? 'Удалить коммерческий отчёт и всю историю расчётов?' : 'Текущий отчёт будет удалён для всех менеджеров. Продолжить?')) return;
        running = true;
        stop = false;
        get('error').textContent = '';
        paint();
        try {
            do {
                await send(op);
                if (!active()) {
                    window.location.assign(root.dataset.home);
                    return;
                }
                paint();
                op = 'step';
                await new Promise(resolve => setTimeout(resolve, 350));
            } while (!stop);
            window.location.assign(root.dataset.home);
        } catch (e) {
            running = false;
            paint();
            get('error').textContent = e.constructor === Error ? e.message :
                'Нет корректного ответа сервера. Обновите страницу и продолжите проверку.';
        }
    }
    pause.onclick = () => { stop = true; pause.disabled = true; get('status').textContent = 'Завершаем текущий шаг перед паузой…'; };
    go.onclick = () => run(active() ? 'step' : 'start');
    if (clear) clear.onclick = () => run('clear');
    paint();
})();

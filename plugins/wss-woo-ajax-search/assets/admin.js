(() => {
    'use strict';
    const page = document.querySelector('.wss-settings');
    if (!page) return;
    const tabs = Array.from(page.querySelectorAll('.wss-tabs__tab'));
    const panels = Array.from(page.querySelectorAll('.wss-panel'));
    const selectTab = (name, focus = false) => {
        const selected = tabs.find(tab => tab.dataset.tab === name) || tabs[0];
        tabs.forEach(tab => {
            const active = tab === selected;
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
        });
        panels.forEach(panel => { panel.hidden = panel.id !== `wss-tab-${selected.dataset.tab}`; });
        if (focus) selected.focus();
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', `#${selected.dataset.tab}`);
        }
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectTab(tab.dataset.tab));
        tab.addEventListener('keydown', event => {
            let next = index;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') next = (index - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = tabs.length - 1;
            else return;
            event.preventDefault();
            selectTab(tabs[next].dataset.tab, true);
        });
    });
    const initial = window.location.hash.slice(1);
    selectTab(tabs.some(tab => tab.dataset.tab === initial) ? initial : 'sources');
})();

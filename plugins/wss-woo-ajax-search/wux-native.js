(() => {
    if (document.querySelector('#wss-ux-nav') || !document.body.classList.contains('wux-native')) return;
    const narrow = window.matchMedia('(max-width: 960px)');
    const adapt = () => {
        for (const table of document.querySelectorAll('#wpbody-content .wrap table.widefat')) {
            if (table.closest('.wss-lm-table-scroll,table table,.ux-scroll')) continue;
            if (!narrow.matches || Math.max(table.offsetWidth,table.scrollWidth) <= table.parentElement.clientWidth) continue;
            const region = document.createElement('div');
            region.className = 'ux-scroll';
            region.dataset.wuxOwned = '1';
            region.tabIndex = 0;
            region.setAttribute('role','region');
            region.setAttribute('aria-label',window.wuxNativeTable?.label || 'Scrollable table');
            table.before(region);
            region.append(table);
        }
        if (!narrow.matches) {
            for (const region of document.querySelectorAll('#wpbody-content .ux-scroll[data-wux-owned]')) {
                region.replaceWith(...region.childNodes);
            }
        }
    };
    adapt();
    window.addEventListener('resize', adapt);
})();

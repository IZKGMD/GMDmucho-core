(() => {
    'use strict';
    if (!location.pathname.replace(/\/+$/, '').match(/^\/dashboard(?:\/index\.php)?$/)) return;
    const links = [...document.querySelectorAll('.mc-player-navigation a')];
    const sync = () => {
        const hash = location.hash.slice(1);
        const section = ['players', 'music'].includes(hash) ? hash : 'discover';
        for (const link of links) {
            if (link.dataset.portalSection === section) {
                link.setAttribute('aria-current', hash === section ? 'location' : 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        }
    };
    sync();
    window.addEventListener('hashchange', sync);
})();

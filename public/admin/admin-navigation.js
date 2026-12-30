(() => {
    'use strict';
    const nav = document.querySelector('.mc-section-nav');
    if (!nav) return;
    const field = nav.querySelector('[data-admin-nav-filter]');
    if (!field) return;
    field.closest('.mc-nav-filter').hidden = false;
    const sections = [...nav.querySelectorAll('.mc-nav-section')];
    const empty = nav.querySelector('[data-admin-nav-empty]');
    const filter = () => {
        const words = field.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        let matches = 0;
        for (const section of sections) {
            let count = 0;
            for (const item of section.querySelectorAll('li')) {
                const link = item.querySelector('a');
                const haystack = (section.getAttribute('aria-label') + ' ' + link.textContent + ' ' + link.getAttribute('href')).toLowerCase();
                item.hidden = !words.every(word => haystack.includes(word));
                if (!item.hidden) count++;
            }
            section.hidden = count === 0;
            matches += count;
        }
        empty.hidden = matches !== 0;
    };
    field.addEventListener('input', filter);
    field.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            field.value = '';
            filter();
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            const link = nav.querySelector('.mc-nav-section:not([hidden]) li:not([hidden]) a');
            if (link) link.click();
        }
    });
    document.addEventListener('mucho:section', () => {
        field.value = '';
        filter();
    });
})();

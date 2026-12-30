/* Smooth SPA navigation for server-rendered admin sections. */
(() => {
    'use strict';
    const body = document.body;
    if (!body.matches('.mc-admin')) return;

    const preference = matchMedia('(prefers-reduced-motion: reduce)');
    const ease = 'cubic-bezier(.22,1,.36,1)';
    const running = new Set();
    const panels = new WeakMap();
    let pending = null;

    function animate(element, frames, options) {
        const effect = element.animate(frames, options);
        running.add(effect);
        effect.finished.then(() => running.delete(effect), () => running.delete(effect));
        return effect;
    }

    function bindDetails(root) {
        root.querySelectorAll('details').forEach(details => {
            if (details.dataset.motionBound === 'true') return;
            const summary = details.querySelector(':scope>summary');
            if (!summary) return;
            details.dataset.motionBound = 'true';
            summary.addEventListener('click', event => {
                if (preference.matches || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                if (event.target.closest('a,button,input,select,textarea,label')) return;
                event.preventDefault();
                const previous = panels.get(details);
                const expanded = previous ? !previous.expanded : !details.open;
                const start = details.getBoundingClientRect().height;
                if (previous) previous.effect.cancel();
                const popover = details.querySelector(':scope>.mc-view-popover');
                details.open = expanded;
                const end = details.getBoundingClientRect().height;
                details.open = true;
                if (!expanded && details.contains(document.activeElement) && !summary.contains(document.activeElement)) summary.focus();
                const frames = popover ? (expanded ? [
                    {opacity:0, transform:'translateY(-5px) scale(.98)'}, {opacity:1, transform:'translateY(0) scale(1)'}
                ] : [
                    {opacity:1, transform:'translateY(0) scale(1)'}, {opacity:0, transform:'translateY(-3px) scale(.99)'}
                ]) : [{height:start+'px'},{height:end+'px'}];
                if (!popover) details.classList.add('mc-detail-moving');
                const effect = animate(popover || details, frames, {
                    duration:popover ? 180 : Math.min(300,Math.max(200,170+Math.abs(end-start)*.12)),
                    easing:ease, fill:'both'
                });
                const current = {effect, expanded};
                panels.set(details,current);
                effect.onfinish = () => {
                    if (panels.get(details) !== current) return;
                    details.open = expanded;
                    details.classList.remove('mc-detail-moving');
                    panels.delete(details);
                    effect.cancel();
                };
            });
        });
    }

    function isAdminSection(url) {
        const host = url.hostname.toLowerCase();
        const sameSite = url.protocol === location.protocol && (host === 'muchogdps.space' || host === 'www.muchogdps.space');
        return sameSite &&
            url.pathname.replace(/\/+$/, '') === '/admin' &&
            url.searchParams.has('page');
    }

    function syncNavigation(nextDocument) {
        const currentLinks = document.querySelectorAll('#adminNavigation .admin-nav a[href]');
        const nextLinks = [...nextDocument.querySelectorAll('#adminNavigation .admin-nav a[href]')];
        for (const link of currentLinks) {
            const match = nextLinks.find(item => item.href === link.href);
            if (!match) continue;
            link.className = match.className;
            for (const name of ['aria-current','aria-expanded']) {
                if (match.hasAttribute(name)) link.setAttribute(name, match.getAttribute(name));
                else link.removeAttribute(name);
            }
        }
        const currentAside = document.querySelector('#adminNavigation');
        const nextAside = nextDocument.querySelector('#adminNavigation');
        if (currentAside && nextAside) {
            currentAside.querySelectorAll('details').forEach((details,index) => {
                const nextDetails = nextAside.querySelectorAll('details')[index];
                if (nextDetails) details.open = nextDetails.open;
            });
        }
    }

    async function runPageScripts(root) {
        const scripts = [...root.querySelectorAll('script')];
        for (const inert of scripts) {
            const type = (inert.getAttribute('type') || '').toLowerCase();
            if (type && !['module','text/javascript','application/javascript'].includes(type)) continue;
            const live = document.createElement('script');
            for (const attr of inert.attributes) live.setAttribute(attr.name,attr.value);
            if (!live.src) live.textContent = inert.textContent;
            const loaded = live.src ? new Promise(resolve => {
                live.addEventListener('load',resolve,{once:true});
                live.addEventListener('error',resolve,{once:true});
            }) : null;
            inert.replaceWith(live);
            if (loaded) await loaded;
        }
    }

    async function navigate(url, addHistory) {
        const destination = new URL(url.pathname + url.search + url.hash,location.origin);
        if (pending) pending.abort();
        const controller = new AbortController();
        pending = controller;
        const currentMain = document.querySelector('.shell>main#main');
        if (!currentMain) { location.assign(url.href); return; }
        currentMain.setAttribute('aria-busy','true');
        try {
            const response = await fetch(destination.href, {
                credentials:'same-origin',
                headers:{'X-Requested-With':'XMLHttpRequest','Accept':'text/html'},
                signal:controller.signal
            });
            if (!response.ok || new URL(response.url).origin !== location.origin) throw new Error('Navigation response unavailable');
            const markup = await response.text();
            const nextDocument = new DOMParser().parseFromString(markup,'text/html');
            const nextMain = nextDocument.querySelector('.shell>main#main');
            if (!nextMain) throw new Error('Admin page not found');

            const update = async () => {
                currentMain.innerHTML = nextMain.innerHTML;
                currentMain.removeAttribute('aria-busy');
                syncNavigation(nextDocument);
                document.title = nextDocument.title || document.title;
                if (addHistory) history.pushState({muchoAdmin:true},'',destination.href);
                await runPageScripts(currentMain);
                bindDetails(currentMain);
                window.scrollTo({top:0,behavior:preference.matches?'auto':'smooth'});
                currentMain.focus({preventScroll:true});
            };

            if (document.startViewTransition && !preference.matches) {
                await document.startViewTransition(update).finished;
            } else {
                await update();
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
            location.assign(url.href);
        } finally {
            if (pending === controller) pending = null;
        }
    }

    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.target || link.hasAttribute('download')) return;
        const url = new URL(link.href,location.href);
        if (!isAdminSection(url)) return;
        event.preventDefault();
        navigate(url,true);
    });

    window.addEventListener('popstate', () => {
        const url = new URL(location.href);
        if (isAdminSection(url)) navigate(url,false);
        else location.reload();
    });

    bindDetails(body);
    const main = document.querySelector('.shell>main');
    if (!preference.matches && main) {
        main.animate([{opacity:.92,transform:'translateY(4px)'},{opacity:1,transform:'translateY(0)'}],{duration:220,easing:ease});
    }
    preference.addEventListener('change', () => {
        if (preference.matches) [...running].forEach(effect => effect.finish());
    });
    window.addEventListener('pagehide', () => [...running].forEach(effect => effect.finish()));
})();

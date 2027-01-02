(() => {
    'use strict';
    const definitions = [
        {page:'dashboard',title:'Your control room',description:'Dashboard brings server activity, player counts and pending work together. Start here to see what needs attention.'},
        {page:'players',title:'Manage your community',description:'Find accounts, inspect player profiles and manage access. Actions are limited by your administrator role.'},
        {page:'rating',title:'Review and rate levels',description:'Rating Studio is where you review requests and classify levels. Use Levels to inspect publication status.'},
        {page:'demonlist',title:'Curate the Demonlist',description:'Review submissions, adjust the ranking and publish verified records for your players.'},
        {page:'universe',title:'Connect to MuchoUniverse',description:'Approve trusted servers, publish your public level catalog and manage your federation without client mods.'},
        {page:'settings',title:'Configure your server',description:'Set branding and server preferences. Review security and backups in the Server and Data sections.'}
    ];

    function buildSteps(availablePages, hasSearch) {
        const steps = [{title:'Welcome to MuchoCore',description:'Take a quick look around your administration workspace. You can skip the introduction at any time.'}];
        if (hasSearch) steps.push({selector:'#commandLauncher',title:'Find any tool quickly',description:'Open Quick navigation or press Ctrl+K to jump directly to a section. On mobile, use the menu button.'});
        for (const definition of definitions) {
            if (availablePages.includes(definition.page)) steps.push(definition);
            else if (definition.page === 'rating' && availablePages.includes('levels')) {
                steps.push({page:'levels',title:'Browse and review levels',description:'Inspect levels and their publication status from one place.'});
            }
        }
        steps.push({title:'You are ready',description:'Explore the workspace at your own pace. If you need this guide again, open View and choose Replay introduction.'});
        return steps;
    }

    function wasSeen(stores, key) {
        for (const storage of stores) {
            try { if (storage.getItem(key) === '1') return true; } catch {}
        }
        return false;
    }

    function remember(stores, key) {
        for (const storage of stores) {
            try { storage.setItem(key, '1'); } catch {}
        }
    }

    function positionPanel(rect, width, height, vw, vh) {
        const margin = 16, gap = 20;
        const clamp = (value, size, limit) => Math.max(margin, Math.min(value, limit-size-margin));
        if (vw <= 700) return {left:clamp((vw-width)/2,width,vw),top:Math.max(margin,vh-height-margin)};
        if (!rect) return {left:clamp((vw-width)/2,width,vw),top:clamp((vh-height)/2,height,vh)};
        const candidates = [
            {left:rect.right+gap,top:rect.top,room:vw-rect.right-gap-width},
            {left:rect.left-gap-width,top:rect.top,room:rect.left-gap-width},
            {left:rect.left,top:rect.bottom+gap,room:vh-rect.bottom-gap-height},
            {left:rect.left,top:rect.top-gap-height,room:rect.top-gap-height}
        ].filter(candidate=>candidate.room>=margin).sort((a,b)=>b.room-a.room);
        const selected = candidates[0] || {left:(vw-width)/2,top:vh-height-margin};
        return {left:clamp(selected.left,width,vw),top:clamp(selected.top,height,vh)};
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {buildSteps,wasSeen,remember,positionPanel};
        return;
    }

    const dialog = document.getElementById('adminTour');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const stores = [];
    for (const name of ['localStorage','sessionStorage']) {
        try { stores.push(window[name]); } catch {}
    }
    const key = 'muchocore.admin-tour.v1:' + dialog.dataset.tourAccount;
    const panel = dialog.querySelector('[data-tour-panel]');
    const spotlight = dialog.querySelector('[data-tour-spotlight]');
    const mark = dialog.querySelector('[data-tour-mark]');
    const title = document.getElementById('adminTourTitle');
    const description = document.getElementById('adminTourDescription');
    const count = dialog.querySelector('[data-tour-count]');
    const progress = dialog.querySelector('[data-tour-progress]');
    const next = dialog.querySelector('[data-tour-next]');
    const back = dialog.querySelector('[data-tour-back]');
    const skip = dialog.querySelector('[data-tour-skip]');
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    let steps = [], index = 0, previousFocus = null, layoutFrame = 0, opening = false;
    let seenInPage = wasSeen(stores,key);

    function navigation() {
        const links = [...document.querySelectorAll('#adminNavigation .admin-nav a[href]')];
        return new Map(links.map(link => [new URL(link.href,location.href).searchParams.get('page'),link]));
    }

    function visible(element) {
        if (!element || !element.getClientRects().length) return false;
        const rect = element.getBoundingClientRect();
        const style = window.getComputedStyle(element);
        return style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0 && rect.height > 0 &&
            rect.right > 0 && rect.left < innerWidth && rect.bottom > 0 && rect.top < innerHeight;
    }

    function targetFor(step,scroll) {
        const menu = document.getElementById('mobileMenuButton');
        if (step.page && visible(menu)) return menu;
        const target = step.page ? navigation().get(step.page) : step.selector ? document.querySelector(step.selector) : null;
        if (target && scroll && step.page) target.scrollIntoView({block:'nearest',inline:'nearest',behavior:'instant'});
        return visible(target) ? target : null;
    }

    function layout(scroll=false) {
        if (!dialog.open) return;
        const target = targetFor(steps[index],scroll);
        const rect = target?.getBoundingClientRect();
        spotlight.classList.toggle('mc-tour-focus',Boolean(rect));
        let bounds = null;
        if (rect) {
            const padding = 6;
            bounds = {left:Math.max(4,rect.left-padding),top:Math.max(4,rect.top-padding),
                right:Math.min(innerWidth-4,rect.right+padding),bottom:Math.min(innerHeight-4,rect.bottom+padding)};
            for (const [name,value] of Object.entries({left:bounds.left,top:bounds.top,width:bounds.right-bounds.left,height:bounds.bottom-bounds.top})) {
                spotlight.style.setProperty('--tour-'+name,value+'px');
            }
        }
        const {left,top} = positionPanel(bounds,panel.offsetWidth,panel.offsetHeight,innerWidth,innerHeight);
        panel.style.setProperty('--tour-panel-x',left+'px');
        panel.style.setProperty('--tour-panel-y',top+'px');
    }

    function scheduleLayout() {
        if (!dialog.open || layoutFrame) return;
        layoutFrame = requestAnimationFrame(() => { layoutFrame=0; layout(); });
    }

    function render() {
        const step = steps[index];
        title.textContent = step.title;
        description.textContent = step.description;
        count.textContent = 'Step '+(index+1)+' of '+steps.length;
        mark.hidden = Boolean(step.page || step.selector);
        back.hidden = index===0;
        next.textContent = index===steps.length-1 ? 'Finish' : index===0 ? 'Start tour' : 'Next';
        progress.replaceChildren(...steps.map((_,n)=>{
            const segment = document.createElement('span');
            segment.classList.toggle('is-complete',n<=index);
            return segment;
        }));
        layout(true);
        if (!reduced.matches && !opening && typeof panel.animate === 'function') {
            panel.querySelector('.mc-tour-copy').animate(
                [{opacity:0,transform:'translateY(7px)'},{opacity:1,transform:'translateY(0)'}],
                {duration:230,easing:'cubic-bezier(.22,1,.36,1)'}
            );
        }
    }

    function start() {
        if (dialog.open) return;
        previousFocus = document.activeElement;
        steps = buildSteps([...navigation().keys()],visible(document.getElementById('commandLauncher')));
        index=0;
        opening=true;
        dialog.showModal();
        render();
        next.focus({preventScroll:true});
        opening=false;
    }

    function dismiss() {
        seenInPage=true;
        remember(stores,key);
        if (dialog.open) dialog.close();
    }

    function revealReplay() {
        document.querySelectorAll('[data-admin-tour-replay]').forEach(button=>{button.hidden=false;});
    }

    next.addEventListener('click',()=>{
        if (index===steps.length-1) dismiss();
        else {index++;render();}
    });
    back.addEventListener('click',()=>{
        if (index>0) {index--;render();if (back.hidden) next.focus({preventScroll:true});}
    });
    skip.addEventListener('click',dismiss);
    dialog.addEventListener('cancel',event=>{event.preventDefault();dismiss();});
    dialog.addEventListener('close',()=>{
        if (!seenInPage) {seenInPage=true;remember(stores,key);}
        if (previousFocus?.isConnected && visible(previousFocus)) previousFocus.focus({preventScroll:true});
    });
    document.addEventListener('click',event=>{
        const replay = event.target.closest('[data-admin-tour-replay]');
        if (!replay) return;
        const details = replay.closest('details');
        if (details) {
            details.open = false;
            details.querySelector('summary')?.focus();
        }
        start();
    });
    document.addEventListener('mucho:section',revealReplay);
    window.addEventListener('resize',scheduleLayout,{passive:true});
    document.addEventListener('scroll',scheduleLayout,{capture:true,passive:true});
    revealReplay();
    if (!seenInPage) requestAnimationFrame(()=>{if (!seenInPage) start();});
})();

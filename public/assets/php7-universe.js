(() => {
    'use strict';
    const encoder = new TextEncoder();
    const base64 = bytes => {
        let value = '';
        for (const byte of new Uint8Array(bytes)) value += String.fromCharCode(byte);
        return btoa(value);
    };
    const hex = bytes => [...new Uint8Array(bytes)].map(byte=>byte.toString(16).padStart(2,'0')).join('');

    async function signCatalog(provider,pair,data) {
        if (!data.ok || !Number.isSafeInteger(data.issued_at) || !Array.isArray(data.levels) || data.levels.length>200) throw new Error('Invalid catalog.');
        const publicBytes = await provider.subtle.exportKey('raw',pair.publicKey);
        const peerId = hex(await provider.subtle.digest('SHA-256',publicBytes));
        const payload = encoder.encode(JSON.stringify({version:1,peer_id:peerId,issued_at:data.issued_at,levels:data.levels}));
        if (payload.byteLength>131072) throw new Error('Catalog too large.');
        const signature = await provider.subtle.sign({name:'Ed25519'},pair.privateKey,payload);
        return {payload:base64(payload),signature:base64(signature)};
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {signCatalog};
        return;
    }
    const panel = document.getElementById('sharedUniverse');
    if (!panel) return;
    const select = name => panel.querySelector('[data-universe-'+name+']');
    const status = select('status'), controls = select('controls'), generate = select('generate');
    const ready = select('ready'), exportButton = select('export'), result = select('result');
    const keyField = select('key'), snapshotField = select('snapshot'), copy = select('copy');
    const instance = panel.dataset.universeInstance;
    function openDatabase() {
        return new Promise((resolve,reject)=>{
            const request = indexedDB.open('muchocore-universe-keys',1);
            request.onupgradeneeded = ()=>request.result.createObjectStore('keys');
            request.onsuccess = ()=>resolve(request.result);
            request.onerror = ()=>reject(request.error);
            request.onblocked = ()=>reject(new Error('Key storage is blocked.'));
        });
    }
    async function accessKey(pair) {
        const db = await openDatabase();
        try {
            return await new Promise((resolve,reject)=>{
                const transaction = db.transaction('keys',pair?'readwrite':'readonly');
                const store = transaction.objectStore('keys');
                const request = pair?store.add(pair,instance):store.get(instance);
                transaction.oncomplete = ()=>resolve(pair || request.result);
                transaction.onerror = ()=>reject(transaction.error || request.error);
                transaction.onabort = ()=>reject(transaction.error || new Error('Key storage failed.'));
            });
        } finally {db.close();}
    }

    let current = null, publicBytes = null;
    async function showKey(pair) {
        current = pair;
        publicBytes = await crypto.subtle.exportKey('raw',pair.publicKey);
        keyField.value = base64(publicBytes);
        generate.hidden = true;
        ready.hidden = false;
        status.textContent = 'Signing key ready. The private key never leaves this browser.';
    }
    function busy(value) {generate.disabled=value;exportButton.disabled=value;}
    function error(message) {status.textContent=message;}
    async function initialize() {
        if (!window.isSecureContext || !window.crypto?.subtle || !window.indexedDB) throw new Error('Secure browser signing unavailable.');
        current = await accessKey(null);
        controls.hidden = false;
        if (current) await showKey(current);
        else status.textContent = 'Generate a signing key to connect this server.';
    }
    generate.addEventListener('click',async()=>{
        busy(true);
        try {
            const pair = await crypto.subtle.generateKey({name:'Ed25519'},false,['sign','verify']);
            await accessKey(pair);
            await showKey(pair);
        } catch {error('Could not generate or store an Ed25519 key. Use a current browser over HTTPS.');}
        finally {busy(false);}
    });
    exportButton.addEventListener('click',async()=>{
        if (!current) return;
        busy(true);result.hidden=true;snapshotField.value='';
        try {
            const url = new URL(location.pathname,location.origin);
            url.searchParams.set('page','universe');
            const response = await fetch(url.href,{method:'POST',credentials:'same-origin',
                body:new URLSearchParams({action:'universe-export',csrf:select('csrf').value}),
                headers:{Accept:'application/json'},cache:'no-store'});
            if (!response.ok) throw new Error('Export unavailable.');
            const data = await response.json();
            snapshotField.value = JSON.stringify(await signCatalog(crypto,current,data));
            result.hidden=false;
            status.textContent = 'Signed '+data.levels.length+' public levels.';
        } catch {error('Could not export the catalog. Check the owner session and level schema.');}
        finally {busy(false);}
    });
    copy.addEventListener('click',async()=>{
        try {await navigator.clipboard.writeText(snapshotField.value);status.textContent='Signed catalog copied.';}
        catch {snapshotField.focus();snapshotField.select();status.textContent='Select and copy the signed catalog manually.';}
    });
    initialize().catch(()=>error('This browser cannot access private signing storage. Use a current browser over HTTPS.'));
})();

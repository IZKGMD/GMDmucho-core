(() => {
    'use strict';

    const form = document.getElementById('admin-file-recovery');
    if (!form) return;

    const status = document.getElementById('recovery-status');
    const download = document.getElementById('recovery-download');
    const passphrase = document.getElementById('file-passphrase');
    const button = form.querySelector('button');
    if (location.protocol !== 'https:' || !window.crypto?.subtle) {
        status.textContent = 'Open this page over HTTPS in a browser that supports Web Crypto.';
        return;
    }

    const encoder = new TextEncoder();
    const origin = location.origin;
    const context = encoder.encode('MuchoCore admin recovery file v1\n' + origin);
    const hex = bytes => Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');
    const bytes = (value, size) => {
        if (typeof value !== 'string' || value.length !== size * 2 || !/^[0-9a-f]+$/.test(value)) {
            throw new Error('Invalid recovery file.');
        }
        return Uint8Array.from(value.match(/../g), pair => parseInt(pair, 16));
    };

    async function deriveKey(phrase, salt) {
        const material = await crypto.subtle.importKey('raw', encoder.encode(phrase), 'PBKDF2', false, ['deriveKey']);
        return crypto.subtle.deriveKey(
            {name: 'PBKDF2', hash: 'SHA-256', salt, iterations: 600000},
            material,
            {name: 'AES-GCM', length: 256},
            false,
            ['encrypt', 'decrypt']
        );
    }

    async function seal(secret, phrase) {
        const salt = crypto.getRandomValues(new Uint8Array(16));
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const key = await deriveKey(phrase, salt);
        const data = await crypto.subtle.encrypt({name: 'AES-GCM', iv, additionalData: context}, key, encoder.encode(secret));
        return {version: 1, origin, salt: hex(salt), iv: hex(iv), data: hex(data)};
    }

    async function unseal(file, phrase) {
        if (!file || file.size > 2048) throw new Error('Choose a MuchoCore recovery file.');
        let packet, salt, iv, data;
        try {
            packet = JSON.parse(await file.text());
            if (!packet || packet.version !== 1 || packet.origin !== origin) {
                throw new Error('Invalid recovery file.');
            }
            salt = bytes(packet.salt, 16);
            iv = bytes(packet.iv, 12);
            data = bytes(packet.data, 80);
        } catch {
            throw new Error('This recovery file is invalid or belongs to another site.');
        }
        const key = await deriveKey(phrase, salt);
        try {
            const plaintext = await crypto.subtle.decrypt({name: 'AES-GCM', iv, additionalData: context}, key, data);
            const secret = new TextDecoder().decode(plaintext);
            if (!/^[0-9a-f]{64}$/.test(secret)) throw new Error();
            return secret;
        } catch {
            throw new Error('The recovery file could not be opened. Check its passphrase.');
        }
    }

    button.disabled = false;
    form.addEventListener('submit', async event => {
        event.preventDefault();
        button.disabled = true;
        status.textContent = '';
        const fields = new FormData(form);
        const setup = form.dataset.mode === 'setup';
        const phrase = passphrase.value;
        try {
            if (phrase.length > 256) throw new Error('The file passphrase is too long.');
            let packet;
            if (setup) {
                if (phrase.length < 14 || phrase !== document.getElementById('file-confirmation').value
                    || phrase === fields.get('current_password')) {
                    throw new Error('Use a separate file passphrase of at least 14 characters and confirm it.');
                }
                const secret = hex(crypto.getRandomValues(new Uint8Array(32)));
                packet = await seal(secret, phrase);
                fields.set('token_hash', hex(await crypto.subtle.digest('SHA-256', encoder.encode(secret))));
            } else {
                const password = fields.get('password');
                const passwordBytes = encoder.encode(password).length;
                if (password !== fields.get('confirmation') || passwordBytes < 12 || passwordBytes > 72) {
                    throw new Error('Choose matching passwords of 12–72 bytes.');
                }
                const file = document.getElementById('recovery-file').files[0];
                fields.set('secret', await unseal(file, phrase));
            }

            const response = await fetch(form.action, {method: 'POST', body: fields, mode: 'same-origin', redirect: 'error'});
            const result = await response.json().catch(() => null);
            if (!response.ok || !result?.ok) {
                throw new Error(setup
                    ? 'Could not create the file. Check your password and 2FA code, or wait and try again.'
                    : 'Could not reset the password. The file may be invalid, replaced, or already used. Try again later if you have made several attempts.');
            }

            form.reset();
            if (setup) {
                if (download.hasAttribute('href')) URL.revokeObjectURL(download.href);
                download.href = URL.createObjectURL(new Blob([JSON.stringify(packet)], {type: 'application/octet-stream'}));
                download.hidden = false;
                status.textContent = 'Recovery file created. Keep it and its passphrase somewhere safe.';
                download.click();
            } else {
                status.textContent = 'Password changed. Sign in and create a fresh recovery file.';
                form.hidden = true;
            }
        } catch (error) {
            status.textContent = error instanceof Error ? error.message : 'The request failed.';
        } finally {
            button.disabled = false;
        }
    });
})();

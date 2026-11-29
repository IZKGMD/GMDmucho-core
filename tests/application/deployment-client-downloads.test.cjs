const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '../..');
const pages = [
    'public/deploy/index.html',
    'public/install/shared/go/index.html',
];

for (const page of pages) {
    for (const verified of [true, false]) {
        test(`${page} offers the right downloads in ${verified ? 'verified' : 'legacy'} mode`, async () => {
            const html = fs.readFileSync(path.join(root, page), 'utf8');
            const prepare = html.match(/async function prepareClients\(\)\{[\s\S]*?\n\}/)[0];
            const escape = html.match(/function (?:esc|escapeHtml)\(value\)\{[\s\S]*?\n\}/)[0];
            const nodes = {};
            const clicks = [];
            const element = id => nodes[id] ??= {
                style: {},
                click() {
                    clicks.push(id);
                },
            };
            const downloads = {
                ok: true,
                server_url: 'https://gdps.example',
                windows: verified ? null : { url: '/api/windows' },
                android: { url: '/api/android' },
                archive: { url: '/api/zip' },
            };
            const context = {
                $: element,
                clients: element('clients'),
                document: { getElementById: element },
                fetch: async url => ({
                    ok: true,
                    json: async () => url.startsWith('/api/deploy/status')
                        ? { ok: true, client_pack_token: 'b'.repeat(64) }
                        : downloads,
                }),
                job: 'fixture',
                setState() {},
                URL,
            };
            await vm.runInNewContext(escape + '\n' + prepare + '\nprepareClients()', context);
            const links = nodes.clientLinks?.innerHTML ?? nodes.clients.innerHTML;
            assert.match(links, /href="\/api\/zip"/);
            assert.match(links, /href="\/api\/android"/);
            assert.equal(links.includes('href="/api/windows"'), !verified);
            assert.deepEqual(clicks, ['downloadArchive']);
        });
    }
}

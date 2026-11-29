import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('playlist toolbar sharing and right-click actions use the intended playlist', {
    skip: !process.env.CHROME_BIN,
    timeout: 90000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-playlist-context-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'playlist-context-test-harness',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                    if (req.url.startsWith('/media/chat-playlists/33/')) {
                        res.setHeader('Content-Type', 'application/json');
                        res.end(JSON.stringify({ tracks: [], count: 0, total: 0, page: 1, per_page: 50, last_page: 1, complete: true }));
                        return;
                    }
                    if (req.url !== '/__playlist_context') return next();
                    res.setHeader('Content-Type', 'text/html');
                    res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><body><div id="app"></div><script type="module">
                        import { createApp, h } from 'vue';
                        import { createInertiaApp, router } from '@inertiajs/vue3';
                        import '/resources/css/app.css';
                        import Index from '/resources/js/pages/media/Index.vue';
                        import { setBrowserAccount } from '/resources/js/lib/browserDownloads.ts';
                        setBrowserAccount(7);
                        const page={component:'media/Index',url:'/__playlist_context',version:'test',props:{
                            auth:{user:{id:7,name:'Owner',email:'owner@example.test'}},errors:{},locale:'en',
                            tagOptions:[],directoryId:null,directories:[],artwork:[],tracks:[],chatTracks:[],
                            playlists:[{id:11,name:'Manual mix',file_ids:[]},{id:22,name:'Smart mix',file_ids:[],smart_rules:{favorite_only:true}},{id:33,name:'Telegram mix',file_ids:[],media_source_id:44,chat_track_ids:[],track_count:0}],
                            folders:[],history:{recent:[],most:[],counts:{}}
                        }};
                        router.get=(url,data)=>{window.lastVisit={url,data};};
                        await createInertiaApp({page,resolve:()=>Index,setup({el,App,props,plugin}){createApp({render:()=>h(App,props)}).use(plugin).mount(el);}});
                        window.ready=true;
                    </script></body></html>`));
                });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id.endsWith('/composables/useLocalization')) return '\0resume-test-localization';
            },
            load(id) {
                if (id === '\0resume-test-localization') return 'export const useLocalization = () => ({ t: key => key, direction: "ltr" })';
            },
        }],
        optimizeDeps: {
            noDiscovery: true,
            include: ['vue', '@inertiajs/vue3', '@lucide/vue', 'vue-sonner', '@vueuse/core', 'clsx', 'class-variance-authority', 'reka-ui', 'tailwind-merge'],
        },
        resolve: { alias: { '@': path.join(root, 'resources/js') } },
        server: { host: '127.0.0.1', port: 0 },
    });
    let chrome, socket;
    try {
        await server.listen();
        chrome = spawn(process.env.CHROME_BIN, ['--no-sandbox', '--headless', '--disable-gpu',
            '--autoplay-policy=no-user-gesture-required', '--remote-debugging-port=0', `--user-data-dir=${path.join(directory, 'profile')}`, 'about:blank'],
            { stdio: ['ignore', 'ignore', 'pipe'] });
        const endpoint = await new Promise((resolve, reject) => {
            chrome.once('error', reject);
            chrome.once('exit', () => reject(new Error('Chromium exited')));
            chrome.stderr.on('data', chunk => {
                const match = String(chunk).match(/DevTools listening on (ws:\/\/[^\s]+)/);
                if (match) resolve(match[1]);
            });
        });
        socket = new WebSocket(endpoint);
        await once(socket, 'open');
        let sequence = 0;
        const pending = new Map();
        socket.addEventListener('message', event => {
            const response = JSON.parse(event.data);
            if (response.method === 'Runtime.exceptionThrown') process.stderr.write(JSON.stringify(response.params.exceptionDetails) + '\n');
            const callback = pending.get(response.id);
            if (!callback) return;
            pending.delete(response.id);
            callback(response);
        });
        function send(method, params = {}, sessionId) {
            return new Promise((resolve, reject) => {
                const id = ++sequence;
                const timer = setTimeout(() => { pending.delete(id); reject(new Error(method + ' timed out')); }, 10000);
                pending.set(id, response => {
                    clearTimeout(timer);
                    if (response.error) reject(new Error(response.error.message));
                    else resolve(response.result);
                });
                socket.send(JSON.stringify({ id, method, params, sessionId }));
            });
        }
        const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
        const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
        await send('Runtime.enable', {}, sessionId);
        async function evaluate(expression) {
            const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
            assert.equal(result.exceptionDetails, undefined, JSON.stringify(result.exceptionDetails));
            return result.result.value;
        }
        async function waitFor(expression) {
            for (let attempt = 0; attempt < 250; attempt++) {
                if (await evaluate(expression)) return;
                await new Promise(resolve => setTimeout(resolve, 40));
            }
            assert.fail('Timed out: ' + expression + '; ' + await evaluate('document.body.innerText'));
        }
        const url = 'http://127.0.0.1:' + server.httpServer.address().port + '/__playlist_context';
        await send('Page.navigate', { url }, sessionId);
        await waitFor('window.ready === true && !!document.querySelector("[data-playlist-id=\\"11\\"]")');
        await evaluate('document.querySelector("[data-playlist-id=\\"11\\"]").click()');
        await waitFor('!!document.querySelector("[data-playlist-toolbar] button[aria-label=\\"Share playlist\\"]")');
        await evaluate('document.querySelector("[data-playlist-toolbar] button[aria-label=\\"Share playlist\\"]").click()');
        assert.equal(await evaluate('lastVisit.data.source_playlist_id'),11);
        async function contextMenu(id) {
            await evaluate(`(()=>{const el=document.querySelector('[data-playlist-id="${id}"]'); const r=el.getBoundingClientRect();el.dispatchEvent(new MouseEvent('contextmenu',{bubbles:true,cancelable:true,button:2,clientX:r.x+10,clientY:r.y+10}));})()`);
            await waitFor('!!document.querySelector("[data-playlist-context-menu][data-state=open]")');
        }
        async function choose(name) {
            await evaluate('Array.from(document.querySelectorAll("[data-playlist-context-menu] [role=menuitem]")).find(el=>el.textContent.trim()==='+JSON.stringify(name)+').click()');
        }
        await contextMenu(22);
        assert.equal(await evaluate('document.querySelector("[data-playlist-context-menu]").innerText.includes("Edit smart playlist rules")'),true);
        await choose('Rename playlist');
        await waitFor('!!document.querySelector("[role=dialog] input")');
        assert.equal(await evaluate('document.querySelector("[role=dialog] input").value'),'Smart mix');
        assert.equal(await evaluate('document.querySelector("[data-playlist-id=\\"11\\"]").getAttribute("aria-current")'),'page');
        await evaluate('Array.from(document.querySelectorAll("[role=dialog] button")).find(el=>el.textContent.trim()==="Cancel").click()');
        await waitFor('!document.querySelector("[role=dialog]")');
        await contextMenu(33);
        assert.equal(await evaluate('document.querySelector("[data-playlist-context-menu]").innerText.includes("Sync music")'),true);
        await choose('Share playlist');
        await waitFor('lastVisit.data.source_playlist_id===33');
        await evaluate('document.querySelector("[data-playlist-id=\\"33\\"]").click()');
        await waitFor('!!document.querySelector("header button[aria-label=\\"Share playlist\\"]")');
        await evaluate('document.querySelector("header button[aria-label=\\"Share playlist\\"]").click()');
        assert.equal(await evaluate('lastVisit.data.source_playlist_id'),33);
    } finally {
        socket?.close();
        if (chrome && chrome.exitCode === null) {
            chrome.kill();
            await once(chrome, 'exit');
        }
        await server.close();
        await rm(directory, { recursive: true, force: true });
    }
});

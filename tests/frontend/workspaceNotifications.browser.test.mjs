import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('Workspace notification inbox, live refresh and email preferences in Chromium', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-workspace-notices-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'workspace-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url !== '/__workspace_notices') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h } from 'vue';
                            import '/resources/css/app.css';
                            import WorkspaceNotifications from '/resources/js/components/WorkspaceNotifications.vue';
                            import { SidebarProvider } from '/resources/js/components/ui/sidebar';
                            window.calls=[];window.deny=false;window.email=false;
                            document.cookie='XSRF-TOKEN=fixture%20token; path=/';
                            window.rows=[{id:'00000000-0000-4000-8000-000000000001',kind:'invitation_created',read:false,created_at:'2026-12-03T00:00:00Z'}];
                            window.fetch=async(url,options)=>{
                                window.calls.push({url,method:options.method,token:options.headers['X-XSRF-TOKEN'],body:options.body});
                                if(window.deny)return new Response('{}',{status:403});
                                if(options.method==='PUT'){window.email=JSON.parse(options.body).email_enabled;return new Response(null,{status:204});}
                                if(options.method==='POST'){for(const row of window.rows)if(url.endsWith('read-all')||url.includes(row.id))row.read=true;return new Response(null,{status:204});}
                                return new Response(JSON.stringify({notifications:window.rows,unread:window.rows.filter(r=>!r.read).length,email_enabled:window.email}));
                            };
                            createApp({render:()=>h(SidebarProvider,null,{default:()=>h(WorkspaceNotifications,{userId:7})})}).mount('#app');
                            window.ready=true;
                        </script></body></html>`));
                    });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id === '@laravel/echo-vue') return '\0workspace-test-echo';
                if (id.endsWith('/composables/useLocalization')) return '\0workspace-test-localization';
            },
            load(id) {
                if (id === '\0workspace-test-echo') return 'export const useEcho=(channel,event,handler)=>{window.channel=channel;window.hint=handler;};';
                if (id === '\0workspace-test-localization') return "import { translate } from '@/lib/localization.js'; export const useLocalization = () => ({ locale: 'en', t: key => translate(key, document.documentElement.lang || 'en') })";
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
            '--remote-debugging-port=0', `--user-data-dir=${path.join(directory, 'profile')}`, 'about:blank'],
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__workspace_notices` }, sessionId);
        await waitFor('window.ready === true');

        await waitFor("window.channel==='workspace-notifications.7'");
        await waitFor("document.querySelector('[aria-label=\"Workspace notifications\"]')?.innerText.includes('1')");
        await evaluate("document.querySelector('[aria-label=\"Workspace notifications\"]').click()");
        await waitFor("document.body.innerText.includes('Invitation created')");
        await evaluate("document.querySelector('[aria-label=\"Mark as read\"]').click()");
        await waitFor("window.rows[0].read && !document.querySelector('[aria-label=\"Mark as read\"]')");
        await evaluate("window.rows.unshift({id:'00000000-0000-4000-8000-000000000002',kind:'invitation_accepted',read:false,created_at:'2026-12-03T00:00:00Z'});window.hint()");
        await waitFor("document.body.innerText.includes('Invitation accepted')");
        await evaluate("document.querySelector('input[type=checkbox]').click()");
        await waitFor("window.email===true && document.querySelector('input[type=checkbox]').checked && !document.querySelector('input[type=checkbox]').disabled");
        assert.deepEqual(await evaluate("JSON.parse(window.calls.find(c=>c.method==='PUT').body)"),{email_enabled:true});
        assert.equal(await evaluate("window.calls.find(c=>c.method==='PUT').token"),'fixture token');
        await evaluate("window.deny=true;window.hint()");
        await waitFor("document.body.innerText.includes('Could not refresh notifications')");
        assert.equal(await evaluate("!document.body.innerText.includes('Invitation accepted') && document.querySelector('input[type=checkbox]').disabled"),true);
        await evaluate("window.deny=false;document.documentElement.lang='fa';document.documentElement.dir='rtl';window.hint()");
        await waitFor("document.body.innerText.includes('اعلان‌های فضای کاری')");
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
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

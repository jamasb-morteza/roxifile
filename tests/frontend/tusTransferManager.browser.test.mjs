import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('TUS manager displays server progress, protected names and refresh failures on desktop and mobile', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-tus-manager-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'tus-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url !== '/__tus_manager') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h } from 'vue';
                            import '/resources/css/app.css';
                            import TusTransferManager from '/resources/js/components/TusTransferManager.vue';
                            window.failTransfer = false;
                            window.actionCalls = [];
                            window.rejectAction = false;
                            document.cookie = 'XSRF-TOKEN=fixture%20token; path=/';
                            window.transfer = { id: '4a8292cc-7ff8-4a46-9550-a97d408942e7', name: null, encrypted: true, length: 1024, received: 768, acknowledged: 256, state: 'receiving', telegram_state: 'forwarding', generation: 1, expires_at: '2026-12-03T00:00:00Z' };
                            window.fetch = async (url, options) => {
                                if (options.headers['Tus-Resumable'] !== '1.0.0') throw new Error('Unexpected protocol');
                                if (url !== '/files/tus') {
                                    window.actionCalls.push({url, method: options.method, token: options.headers['X-XSRF-TOKEN']});
                                    await new Promise(resolve => setTimeout(resolve, 200));
                                    if (window.rejectAction) return new Response(null, {status:409});
                                    if (options.method === 'POST') window.transfer.telegram_state = 'retrying';
                                    else window.removed = true;
                                    return new Response(null, {status:204});
                                }
                                return new Response(JSON.stringify({transfers:window.removed ? [] : [window.transfer,...(window.extraTransfers ?? [])], truncated:!!window.truncatedTransfers}), {status:window.failTransfer ? 503 : 200});
                            };
                            createApp({ render: () => h(TusTransferManager) }).mount('#app');
                            window.ready = true;
                        </script></body></html>`));
                    });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id.endsWith('/composables/useLocalization')) return '\0tus-test-localization';
            },
            load(id) {
                if (id === '\0tus-test-localization') return "import { translate } from '@/lib/localization.js'; export const useLocalization = () => ({ t: key => translate(key, document.documentElement.lang || 'en') })";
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__tus_manager` }, sessionId);
        await waitFor('window.ready === true');
        await evaluate("document.querySelector('[aria-expanded=false]').click()");
        await waitFor("document.body.innerText.includes('Protected file')");
        assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[role=progressbar]'), e => e.getAttribute('aria-valuenow'))"), ['75','25']);
        await evaluate("window.transfer = {...window.transfer, received:1024, acknowledged:512}; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.querySelectorAll('[role=progressbar]')[1]?.getAttribute('aria-valuenow') === '50'");
        for (const viewport of [{ width:1280,height:900,mobile:false },{ width:390,height:844,mobile:true }]) {
            await send('Emulation.setDeviceMetricsOverride', {...viewport,deviceScaleFactor:1}, sessionId);
            assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        }
        await evaluate("window.failTransfer=true; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.body.innerText.includes('Transfer status unavailable')");
        assert.equal(await evaluate("document.querySelectorAll('[role=progressbar]').length"),0);
        await evaluate("window.failTransfer=false; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.querySelectorAll('[role=progressbar]').length === 2");
        const clickText = label => evaluate(`Array.from(document.querySelectorAll('button')).find(e => e.textContent.trim() === ${JSON.stringify(label)}).click()`);
        await evaluate("window.transfer.telegram_state='failed'; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.body.innerText.includes('Retry Telegram transfer')");
        await evaluate("window.rejectAction=true");
        await clickText('Retry Telegram transfer');
        await waitFor("document.body.innerText.includes('Transfer action pending')");
        assert.equal(await evaluate("Array.from(document.querySelectorAll('button')).find(e=>e.textContent.trim()==='Transfer action pending').disabled"),true);
        await waitFor("document.body.innerText.includes('Transfer state changed or action is unsafe')");
        assert.equal(await evaluate("window.actionCalls.length"),1);
        await evaluate("window.rejectAction=false");
        await clickText('Retry Telegram transfer');
        await waitFor("document.body.innerText.includes('Retrying')");
        assert.deepEqual(await evaluate("window.actionCalls[1]"),{url:'/files/tus/4a8292cc-7ff8-4a46-9550-a97d408942e7/retry',method:'POST',token:'fixture token'});
        await clickText('Cancel transfer');
        await clickText('Keep transfer');
        assert.equal(await evaluate("window.actionCalls.length"),2);
        await clickText('Cancel transfer');
        await clickText('Confirm cancellation');
        await waitFor("document.body.innerText.includes('No resumable transfers')");
        assert.equal(await evaluate("window.actionCalls[2].method"),'DELETE');
        await evaluate("window.removed=false; window.transfer={...window.transfer,state:'cleaned',telegram_state:'published',acknowledged:1024}; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.body.innerText.includes('Clear completed transfer')");
        await clickText('Clear completed transfer');
        await waitFor("document.body.innerText.includes('No resumable transfers')");
        assert.equal(await evaluate("window.actionCalls.length"),4);
        // The real translation catalog and inherited direction/theme, not fake translated strings.
        await evaluate("window.removed=false; window.transfer={...window.transfer,state:'receiving',telegram_state:'failed',received:768,acknowledged:256}; document.documentElement.lang='fa'; document.documentElement.dir='rtl'; document.querySelector('[aria-label=Refresh]').click()");
        await waitFor("document.body.innerText.includes('تلاش مجدد انتقال به تلگرام')");
        assert.equal(await evaluate("getComputedStyle(document.querySelector('[data-test=tus-transfer-manager]')).direction"),'rtl');
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        const light = await evaluate("getComputedStyle(document.querySelector('[data-test=tus-transfer-manager]')).backgroundColor");
        await evaluate("document.documentElement.classList.add('dark')");
        const dark = await evaluate("getComputedStyle(document.querySelector('[data-test=tus-transfer-manager]')).backgroundColor");
        assert.notEqual(dark,light);
        await clickText('لغو انتقال');
        await waitFor("document.body.innerText.includes('تأیید لغو')");
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        assert.equal(await evaluate("window.actionCalls.length"),4);
        // Group filters remain stable across snapshots and distinguish
        // actual cancellation from retirement and 100% ingress.
        await evaluate(`window.extraTransfers = [
            {...window.transfer,id:'4a8292cc-7ff8-4a46-9550-a97d408942e8',state:'cleaned',telegram_state:'published',received:1024,acknowledged:1024,name:'Completed example'},
            {...window.transfer,id:'4a8292cc-7ff8-4a46-9550-a97d408942e9',state:'retiring',telegram_state:'waiting',name:'Retiring example'},
            {...window.transfer,id:'4a8292cc-7ff8-4a46-9550-a97d408942ea',state:'cancelled',telegram_state:'cancelled',name:null}
        ]; window.truncatedTransfers=true; document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()`);
        await waitFor("document.querySelector('[data-test=tus-group-cancelled]') !== null");
        const counts = await evaluate("Array.from(document.querySelectorAll('[data-test^=tus-filter-]'), e => e.innerText.trim().split(/\\s+/).at(-1))");
        assert.deepEqual(counts,['4','1','1','1','1']);
        await evaluate("document.querySelector('[data-test=tus-filter-completed]').click()");
        assert.equal(await evaluate("document.querySelectorAll('[data-test^=tus-group-]').length"),1);
        assert.equal(await evaluate("document.querySelector('[data-test=tus-group-completed]') !== null"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=tus-filter-completed]').getAttribute('aria-pressed')"),'true');
        await evaluate("window.extraTransfers = window.extraTransfers.filter(row=>row.state!=='cancelled'); document.querySelector('[data-test=tus-filter-cancelled]').click(); document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()");
        await waitFor("document.body.innerText.includes('انتقال لغوشده تأییدشده‌ای در دسترس نیست')");
        assert.equal(await evaluate("document.querySelector('[data-test=tus-filter-cancelled]').getAttribute('aria-pressed')"),'true');
        await evaluate(`window.extraTransfers=Array.from({length:99},(_,i)=>({...window.transfer,id:'long-'+i,name:'Very long filename '.repeat(20),state:'receiving',telegram_state:'forwarding'})); document.querySelector('[data-test=tus-filter-all]').click(); document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()`);
        await waitFor("document.querySelectorAll('[data-test^=tus-transfer-][data-test]:not([data-test=tus-transfer-manager]):not([data-test=tus-transfer-scroll])').length === 100");
        for (const width of [320,390,1280]) {
            await send('Emulation.setDeviceMetricsOverride',{width,height:844,mobile:width<500,deviceScaleFactor:1},sessionId);
            assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
            assert.equal(await evaluate("document.querySelector('[data-test=tus-transfer-scroll]').scrollHeight > document.querySelector('[data-test=tus-transfer-scroll]').clientHeight"),true);
        }
        await evaluate(`window.extraTransfers=[];window.transfer={...window.transfer,state:'receiving',telegram_state:'forwarding',received:768,acknowledged:256,total_acknowledged:512,parallel:{total_parts:4,acknowledged_parts:2,leased_parts:1,configured_concurrency:4},retry_at:new Date(Date.now()+30000).toISOString()};document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()`);
        await waitFor("document.querySelector('[data-test=tus-parallel-metrics]') !== null");
        assert.deepEqual(await evaluate("Array.from(document.querySelectorAll('[role=progressbar]'), e => e.getAttribute('aria-valuenow'))"),['75','50']);
        assert.equal(await evaluate("document.querySelector('[data-test=tus-parallel-metrics]').innerText.includes('2/4')"),true);
        assert.equal(await evaluate("!!document.querySelector('[data-test=tus-retry-countdown]')"),true);
        await evaluate("window.transfer.media_dc=2;window.transfer.redirect_dc=4;document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()");
        await waitFor("document.querySelector('[data-test=tus-media-route]')?.innerText.includes('DC4')");
        assert.equal(await evaluate("document.querySelector('[data-test=tus-media-route]').innerText.includes('دیتاسنتر نسل انتقال تلگرام')"),true);
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        await evaluate("window.transfer.media_dc=4;window.transfer.redirect_dc=null;window.transfer.generation++;document.querySelector('[data-test=tus-transfer-manager] button[aria-label]').click()");
        await waitFor("document.querySelector('[data-test=tus-media-route]')?.innerText.includes('DC4') && !document.querySelector('[data-test=tus-media-route]').innerText.includes('DC2')");
        assert.equal(await evaluate("document.querySelector('[data-test=tus-media-route]').innerText.includes('تغییر مسیر دیتاسنتر در انتظار')"),false);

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

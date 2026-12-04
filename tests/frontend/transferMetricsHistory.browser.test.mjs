import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('transfer history renders gaps, alerts, percentiles and range switching in EN/FA', {
    skip: !process.env.CHROME_BIN,
    timeout: 90000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-history-ui-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'proxy-test-fixture',
            enforce: 'pre',
            resolveId(id, importer) {
                if (id === '@inertiajs/vue3' && importer?.endsWith('/settings/Proxies.vue')) return '\0proxy-fixture-inertia';
                if (id.endsWith('/composables/useLocalization')) return '\0proxy-fixture-localization';
            },
            load(id) {
                if (id === '\0proxy-fixture-inertia') return "import { reactive } from 'vue'; export const Head = { render: () => null }; export const useForm = data => reactive({...data,errors:{},processing:false,reset(){},clearErrors(){}});";
                if (id === '\0proxy-fixture-localization') return "import { translate } from '@/lib/localization.js'; export const useLocalization = () => ({t:key=>translate(key,document.documentElement.lang || 'en'),locale:{value:document.documentElement.lang || 'en'},direction:document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr'});";
            },
            configureServer(server) {
                server.middlewares.use(async (req,res,next) => {
                    if (req.url !== '/__history_test') return next();
                    res.setHeader('Content-Type','text/html');
                    res.end(await server.transformIndexHtml(req.url, `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app" class="p-3"></div><script type="module">
                    import {createApp,h,ref} from 'vue';
                    import '/resources/css/app.css';
                    import History from '/resources/js/components/TransferMetricsHistory.vue';
                    const at = Math.floor(Date.now()/60000)*60;
                    const point = {at,online:true,utilization:90,queue:{ready:140,delayed:2,reserved:1},rates:{upload:1024,download:2048},retry_per_minute:6,route_health:{routes:[{state:'open'}],tracked_routes:2},selected_age_seconds:{p50:5,p95:60,p99:120},selected_age_count:24,alerts:['pressure']};
                    const points = [{...point,at:at-180,utilization:20},{...point,at:at-60,utilization:null,rates:{upload:null,download:null}},point];
                    window.calls=[];window.historyFail=false;window.stale=false;
                    window.fetch=async (url,options={})=>{
                        const target=new URL(url,location.href);
                        if(target.pathname!=='/settings/connections/transfer-metrics') throw new Error('Unexpected request');
                        const minutes=Number(target.searchParams.get('minutes'));
                        window.calls.push(minutes);
                        return new Response(JSON.stringify({minutes,window_end:at,points,alerts:window.stale?null:['pressure'],unknown:['starvation'],sampled_at:at}),{status:window.historyFail?503:200});
                    };
                    const localeKey=ref(0);
                    window.remountFa=()=>{document.documentElement.lang='fa';document.documentElement.dir='rtl';document.documentElement.classList.add('dark');localeKey.value++};
                    createApp({render:()=>h(History,{key:localeKey.value})}).mount('#app');
                    window.ready=true;
                    </script></body></html>`));
                });
            },
        }],
        optimizeDeps:{noDiscovery:true,include:['vue','@inertiajs/vue3','@lucide/vue','vue-sonner','@vueuse/core','clsx','class-variance-authority','reka-ui','tailwind-merge']},
        resolve:{alias:{'@':path.join(root,'resources/js')}},
        server:{host:'127.0.0.1',port:0},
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
        await send('Page.navigate', {url:`http://127.0.0.1:${server.httpServer.address().port}/__history_test`},sessionId);
        await waitFor('window.ready === true');
        await waitFor("document.querySelector('[data-test=history-chart-utilization]')");
        assert.equal(await evaluate("document.querySelector('[data-test=history-alerts]').innerText.includes('Sustained worker capacity pressure')"), true);
        assert.equal(await evaluate("document.querySelector('[data-test=history-percentiles]').innerText.includes('120')"), true);
        assert.equal(await evaluate("document.querySelector('[data-test=history-chart-utilization] g path').getAttribute('d').match(/M/g).length"), 2);
        assert.equal(await evaluate("document.querySelector('[data-test=history-chart-rates]').innerText.includes('2 KiB/s')"), true);
        assert.equal(await evaluate("document.querySelector('[data-test=history-chart-routes]').innerText.includes('Open circuits in sample: 1')"),true);

        assert.deepEqual(await evaluate('window.calls'),[60]);
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.innerText==='6 hours').click()");
        await waitFor('window.calls.length===2 && window.calls[1]===360');
        await waitFor("document.querySelector('[data-test=history-chart-utilization]')");
        for (const width of [320,390,1280]) {
            await send('Emulation.setDeviceMetricsOverride',{width,height:844,mobile:width<500,deviceScaleFactor:1},sessionId);
            assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        }
        await evaluate("window.stale=true;Array.from(document.querySelectorAll('button')).find(b=>b.innerText==='Refresh').click()");
        await waitFor("document.querySelector('[data-test=history-alerts]').innerText.includes('Alert evaluation is stale or unavailable.')");
        await evaluate("window.historyFail=true;Array.from(document.querySelectorAll('button')).find(b=>b.innerText==='Refresh').click()");
        await waitFor("document.querySelector('[data-test=transfer-history]').innerText.includes('Transfer history unavailable.')");
        await evaluate('window.historyFail=false;window.remountFa()');
        await waitFor("document.querySelector('[data-test=history-chart-utilization]')");
        await waitFor("document.querySelector('[data-test=transfer-history]').innerText.includes('تاریخچه آمار انتقال‌ها')");
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("getComputedStyle(document.querySelector('[data-test=transfer-history]')).direction"),'rtl');
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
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

import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('transfer monitor renders capacity, pressure, sample age and offline state in EN/FA', {
    skip: !process.env.CHROME_BIN,
    timeout: 90000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-monitor-ui-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'proxy-test-fixture',
            enforce: 'pre',
            resolveId(id, importer) {
                if (id === '@inertiajs/vue3' && importer?.endsWith('/components/WorkerResourcePolicy.vue')) return '\0proxy-fixture-inertia';
                if (id.endsWith('/composables/useLocalization')) return '\0proxy-fixture-localization';
            },
            load(id) {
                if (id === '\0proxy-fixture-inertia') return "import { reactive } from 'vue'; export const Head = { render: () => null }; export const useHttp = data => reactive({...data,processing:false,put(url,opts){window.policyMode=this.mode;window.policySaves++;opts.onSuccess();}});";
                if (id === '\0proxy-fixture-localization') return "import { translate } from '@/lib/localization.js'; export const useLocalization = () => ({t:key=>translate(key,document.documentElement.lang || 'en'),locale:{value:document.documentElement.lang || 'en'},direction:document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr'});";
            },
            configureServer(server) {
                server.middlewares.use(async (req,res,next) => {
                    if (req.url !== '/__monitor_test') return next();
                    res.setHeader('Content-Type','text/html');
                    res.end(await server.transformIndexHtml(req.url, `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app" class="p-3"></div><script type="module">
                    import {createApp,h,ref} from 'vue';
                    import '/resources/css/app.css';
                    import Monitor from '/resources/js/components/TransferMonitor.vue';
                    import Policy from '/resources/js/components/WorkerResourcePolicy.vue';
                    window.policyMode='manual';window.policySaves=0;
                    window.fetch=async (url)=>{if(!String(url).endsWith('/resource-mode'))throw new Error('Unexpected request');return new Response(JSON.stringify({mode:window.policyMode}),{status:200})};

                    const snapshot = {version:1,observed_at:'2026-12-04T12:00:00Z',budget:12,used:7,free:5,route_health:{persistence_available:true,fallback_selections:3,personal_observations:[{route:'personal1234',applied:'applied12345',matches_config:false,at:1764849600}],routes:[{route:'abcdef012345',transport:'bot',state:'open',cooldown_seconds:25,last_fault:'timeout',last_success_at:null,recent_failures:3}],tracked_routes:1,account_cooldowns:1,authorization_faults:0,dc_redirects:1,dc_conflicts:0},adaptive:{mode:'adaptive',state:'recovering',maximum:12,effective_budget:12,memory_pressure:true,cooldown_seconds:0,coordinator_limit:1,tus_width_limit:1},classes:{download:2,upload:1,music:1,queue:1,tus:2},class_limits:{download:4,upload:2,music:2,queue:4,tus:8},class_budget_headroom:{},queue_active_owners:1,queue_max_active_per_owner:1,queue_owner_limit:2,reservation_attempts_granted:{},backpressure:{'download.owner_limit':3},queue_depth:{ready:140,delayed:2,reserved:1},fairness:{selected:12,owner_blocked_polls:1,owner_blocked_candidate_observations:64,last_selected_age_seconds:4,max_selected_age_seconds:130,sample_size:64,visible_owners:2,visible_owner_blocked:12,visible_oldest_age_seconds:130,sample_fresh:true,starvation_risk:true,owners:[{owner_id:7,ready:12,blocked:12,oldest_age_seconds:130}],sampled_at:'2026-12-04T12:00:00Z'}};
                    const current = ref(snapshot), running = ref(true), unavailable = ref(false), localeKey = ref(0);
                    window.offline=()=>{running.value=false};
                    window.stale=()=>{running.value=true;current.value={...snapshot,queue_depth:null,fairness:{...snapshot.fairness,sample_fresh:false,starvation_risk:false,sample_size:null,visible_owners:null,visible_owner_blocked:null,visible_oldest_age_seconds:null}}};
                    window.remountFa=()=>{document.documentElement.lang='fa';document.documentElement.dir='rtl';document.documentElement.classList.add('dark');current.value=snapshot;localeKey.value++};
                    createApp({render:()=>h('div',[h(Policy,{key:'p'+localeKey.value}),h(Monitor,{key:localeKey.value,snapshot:current.value,running:running.value,unavailable:unavailable.value})])}).mount('#app');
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
        await send('Page.navigate', {url:`http://127.0.0.1:${server.httpServer.address().port}/__monitor_test`},sessionId);
        await waitFor('window.ready === true');
        await waitFor("document.querySelector('[data-test=monitor-budget]')?.innerText.includes('7 / 12')");
        await waitFor("Array.from(document.querySelectorAll('button')).some(b=>b.innerText==='Manual capacity' && b.getAttribute('aria-pressed')==='true')");
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-adaptive]').innerText.includes('Gradual recovery')"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-routes]').innerText.includes('Route circuit open')"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-routes]').innerText.includes('abcdef012345')"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-routes]').innerText.includes('Fallback transfer selections')"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-routes]').innerText.includes('IPC settings differ from configuration')"),true);


        assert.equal(await evaluate("document.querySelector('[data-test=monitor-adaptive]').innerText.includes('PHP memory pressure')"),true);
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.innerText==='Adaptive capacity').click()");
        await waitFor("Array.from(document.querySelectorAll('button')).some(b=>b.innerText==='Adaptive capacity' && b.getAttribute('aria-pressed')==='true')");
        assert.equal(await evaluate('window.policySaves'),1);

        assert.equal(await evaluate("document.querySelector('[role=progressbar]').getAttribute('aria-valuenow')"), '7');
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-class-download]').innerText.includes('2 / 4')"), true);
        assert.equal(await evaluate("document.querySelector('[data-test=transfer-monitor]').innerText.includes('140')"), true);
        assert.equal(await evaluate("document.querySelector('[data-test=transfer-monitor]').innerText.includes('Owner limit')"), true);
        await waitFor("!!document.querySelector('[data-test=monitor-starvation-risk]')");
        assert.equal(await evaluate("document.querySelector('[data-test=monitor-owner-sample]').innerText.includes('#7')"), true);
        for (const width of [320,390,1280]) {
            await send('Emulation.setDeviceMetricsOverride',{width,height:844,mobile:width<500,deviceScaleFactor:1},sessionId);
            assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        }
        await evaluate('window.offline()');
        await waitFor("document.querySelector('[data-test=monitor-unavailable]')?.innerText.includes('Worker offline')");
        assert.equal(await evaluate("!!document.querySelector('[data-test=monitor-budget]')"), false);
        await evaluate('window.stale()');
        await waitFor("document.querySelector('[data-test=transfer-monitor]').innerText.includes('No recent ready-queue sample.')");
        assert.equal(await evaluate("!!document.querySelector('[data-test=monitor-starvation-risk]')"), false);
        await evaluate('window.remountFa()');
        await waitFor("document.querySelector('[data-test=transfer-monitor]').innerText.includes('پایش انتقال‌ها')");
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("getComputedStyle(document.querySelector('[data-test=transfer-monitor]')).direction"),'rtl');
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

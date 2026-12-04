import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('proxy diagnostics renders multilayer results and reloadable history in EN/FA and mobile', {
    skip: !process.env.CHROME_BIN,
    timeout: 90000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-proxy-ui-'));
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
                if (id === '\0proxy-fixture-localization') return "import { translate } from '@/lib/localization.js'; export const useLocalization = () => ({t:key=>translate(key,document.documentElement.lang || 'en'),direction:document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr'});";
            },
            configureServer(server) {
                server.middlewares.use(async (req,res,next) => {
                    if (req.url !== '/__proxy_test') return next();
                    res.setHeader('Content-Type','text/html');
                    res.end(await server.transformIndexHtml(req.url, `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app" class="p-3"></div><script type="module">
                    import {createApp,h,ref} from 'vue';
                    import '/resources/css/app.css';
                    import Proxies from '/resources/js/pages/settings/Proxies.vue';
                    const ok = {ok:true,latency_ms:41,http_status:null,error:null};
                    const fail = {ok:false,latency_ms:5000,http_status:null,error:'Connection timed out.'};
                    const result = {
                        mtproto:ok,https:fail,proxy_tcp:ok,history_id:10,
                        destinations:[
                            {id:'telegram_api',label:'Telegram Bot API',host:'api.telegram.org',...fail},
                            {id:'google',label:'Google',host:'www.google.com',...ok,http_status:204},
                            {id:'cloudflare_ip',label:'Cloudflare (IP)',host:'1.1.1.1',...ok,http_status:301}],
                        dns:{ok:true,latency_ms:75,http_status:200,answer_count:1,error:null},
                        host_network:{gateway:{status:'reachable',interface:'eth0',sent:2,received:2,avg_rtt_ms:2.5},tcp_delta:{out_segments:400,retransmitted_segments:7}},
                        packets:{ok:false,target:'MTProto DC 2',attempts:3,successful:2,failed:1,min_rtt_ms:40,avg_rtt_ms:50,max_rtt_ms:60,sent_bytes:126,received_bytes:202,samples:[{ok:false,tunnel_ms:10,rtt_ms:null,error:'response_timeout',stage:'response',sent_bytes:42,received_bytes:0}]}
                    };
                    window.calls=[];window.historyFail=false;window.probeFail=false;
                    document.cookie='XSRF-TOKEN=fixture%20token; path=/';
                    window.fetch=async (url,options={})=>{
                        const target=new URL(url,location.href);
                        if(target.pathname==='/settings/proxies/probe'){
                            window.calls.push({method:options.method,body:JSON.parse(options.body),csrf:options.headers['X-XSRF-TOKEN']});
                            return new Response(JSON.stringify(result),{status:window.probeFail?503:200});
                        }
                        if(target.pathname==='/settings/proxies/probe/history'){
                            const before=target.searchParams.get('before');window.calls.push({history:true,id:target.searchParams.get('telegram_proxy_id'),before});
                            return new Response(JSON.stringify({items:[{id:before?9:10,source:'api',route_type:'socks5',observed_at:'2026-12-03T10:00:00Z',duration_ms:15000,result}],next_before:before?null:10}),{status:window.historyFail?503:200});
                        }
                        throw new Error('Unexpected request '+target.pathname);
                    };
                    const localeKey=ref(0);
                    window.remountFa=()=>{document.documentElement.lang='fa';document.documentElement.dir='rtl';document.documentElement.classList.add('dark');localeKey.value++};
                    createApp({render:()=>h(Proxies,{key:localeKey.value,proxies:[{id:7,name:'QA SOCKS',type:'socks5',host:'127.0.0.1',port:2080,credentials_configured:false,connections_count:0,fallback_proxy_id:8},{id:8,name:'QA Fallback',type:'socks5',host:'127.0.0.1',port:2081,credentials_configured:false,connections_count:0,fallback_for_count:1}],default_proxy_id:7,legacy_default_configured:false})}).mount('#app');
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
        await send('Page.navigate', {url:`http://127.0.0.1:${server.httpServer.address().port}/__proxy_test`},sessionId);
        await waitFor('window.ready === true');
        assert.equal(await evaluate("document.body.innerText.includes('Fallback proxy: QA Fallback')"),true);
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.innerText.includes('Add proxy')).click()");
        await waitFor("!!document.querySelector('#proxy-fallback')");
        assert.equal(await evaluate("Array.from(document.querySelector('#proxy-fallback').options).some(o=>o.text==='QA Fallback')"),true);
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.innerText==='Cancel').click()");
        await waitFor("!document.querySelector('#proxy-fallback')");

        await evaluate("document.querySelectorAll('[data-test=proxy-probe-button]')[1].click()");
        await waitFor("document.querySelector('[data-test=proxy-destination-summary]')?.innerText.includes('2/3')");
        assert.deepEqual(await evaluate('window.calls[0]'),{method:'POST',body:{telegram_proxy_id:7,include_packets:true},csrf:'fixture token'});
        await evaluate("document.querySelector('[data-test=card-info-trigger][aria-label=\"QA SOCKS\"]').click()");
        await waitFor("!!document.querySelector('[data-test=proxy-dns-results]')");
        assert.equal(await evaluate("document.querySelector('[data-test=proxy-destination-results]').innerText.includes('HTTP 204')"),true);
        assert.equal(await evaluate("document.querySelector('[data-test=proxy-host-network]').innerText.includes('7 / 400')"),true);
        await evaluate("document.querySelector('[data-test=proxy-history] button').click()");
        await waitFor("document.querySelector('[data-test=proxy-history]').innerText.includes('HTTPS 2/3')");
        assert.deepEqual(await evaluate('window.calls[1]'),{history:true,id:'7',before:null});
        await evaluate("document.querySelector('[data-test=proxy-history] button[aria-expanded=false]').click()");
        await waitFor("document.querySelector('[data-test=proxy-history]').innerText.includes('Connection timed out.')");
        await evaluate("Array.from(document.querySelectorAll('[data-test=proxy-history] button')).find(e=>e.innerText.includes('Load older probes')).click()");
        await waitFor("window.calls.length === 3 && !document.querySelector('[data-test=proxy-history]').innerText.includes('Load older probes')");
        assert.equal(await evaluate('window.calls[2].before'),'10');
        for(const width of [320,390,1280]){
            await send('Emulation.setDeviceMetricsOverride',{width,height:844,mobile:width<500,deviceScaleFactor:1},sessionId);
            assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        }
        await evaluate("window.historyFail=true; document.querySelector('[aria-label=\"Refresh probe history\"]').click()");
        await waitFor("document.querySelector('[data-test=proxy-history]').innerText.includes('Unable to load probe history.')");
        await evaluate("window.historyFail=false;window.remountFa()");
        await waitFor("document.querySelectorAll('[data-test=proxy-probe-button]').length === 3");
        await evaluate("document.querySelectorAll('[data-test=proxy-probe-button]')[1].click()");
        await waitFor("!!document.querySelector('[data-test=proxy-destination-summary]')");
        await evaluate("document.querySelector('[data-test=card-info-trigger][aria-label=\"QA SOCKS\"]').click()");
        await waitFor("document.querySelector('[data-test=proxy-destination-results]')?.innerText.includes('مقصدهای HTTPS')");
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("getComputedStyle(document.querySelector('[data-test=proxy-probe-results]')).direction"),'rtl');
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

import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('Workspace folder ACL editor saves, removes, handles errors and renders RTL in Chromium', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-workspace-acl-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'workspace-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url !== '/__workspace_acl') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h, ref } from 'vue';
                            import '/resources/css/app.css';
                            import WorkspaceFolderAccessDialog from '/resources/js/components/WorkspaceFolderAccessDialog.vue';
                            const open=ref(true), folder=ref({id:9,name:'Restricted folder'});
                            const members=[{id:1,name:'Owner',role:'owner'},{id:2,name:'Editor',role:'editor'},{id:3,name:'Viewer',role:'viewer'}];
                            window.calls=[];window.fail=false;window.saved=0;
                            document.cookie='XSRF-TOKEN=fixture%20token; path=/';
                            let rules=[];
                            window.fetch=async(url,options)=>{
                                window.calls.push({url,method:options.method,token:options.headers['X-XSRF-TOKEN'],body:options.body});
                                if(options.method==='PUT'){
                                    if(window.fail)return new Response('{"message":"Fixture denied"}',{status:403});
                                    const id=Number(String(url).split('/').pop()), cap=JSON.parse(options.body).maximum_role;
                                    rules=rules.filter(rule=>rule.user_id!==id);
                                    if(cap!==null)rules.push({user_id:id,name:members.find(m=>m.id===id).name,maximum_role:cap});
                                    return new Response(null,{status:204});
                                }
                                return new Response(JSON.stringify({rules}));
                            };
                            createApp({render:()=>h(WorkspaceFolderAccessDialog,{open:open.value,workspace:7,folder:folder.value,members,'onUpdate:open':v=>open.value=v,onSaved:()=>window.saved++})}).mount('#app');
                            window.setFolder=id=>{folder.value={id,name:'Folder '+id};};
                            window.ready=true;
                        </script></body></html>`));
                    });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id.endsWith('/composables/useLocalization')) return '\0workspace-test-localization';
            },
            load(id) {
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__workspace_acl` }, sessionId);
        await waitFor('window.ready === true');

        const clickText = label => evaluate(`Array.from(document.querySelectorAll('button')).find(e => e.textContent.trim() === ${JSON.stringify(label)}).click()`);
        const select = (index,value) => evaluate(`(()=>{const e=document.querySelectorAll('select')[${index}];e.value=${JSON.stringify(value)};e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
        await waitFor("document.body.innerText.includes('No explicit folder restrictions.')");
        assert.equal(await evaluate("Array.from(document.querySelector('select').options).some(o=>o.value==='1')"),false);
        await select(0,'2'); await select(1,'viewer'); await clickText('Save');
        await waitFor("window.saved===1 && document.body.innerText.includes('Remove restriction')");
        const write = await evaluate("window.calls.find(c=>c.method==='PUT')");
        assert.equal(write.url,'/workspaces/7/folders/9/access/2');
        assert.equal(write.token,'fixture token');
        assert.deepEqual(JSON.parse(write.body),{maximum_role:'viewer'});
        await evaluate("window.fail=true"); await clickText('Remove restriction');
        await waitFor("document.body.innerText.includes('Fixture denied')");
        assert.equal(await evaluate("window.saved"),1);
        await evaluate("window.fail=false"); await clickText('Remove restriction');
        await waitFor("window.saved===2 && document.body.innerText.includes('No explicit folder restrictions.')");
        assert.deepEqual(JSON.parse(await evaluate("window.calls.filter(c=>c.method==='PUT').at(-1).body")),{maximum_role:null});
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        await evaluate("document.documentElement.lang='fa';document.documentElement.dir='rtl';window.setFolder(10)");
        await waitFor("document.body.innerText.includes('دسترسی پوشه')");
        assert.equal(await evaluate("getComputedStyle(document.querySelector('[data-slot=dialog-content]')).direction"),'rtl');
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

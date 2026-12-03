import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('Workspace file discussion replies, older pages and revoked access in Chromium', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-workspace-comments-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'workspace-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url !== '/__workspace_comments') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h, ref } from 'vue';
                            import '/resources/css/app.css';
                            import WorkspaceFileCommentsDialog from '/resources/js/components/WorkspaceFileCommentsDialog.vue';
                            const open=ref(true), file=ref({id:9,name:'Fixture document',size:7,mime_type:'text/plain',description:null,can_preview:true});
                            window.setFile=id=>{file.value={...file.value,id,name:'Document '+id};};
                            window.calls=[];window.deny=false;window.failPost=false;window.delayed=false;
                            document.cookie='XSRF-TOKEN=fixture%20token; path=/';
                            const root={id:1,parent_id:null,body:'<img src=x onerror=window.bad=true> fixture root',created_at:'2026-12-03T00:00:00Z',actor:'Viewer',parent_body:null};
                            let rows=[root];
                            window.fetch=async(url,options)=>{
                                window.calls.push({url,method:options.method,token:options.headers['X-XSRF-TOKEN'],body:options.body});
                                if(window.deny)return new Response('{}',{status:404});
                                if(options.method==='POST'){
                                    if(window.failPost)return new Response('{}',{status:503});
                                    const data=JSON.parse(options.body);
                                    rows=[{id:2,parent_id:data.parent_id,body:data.body,created_at:root.created_at,actor:'Owner',parent_body:root.body},...rows];
                                    return new Response('{"id":2}',{status:201});
                                }
                                const requested=String(url);
                                if(window.delayed && requested.includes('/files/9/'))await new Promise(resolve=>setTimeout(resolve,300));
                                if(requested.includes('/files/10/'))return new Response(JSON.stringify({comments:[],next_before:null}));
                                return new Response(JSON.stringify(requested.includes('before=')?{comments:[root],next_before:null}:{comments:rows,next_before:1}));
                            };
                            createApp({render:()=>h(WorkspaceFileCommentsDialog,{open:open.value,workspace:7,file:file.value,'onUpdate:open':v=>open.value=v})}).mount('#app');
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__workspace_comments` }, sessionId);
        await waitFor('window.ready === true');

        const clickText = label => evaluate(`Array.from(document.querySelectorAll('button')).find(e => e.textContent.trim() === ${JSON.stringify(label)}).click()`);
        const draft = value => evaluate(`(()=>{const e=document.querySelector('textarea');e.value=${JSON.stringify(value)};e.dispatchEvent(new Event('input',{bubbles:true}));})()`);
        await waitFor("document.body.innerText.includes('fixture root')");
        assert.equal(await evaluate("document.querySelector('article img')===null && !window.bad"),true);
        await clickText('Reply'); await draft('Exact reply'); await clickText('Post comment');
        await waitFor("document.body.innerText.includes('Exact reply')");
        const post = await evaluate("window.calls.find(c=>c.method==='POST')");
        assert.equal(post.url,'/workspaces/7/files/9/comments');
        assert.equal(post.token,'fixture token');
        assert.deepEqual(JSON.parse(post.body),{body:'Exact reply',parent_id:1});
        await clickText('Older comments');
        await waitFor("!document.body.innerText.includes('Exact reply') && document.body.innerText.includes('fixture root')");
        assert.equal(await evaluate("window.calls.at(-1).url.includes('before=1')"),true);
        await evaluate("window.deny=true"); await clickText('Refresh');
        await waitFor("document.body.innerText.includes('Access may have changed')");
        assert.equal(await evaluate("document.querySelectorAll('article').length===0 && document.querySelector('textarea').disabled"),true);
        await evaluate("window.deny=false"); await clickText('Refresh');
        await waitFor("document.body.innerText.includes('Exact reply')");
        await evaluate("window.failPost=true"); await draft('Ambiguous submission'); await clickText('Post comment');
        await waitFor("document.body.innerText.includes('Comment submission was not confirmed')");
        assert.equal(await evaluate("window.calls.filter(c=>c.method==='POST').length"),2);
        await evaluate("window.delayed=true"); await clickText('Refresh');
        await evaluate("window.setFile(10)");
        await waitFor("document.body.innerText.includes('Document 10') && document.body.innerText.includes('No comments yet.')");
        await new Promise(resolve=>setTimeout(resolve,400));
        assert.equal(await evaluate("document.querySelectorAll('article').length"),0);
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"),true);
        await evaluate("document.documentElement.lang='fa';document.documentElement.dir='rtl';window.setFile(9)");
        await waitFor("document.body.innerText.includes('گفتگوی فایل')");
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

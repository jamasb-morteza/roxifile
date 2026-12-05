import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('portrait and landscape previews remain within their frames above long file details', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-preview-layout-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'preview-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url?.startsWith('/files/4/download?')) { res.statusCode=204;res.end();return; }
                        if (req.url !== '/__preview_layout') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h, reactive } from 'vue';
                            import '/resources/css/app.css';
                            import MediaViewer from '/resources/js/components/MediaViewer.vue';
                            import { makeThumbnail } from '/resources/js/lib/filePreview.ts';
                            const state = reactive({ open: true, file: { id: 1, name: 'Preview', mime_type: 'image/png' }, url: '', error: '' });
                            const originalFetch=window.fetch.bind(window);
                            window.pdfCalls=[];
                            window.fetch=async (input,options) => {
                                const url=new URL(typeof input==='string'?input:input.url,location.origin);
                                if(url.pathname!=='/files/4/pdf-preview')return originalFetch(input,options);
                                const mode=url.searchParams.get('mode'), page=Number(url.searchParams.get('page'));
                                window.pdfCalls.push({mode,page,scope:options.headers['X-Roxifile-Offline-Scope'],operation:url.searchParams.get('operation_id'),checksum:url.searchParams.get('checksum')});
                                if(mode==='info')return Response.json({pages:2,checksum:'a'.repeat(64)});
                                if(mode==='text')return Response.json({pages:['First page: research','Second page: notes']});
                                const canvas=document.createElement('canvas');
                                canvas.width=mode==='thumbnail'?180:600;canvas.height=mode==='thumbnail'?135:800;
                                const ctx=canvas.getContext('2d');ctx.fillStyle=page===1?'red':'blue';ctx.fillRect(0,0,canvas.width,canvas.height);
                                const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg'));
                                return new Response(blob,{headers:{'Content-Type':'image/jpeg'}});
                            };
                            window.setPdf=()=>{
                                state.file={id:4,name:'document.pdf',mime_type:'application/pdf',size:1024};
                                state.accountId=1;state.accountScope='b'.repeat(64);state.advancedPdfEnabled=true;
                                state.url='/files/4/download?operation_id=99&inline=1';
                            };
                            window.setGallery = () => {
                                state.gallery = [{id:1,name:'First'},{id:2,name:'Second'}];
                                state.file = {id:1,name:'First',mime_type:'image/png'};
                                window.setImage(900,600);
                            };
                            window.setText = () => {
                                const source = '<script>alert(1)</'+'script>\\nconst answer = 42; سلام';
                                const blob = new Blob([source], {type:'text/html'});
                                state.file={id:3,name:'code.html',mime_type:'text/html',size:blob.size};
                                state.url=URL.createObjectURL(blob);
                            };
                            window.thumbnailCheck = async () => {
                                const canvas=document.createElement('canvas');canvas.width=900;canvas.height=600;
                                canvas.getContext('2d').fillRect(0,0,900,600);
                                const source=await new Promise(resolve=>canvas.toBlob(resolve,'image/png'));
                                const blob=await makeThumbnail(new Uint8Array(await source.arrayBuffer()),'image/png',new AbortController().signal);
                                const bitmap=await createImageBitmap(blob);
                                const size=[bitmap.width,bitmap.height];bitmap.close();return size;
                            };
                            window.setImage = (width, height) => {
                                const canvas = document.createElement('canvas');
                                canvas.width = width;
                                canvas.height = height;
                                state.url = canvas.toDataURL();
                            };
                            createApp({ render: () => h(MediaViewer, { ...state, onNavigate: id => { state.file={id,name:id===1?'First':'Second',mime_type:'image/png'};window.setImage(id===1?900:600,id===1?600:900); } }, {
                                default: () => h('div', { 'data-test': 'preview-test-details', style: 'height: 900px' }, 'File details'),
                            }) }).mount('#app');
                            window.setImage(900, 1600);
                            window.ready = true;
                        </script></body></html>`));
                    });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id.endsWith('/composables/useLocalization')) return '\0preview-test-localization';
            },
            load(id) {
                if (id === '\0preview-test-localization') return 'export const useLocalization = () => ({ t: key => key })';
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__preview_layout` }, sessionId);
        await waitFor('window.ready === true');
        for (const viewport of [{ width: 1280, height: 900, mobile: false }, { width: 390, height: 844, mobile: true }]) {
            await send('Emulation.setDeviceMetricsOverride', { ...viewport, deviceScaleFactor: 1 }, sessionId);
            for (const [width, height] of [[900, 1600], [1600, 900], [1000, 1000]]) {
                await evaluate(`window.setImage(${width}, ${height})`);
                await waitFor(`document.querySelector('[data-test=media-preview-frame] img')?.naturalWidth === ${width}`);
                await evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
                const fits = await evaluate(`(() => {
                    const element = document.querySelector('[data-test=media-preview-frame]');
                    const frame = element.getBoundingClientRect();
                    const image = element.querySelector('img').getBoundingClientRect();
                    const details = document.querySelector('[data-test=preview-test-details]').getBoundingClientRect();
                    return image.height > 0 && image.top >= frame.top && image.bottom <= frame.bottom + 1 &&
                        image.left >= frame.left && image.right <= frame.right + 1 && frame.bottom <= details.top &&
                        Math.abs(image.width / image.height - ${width / height}) < 0.02 &&
                        element.parentElement.scrollHeight > element.parentElement.clientHeight;
                })()`);
                assert.equal(fits, true, `Preview ${width}x${height} at ${viewport.width}px`);
            }
        }
        await evaluate('window.setGallery()');
        await waitFor('!!document.querySelector("[data-test=gallery-navigation]")');
        await evaluate('document.querySelector("[aria-label=\\\"Next image\\\"]").click()');
        await waitFor('document.querySelector("[data-test=media-preview-frame] img")?.naturalWidth === 600');
        assert.equal(await evaluate('document.querySelector("[aria-label=\\\"Next image\\\"]").disabled'),true);
        await evaluate('document.querySelector("[aria-label=\\\"Actual size\\\"]").click()');
        await waitFor('!!document.querySelector("[aria-label=\\\"Fit image\\\"]")');
        await evaluate('document.querySelector("[aria-label=\\\"Previous image\\\"]").click()');
        await waitFor('document.querySelector("[data-test=media-preview-frame] img")?.naturalWidth === 900');
        assert.equal(await evaluate('!!document.querySelector("[aria-label=\\\"Actual size\\\"]")'),true);
        assert.deepEqual(await evaluate('window.thumbnailCheck()'),[240,160]);
        await evaluate('window.setText()');
        await waitFor('document.querySelector("[data-test=text-preview-content]")?.textContent.includes("const answer = 42")');
        assert.equal(await evaluate('document.querySelector("[data-test=text-preview-content]").textContent.includes("<script>alert(1)</script>")'),true);
        assert.equal(await evaluate('!!document.querySelector("[data-test=text-preview-content] script")'),false);
        assert.equal(await evaluate('!!document.querySelector("[data-test=media-preview-frame] iframe")'),false);
        await evaluate('window.setPdf()');
        await waitFor('Array.from(document.querySelectorAll("button")).some(button=>button.textContent.trim()==="Advanced PDF viewer")');
        const clickText = label => evaluate(`Array.from(document.querySelectorAll('button')).find(button=>button.textContent.trim()===${JSON.stringify(label)}).click()`);
        const clickLabel = label => evaluate(`Array.from(document.querySelectorAll('button')).find(button=>button.getAttribute('aria-label')===${JSON.stringify(label)}).click()`);
        await clickText('Advanced PDF viewer');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.naturalWidth===600');
        await clickLabel('Next page');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.alt==="Page number 2"&&document.querySelector("[data-test=pdf-page]")?.naturalWidth===600');
        await clickLabel('Rotate page');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.style.transform.includes("rotate(90deg)")');
        await clickLabel('Zoom in');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.parentElement.style.width==="125%"');
        await clickText('Page thumbnails');
        await waitFor('document.querySelectorAll("[data-test=advanced-pdf-viewer] button img").length===2');
        await clickText('Search document');
        await waitFor('document.querySelector("[data-test=advanced-pdf-viewer] pre")?.textContent.includes("Second page")');
        await evaluate(`(() => {const input=document.querySelector('input[placeholder="Search extracted text"]');input.value='research';input.dispatchEvent(new Event('input',{bubbles:true}));})()`);
        await waitFor('Array.from(document.querySelectorAll("button")).some(button=>button.textContent.trim()==="Page number 1 · 1")');
        await clickText('Page number 1 · 1');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.alt==="Page number 1"&&document.querySelector("[data-test=pdf-page]")?.naturalWidth===600');
        await clickLabel('Next page');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.alt==="Page number 2"&&document.querySelector("[data-test=pdf-page]")?.naturalWidth===600');
        await clickText('Native PDF viewer');
        await waitFor('!!document.querySelector("[data-test=media-preview-frame] iframe")');
        await clickText('Advanced PDF viewer');
        await waitFor('document.querySelector("[data-test=pdf-page]")?.alt==="Page number 2"&&document.querySelector("[data-test=pdf-page]")?.naturalWidth===600');
        assert.equal(await evaluate('window.pdfCalls.every(call=>call.scope==="b".repeat(64)&&call.operation==="99"&&(call.mode==="info"?call.checksum===null:call.checksum==="a".repeat(64)))'),true);
        assert.equal(await evaluate('window.pdfCalls.some(call=>call.mode==="text")'),true);
        assert.equal(await evaluate('window.pdfCalls.filter(call=>call.mode==="thumbnail").length'),2);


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

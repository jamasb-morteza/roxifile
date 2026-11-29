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
                        if (req.url !== '/__preview_layout') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h, reactive } from 'vue';
                            import '/resources/css/app.css';
                            import MediaViewer from '/resources/js/components/MediaViewer.vue';
                            const state = reactive({ open: true, file: { id: 1, name: 'Preview', mime_type: 'image/png' }, url: '', error: '' });
                            window.setImage = (width, height) => {
                                const canvas = document.createElement('canvas');
                                canvas.width = width;
                                canvas.height = height;
                                state.url = canvas.toDataURL();
                            };
                            createApp({ render: () => h(MediaViewer, { ...state }, {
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

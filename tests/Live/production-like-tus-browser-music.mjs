import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile, access } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('live Telegram audio in MediaPlayback survives worker replacement with explicit in-page replay', {
    timeout: 720000,
}, async () => {
    assert.equal(process.env.ROXI_QA_TUS_BROWSER_MUSIC, '1');
    assert.match(process.env.ROXI_QA_MUSIC_TOKEN ?? '', /^[a-f0-9]{48}$/);
    const fixture = process.cwd();
    const bridge = 'http://127.0.0.1:' + Number(process.env.ROXI_QA_MUSIC_PORT) + '/' + process.env.ROXI_QA_MUSIC_TOKEN;
    const replacementBridge = new URL(bridge);
    replacementBridge.port = String(Number(process.env.ROXI_QA_MUSIC_REPLACEMENT_PORT));
    assert.notEqual(replacementBridge.origin, new URL(bridge).origin);
    const mark = name => writeFile(path.join(fixture, name), '');
    async function marker(name) {
        for (let i = 0; i < 2400; i++) {
            try { await access(path.join(fixture, name)); return; } catch {}
            await new Promise(resolve => setTimeout(resolve, 250));
        }
        throw new Error('Missing fixture marker: ' + name);
    }
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = process.cwd();
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-media-resume-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'resume-test-harness',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                    if (req.url !== '/__resume') return next();
                    res.setHeader('Content-Type', 'text/html');
                    res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><body><div id="app"></div><script type="module">
                        import { createApp, h, ref } from 'vue';
                        import MediaPlayback from '/resources/js/components/MediaPlayback.vue';
                        import { setBrowserAccount } from '/resources/js/lib/browserDownloads.ts';
                        setBrowserAccount(7);
                        const tracks = [1,2,3].map(id => ({ id, name: 'Track ' + id, mime_type: 'audio/wav', streamable: true }));
                        const audio = '/__live-audio';
                        let version = 0;
                        const player = ref();
                        createApp({ render: () => h(MediaPlayback, { ref: player, account: 7, tracks: [tracks[0]], resumeTracks: tracks, playlistId: 12, copies: [], offline: false, remoteUrl: async () => (++version === 1 ? audio : "/__recovered-audio") + "?v=" + version, onResumed: id => { window.restoredPlaylist = id; } }) }).mount('#app');
                        window.startPlayback = () => player.value.play(2, tracks);
                        window.ready = true; window.pageIdentity = Math.random();
                    </script></body></html>`));
                });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id.endsWith('/composables/useLocalization')) return '\0resume-test-localization';
            },
            load(id) {
                if (id === '\0resume-test-localization') return 'export const useLocalization = () => ({ t: key => key })';
            },
        }],
        optimizeDeps: {
            noDiscovery: true,
            include: ['vue', '@inertiajs/vue3', '@lucide/vue', 'vue-sonner', '@vueuse/core', 'clsx', 'class-variance-authority', 'reka-ui', 'tailwind-merge'],
        },
        resolve: { alias: { '@': path.join(root, 'resources/js') } },
        server: { host: '127.0.0.1', port: 0, proxy: {
            '/__recovered-audio': { target: replacementBridge.origin, rewrite: () => replacementBridge.pathname, timeout: 180000, proxyTimeout: 180000 },
            '/__live-audio': { target: new URL(bridge).origin, rewrite: () => new URL(bridge).pathname, timeout: 180000, proxyTimeout: 180000 },
        } },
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
        function send(method, params = {}, sessionId, timeout = 10000) {
            return new Promise((resolve, reject) => {
                const id = ++sequence;
                const timer = setTimeout(() => { pending.delete(id); reject(new Error(method + ' timed out')); }, timeout);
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
        await send('Page.enable', {}, sessionId);
        await send('Network.enable', {}, sessionId);
        await send('Emulation.setDeviceMetricsOverride', {width:1280,height:800,deviceScaleFactor:1,mobile:false}, sessionId);
        const failures = [];
        socket.addEventListener('message', event => {
            const msg = JSON.parse(event.data);
            if (msg.method === 'Runtime.exceptionThrown') failures.push('runtime exception');
        });
        async function screenshot(name) {
            const {data} = await send('Page.captureScreenshot', {format:'png'}, sessionId);
            await writeFile(path.join(fixture, name + '.png'), Buffer.from(data, 'base64'));
        }
        async function evaluate(expression, timeout = 10000) {
            const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId, timeout);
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
        const url = `http://127.0.0.1:${server.httpServer.address().port}/__resume`;
        await send('Page.navigate', { url }, sessionId);
        await waitFor('window.ready === true');
        const identity = await evaluate('window.pageIdentity');
        await evaluate('window.startPlayback()');
        await waitFor('document.querySelector("audio")?.readyState >= 2 && document.querySelector("audio").currentTime > 0.1');
        await evaluate('document.querySelector("audio").pause(); document.querySelector("audio").currentTime = 4.5');
        await waitFor('Math.abs(document.querySelector("audio").currentTime - 4.5) < 0.2');
        await evaluate('document.querySelector("audio").play()');
        async function verifyRange(url) {
            const result = await evaluate(`(async () => {
                const response = await fetch("${url}", {headers:{Range:"bytes=44-65579"},cache:"no-store"});
                const bytes = await response.arrayBuffer();
                const digest = Array.from(new Uint8Array(await crypto.subtle.digest("SHA-256",bytes)), x => x.toString(16).padStart(2,"0")).join("");
                return {status:response.status,range:response.headers.get("content-range"),size:bytes.byteLength,digest};
            })()`, 90000);
            const { readFile } = await import('node:fs/promises');
            const { createHash } = await import('node:crypto');
            const original = await readFile(path.join(fixture,'qa-audio.wav'));
            assert.deepEqual(result,{status:206,range:'bytes 44-65579/'+original.length,size:65536,digest:createHash('sha256').update(original.subarray(44,65580)).digest('hex')});
        }
        await verifyRange('/__live-audio');
        await screenshot('browser-before-crash');
        await mark('browser-playing');
        if (process.env.ROXI_QA_TUS_PARALLEL_RECOVERY === '1') {
            await marker('music-part-1-dispatched');
            if (process.env.ROXI_QA_TUS_ADAPTIVE_RECOVERY !== '1') await marker('music-part-2-dispatched');
            const started = await evaluate('document.querySelector("audio").currentTime');
            await evaluate(`(() => { const a=document.querySelector('audio'); window.qaPlayback={waiting:0,stall:0,waitingMs:0,since:null}; a.addEventListener('waiting',()=>{window.qaPlayback.waiting++; window.qaPlayback.since ??= performance.now()}); a.addEventListener('stalled',()=>window.qaPlayback.stall++); a.addEventListener('playing',()=>{if(window.qaPlayback.since!==null){window.qaPlayback.waitingMs+=performance.now()-window.qaPlayback.since;window.qaPlayback.since=null}}); })()`);
            await waitFor('!document.querySelector("audio").paused && document.querySelector("audio").currentTime > ' + (started + 0.25));
            const ended = await evaluate('document.querySelector("audio").currentTime');
            await writeFile(path.join(fixture, 'browser-mixed-metrics.json'), JSON.stringify({started, ended, advanced_seconds: ended - started, ...await evaluate('window.qaPlayback')}));
            await mark('browser-mixed-playing');
        }

        await marker('browser-worker-crashed');
        await screenshot('browser-after-crash');
        await mark('browser-observed-crash');
        await marker('browser-recovery-ready');
        // Explicit reselect in the same page; automatic UI retry is not claimed.
        await evaluate('window.startPlayback()');
        await waitFor('document.querySelector("audio")?.readyState >= 2 && document.querySelector("audio").currentTime > 0.1');
        await evaluate('document.querySelector("audio").pause(); document.querySelector("audio").currentTime = 20');
        await waitFor('Math.abs(document.querySelector("audio").currentTime - 20) < 0.3 && !document.querySelector("audio").seeking');
        await evaluate('document.querySelector("audio").play()');
        await waitFor('document.querySelector("audio").currentTime > 20.1');
        assert.equal(await evaluate('window.pageIdentity'), identity);
        assert.deepEqual(failures, []);
        await verifyRange('/__recovered-audio');
        await screenshot('browser-recovered');
        await mark('browser-music-passed');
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

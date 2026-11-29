import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('player restores its playlist queue and seek position after a browser reload', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-media-resume-'));
    const audio = Buffer.alloc(44 + 8000 * 15, 128);
    audio.write('RIFF', 0);
    audio.writeUInt32LE(audio.length - 8, 4);
    audio.write('WAVEfmt ', 8);
    audio.writeUInt32LE(16, 16);
    audio.writeUInt16LE(1, 20);
    audio.writeUInt16LE(1, 22);
    audio.writeUInt32LE(8000, 24);
    audio.writeUInt32LE(8000, 28);
    audio.writeUInt16LE(1, 32);
    audio.writeUInt16LE(8, 34);
    audio.write('data', 36);
    audio.writeUInt32LE(audio.length - 44, 40);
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
                        const audio = URL.createObjectURL(new Blob([Uint8Array.from(atob('${audio.toString('base64')}'), char => char.charCodeAt(0))], { type: 'audio/wav' }));
                        const player = ref();
                        createApp({ render: () => h(MediaPlayback, { ref: player, account: 7, tracks: [tracks[0]], resumeTracks: tracks, playlistId: 12, copies: [], offline: false, remoteUrl: async () => audio, onResumed: id => { window.restoredPlaylist = id; } }) }).mount('#app');
                        window.startPlayback = () => player.value.play(2, tracks);
                        window.ready = true;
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
        server: { host: '127.0.0.1', port: 0 },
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
        const url = `http://127.0.0.1:${server.httpServer.address().port}/__resume`;
        await send('Page.navigate', { url }, sessionId);
        await waitFor('window.ready === true');
        await evaluate('window.startPlayback()');
        await waitFor('document.querySelector("audio")?.readyState >= 2');
        await evaluate('document.querySelector("audio").pause(); document.querySelector("audio").currentTime = 4.5');
        await waitFor('Math.abs(JSON.parse(localStorage.getItem("roxifile.media-resume.7")).position - 4.5) < 0.1');
        const saved = await evaluate('JSON.parse(localStorage.getItem("roxifile.media-resume.7"))');
        assert.deepEqual(saved.queue, [1, 2, 3]);
        assert.equal(saved.trackId, 2);
        assert.equal(saved.playlistId, 12);
        await send('Page.reload', {}, sessionId);
        await waitFor('window.ready === true && document.body.innerText.includes("Continue listening")');
        assert.equal(await evaluate('!!document.querySelector("audio")'), false);
        await evaluate('Array.from(document.querySelectorAll("button")).find(button => button.textContent.trim() === "Resume").click()');
        await waitFor('document.querySelector("audio")?.readyState >= 2 && document.querySelector("audio").currentTime >= 4.4');
        assert.equal(await evaluate('window.restoredPlaylist'), 12);
        assert.ok(await evaluate('document.querySelector("audio").currentTime < 7'));
        assert.deepEqual(await evaluate('JSON.parse(localStorage.getItem("roxifile.media-resume.7")).queue'), [1, 2, 3]);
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

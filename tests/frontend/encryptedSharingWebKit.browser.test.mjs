import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { randomBytes } from 'node:crypto';
import { mkdir, mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('WebKitGTK completes sharing proof, selective disclosure and independent protected copy', {
    skip: !process.env.WEBKIT_BIN,
    timeout: 120_000,
}, async () => {
    const { createServer } = await import('vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxi-webkit-'));
    const token = randomBytes(32).toString('hex');
    await mkdir(path.join(directory, 'profile'), { mode: 0o700 });
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        optimizeDeps: { noDiscovery: true },
        resolve: { alias: { '@': path.join(root, 'resources/js') } },
        server: { host: '127.0.0.1', port: 0, watch: null },
        logLevel: 'silent',
    });
    let resolveResult;
    const result = new Promise((resolve) => { resolveResult = resolve; });
    server.middlewares.stack.unshift({
        route: '',
        handle: async (req, res, next) => {
            if (req.url === '/__webkit_qa/' + token && req.method === 'GET') {
                res.setHeader('Content-Type', 'text/html');
                res.setHeader('Cache-Control', 'no-store');
                res.end('<!doctype html><meta charset="utf-8"><title>RoxiFile synthetic WebKit QA</title><script type="module">const endpoint = location.pathname; const report = async value => fetch(endpoint, {method: "POST", headers: {"Content-Type":"application/json"}, body: JSON.stringify(value)}); try { const fixture = await import("/tests/frontend/encryptedGrantBrowserFixture.mjs"); await report({result: await fixture.runGrantIntegrationBrowser()}); } catch (error) { await report({error: String(error)}); }</script>');
                return;
            }
            if (req.url !== '/__webkit_qa/' + token || req.method !== 'POST') return next();
            let body = '';
            for await (const chunk of req) {
                body += chunk;
                if (body.length > 4096) {
                    res.statusCode = 413;
                    res.end();
                    return;
                }
            }
            try {
                resolveResult(JSON.parse(body));
                res.end('OK');
            } catch {
                res.statusCode = 400;
                res.end();
            }
        },
    });
    let browser, timer, exit;
    try {
        await server.listen();
        const origin = 'http://127.0.0.1:' + server.httpServer.address().port;
        browser = spawn('dbus-run-session', ['--', process.env.WEBKIT_BIN,
            '--profile-dir=' + path.join(directory, 'profile'),
            '--enable-sandbox',
            origin + '/__webkit_qa/' + token,
        ], {
            env: {
                ...process.env,
                HOME: directory,
                WEBKIT_DISABLE_DMABUF_RENDERER: '1',
                XDG_CONFIG_HOME: path.join(directory, 'config'),
                XDG_DATA_HOME: path.join(directory, 'data'),
                XDG_CACHE_HOME: path.join(directory, 'cache'),
                NO_PROXY: '127.0.0.1',
                no_proxy: '127.0.0.1',
                HTTP_PROXY: '', HTTPS_PROXY: '', ALL_PROXY: '',
                http_proxy: '', https_proxy: '', all_proxy: '',
            },
            stdio: ['ignore', 'ignore', 'pipe'],
            detached: true,
        });
        let diagnostic = '';
        browser.stderr.on('data', chunk => {
            diagnostic = (diagnostic + chunk.toString()).slice(-4000);
        });
        exit = once(browser, 'exit');
        const outcome = await Promise.race([
            result,
            exit.then(([code, signal]) => { throw new Error('WebKit exited: ' + code + '/' + signal + ' ' + diagnostic); }),
            new Promise((_, reject) => {
                timer = setTimeout(() => reject(new Error('WebKit fixture timed out: ' + diagnostic)), 90_000);
            }),
        ]);
        assert.equal(outcome.error, undefined);
        assert.deepEqual(outcome.result, {
            created: true,
            opened: true,
            metadataHidden: true,
            uploadVerified: true,
            proofs: 4,
            staleDenied: true,
            saved: true,
        });
    } finally {
        clearTimeout(timer);
        if (browser && browser.exitCode === null && browser.signalCode === null) {
            process.kill(-browser.pid, 'SIGTERM');
            const force = setTimeout(() => { try { process.kill(-browser.pid, 'SIGKILL'); } catch {} }, 5000);
            try { await exit; } finally { clearTimeout(force); }
        }
        await server.close();
        await rm(directory, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
    }
});

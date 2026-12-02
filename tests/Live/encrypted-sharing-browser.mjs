import { createInterface } from 'node:readline';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { randomBytes } from 'node:crypto';
import path from 'node:path';
import { createServer } from 'vite';
import { qaBrowserBudget } from './qa-browser-budget.mjs';
import { secondSessionHandler } from './production-like-second-session.mjs';

const root = process.env.ROXI_SHARING_QA_ROOT;
if (
    !root ||
    root !== process.cwd() ||
    !/^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root)
)
    throw new Error('Isolated launcher required');
const lines = createInterface({ input: process.stdin, crlfDelay: Infinity })[
    Symbol.asyncIterator
]();
const send = (value) => process.stdout.write(JSON.stringify(value) + '\n');
const initial = JSON.parse((await lines.next()).value);
const token = randomBytes(32).toString('hex');
const config = { ...initial, token };
const page = initial.realServices ? '/__qa/' + token : '/__qa';
const server = await createServer({
    root,
    configFile: false,
    logLevel: 'silent',
    cacheDir: path.join(root, 'tmp/vite'),
    optimizeDeps: { noDiscovery: true },
    resolve: { alias: { '@': path.join(root, 'resources/js') } },
    server: {
        host: '127.0.0.1', port: 0, watch: null,
        ...(initial.realServices ? { fs: { deny: ['.env', '.env.*', '*.{crt,pem}', '**/.git/**', '**/pg-data/**', '**/pg-socket/**', '**/storage/**', root + '/home/**', root + '/tmp/**', '**/ready.*', '**/redis.sock', '**/pending.json'] } } : {}),
        proxy: initial.realServices ? Object.fromEntries(
            ['/login','/logout','/user/confirm-password','/telegram','/settings','/files','/encrypted-grants','/file-operations','/broadcasting','/build','/dashboard','/up']
                .map(prefix => [prefix, {target: initial.httpOrigin, changeOrigin: false}]),
        ) : {},
    },
});
const secondSession = initial.grantRace ? secondSessionHandler(initial, token) : null;
let busy = false;
server.middlewares.stack.unshift({
    route: '',
    handle: async (req, res, next) => {
        if (req.url === page) {
            res.setHeader('Content-Type', 'text/html');
            res.setHeader('Cache-Control', 'no-store');
            res.end(
                '<!doctype html><html><body><script>window.qaConfig=' +
                    JSON.stringify(config) +
                    '</script><script type="module" src="/tests/Live/encrypted-sharing-client.mjs"></script></body></html>',
            );
            return;
        }
        if (secondSession && ['/__qa_second_challenge', '/__qa_second_download'].includes(req.url)) return secondSession(req, res);
        if (req.url !== '/__qa_rpc') return next();
        if (initial.realServices) { res.statusCode = 404; res.end(); return; }
        if (
            busy ||
            req.method !== 'POST' ||
            req.headers['x-qa-token'] !== token
        ) {
            res.statusCode = 403;
            res.end();
            return;
        }
        busy = true;
        try {
            let body = '';
            for await (const chunk of req) {
                body += chunk;
                if (body.length > 6 * 1024 * 1024)
                    throw new Error('Oversized fixture');
            }
            send(JSON.parse(body));
            const reply = JSON.parse((await lines.next()).value);
            res.statusCode = reply.status;
            res.setHeader('Content-Type', reply.contentType);
            res.setHeader('Cache-Control', 'no-store');
            res.end(Buffer.from(reply.body, 'base64'));
        } catch {
            res.statusCode = 500;
            res.end();
        } finally {
            busy = false;
        }
    },
});

let chrome, socket;
try {
    await server.listen();
    const origin = 'http://127.0.0.1:' + server.httpServer.address().port;
    chrome = spawn(
        process.env.CHROME_BIN,
        [
            '--headless',
            '--no-sandbox',
            '--disable-gpu',
            '--disable-background-networking',
            '--disable-sync',
            '--no-first-run',
            '--remote-debugging-port=0',
            '--user-data-dir=' + path.join(root, 'tmp/chromium'),
            'about:blank',
        ],
        { stdio: ['ignore', 'ignore', 'pipe'] },
    );
    const endpoint = await new Promise((resolve, reject) => {
        let output = '';
        chrome.once('error', reject);
        chrome.once('exit', () => reject(new Error('Chromium exited')));
        chrome.stderr.on('data', (chunk) => {
            output += chunk;
            const match = output.match(/DevTools listening on (ws:\/\/[^\s]+)/);
            if (match) resolve(match[1]);
        });
    });
    socket = new WebSocket(endpoint);
    await once(socket, 'open');
    let seq = 0;
    const pending = new Map();
    socket.addEventListener('message', (event) => {
        const message = JSON.parse(event.data),
            resolve = pending.get(message.id);
        if (resolve) {
            pending.delete(message.id);
            resolve(message);
        }
    });
    async function cdp(method, params = {}, sessionId) {
        const id = ++seq;
        const result = await new Promise((resolve, reject) => {
            const timeout = setTimeout(() => {
                pending.delete(id);
                reject(new Error('Browser command timed out'));
            }, 15000);
            pending.set(id, (message) => {
                clearTimeout(timeout);
                resolve(message);
            });
            socket.send(JSON.stringify({ id, method, params, sessionId }));
        });
        if (result.error) throw new Error('Browser command failed: ' + method);
        return result.result;
    }
    const { targetId } = await cdp('Target.createTarget', {
        url: 'about:blank',
    });
    const { sessionId } = await cdp('Target.attachToTarget', {
        targetId,
        flatten: true,
    });
    let cspVerified = false;
    if (initial.grantRace) {
        // Load the real built Laravel/Inertia entry document, not the QA page.
        // CSP must permit the trusted bundle and deny non-nonced inline code.
        await cdp('Page.navigate', { url: initial.httpOrigin + '/login' }, sessionId);
        const until = performance.now() + 20000;
        while (performance.now() < until) {
            const ready = await cdp('Runtime.evaluate', {
                expression: "document.querySelector('[data-test=login-button]') !== null",
                returnByValue: true,
            }, sessionId);
            if (ready.result.value === true) break;
            await new Promise(resolve => setTimeout(resolve, 100));
        }
        const probe = await cdp('Runtime.evaluate', {
            expression: `(async () => {
                const script = document.getElementById('qa-untrusted-script');
                const button = document.getElementById('qa-untrusted-handler');
                if (!document.querySelector('[data-test=login-button]') || !script || !button) return null;
                if (script.textContent !== 'window.__qaInlineExecuted=true;' ||
                    button.getAttribute('onclick') !== 'window.__qaHandlerExecuted=true') return null;
                button.click();
                await new Promise(resolve => setTimeout(resolve, 100));
                return { inlineExecuted: window.__qaInlineExecuted === true, handlerExecuted: window.__qaHandlerExecuted === true };
            })()`,
            awaitPromise: true, returnByValue: true,
        }, sessionId);
        const report = probe.result.value;
        if (!report || report.inlineExecuted || report.handlerExecuted) {
            throw new Error('Built app CSP enforcement probe failed: ' + JSON.stringify(report));
        }
        cspVerified = true;
    }
    await cdp('Page.navigate', { url: origin + page }, sessionId);
    let result;
    const deadline = performance.now() + qaBrowserBudget(initial.live, initial.plaintextSize).browserMs;
    while (performance.now() < deadline) {
        const value = await cdp(
            'Runtime.evaluate',
            { expression: 'window.qaResult', returnByValue: true },
            sessionId,
        );
        if (value.result.value) {
            result = value.result.value;
            break;
        }
        await new Promise((resolve) => setTimeout(resolve, 200));
    }
    send({
        type: 'done',
        ...(initial.grantRace ? { cspVerified } : {}),
        ...(result ?? { passed: false, error: 'Browser QA timed out' }),
    });
} catch (error) {
    send({
        type: 'done',
        passed: false,
        error: error instanceof Error ? error.message : 'Harness failed',
    });
} finally {
    socket?.close();
    if (chrome && chrome.exitCode === null && chrome.signalCode === null) {
        chrome.kill();
        await once(chrome, 'exit');
    }
    await server.close();
    lines.return?.();
    process.stdin.destroy();
}

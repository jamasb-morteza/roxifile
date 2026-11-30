import test from 'node:test';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test(
    'Firefox supports OPFS snapshots and rejects unavailable local storage without silently falling back',
    {
        skip: !process.env.FIREFOX_BIN,
        timeout: 240000,
    },
    async () => {
        const { createServer } = await import('vite');
        const root = path.resolve(import.meta.dirname, '../..');
        const directory = await mkdtemp(
            path.join(tmpdir(), 'roxifile-firefox-'),
        );
        const server = await createServer({
            configFile: false,
            root,
            cacheDir: path.join(directory, 'vite'),
            optimizeDeps: { noDiscovery: true },
            resolve: { alias: { '@': path.join(root, 'resources/js') } },
            server: { host: '127.0.0.1', port: 0, watch: null },
        });
        server.middlewares.stack.unshift({
            route: '',
            handle: async (req, res, next) => {
                if (req.url !== '/__offline_firefox') return next();
                res.setHeader('Content-Type', 'text/html');
                res.end(
                    await server.transformIndexHtml(
                        req.url,
                        '<!doctype html><html><body>Firefox offline test</body></html>',
                    ),
                );
            },
        });
        let firefox, socket, closeBrowser;
        async function start() {
            firefox = spawn(
                process.env.FIREFOX_BIN,
                [
                    '--headless',
                    '--no-remote',
                    '--profile',
                    directory,
                    '--remote-debugging-port',
                    '0',
                    'about:blank',
                ],
                { stdio: ['ignore', 'pipe', 'pipe'] },
            );
            const endpoint = await new Promise((resolve, reject) => {
                let output = '';
                const timer = setTimeout(
                    () =>
                        reject(
                            new Error(
                                'Firefox BiDi startup timed out: ' + output,
                            ),
                        ),
                    20000,
                );
                const read = (chunk) => {
                    output += chunk;
                    const match = output.match(
                        /WebDriver BiDi listening on (ws:\/\/[^\s]+)/,
                    );
                    if (match) {
                        clearTimeout(timer);
                        resolve(match[1] + '/session');
                    }
                };
                firefox.stdout.on('data', read);
                firefox.stderr.on('data', read);
                firefox.once('error', (error) => {
                    clearTimeout(timer);
                    reject(error);
                });
                firefox.once('exit', () => {
                    clearTimeout(timer);
                    reject(new Error(output));
                });
            });
            socket = new WebSocket(endpoint);
            await once(socket, 'open');
            let sequence = 0;
            const pending = new Map();
            socket.addEventListener('message', (event) => {
                const response = JSON.parse(event.data);
                const callback = pending.get(response.id);
                if (!callback) return;
                pending.delete(response.id);
                callback(response);
            });
            socket.addEventListener('close', () => {
                for (const callback of pending.values())
                    callback({
                        type: 'error',
                        error: 'Disconnected',
                        message: 'Firefox closed',
                    });
                pending.clear();
            });
            function send(method, params = {}) {
                return new Promise((resolve, reject) => {
                    const id = ++sequence;
                    const timer = setTimeout(() => {
                        pending.delete(id);
                        reject(new Error('BiDi timeout: ' + method));
                    }, 120000);
                    pending.set(id, (response) => {
                        clearTimeout(timer);
                        if (response.type === 'error')
                            reject(
                                new Error(
                                    response.error + ': ' + response.message,
                                ),
                            );
                        else resolve(response.result);
                    });
                    socket.send(JSON.stringify({ id, method, params }));
                });
            }
            await send('session.new', { capabilities: {} });
            const { context } = await send('browsingContext.create', {
                type: 'tab',
            });
            await send('browsingContext.navigate', {
                context,
                url:
                    'http://127.0.0.1:' +
                    server.httpServer.address().port +
                    '/__offline_firefox',
                wait: 'complete',
            });
            const evaluate = async (expression) => {
                const response = await send('script.evaluate', {
                    expression,
                    target: { context },
                    awaitPromise: true,
                });
                assert.equal(
                    response.type,
                    'success',
                    JSON.stringify(response),
                );
                return JSON.parse(response.result.value);
            };
            closeBrowser = () => send('browser.close');
            return { send, evaluate };
        }
        async function stop() {
            if (
                firefox &&
                firefox.exitCode === null &&
                firefox.signalCode === null
            ) {
                const exited = once(firefox, 'exit');
                // Ask the browser to shut down cleanly so its profile is flushed.
                // BiDi may close the socket before acknowledging browser.close.
                void closeBrowser?.().catch(() => {});
                const terminate = setTimeout(
                    () => firefox?.kill('SIGTERM'),
                    8000,
                );
                const kill = setTimeout(() => firefox?.kill('SIGKILL'), 12000);
                try {
                    await exited;
                } finally {
                    clearTimeout(terminate);
                    clearTimeout(kill);
                }
            }
            socket?.close();
            socket = undefined;
            firefox = undefined;
            closeBrowser = undefined;
        }
        try {
            await server.listen();
            const browser = await start();
            const sharing = await browser.evaluate(
                "(async()=>{const fixture=await import('/tests/frontend/encryptedGrantBrowserFixture.mjs');return JSON.stringify(await fixture.runGrantIntegrationBrowser());})()",
            );
            assert.deepEqual(sharing, {
                created: true,
                opened: true,
                metadataHidden: true,
                uploadVerified: true,
                proofs: 4,
                staleDenied: true,
                saved: true,
            });

            const hash = createHash('sha256');
            for (let i = 0; i < 33; i++)
                hash.update(Buffer.alloc(1024 * 1024, 97));
            const expected = hash.update(Buffer.from([255])).digest('hex');
            const large = await browser.evaluate(
                `(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');return JSON.stringify(await b.verifyLargeOfflineChecksum('${expected}'));})()`,
            );
            console.log('OFFLINE_SHA256 Firefox ' + JSON.stringify(large));
            assert.equal(large.maxSlice, 1024 * 1024);
            if (process.env.OFFLINE_BENCHMARK === '1') {
                const benchmark = await browser.evaluate(
                    "(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');return JSON.stringify(await b.benchmarkOfflineCatalog());})()",
                );
                console.log(
                    'OFFLINE_BENCHMARK Firefox ' + JSON.stringify(benchmark),
                );
                assert.deepEqual(
                    benchmark.map((row) => row.count),
                    [1000, 10000, 50000],
                );
            }

            const result = await browser.evaluate(`(async()=>{
            const w=await import('/resources/js/lib/browserDownloads.ts');
            const local=await import('/resources/js/lib/localFilesystemStorage.ts');
            w.setBrowserAccount(7);
            const snapshot={id:1,name:'hello.txt',mime_type:'text/plain',size:5,directory_path:'',description:null,tags:[]};
            const signal=new AbortController().signal;
            const supported=w.browserStorageAvailable();
            if(!supported) return JSON.stringify({supported,secure:isSecureContext,opfs:typeof navigator.storage.getDirectory,writable:typeof globalThis.FileSystemFileHandle?.prototype.createWritable});
            await w.saveBrowserCopy(7,snapshot,new Response('hello'),signal,()=>{});
            const controller=new AbortController();
            let cancelled=false;
            try {await w.saveBrowserCopy(7,snapshot,new Response('world'),controller.signal,()=>controller.abort());}catch(error){cancelled=error.name==='AbortError';}
            const localStatus=await local.localFilesystemStorage.status(7);
            localStorage.setItem('roxifile.offline-driver.7','local');
            let blocked=false;
            try {await w.saveBrowserCopy(7,{...snapshot,id:2},new Response('world'),signal,()=>{});}catch{blocked=true;}
            localStorage.setItem('roxifile.offline-driver.7','opfs');
            return JSON.stringify({supported,localStatus,cancelled,blocked,text:await(await w.readBrowserCopy(7,1)).text(),count:(await w.listBrowserCopies(7)).length});
        })()`);
            assert.deepEqual(result, {
                supported: true,
                localStatus: 'unsupported',
                cancelled: true,
                blocked: true,
                text: 'hello',
                count: 1,
            });
            // Restart the actual Firefox process, not just the page.
            await stop();
            const restarted = await start();
            assert.deepEqual(
                await restarted.evaluate(`(async()=>{
            const w=await import('/resources/js/lib/browserDownloads.ts');
            const text=await(await w.readBrowserCopy(7,1)).text();
            const rows=await w.listBrowserCopies(7);
            await w.logoutBrowserCopies(7);
            return JSON.stringify({text,driver:rows[0].storage_driver,account:w.browserAccount()});
        })()`),
                { text: 'hello', driver: 'opfs', account: null },
            );
        } finally {
            await stop();
            await server.close();
            await rm(directory, {
                recursive: true,
                force: true,
                maxRetries: 10,
                retryDelay: 100,
            });
        }
    },
);

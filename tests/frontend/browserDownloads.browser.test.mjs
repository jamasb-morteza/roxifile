import test from 'node:test';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, rm, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { once } from 'node:events';
void test(
    'browser snapshots survive restart offline and preserve complete copies through failures',
    {
        skip: !process.env.CHROME_BIN,
        timeout:
            process.env.OFFLINE_FULL_SCAN_BENCHMARK === '1' ? 900000 : 240000,
    },
    async () => {
        const { createServer } = await import('vite');
        const root = path.resolve(import.meta.dirname, '../..');
        const directory = await mkdtemp(
            path.join(tmpdir(), 'roxifile-offline-test-'),
        );
        const server = await createServer({
            configFile: false,
            root,
            cacheDir: path.join(directory, 'vite-cache'),
            optimizeDeps: { noDiscovery: true },
            resolve: { alias: { '@': path.join(root, 'resources/js') } },
            server: { host: '127.0.0.1', port: 0, watch: null },
        });
        let missingOriginal = false;
        let preparedBytes = 'hello';
        let preparationPolls = 0;
        const recoveryAnchors = new Map();
        const audio = Buffer.alloc(16_044, 128);
        audio.write('RIFF', 0);
        audio.writeUInt32LE(16_036, 4);
        audio.write('WAVEfmt ', 8);
        audio.writeUInt32LE(16, 16);
        audio.writeUInt16LE(1, 20);
        audio.writeUInt16LE(1, 22);
        audio.writeUInt32LE(8_000, 24);
        audio.writeUInt32LE(8_000, 28);
        audio.writeUInt16LE(1, 32);
        audio.writeUInt16LE(8, 34);
        audio.write('data', 36);
        audio.writeUInt32LE(16_000, 40);
        server.middlewares.stack.unshift({
            route: '',
            handle: async (req, res, next) => {
                if (
                    req.url.startsWith('/build/') ||
                    req.url === '/browser-downloads-sw.js'
                ) {
                    try {
                        const target =
                            req.url.startsWith('/build/') &&
                            process.env.BROWSER_BUILD_DIR
                                ? path.join(
                                      process.env.BROWSER_BUILD_DIR,
                                      new URL(
                                          req.url,
                                          'http://localhost',
                                      ).pathname.slice('/build/'.length),
                                  )
                                : path.join(
                                      root,
                                      'public',
                                      new URL(req.url, 'http://localhost')
                                          .pathname,
                                  );
                        const type = target.endsWith('.html')
                            ? 'text/html'
                            : target.endsWith('.js')
                              ? 'text/javascript'
                              : target.endsWith('.css')
                                ? 'text/css'
                                : 'application/octet-stream';
                        res.setHeader('Content-Type', type);
                        res.end(await readFile(target));
                    } catch {
                        res.statusCode = 404;
                        res.end();
                    }
                    return;
                }

                if (req.url === '/offline/scope') {
                    res.setHeader('Content-Type', 'application/json');
                    res.end(
                        JSON.stringify({
                            instance: 'a'.repeat(64),
                            account: 'b'.repeat(64),
                        }),
                    );
                    return;
                }
                if (req.url.startsWith('/offline/recovery-anchor/')) {
                    if (
                        req.headers['x-roxifile-offline-scope'] !==
                        'b'.repeat(64)
                    ) {
                        res.statusCode = 409;
                        res.end();
                        return;
                    }
                    const id = req.url.split('/').at(-1);
                    const current = recoveryAnchors.get(id) ?? {
                        digest: null,
                        revoked: false,
                    };
                    res.setHeader('Content-Type', 'application/json');
                    if (req.method === 'GET') {
                        res.end(JSON.stringify(current));
                        return;
                    }
                    const chunks = [];
                    for await (const chunk of req) chunks.push(chunk);
                    const { expected, digest, revoke } = JSON.parse(
                        Buffer.concat(chunks).toString(),
                    );
                    if (
                        current.digest !== digest ||
                        current.revoked !== revoke
                    ) {
                        if (current.revoked || current.digest !== expected) {
                            res.statusCode = 409;
                            res.end();
                            return;
                        }
                        recoveryAnchors.set(id, { digest, revoked: revoke });
                    }
                    res.end(JSON.stringify(recoveryAnchors.get(id)));
                    return;
                }
                if (req.url.startsWith('/files?')) {
                    const file = Number(
                        new URL(req.url, 'http://localhost').searchParams.get(
                            'file',
                        ),
                    );
                    const isAudio = file === 4 || file === 6;
                    res.statusCode = missingOriginal || file === 99 ? 404 : 200;
                    res.setHeader('Content-Type', 'application/json');
                    res.end(
                        JSON.stringify({
                            selected_file: {
                                id: file,
                                name: isAudio ? 'saved.wav' : 'saved.txt',
                                mime_type: isAudio ? 'audio/wav' : 'text/plain',
                                size: isAudio ? audio.length : 5,
                                directory_path: 'Saved',
                                description: null,
                                tags: [],
                                encryption_header: null,
                                metadata_protected: false,
                            },
                        }),
                    );
                    return;
                }
                // The fixture exercises the explicitly unsupported streaming
                // response, which permits the prepared-download fallback.
                if (/^\/files\/(1|4|6)\/stream-download$/.test(req.url)) {
                    res.statusCode = 501;
                    res.end();
                    return;
                }
                if (/^\/files\/(1|4|6)\/prepare-download$/.test(req.url)) {
                    res.setHeader('Content-Type', 'application/json');
                    res.end(
                        JSON.stringify({
                            operation_id: 88,
                            status: req.url.startsWith('/files/1/')
                                ? 'pending'
                                : 'completed',
                        }),
                    );
                    return;
                }
                if (req.url.startsWith('/file-operations?')) {
                    const query = new URL(req.url, 'http://localhost')
                        .searchParams;
                    const ids = [...query.entries()]
                        .filter(
                            ([key]) => key.startsWith('ids[') || key === 'ids',
                        )
                        .map(([, value]) => value);
                    if (!ids.includes('88')) {
                        res.statusCode = 422;
                        res.end('{}');
                        return;
                    }
                    preparationPolls++;
                    res.setHeader('Content-Type', 'application/json');
                    res.end(
                        JSON.stringify({
                            operations: [
                                {
                                    operation_id: 88,
                                    status:
                                        preparationPolls === 1
                                            ? 'downloading'
                                            : 'completed',
                                },
                            ],
                        }),
                    );
                    return;
                }
                if (/^\/files\/(1|4|6)\/download[?]/.test(req.url)) {
                    res.setHeader('Content-Type', 'application/octet-stream');
                    res.setHeader('Cache-Control', 'private, no-store');
                    res.end(
                        req.url.startsWith('/files/1/') ? preparedBytes : audio,
                    );
                    return;
                }
                if (req.url !== '/__browser_test') return next();
                res.setHeader('Content-Type', 'text/html');
                res.end(
                    await server.transformIndexHtml(
                        req.url,
                        `<html><body><script type="module">
window.workflow=await import('/resources/js/lib/browserDownloads.ts');
window.transfer=await import('/resources/js/lib/browserDownloadTransfer.ts');
window.workflow.setBrowserAccount(7);
window.snapshot={id:1,name:'saved.txt',mime_type:'text/plain',size:5,directory_path:'Saved',description:null,tags:[]};
window.ready=true;
</script></body></html>`,
                    ),
                );
            },
        });
        let chrome;
        let socket;
        try {
            await server.listen();
            const origin = `http://127.0.0.1:${server.httpServer.address().port}`;
            chrome = spawn(
                process.env.CHROME_BIN,
                [
                    '--no-sandbox',
                    '--headless',
                    '--disable-gpu',
                    '--autoplay-policy=no-user-gesture-required',
                    '--remote-debugging-port=0',
                    `--user-data-dir=${path.join(directory, 'profile')}`,
                    'about:blank',
                ],
                { stdio: ['ignore', 'ignore', 'pipe'] },
            );
            const endpoint = await new Promise((resolve, reject) => {
                let output = '';
                chrome.once('error', reject);
                chrome.once('exit', () =>
                    reject(new Error(`Browser exited: ${output}`)),
                );
                chrome.stderr.on('data', (chunk) => {
                    output += chunk;
                    const match = output.match(
                        /DevTools listening on (ws:\/\/[^\s]+)/,
                    );
                    if (match) resolve(match[1]);
                });
            });
            socket = new WebSocket(endpoint);
            await once(socket, 'open');
            let sequence = 0;
            const pending = new Map();
            socket.addEventListener('message', (event) => {
                const response = JSON.parse(event.data);
                if (response.method === 'Runtime.exceptionThrown')
                    process.stderr.write(
                        JSON.stringify(response.params) + '\n',
                    );
                const callback = pending.get(response.id);
                if (callback) {
                    pending.delete(response.id);
                    if (response.error)
                        callback.reject(new Error(response.error.message));
                    else callback.resolve(response.result);
                }
            });
            function send(method, params = {}, sessionId) {
                const id = ++sequence;
                return new Promise((resolve, reject) => {
                    const timeout = setTimeout(
                        () => {
                            pending.delete(id);
                            reject(new Error(`CDP timeout: ${method}`));
                        },
                        process.env.OFFLINE_FULL_SCAN_BENCHMARK === '1'
                            ? 300000
                            : 120000,
                    );
                    pending.set(id, {
                        resolve: (value) => {
                            clearTimeout(timeout);
                            resolve(value);
                        },
                        reject: (error) => {
                            clearTimeout(timeout);
                            reject(error);
                        },
                    });
                    socket.send(
                        JSON.stringify({ id, method, params, sessionId }),
                    );
                });
            }
            const { targetId } = await send('Target.createTarget', {
                url: 'about:blank',
            });
            const { sessionId } = await send('Target.attachToTarget', {
                targetId,
                flatten: true,
            });
            await send('Runtime.enable', {}, sessionId);
            async function evaluate(expression) {
                const response = await send(
                    'Runtime.evaluate',
                    { expression, awaitPromise: true, returnByValue: true },
                    sessionId,
                );
                assert.equal(
                    response.exceptionDetails,
                    undefined,
                    JSON.stringify(response.exceptionDetails),
                );
                return response.result.value;
            }
            async function waitFor(expression) {
                for (let attempt = 0; attempt < 200; attempt++) {
                    if (await evaluate(expression)) return;
                    await new Promise((resolve) => setTimeout(resolve, 30));
                }
                assert.fail(
                    `Timed out: ${expression}; ${await evaluate('document.body.innerText')}`,
                );
            }
            async function open() {
                await send(
                    'Page.navigate',
                    { url: `${origin}/__browser_test` },
                    sessionId,
                );
                await waitFor('window.ready === true');
            }
            await open();
            // Seed the exact v1 catalog and OPFS layout before any v3 access.
            await evaluate(`(async()=>{
                const root=await navigator.storage.getDirectory();
                const folder=await (await root.getDirectoryHandle('roxifile-browser-copies',{create:true})).getDirectoryHandle('7',{create:true});
                const writer=await (await folder.getFileHandle('legacy-copy',{create:true})).createWritable();
                await writer.write('hello');await writer.close();
                const db=await new Promise((resolve,reject)=>{
                    const request=indexedDB.open('roxifile-browser-downloads',1);
                    request.onupgradeneeded=()=>request.result.createObjectStore('copies',{keyPath:['account','id']});
                    request.onsuccess=()=>resolve(request.result);
                    request.onerror=()=>reject(request.error);
                });
                await new Promise((resolve,reject)=>{
                    const tx=db.transaction('copies','readwrite');
                    tx.objectStore('copies').put({...workflow.sanitizeBrowserSnapshot({...snapshot,id:99}),account:7,path:'legacy-copy',saved_at:'2026-10-30T00:00:00.000Z',original_missing:true});
                    tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);
                });
                db.close();
            })()`);
            const legacy = await evaluate(`(async()=>{
                const row=(await workflow.listBrowserCopies(7)).find(row=>row.id===99);
                return {row,text:await (await workflow.readBrowserCopy(7,99)).text()};
            })()`);
            assert.equal(legacy.row.storage_driver, 'opfs');
            assert.equal(legacy.row.path, 'legacy-copy');
            assert.equal(legacy.row.saved_at, '2026-10-30T00:00:00.000Z');
            assert.equal(legacy.row.original_missing, true);
            assert.equal(legacy.row.available, true);
            assert.equal(legacy.text, 'hello');
            await evaluate('workflow.removeBrowserCopy(7,99)');
            // Exercise the deployed v2 schema separately before the mixed-driver tests.
            const upgradedV2 = await evaluate(`(async()=>{
                await new Promise((resolve,reject)=>{
                    const request=indexedDB.deleteDatabase('roxifile-browser-downloads');
                    request.onsuccess=resolve;request.onerror=()=>reject(request.error);
                    request.onblocked=()=>reject(new Error('Catalog remained open'));
                });
                const root=await navigator.storage.getDirectory();
                const folder=await (await root.getDirectoryHandle('roxifile-browser-copies',{create:true})).getDirectoryHandle('7',{create:true});
                const writer=await (await folder.getFileHandle('v2-copy',{create:true})).createWritable();
                await writer.write('hello');await writer.close();
                const db=await new Promise((resolve,reject)=>{
                    const request=indexedDB.open('roxifile-browser-downloads',2);
                    request.onupgradeneeded=()=>request.result.createObjectStore('copies',{keyPath:['account','id']});
                    request.onsuccess=()=>resolve(request.result);
                    request.onerror=()=>reject(request.error);
                });
                await new Promise((resolve,reject)=>{
                    const tx=db.transaction('copies','readwrite');
                    tx.objectStore('copies').put({...workflow.sanitizeBrowserSnapshot({...snapshot,id:98}),account:7,path:'v2-copy',saved_at:'2026-10-30T00:00:00.000Z',original_missing:false,storage_driver:'opfs'});
                    tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);
                });
                db.close();
                const row=(await workflow.listBrowserCopies(7)).find(row=>row.id===98);
                return {row,text:await (await workflow.readBrowserCopy(7,98)).text()};
            })()`);
            assert.equal(upgradedV2.row.path, 'v2-copy');
            assert.equal(upgradedV2.row.storage_driver, 'opfs');
            assert.equal(upgradedV2.text, 'hello');
            await evaluate('workflow.removeBrowserCopy(7,98)');
            const hash = createHash('sha256');
            for (let i = 0; i < 33; i++)
                hash.update(Buffer.alloc(1024 * 1024, 97));
            const expected = hash.update(Buffer.from([255])).digest('hex');
            const large = await evaluate(
                `(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');return b.verifyLargeOfflineChecksum('${expected}');})()`,
            );
            console.log('OFFLINE_SHA256 Chromium ' + JSON.stringify(large));
            assert.equal(large.maxSlice, 1024 * 1024);
            if (process.env.OFFLINE_BENCHMARK === '1') {
                const benchmark = await evaluate(
                    "(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');return b.benchmarkOfflineCatalog();})()",
                );
                console.log(
                    'OFFLINE_BENCHMARK Chromium ' + JSON.stringify(benchmark),
                );
                assert.deepEqual(
                    benchmark.map((row) => row.count),
                    [1000, 10000, 50000],
                );
            }
            if (process.env.OFFLINE_FULL_SCAN_BENCHMARK === '1') {
                try {
                    for (const count of [1000, 10000, 50000]) {
                        const result = await evaluate(
                            `(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');return b.benchmarkFullOfflineScan(${count});})()`,
                        );
                        console.log(
                            'OFFLINE_FULL_SCAN Chromium ' +
                                JSON.stringify(result),
                        );
                        assert.equal(result.verified, count);
                    }
                } finally {
                    await evaluate(
                        "(async()=>{const b=await import('/tests/frontend/offlineCatalogBenchmark.mjs');await b.clearFullOfflineScan();})()",
                    );
                }
            }
            await evaluate('workflow.setBrowserAccount(7)');

            // Exercise native handle structured cloning and the local driver with
            // an OPFS-backed picker double. A real OS picker still needs manual QA.
            const local = await evaluate(`(async()=>{
                const {localFilesystemStorage: local}=await import('/resources/js/lib/localFilesystemStorage.ts');
                const root=await (await navigator.storage.getDirectory()).getDirectoryHandle('local-driver-test',{create:true});
                const picker=Object.getOwnPropertyDescriptor(window,'showDirectoryPicker');
                Object.defineProperty(window,'showDirectoryPicker',{configurable:true,value:async()=>root});
                try {
                    const status=await local.select(7);
                    const path=crypto.randomUUID();
                    const folder=await local.driver.open(7);
                    await folder.write(path,{stream:new Blob(['opaque']).stream(),size:6,signal:new AbortController().signal,progress:()=>{}});
                    const {createLocalFilesystemStorage}=await import('/resources/js/lib/localFilesystemStorage.ts');
                    const restored=createLocalFilesystemStorage();
                    const reopened=await restored.driver.open(7);
                    const text=await (await reopened.read(path)).text();
                    await restored.driver.clear(7);
                    const settings=await import('/resources/js/lib/offlineStorageSettings.ts');
                    const signal=new AbortController().signal;
                    await workflow.saveBrowserCopy(7,{...snapshot,id:97},new Response('hello'),signal,()=>{});
                    settings.setPreferredOfflineDriver(7,'local','ready');
                    await workflow.saveBrowserCopy(7,{...snapshot,id:97},new Response('world'),signal,()=>{});
                    const rows=(await workflow.listBrowserCopies(7)).filter(row=>row.id===97);
                    const preferred=await (await workflow.readBrowserCopy(7,97)).text();
                    const opfs=await (await workflow.readBrowserCopy(7,97,rows.find(row=>row.storage_driver==='opfs'))).text();
                    Object.defineProperty(window,'showDirectoryPicker',{configurable:true,value:undefined});
                    const fallback=await (await workflow.readBrowserCopy(7,97)).text();
                    let blocked=false;
                    try {await workflow.saveBrowserCopy(7,{...snapshot,id:97},new Response('other'),signal,()=>{});} catch {blocked=true;}
                    Object.defineProperty(window,'showDirectoryPicker',{configurable:true,value:async()=>root});
                    const permission=Object.getOwnPropertyDescriptor(FileSystemHandle.prototype,'queryPermission');
                    Object.defineProperty(FileSystemHandle.prototype,'queryPermission',{configurable:true,value:async()=> 'denied'});
                    let denied;
                    try {
                        denied=await local.status(7)==='permission-denied' && await (await workflow.readBrowserCopy(7,97)).text()==='hello';
                        try{await workflow.saveBrowserCopy(7,{...snapshot,id:97},new Response('other'),signal,()=>{});denied=false;}catch{}
                    } finally {
                        if(permission)Object.defineProperty(FileSystemHandle.prototype,'queryPermission',permission);
                        else delete FileSystemHandle.prototype.queryPermission;
                    }
                    settings.setPreferredOfflineDriver(7,'opfs','ready');
                    await workflow.removeBrowserCopy(7,97);
                    // Migration uses only saved bytes and native catalog transactions.
                    await workflow.saveBrowserCopy(7,{...snapshot,id:96},new Response('hello'),signal,()=>{});
                    const migrated=await workflow.migrateOfflineCopies(7,'opfs',signal,()=>{});
                    const resumed=await workflow.migrateOfflineCopies(7,'opfs',signal,()=>{});
                    const both=(await workflow.listBrowserCopies(7)).filter(row=>row.id===96).length;
                    const removed=await workflow.removeVerifiedMigrationSources(7,'opfs',true,signal,()=>{});
                    const reversed=await workflow.migrateOfflineCopies(7,'local',signal,()=>{});
                    const removedLocal=await workflow.removeVerifiedMigrationSources(7,'local',true,signal,()=>{});
                    const migratedText=await (await workflow.readBrowserCopy(7,96)).text();
                    await workflow.removeBrowserCopy(7,96);
                    settings.setPreferredOfflineDriver(7,'local','ready');
                    await workflow.saveBrowserCopy(7,{...snapshot,id:95},new Response('hello'),signal,()=>{});
                    const code=await local.prepareRecoveryCode(7);
                    window.localRecoveryCode=code;
                    await workflow.enableOfflineRecovery(7,code);
                    for (const name of ['roxifile-browser-downloads','roxifile-local-filesystem']) {
                        await new Promise((resolve,reject)=>{
                            const request=indexedDB.deleteDatabase(name);
                            request.onsuccess=resolve;request.onerror=()=>reject(request.error);
                            request.onblocked=()=>reject(new Error('Recovery database remained open'));
                        });
                    }
                    const recovered=await workflow.recoverOfflineCatalog(7,code);
                    const recoveredText=await (await workflow.readBrowserCopy(7,95)).text();
                    await workflow.removeBrowserCopy(7,95);
                    settings.setPreferredOfflineDriver(7,'opfs','ready');
                    return {status,text,remaining:await Array.fromAsync(reopened.list()),count:rows.length,preferred,opfs,fallback,blocked,denied,
                        migration:{copied:migrated.copied,verified:resumed.verified,both,removed:removed.removed,reversed:reversed.copied,removedLocal:removedLocal.removed,text:migratedText},recovery:{...recovered,text:recoveredText}};
                } finally {
                    if(picker)Object.defineProperty(window,'showDirectoryPicker',picker);
                    else delete window.showDirectoryPicker;
                }
            })()`);
            assert.deepEqual(local, {
                status: 'ready',
                text: 'opaque',
                remaining: [],
                count: 2,
                preferred: 'world',
                opfs: 'hello',
                fallback: 'hello',
                blocked: true,
                denied: true,
                migration: {
                    copied: 1,
                    verified: 1,
                    both: 2,
                    removed: 1,
                    reversed: 1,
                    removedLocal: 1,
                    text: 'hello',
                },
                recovery: { restored: 1, skipped: 0, text: 'hello' },
            });
            await evaluate('workflow.installOfflineShell()');
            const saved = await evaluate(
                `(async()=>{Object.defineProperty(navigator.storage,'persist',{configurable:true,value:async()=>false});const result=await transfer.downloadToBrowser(7,1,new AbortController().signal,()=>{});return {text:await (await workflow.readBrowserCopy(7,1)).text(),rows:await workflow.listBrowserCopies(7),persistent:result.persistent};})()`,
            );
            assert.ok(
                preparationPolls >= 2,
                'prepared download waits for the scoped operation to complete',
            );
            assert.equal(saved.text, 'hello');
            assert.equal(saved.rows.length, 1);
            assert.equal(saved.rows[0].available, true);
            assert.equal(saved.rows[0].storage_driver, 'opfs');
            assert.ok(saved.rows[0].saved_at);
            assert.equal(saved.persistent, false);
            await evaluate(
                `(async()=>{const bytes=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP6sAAAAASUVORK5CYII='),char=>char.charCodeAt(0));await workflow.saveBrowserCopy(7,{id:3,name:'saved.png',mime_type:'image/png',size:bytes.length,directory_path:'',description:null,tags:[]},new Response(bytes),new AbortController().signal,()=>{});return true;})()`,
            );
            const originalTime = saved.rows.find(
                (row) => row.id === 1,
            ).saved_at;
            assert.equal(
                await evaluate(
                    `(async()=>{try{await workflow.saveBrowserCopy(7,{...snapshot,name:'bad.txt'},new Response('cut'),new AbortController().signal,()=>{});return false;}catch{return true;}})()`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    '(async()=>{return (await workflow.listBrowserCopies(7)).find(row=>row.id===1).saved_at;})()',
                ),
                originalTime,
            );
            assert.equal(
                await evaluate(
                    '(async()=>await (await workflow.readBrowserCopy(7,1)).text())()',
                ),
                'hello',
            );
            await evaluate('workflow.setBrowserAccount(8)');
            assert.deepEqual(
                await evaluate('workflow.listBrowserCopies(8)'),
                [],
            );
            assert.equal(
                await evaluate(
                    '(async()=>{try{await workflow.readBrowserCopy(7,1);return false;}catch{return true;}})()',
                ),
                true,
            );
            await evaluate(
                'workflow.setBrowserAccount(7);workflow.retainBrowserCopies(7,true)',
            );
            await evaluate('workflow.logoutBrowserCopies(7)');
            assert.equal(
                await evaluate(
                    '(async()=>await (await workflow.readBrowserCopy(7,1)).text())()',
                ),
                'hello',
            );
            assert.equal(
                await evaluate(
                    `(async()=>{try{await workflow.saveBrowserCopy(7,snapshot,new Response('world'),new AbortController().signal,()=>{});return false;}catch(error){return error.message.includes('Sign in');}})()`,
                ),
                true,
            );
            // A retained logout is read-only until a fresh authenticated scope check.
            await evaluate(
                "workflow.activateBrowserAccount(7,{instance:'a'.repeat(64),account:'b'.repeat(64)},()=>true)",
            );
            // Upgrade the legacy manifest to the scoped server-anchored format,
            // then exercise replay after registry loss in the native browser.
            assert.deepEqual(
                await evaluate(`(async()=>{
                const {localFilesystemStorage:local}=await import('/resources/js/lib/localFilesystemStorage.ts');
                const settings=await import('/resources/js/lib/offlineStorageSettings.ts');
                const manifest=await import('/resources/js/lib/offlineRecoveryManifest.ts');
                const root=await (await navigator.storage.getDirectory()).getDirectoryHandle('local-driver-test');
                const picker=Object.getOwnPropertyDescriptor(window,'showDirectoryPicker');
                Object.defineProperty(window,'showDirectoryPicker',{configurable:true,value:async()=>root});
                try {
                    const code=window.localRecoveryCode;
                    const binding=manifest.parseRecoveryCode(code);
                    const folder=await root.getDirectoryHandle('roxifile-offline-'+binding.directory);
                    const name=manifest.recoveryManifestName(binding);
                    settings.setPreferredOfflineDriver(7,'local','ready');
                    const signal=new AbortController().signal;
                    await workflow.saveBrowserCopy(7,{...snapshot,id:95},new Response('hello'),signal,()=>{});
                    const old=await (await folder.getFileHandle(name)).getFile();
                    const format=await old.slice(0,8).text();
                    const oldBytes=await old.arrayBuffer();
                    await workflow.saveBrowserCopy(7,{...snapshot,id:96},new Response('world'),signal,()=>{});
                    const latest=await (await folder.getFileHandle(name)).getFile();
                    const latestBytes=await latest.arrayBuffer();
                    const put=async bytes=>{const writer=await(await folder.getFileHandle(name)).createWritable();await writer.write(bytes);await writer.close();};
                    await put(oldBytes);
                    await new Promise((resolve,reject)=>{
                        const request=indexedDB.deleteDatabase('roxifile-local-filesystem');
                        request.onsuccess=resolve;request.onerror=()=>reject(request.error);
                        request.onblocked=()=>reject(new Error('Registry remained open'));
                    });
                    let rejected=false;
                    try{await workflow.recoverOfflineCatalog(7,code);}catch(error){rejected=error.message.includes('stale or revoked');}
                    await put(latestBytes);
                    const restored=await workflow.recoverOfflineCatalog(7,code);
                    await workflow.removeBrowserCopy(7,95);await workflow.removeBrowserCopy(7,96);
                    settings.setPreferredOfflineDriver(7,'opfs','ready');
                    return {format,rejected,...restored};
                } finally {
                    if(picker)Object.defineProperty(window,'showDirectoryPicker',picker);
                    else delete window.showDirectoryPicker;
                }
            })()`),
                { format: 'ROXIR002', rejected: true, restored: 2, skipped: 0 },
            );
            // Real second tab: its active write must stop on the first tab's
            // logout epoch change, and retained copies remain read-only.
            const second = await send('Target.createTarget', {
                url: 'about:blank',
            });
            const attached = await send('Target.attachToTarget', {
                targetId: second.targetId,
                flatten: true,
            });
            const secondSession = attached.sessionId;
            async function secondEvaluate(expression) {
                const result = await send(
                    'Runtime.evaluate',
                    { expression, awaitPromise: true, returnByValue: true },
                    secondSession,
                );
                assert.equal(
                    result.exceptionDetails,
                    undefined,
                    JSON.stringify(result.exceptionDetails),
                );
                return result.result.value;
            }
            try {
                await send(
                    'Page.navigate',
                    { url: origin + '/__browser_test' },
                    secondSession,
                );
                for (
                    let i = 0;
                    i < 200 && !(await secondEvaluate('window.ready===true'));
                    i++
                )
                    await new Promise((resolve) => setTimeout(resolve, 25));
                assert.equal(await secondEvaluate('window.ready===true'), true);
                await secondEvaluate(`(()=>{
                    window.writeStarted=false;
                    const stream=new ReadableStream({start(controller){controller.enqueue(new TextEncoder().encode('ab'));}});
                    window.writeOutcome=workflow.saveBrowserCopy(7,snapshot,new Response(stream),new AbortController().signal,()=>{window.writeStarted=true;}).then(()=> 'committed',error=>error.name);
                    return true;
                })()`);
                for (
                    let i = 0;
                    i < 200 && !(await secondEvaluate('window.writeStarted'));
                    i++
                )
                    await new Promise((resolve) => setTimeout(resolve, 25));
                assert.equal(await secondEvaluate('window.writeStarted'), true);
                await evaluate('workflow.logoutBrowserCopies(7)');
                assert.equal(
                    await secondEvaluate('window.writeOutcome'),
                    'AbortError',
                );
                assert.equal(
                    await secondEvaluate(
                        '(async()=>await(await workflow.readBrowserCopy(7,1)).text())()',
                    ),
                    'hello',
                );
                assert.equal(
                    await secondEvaluate(
                        `(async()=>{try{await workflow.saveBrowserCopy(7,snapshot,new Response('world'),new AbortController().signal,()=>{});return false;}catch(error){return error.message.includes('Sign in');}})()`,
                    ),
                    true,
                );
                await evaluate(
                    "workflow.activateBrowserAccount(7,{instance:'a'.repeat(64),account:'b'.repeat(64)},()=>true)",
                );
            } finally {
                await send('Target.closeTarget', { targetId: second.targetId });
            }
            await send(
                'Storage.overrideQuotaForOrigin',
                { origin, quotaSize: 1 },
                sessionId,
            );
            assert.equal(
                await evaluate(
                    `(async()=>{try{await workflow.saveBrowserCopy(7,{...snapshot,size:100000},new Response(new Uint8Array(100000)),new AbortController().signal,()=>{});return false;}catch(error){return error.name==='QuotaExceededError';}})()`,
                ),
                true,
            );
            await send('Storage.overrideQuotaForOrigin', { origin }, sessionId);
            assert.equal(
                await evaluate(
                    '(async()=>await (await workflow.readBrowserCopy(7,1)).text())()',
                ),
                'hello',
            );
            assert.equal(
                await evaluate(
                    `(async()=>{const controller=new AbortController();controller.abort();try{await workflow.saveBrowserCopy(7,snapshot,new Response('other'),controller.signal,()=>{});return false;}catch(error){return error.name==='AbortError';}})()`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `(async()=>{const controller=new AbortController();const stream=new ReadableStream({start(source){source.enqueue(new TextEncoder().encode('ab'));source.enqueue(new TextEncoder().encode('cde'));source.close();}});try{await workflow.saveBrowserCopy(7,snapshot,new Response(stream),controller.signal,()=>controller.abort());return false;}catch(error){return error.name==='AbortError' && await (await workflow.readBrowserCopy(7,1)).text()==='hello';}})()`,
                ),
                true,
            );
            assert.equal(
                await evaluate(
                    `(async()=>{Object.defineProperty(navigator.storage,'getDirectory',{configurable:true,value:undefined});try{await workflow.saveBrowserCopy(7,snapshot,new Response('hello'),new AbortController().signal,()=>{});return false;}catch(error){return !workflow.browserStorageAvailable()&&error.message.includes('regular download');}finally{delete navigator.storage.getDirectory;}})()`,
                ),
                true,
            );
            await evaluate(
                `(async()=>{await workflow.saveBrowserCopy(7,{...snapshot,id:2},new Response('hello'),new AbortController().signal,()=>{});const row=(await workflow.listBrowserCopies(7)).find(row=>row.id===2);const root=await navigator.storage.getDirectory();const folder=await (await root.getDirectoryHandle('roxifile-browser-copies')).getDirectoryHandle('7');await folder.removeEntry(row.path);})()`,
            );
            assert.equal(
                await evaluate(
                    `(async()=>{const row=(await workflow.listBrowserCopies(7)).find(row=>row.id===2);try{await workflow.readBrowserCopy(7,2);return false;}catch(error){return !row.available&&error.message.includes('evicted');}})()`,
                ),
                true,
            );
            await evaluate('workflow.removeBrowserCopy(7,2)');
            await evaluate('workflow.retainBrowserCopies(7,false)');
            await evaluate('workflow.logoutBrowserCopies(7)');
            assert.equal(await evaluate('workflow.browserAccount()'), null);
            assert.equal(
                [...recoveryAnchors.values()].filter((anchor) => anchor.revoked)
                    .length,
                1,
            );
            await evaluate('workflow.setBrowserAccount(7)');
            assert.deepEqual(
                await evaluate('workflow.listBrowserCopies(7)'),
                [],
            );
            await evaluate(
                `workflow.saveBrowserCopy(7,snapshot,new Response('hello'),new AbortController().signal,()=>{})`,
            );
            await evaluate(
                `(async()=>{const bytes=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP6sAAAAASUVORK5CYII='),char=>char.charCodeAt(0));await workflow.saveBrowserCopy(7,{id:3,name:'saved.png',mime_type:'image/png',size:bytes.length,directory_path:'',description:null,tags:[]},new Response(bytes),new AbortController().signal,()=>{});return true;})()`,
            );
            const batch = await evaluate(`(async()=>{
                const { downloadMediaBatch } = await import('/resources/js/lib/mediaDownloads.ts');
                const controller = new AbortController();
                const result = await downloadMediaBatch(
                    [4, 99, 6], new Set(), controller.signal,
                    (id, signal, progress) => transfer.downloadToBrowser(7, id, signal, progress),
                    ({ id, bytes }) => { if (id === 6 && bytes > 0) controller.abort(); },
                );
                return {
                    result,
                    savedAudio: (await workflow.readBrowserCopy(7, 4)).size,
                    interruptedCopy: (await workflow.listBrowserCopies(7)).some(copy => copy.id === 6),
                };
            })()`);
            assert.deepEqual(batch, {
                result: {
                    saved: [4],
                    failures: [
                        {
                            id: 99,
                            message:
                                'The original file is missing. Any saved browser copy is preserved.',
                        },
                    ],
                    cancelled: true,
                },
                savedAudio: 16044,
                interruptedCopy: false,
            });
            await evaluate(
                `(async()=>{const canvas=document.createElement('canvas');canvas.width=16;canvas.height=16;const stream=canvas.captureStream(10);const chunks=[];const recorder=new MediaRecorder(stream,{mimeType:'video/webm;codecs=vp8'});const finished=new Promise(resolve=>recorder.onstop=resolve);recorder.ondataavailable=event=>chunks.push(event.data);recorder.start();const context=canvas.getContext('2d');for(let index=0;index<5;index++){context.fillStyle=index%2?'red':'blue';context.fillRect(0,0,16,16);await new Promise(resolve=>setTimeout(resolve,100));}recorder.stop();await finished;stream.getTracks().forEach(track=>track.stop());const bytes=new Uint8Array(await new Blob(chunks,{type:'video/webm'}).arrayBuffer());await workflow.saveBrowserCopy(7,{id:5,name:'saved.webm',mime_type:'video/webm',size:bytes.length,directory_path:'',description:null,tags:[]},new Response(bytes),new AbortController().signal,()=>{});return bytes.length;})()`,
            );
            await evaluate('workflow.retainBrowserCopies(7,true)');
            await evaluate(
                `(async()=>{const {cacheMediaPlaylists}=await import('/resources/js/lib/browserDownloads.ts');cacheMediaPlaylists(7,[{id:1,name:'Saved mix',file_ids:[4]}]);})()`,
            );
            assert.equal(
                await evaluate(
                    `(async()=>{
                        const { cacheMediaPlaylists, cachedMediaPlaylists } = await import('/resources/js/lib/browserDownloads.ts');
                        cacheMediaPlaylists(7, []);
                        const savedAudio = await workflow.readBrowserCopy(7, 4);
                        const copyRemains = cachedMediaPlaylists(7).length === 0 && savedAudio.size === 16044;
                        cacheMediaPlaylists(7, [{ id: 1, name: 'Saved mix', file_ids: [4], folder_id: 99 }]);
                        const [playlist] = cachedMediaPlaylists(7);
                        return copyRemains && playlist.folder_id === 99 && playlist.file_ids[0] === 4;
                    })()`,
                ),
                true,
            );
            const cacheUrls = await evaluate(
                `(async()=>{const cache=await caches.open('roxifile-offline-v1');return (await cache.keys()).map(request=>new URL(request.url).pathname);})()`,
            );
            assert.ok(cacheUrls.includes('/build/resources/offline.html'));
            assert.ok(
                cacheUrls.every(
                    (url) =>
                        url === '/build/resources/offline.html' ||
                        url.startsWith('/build/assets/'),
                ),
            );
            missingOriginal = true;
            assert.equal(await evaluate('transfer.browserOriginal(1)'), null);
            await evaluate('workflow.markBrowserOriginalMissing(7,1,true)');
            // A fresh Chrome process with the same profile and no network proves persistent offline startup.
            await send('Browser.close');
            await once(chrome, 'exit');
            socket.close();
            socket = undefined;
            chrome = spawn(
                process.env.CHROME_BIN,
                [
                    '--no-sandbox',
                    '--headless',
                    '--disable-gpu',
                    '--autoplay-policy=no-user-gesture-required',
                    '--remote-debugging-port=0',
                    `--user-data-dir=${path.join(directory, 'profile')}`,
                    'about:blank',
                ],
                { stdio: ['ignore', 'ignore', 'pipe'] },
            );
            const restartedEndpoint = await new Promise((resolve, reject) => {
                let output = '';
                chrome.once('error', reject);
                chrome.stderr.on('data', (chunk) => {
                    output += chunk;
                    const match = output.match(
                        /DevTools listening on (ws:\/\/[^\s]+)/,
                    );
                    if (match) resolve(match[1]);
                });
            });
            socket = new WebSocket(restartedEndpoint);
            await once(socket, 'open');
            socket.addEventListener('message', (event) => {
                const response = JSON.parse(event.data);
                const callback = pending.get(response.id);
                if (callback) {
                    pending.delete(response.id);
                    if (response.error)
                        callback.reject(new Error(response.error.message));
                    else callback.resolve(response.result);
                }
            });
            const restartedTarget = await send('Target.createTarget', {
                url: 'about:blank',
            });
            const restartedSession = await send('Target.attachToTarget', {
                targetId: restartedTarget.targetId,
                flatten: true,
            });
            socket.addEventListener('message', (event) => {
                const response = JSON.parse(event.data);
                if (
                    [
                        'Runtime.exceptionThrown',
                        'Network.loadingFailed',
                        'Runtime.consoleAPICalled',
                    ].includes(response.method)
                )
                    process.stderr.write(JSON.stringify(response) + '\n');
            });
            await send('Runtime.enable', {}, restartedSession.sessionId);

            await send('Network.enable', {}, restartedSession.sessionId);
            await send(
                'Network.emulateNetworkConditions',
                {
                    offline: true,
                    latency: 0,
                    downloadThroughput: 0,
                    uploadThroughput: 0,
                },
                restartedSession.sessionId,
            );
            await send(
                'Page.navigate',
                { url: `${origin}/media` },
                restartedSession.sessionId,
            );
            async function offlineEvaluate(expression) {
                const result = await send(
                    'Runtime.evaluate',
                    { expression, awaitPromise: true, returnByValue: true },
                    restartedSession.sessionId,
                );
                assert.equal(
                    result.exceptionDetails,
                    undefined,
                    JSON.stringify(result.exceptionDetails),
                );
                return result.result.value;
            }
            for (let attempt = 0; attempt < 200; attempt++) {
                if (
                    await offlineEvaluate(
                        'document.body?.innerText.includes("saved.txt")',
                    )
                )
                    break;
                await new Promise((resolve) => setTimeout(resolve, 30));
            }
            assert.equal(await offlineEvaluate('location.pathname'), '/media');
            assert.equal(
                await offlineEvaluate(`(async()=>{
                const section = document.querySelector('[aria-label="Offline media player"]');
                const playlist = Array.from(section.querySelectorAll('nav button')).find(button => button.querySelector('span')?.textContent.trim() === 'Saved mix');
                if (!playlist) return false;
                playlist.click();
                await new Promise(resolve => setTimeout(resolve, 0));
                section.querySelector('li button')?.click();
                for (let i = 0; i < 100; i++) {
                    const audio = section.querySelector('audio');
                    if (audio?.readyState > 0) {
                        await audio.play();
                        return audio.currentSrc.startsWith('blob:') && audio.duration === 2 && !audio.paused;
                    }
                    await new Promise(resolve => setTimeout(resolve, 20));
                }
                return false;
            })()`),
                true,
            );
            assert.equal(
                await offlineEvaluate(
                    'document.body?.innerText.includes("saved.txt") && document.body?.innerText.includes("Offline ready")',
                ),
                true,
                await offlineEvaluate(
                    'JSON.stringify({text:document.body?.innerText,url:location.href,html:document.body?.innerHTML,controller:!!navigator.serviceWorker.controller})',
                ),
            );
            assert.equal(
                await offlineEvaluate(
                    'document.body?.innerText.includes("The original is missing")',
                ),
                true,
            );
            await offlineEvaluate(
                `window.offlineFetches=0;const originalFetch=window.fetch;window.fetch=(...args)=>{window.offlineFetches++;return originalFetch(...args);}`,
            );
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.png')).querySelector('button').click()`,
            );
            for (let attempt = 0; attempt < 200; attempt++) {
                if (
                    await offlineEvaluate(
                        'document.querySelector("[data-test=media-viewer] img")?.naturalWidth === 1',
                    )
                )
                    break;
                await new Promise((resolve) => setTimeout(resolve, 30));
            }
            assert.equal(
                await offlineEvaluate(
                    'document.querySelector("[data-test=media-viewer] img")?.naturalWidth',
                ),
                1,
            );
            assert.equal(await offlineEvaluate('offlineFetches'), 0);
            await offlineEvaluate(
                `localStorage.setItem('roxifile.browser-account','8');window.dispatchEvent(new StorageEvent('storage',{key:'roxifile.browser-account'}))`,
            );
            assert.equal(
                await offlineEvaluate(
                    'document.querySelector("[data-test=media-viewer] img") === null',
                ),
                true,
            );
            await offlineEvaluate(
                `localStorage.setItem('roxifile.browser-account','7');window.dispatchEvent(new StorageEvent('storage',{key:'roxifile.browser-account'}))`,
            );
            for (let attempt = 0; attempt < 200; attempt++) {
                if (
                    await offlineEvaluate(
                        `Array.from(document.querySelectorAll('[data-test=browser-copy]')).some(row=>row.innerText.includes('saved.txt'))`,
                    )
                )
                    break;
                await new Promise((resolve) => setTimeout(resolve, 30));
            }
            await send('Browser.setDownloadBehavior', {
                behavior: 'allow',
                downloadPath: directory,
            });
            for (const [name, selector, ready] of [
                ['saved.wav', 'audio', 'readyState >= 2'],
                ['saved.webm', 'video', 'readyState >= 2'],
            ]) {
                await offlineEvaluate(
                    `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('${name}')).querySelector('button').click()`,
                );
                for (let attempt = 0; attempt < 200; attempt++) {
                    if (
                        await offlineEvaluate(
                            `document.querySelector('${selector}')?.${ready}`,
                        )
                    )
                        break;
                    await new Promise((resolve) => setTimeout(resolve, 30));
                }
                assert.equal(
                    await offlineEvaluate(
                        `document.querySelector('${selector}')?.${ready}`,
                    ),
                    true,
                );
                assert.equal(
                    await offlineEvaluate(
                        `(async()=>{const media=document.querySelector('${selector}');media.loop=true;await media.play();return !media.paused;})()`,
                    ),
                    true,
                );
                await offlineEvaluate(
                    `document.querySelector('${selector}').pause()`,
                );
                assert.equal(
                    await offlineEvaluate(
                        `document.querySelector('${selector}').paused`,
                    ),
                    true,
                );
            }
            assert.equal(await offlineEvaluate('offlineFetches'), 0);
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.txt')).querySelector('button').click()`,
            );
            let exported;
            for (let attempt = 0; attempt < 200; attempt++) {
                try {
                    exported = await readFile(
                        path.join(directory, 'saved.txt'),
                        'utf8',
                    );
                    break;
                } catch {
                    await new Promise((resolve) => setTimeout(resolve, 30));
                }
            }
            assert.equal(exported, 'hello');
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.txt')).querySelectorAll('button')[1].click()`,
            );
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.png')).querySelectorAll('button')[2].click()`,
            );
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.wav')).querySelectorAll('button')[2].click()`,
            );
            await offlineEvaluate(
                `Array.from(document.querySelectorAll('[data-test=browser-copy]')).find(row=>row.innerText.includes('saved.webm')).querySelectorAll('button')[2].click()`,
            );
            for (let attempt = 0; attempt < 200; attempt++) {
                if (
                    await offlineEvaluate(
                        'document.body?.innerText.includes("No complete browser copies")',
                    )
                )
                    break;
                await new Promise((resolve) => setTimeout(resolve, 30));
            }
            assert.equal(
                await offlineEvaluate(
                    'document.body?.innerText.includes("No complete browser copies")',
                ),
                true,
            );
        } finally {
            socket?.close();
            chrome?.kill();
            await server.close();
            if (chrome && chrome.exitCode === null) await once(chrome, 'exit');
            await rm(directory, {
                recursive: true,
                force: true,
                maxRetries: 10,
                retryDelay: 100,
            });
        }
    },
);

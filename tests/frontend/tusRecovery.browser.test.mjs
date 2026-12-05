import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('TUS recovery retains exact ciphertext across reload and isolates account and server scope', {
    skip: !process.env.CHROME_BIN,
    timeout: 120000,
}, async () => {
    const { createServer } = await import('vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-tus-recovery-'));
    const server = await createServer({
        configFile:false, root, cacheDir:path.join(directory,'vite'),
        optimizeDeps:{noDiscovery:true,include:[]},
        plugins:[{
            name:'tus-recovery-fixture',
            configureServer(server) {
                server.middlewares.use(async(req,res,next)=>{
                    if(req.url!=='/__tus_recovery') return next();
                    res.setHeader('Content-Type','text/html');
                    res.end(await server.transformIndexHtml(req.url,`<!doctype html><html><body><script type="module">
                        import { createTusRecovery } from '/resources/js/lib/tusRecovery.ts';
                        import { createTusIngress, identifyTusSource, withTusReceiptLock, TusIngressError } from '/resources/js/lib/tusIngress.ts';
                        import { encryptFile, decryptFile } from '/resources/js/lib/contentsEncryption.ts';
                        import { prepareEncryptedStorageCopy, blobDigest } from '/resources/js/lib/encryptedStorageCopy.ts';
                        const scope={instance:'a'.repeat(64),account:'b'.repeat(64)};
                        const other={instance:scope.instance,account:'c'.repeat(64)};
                        const otherServer={instance:'d'.repeat(64),account:scope.account};
                        const id='4a8292cc-7ff8-4a46-9550-a97d408942e7';
                        const plainId='9a8292cc-7ff8-4a46-9550-a97d408942e7';
                        const key=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(17),'HKDF',false,['deriveKey']);
                        const ctx={userId:1,connectionId:7};
                        let current=scope;
                        window.calls=[];
                        window.fetch=async (url,o)=>{
                            if(url==='/offline/scope') return new Response(JSON.stringify(current));
                            if(o.headers['X-Roxifile-Offline-Scope']!==current.account) return new Response(null,{status:409});
                            window.calls.push(o.method);
                            const length=Number(sessionStorage.getItem('length'));
                            const offset=Number(sessionStorage.getItem('offset'));
                            const headers={'Tus-Resumable':'1.0.0','Upload-Length':String(length),'Upload-Offset':String(offset)};
                            if(o.method==='HEAD') return new Response(null,{status:204,headers});
                            if(o.method==='PATCH'){
                                if(Number(o.headers['Upload-Offset'])!==offset) throw Error('Wrong offset');
                                const full=Uint8Array.from(atob(sessionStorage.getItem('fixture')),c=>c.charCodeAt(0));
                                const bytes=new Uint8Array(o.body);
                                if(!bytes.every((b,i)=>b===full[offset+i])) throw Error('Ciphertext mismatch');
                                sessionStorage.setItem('offset',String(offset+bytes.length));
                                headers['Upload-Offset']=String(offset+bytes.length);
                                return new Response(null,{status:204,headers});
                            }
                            throw Error('Unexpected request');
                        };
                        const recovery=()=>createTusRecovery(current,()=>{});
                        window.seed=async()=>{
                            const fromCtx={userId:1,connectionId:6};
                            const fromKey=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(11),'HKDF',false,['deriveKey']);
                            const original=await encryptFile(new Blob(['private original bytes']),fromKey,fromCtx);
                            const source={id:1,size:original.file.size,connection_id:6,encryption_mode:'contents',encryption_header:btoa(String.fromCharCode(...new Uint8Array(await original.file.slice(0,64).arrayBuffer()))),checksum:await blobDigest(original.file),storage_name:'fixture.bin',name:'fixture.bin',mime_type:'application/octet-stream',metadata_protected:false,protected_metadata:null};
                            let copy;
                            try{
                                copy=await prepareEncryptedStorageCopy(source,new Response(original.file),fromKey,key,ctx,()=>{},new AbortController().signal,1024*1024,{scope,check:()=>{}});
                            }finally{await original.dispose();}
                            const staged=copy.staged;
                            if(copy.digest===source.checksum)throw Error('Migration did not create independent ciphertext');

                            const identity=await identifyTusSource(staged.file,()=>{});
                            const receipt={id,scope,encrypted:true,...identity};
                            const store=recovery();
                            // Pre-registration draft: no network request until the exact recovery source commits.
                            await store.save({...receipt,secret:'never persist'},staged.file);
                            if(window.calls.length)throw Error('Registration happened before persistence');
                            await store.save({id:plainId,scope,encrypted:false,...await identifyTusSource(new Blob(['plain']),()=>{})});
                            const bytes=new Uint8Array(await staged.file.arrayBuffer());
                            sessionStorage.setItem('fixture',btoa(String.fromCharCode(...bytes)));
                            sessionStorage.setItem('length',String(bytes.length));
                            sessionStorage.setItem('offset','64');
                            await staged.dispose();
                            return (await store.list()).length;
                        };
                        window.recover=async()=>{
                            const store=recovery();
                            const rows=await store.list();
                            const receipt=rows.find(r=>r.id===id);
                            const bytes=await store.source(receipt);
                            const decrypted=await decryptFile(bytes,key,ctx);
                            const text=await decrypted.file.text();
                            await decrypted.dispose();
                            await createTusIngress({scope,cookie:()=>'',check:()=>{}}).resume(receipt,bytes,new AbortController().signal);
                            return {text,rows:rows.length,secret:'secret' in receipt,offset:Number(sessionStorage.getItem('offset')),length:receipt.length,methods:window.calls,plainSource:!!await store.source(rows.find(r=>r.id===plainId))};
                        };
                        window.isolation=async()=>{
                            const original=recovery();
                            const receipt=(await original.list()).find(r=>r.id===id);
                            current=other;
                            let rejected=false;
                            try{await original.list()}catch{rejected=true}
                            const count=(await recovery().list()).length;
                            let foreign=false;
                            try{await recovery().source(receipt)}catch{foreign=true}
                            current=otherServer;
                            const serverCount=(await recovery().list()).length;
                            current=scope;
                            let plaintextRejected=false;
                            try{await recovery().save({id:plainId,scope,encrypted:false,...await identifyTusSource(new Blob(['plain']),()=>{})},new Blob(['plain']))}catch{plaintextRejected=true}
                            await recovery().remove(receipt);
                            return {rejected,count,foreign,serverCount,plaintextRejected,remaining:(await recovery().list()).length};
                        };
                        window.largeRecovery=async()=>{
                            const staged=await encryptFile(new Blob([new Uint8Array(33*1024*1024).fill(27)]),key,ctx);
                            const receipt={id,scope,encrypted:true,...await identifyTusSource(staged.file,()=>{})};
                            const store=recovery();
                            await store.save(receipt,staged.file);
                            await staged.dispose();
                            const dir=await (await (await navigator.storage.getDirectory()).getDirectoryHandle('roxifile-tus-recovery-v1')).getDirectoryHandle(scope.instance+'-'+scope.account);
                            const files=[];for await(const entry of dir.values())files.push(entry.name);
                            const bytes=await store.source(receipt);
                            const verified=(await identifyTusSource(bytes,()=>{})).sha256===receipt.sha256;
                            await store.save(receipt); // metadata-only save must not overwrite exact source
                            const retained=!!await store.source(receipt);
                            let collision=false;
                            await withTusReceiptLock(scope.account,id,new AbortController().signal,async()=>{
                                try {await withTusReceiptLock(scope.account,id,new AbortController().signal,async()=>{});}catch(e){collision=e instanceof TusIngressError&&e.status===423;}
                            });
                            await store.remove(receipt);
                            const after=[];for await(const entry of dir.values())after.push(entry.name);
                            return {files:files.length,verified,retained,collision,remaining:after.length};
                        };
                        window.ready=true;
                    </script></body></html>`));
                });
            }
        }], server:{host:'127.0.0.1',port:0},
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
                const timer = setTimeout(() => { pending.delete(id); reject(new Error(method + ' timed out')); }, 45000);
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
        const url='http://127.0.0.1:'+server.httpServer.address().port+'/__tus_recovery';
        await send('Page.navigate',{url},sessionId);
        await waitFor('window.ready === true');
        assert.equal(await evaluate('window.seed()'),2);
        const beforeReload = await evaluate('performance.timeOrigin');
        await send('Page.reload',{},sessionId);
        await waitFor('performance.timeOrigin !== ' + beforeReload + ' && typeof window.recover === "function" && window.ready === true');
        const result=await evaluate('window.recover()');
        assert.equal(result.text,'private original bytes');
        assert.equal(result.rows,2);
        assert.equal(result.secret,false);
        assert.equal(result.offset,result.length);
        assert.deepEqual(result.methods,['HEAD','PATCH']);
        assert.equal(result.plainSource,false);
        assert.deepEqual(await evaluate('window.isolation()'),{rejected:true,count:0,foreign:true,serverCount:0,plaintextRejected:true,remaining:1});
        assert.deepEqual(await evaluate('window.largeRecovery()'),{files:1,verified:true,retained:true,collision:true,remaining:0});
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

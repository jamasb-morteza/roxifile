// Synthetic data only. No application server, credentials or Telegram session.
import { createTusRecovery } from '../../resources/js/lib/tusRecovery.ts';
import { createTusIngress, identifyTusSource, withTusReceiptLock, TusIngressError } from '../../resources/js/lib/tusIngress.ts';
import { encryptFile, decryptFileStream } from '../../resources/js/lib/contentsEncryption.ts';
import { sha256TusFile } from '../../resources/js/lib/tusChecksum.ts';
import { sha256OfflineFile } from '../../resources/js/lib/offlineSha256.ts';
import { claimTusNotice } from '../../resources/js/lib/tusNotifications.ts';

const MiB = 1024 * 1024;
const scope = {instance:'a'.repeat(64),account:'b'.repeat(64)};
const other = {instance:scope.instance,account:'c'.repeat(64)};
const otherInstance = {instance:'d'.repeat(64),account:scope.account};
const dbName = 'roxifile-tus-recovery-v1';
const lockName = dbName + ':' + scope.instance + ':' + scope.account;
const activeKey = 'tus-audit-active-account';
const check = () => {
    if (localStorage.getItem(activeKey) !== scope.account) throw Error('Fixture account changed');
};
const store = () => createTusRecovery(scope,check);
const ctx = {userId:1,connectionId:7};
const key = await crypto.subtle.importKey('raw',new Uint8Array(32).fill(17),'HKDF',false,['deriveKey']);
const root = await navigator.storage.getDirectory();
const ok = (condition, message) => {if(!condition) throw Error(message);};
const rejects = async (fn,expected) => {
    try {await fn();} catch (error) {if(expected(error))return;throw error;}
    throw Error('Expected failure');
};
const time = () => performance.now();
async function receiptDir() {
    return (await root.getDirectoryHandle(dbName)).getDirectoryHandle(scope.instance+'-'+scope.account);
}
async function rawRows() {
    const db = await new Promise((resolve,reject)=>{
        const req=indexedDB.open(dbName,1);req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error);
    });
    try {
        return await new Promise((resolve,reject)=>{
            const tx=db.transaction('receipts','readonly');
            const req=tx.objectStore('receipts').getAll();
            tx.oncomplete=()=>resolve(req.result);tx.onerror=()=>reject(tx.error);
        });
    } finally {db.close();}
}
async function mutateRecord(record) {
    const db = await new Promise((resolve,reject)=>{
        const req=indexedDB.open(dbName,1);req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error);
    });
    try {await new Promise((resolve,reject)=>{
        const tx=db.transaction('receipts','readwrite');tx.objectStore('receipts').put(record);
        tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);
    });} finally {db.close();}
}
function wireMock(receipt) {
    let offset=0,patches=0,maxChunk=0;
    const original=globalThis.fetch;
    globalThis.fetch=async (url,options)=>{
        if(url==='/offline/scope')return original(url,options);
        ok(url==='/files/tus/'+receipt.id,'unexpected wire URL');
        ok(options.headers['X-Roxifile-Offline-Scope']===scope.account,'scope missing');
        const headers={'Tus-Resumable':'1.0.0','Upload-Length':String(receipt.length),'Upload-Offset':String(offset)};
        if(options.method==='HEAD')return new Response(null,{status:204,headers});
        ok(options.method==='PATCH'&&Number(options.headers['Upload-Offset'])===offset,'offset mismatch');
        const body=options.body;
        maxChunk=Math.max(maxChunk,body.byteLength);
        const digest=new Uint8Array(await crypto.subtle.digest('SHA-256',body));
        ok(options.headers['Upload-Checksum']==='sha256 '+btoa(String.fromCharCode(...digest)),'checksum mismatch');
        offset+=body.byteLength;patches++;
        headers['Upload-Offset']=String(offset);
        return new Response(null,{status:204,headers});
    };
    return {result:()=>({offset,patches,maxChunk}),restore:()=>{globalThis.fetch=original;}};
}

export function initializeAccount() {localStorage.setItem(activeKey,scope.account);return true;}
export async function benchmark(sizeMiB,expectedHash) {
    check();
    const path='synthetic-'+crypto.randomUUID();
    let staged, receipt, mock;
    const results={sizeMiB};
    let lag=0,last=time();
    const ticker=setInterval(()=>{const now=time();lag=Math.max(lag,now-last-20);last=now;},20);
    const measure=async(label,fn)=>{const start=time();const result=await fn();results[label]=Math.round(time()-start);return result;};
    try {
        const handle=await root.getFileHandle(path,{create:true});
        const writer=await handle.createWritable();
        const chunk=new Uint8Array(MiB).fill(97);
        for(let i=0;i<sizeMiB;i++)await writer.write(chunk);
        await writer.close();
        const source=await handle.getFile();
        staged=await measure('encryptMs',()=>encryptFile(source,key,ctx));
        const baseline=await measure('mainThreadHashMs',()=>sha256OfflineFile(staged.file,check));
        const id=crypto.randomUUID();
        const originalFetch=globalThis.fetch;
        // Real registration client with an isolated, synthetic server reply.
        // This exercises the same one-use source proof as the File Manager.
        globalThis.fetch=async (url,options)=>{
            ok(url==='/files/tus/register'&&options.method==='POST','unexpected registration');
            const body=JSON.parse(options.body);
            ok(body.expected_sha256===baseline&&body.length===staged.file.size,'registration identity mismatch');
            return new Response(null,{status:201,headers:{'Tus-Resumable':'1.0.0','Location':'/files/tus/'+id,'Upload-Offset':'0'}});
        };
        try {
            receipt=await measure('hashMs',()=>createTusIngress({scope,cookie:()=>'',check}).create(staged.file,
                {connectionId:ctx.connectionId,directoryId:null,filename:'fixture.bin',mode:'contents'},new AbortController().signal));
        } finally {globalThis.fetch=originalFetch;}
        ok(receipt.sha256===baseline,'worker and main-thread digests differ');
        const recovery=store();
        const persisted=await measure('saveMs',async()=>{await recovery.save(receipt);return recovery.save(receipt,staged.file);});
        ok(persisted&&persisted.size===receipt.length,'missing verified saved snapshot');
        results.usesPersistedSnapshot=persisted!==staged.file;
        const row=(await rawRows()).find(row=>row.receipt.id===receipt.id);
        ok(row&&!('secret' in row.receipt),'invalid recovery row');
        results.storage=row.privateFile?'OPFS':'IndexedDB';
        results.ciphertextBytes=receipt.length;
        await staged.dispose();staged=undefined;
        const recovered=await measure('restoreMs',()=>recovery.source(receipt));
        ok(recovered&&recovered.size===receipt.length,'missing ciphertext');
        mock=wireMock(receipt);
        await measure('ingressMs',()=>withTusReceiptLock(scope.account,receipt.id,new AbortController().signal,()=>createTusIngress({scope,cookie:()=>'',check}).resume(receipt,recovered,new AbortController().signal)));
        Object.assign(results,mock.result());
        mock.restore();mock=undefined;
        // Verify the known source digest independently and decrypt using the
        // actual bounded streaming API. Never stage large plaintext on disk.
        const verified=await measure('verifyPlainMs',()=>identifyTusSource(source,check));
        ok(verified.sha256===expectedHash,'independent plaintext hash mismatch');
        await measure('decryptVerifyMs',async()=>{
            const reader=(await decryptFileStream(recovered,key,ctx)).getReader();
            let length=0;
            try {
                for(;;){
                    const {value,done}=await reader.read();
                    if(done)break;
                    ok(value.length<=MiB&&value.every(byte=>byte===97),'decrypted bytes mismatch');
                    length+=value.length;
                }
            } finally {await reader.cancel();reader.releaseLock();}
            ok(length===source.size,'decrypted length mismatch');
        });
        results.shaVerified=true;
        results.maxEventLoopLagMs=Math.round(lag);
        return results;
    } finally {
        clearInterval(ticker);
        mock?.restore();
        await staged?.dispose();
        if(receipt)await store().remove(receipt);
        await root.removeEntry(path);
    }
}
export async function seedSecurity() {
    check();
    // Two small records and a separately encrypted >32 MiB record.
    const a=await encryptFile(new Blob(['private-A']),key,ctx);
    const b=await encryptFile(new Blob(['private-B']),key,ctx);
    const big=await encryptFile(new Blob([new Uint8Array(33*MiB).fill(98)]),key,ctx);
    const receipts=[];
    try {
        for(const staged of [a,b,big]){
            const receipt={id:crypto.randomUUID(),scope,encrypted:true,...await identifyTusSource(staged.file,check)};
            await store().save({...receipt,secret:'ignored',filename:'protected-test-name'},staged.file);
            receipts.push(receipt);
        }
        const plain={id:crypto.randomUUID(),scope,encrypted:false,...await identifyTusSource(new Blob(['private plaintext']),check)};
        await rejects(()=>store().save(plain,new Blob(['private plaintext'])),e=>String(e).includes('Plaintext'));
        await store().save(plain);
        ok(!await store().source(plain),'plaintext unexpectedly recovered');
        const [first,second,large]=receipts;
        const rows=await rawRows();
        ok(rows.every(row=>!('filename' in row.receipt)&&!('secret' in row.receipt)),'secret persisted');
        const row=rows.find(row=>row.receipt.id===large.id);
        ok(row.privateFile&&!row.ciphertext,'OPFS record not used');
        // Tampered metadata must be projected, not returned to the caller.
        const firstRow=rows.find(row=>row.receipt.id===first.id);
        await mutateRecord({...firstRow,receipt:{...firstRow.receipt,secret:'injected'}});
        ok((await store().list()).every(r=>!('secret' in r)),'extra record fields escaped');
        // A corrupt pointer cannot read or delete another receipt's file.
        const secondRow=rows.find(row=>row.receipt.id===second.id);
        await mutateRecord({...secondRow,privateFile:row.privateFile});
        ok(!await store().source(second),'foreign pointer accepted');
        await store().remove(second);
        ok(!!await store().source(large),'foreign pointer deleted correct source');
        // Quota failure keeps the prior verified source.
        const originalEstimate=navigator.storage.estimate;
        Object.defineProperty(navigator.storage,'estimate',{configurable:true,value:async()=>({quota:1,usage:1})});
        try {await rejects(()=>store().save(large,big.file),e=>String(e).includes('quota'));}
        finally {Object.defineProperty(navigator.storage,'estimate',{configurable:true,value:originalEstimate});}
        ok(!!await store().source(large),'quota failure lost previous source');
        // A structurally valid but wrong candidate must not replace the
        // original receipt after the provisional OPFS copy is written.
        const bad=new Blob([big.file.slice(0,100),new Uint8Array([0,1,2,3]),big.file.slice(104)]);
        await rejects(()=>store().save(large,bad),e=>String(e).includes('does not match'));
        ok(!!await store().source(large),'bad candidate lost prior source');
        // Interrupt waiting for the storage lock, preserving the original row.
        const cancel=new AbortController();
        await navigator.locks.request(lockName,async()=>{
            const blocked=store().source(large,cancel.signal);
            cancel.abort();
            await rejects(()=>blocked,e=>e.name==='AbortError');
        });
        // Cancel during hashing/copy. The first receipt remains committed.
        const abort=new AbortController();
        let checks=0;
        const abortingStore=createTusRecovery(scope,()=>{check();if(++checks===12)abort.abort();});
        await rejects(()=>abortingStore.save(large,big.file,abort.signal),e=>e.name==='AbortError');
        ok(!!await store().source(large),'aborted save lost prior ciphertext');
        // Modify ciphertext on disk, keeping length/header: digest must reject.
        const dir=await receiptDir();
        const handle=await dir.getFileHandle(row.privateFile);
        const corrupt=await handle.createWritable({keepExistingData:true});
        await corrupt.write({type:'write',position:100,data:new Uint8Array([0,1,2,3])});
        await corrupt.close();
        await rejects(()=>store().source(large),e=>String(e).includes('does not match'));
        await store().remove(large);
        await store().remove(plain);
        // Keep first record for the independent second-tab test.
        return {receipt:first,projection:true,plaintextRejected:true,pointerIsolation:true,quota:true,abort:true,tamper:true};
    } finally {await a.dispose();await b.dispose();await big.dispose();}
}

let release;
export function holdTransfer(receipt) {
    let started;
    const entered=new Promise(resolve=>{started=resolve;});
    const held=new Promise(resolve=>{release=resolve;});
    void withTusReceiptLock(scope.account,receipt.id,new AbortController().signal,async()=>{started();await held;});
    return entered.then(()=>true);
}
export function releaseTransfer(){release?.();return true;}
export async function testCollision(receipt){
    await rejects(()=>withTusReceiptLock(scope.account,receipt.id,new AbortController().signal,async()=>{}),e=>e instanceof TusIngressError&&e.status===423);
    return true;
}
export async function testReleased(receipt){
    return withTusReceiptLock(scope.account,receipt.id,new AbortController().signal,async()=>true);
}
export async function claim(receipt){
    return claimTusNotice(scope.account,{id:receipt.id,generation:1,type:'completed'},()=>localStorage.getItem(activeKey)===scope.account);
}
export async function testIsolation(receipt){
    const originalFetch=globalThis.fetch;
    // The test server returns only the authenticated scope, never trusts the
    // requested scope. Use controlled response in this fixture for mismatch.
    globalThis.fetch=async(url,options)=>url==='/offline/scope'?new Response(JSON.stringify(other)):originalFetch(url,options);
    try {
        await rejects(()=>store().source(receipt),e=>String(e).includes('different server or account'));
        ok((await createTusRecovery(other,()=>{}).list()).length===0,'other account received records');
        await rejects(()=>createTusRecovery(other,()=>{}).source(receipt),e=>String(e).includes('scope changed'));
    } finally {globalThis.fetch=originalFetch;}
    globalThis.fetch=async(url,options)=>url==='/offline/scope'?new Response(JSON.stringify(otherInstance)):originalFetch(url,options);
    try {ok((await createTusRecovery(otherInstance,()=>{}).list()).length===0,'other installation received records');}
    finally {globalThis.fetch=originalFetch;}
    return true;
}
export function switchAccount(){localStorage.setItem(activeKey,other.account);return true;}
export async function testRevoked(receipt){
    await rejects(()=>store().source(receipt),e=>String(e).includes('account changed'));
    await rejects(()=>store().remove(receipt),e=>String(e).includes('account changed'));
    ok(!await claim(receipt),'revoked account claimed notice');
    return true;
}
export async function cleanup(receipt){
    initializeAccount();
    await store().remove(receipt);
    ok((await store().list()).length===0,'recovery rows left');
    const dir=await receiptDir();
    const files=[];for await(const file of dir.values())files.push(file.name);
    ok(files.length===0,'private recovery files left');
    return true;
}

export async function checksumAudit(expected){
    const original=globalThis.Worker;
    let created=0,terminated=0;
    class CountingWorker extends original {
        constructor(...args){super(...args);created++;}
        terminate(){terminated++;super.terminate();}
    }
    const source=new Blob([new Uint8Array(8*MiB).fill(91)]);
    globalThis.Worker=CountingWorker;
    try {
        ok(await sha256TusFile(source,check)===expected,'worker digest mismatch');
        ok(created===1&&terminated===1,'worker was not used/terminated');
        const abort=new AbortController();
        const pending=sha256TusFile(source,check,abort.signal);
        abort.abort();
        await rejects(()=>pending,e=>e.name==='AbortError');
        let guards=0;
        await rejects(()=>sha256TusFile(source,()=>{if(++guards===4)throw Error('scope revoked');}),e=>String(e).includes('scope revoked'));
        ok(created===3&&terminated===3,'worker leak after abort or scope change');
        // No worker: fallback must still hash all bytes.
        globalThis.Worker=undefined;
        ok(await sha256TusFile(source,check)===expected,'fallback digest mismatch');
        // Constructor rejection also falls back without weakening verification.
        globalThis.Worker=class {constructor(){throw Error('worker blocked');}};
        ok(await sha256TusFile(source,check)===expected,'blocked worker fallback mismatch');
        return {created,terminated,abort:true,scopeRevocation:true,fallback:true};
    } finally {globalThis.Worker=original;}
}

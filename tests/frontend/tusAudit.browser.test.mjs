import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { createHash } from 'node:crypto';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const MiB=1024*1024;
// Large-file measurements are opt-in, so ordinary regressions stay bounded.
const sizes=process.env.TUS_AUDIT_LARGE === "1" ? [100,200] : [16,64];

async function browserDriver(binary,kind,profile,origin) {
    const firefox=kind==='firefox';
    const args=firefox?['--headless','--no-remote','--profile',profile,'--remote-debugging-port','0','about:blank']
        : ['--headless','--no-sandbox','--disable-gpu','--remote-debugging-port=0','--user-data-dir='+profile,'about:blank'];
    const process=spawn(binary,args,{stdio:['ignore','pipe','pipe']});
    let socket;
    try {
        const endpoint=await new Promise((resolve,reject)=>{
            let output='';
            const timeout=setTimeout(()=>reject(Error('Browser startup timeout: '+output.slice(-2000))),30000);
            const read=chunk=>{
                output+=chunk;
                const match=output.match(firefox?/WebDriver BiDi listening on (ws:\/\/[^\s]+)/:/DevTools listening on (ws:\/\/[^\s]+)/);
                if(match){clearTimeout(timeout);resolve(match[1]+(firefox?'/session':''));}
            };
            process.stdout.on('data',read);process.stderr.on('data',read);
            process.once('error',e=>{clearTimeout(timeout);reject(e);});
            process.once('exit',()=>{clearTimeout(timeout);reject(Error(output.slice(-2000)));});
        });
        socket=new WebSocket(endpoint);
        await once(socket,'open');
        let sequence=0;
        const pending=new Map();
        socket.addEventListener('message',event=>{
            const msg=JSON.parse(event.data);
            if(msg.id!==undefined)pending.get(msg.id)?.(msg);
        });
        socket.addEventListener('close',()=>{
            for(const callback of pending.values())callback({error:{message:'Browser disconnected'}});
        });
        function send(method,params={},sessionId){
            return new Promise((resolve,reject)=>{
                const id=++sequence;
                const timer=setTimeout(()=>{pending.delete(id);reject(Error(method+' timeout'));},90000);
                pending.set(id,msg=>{
                    clearTimeout(timer);pending.delete(id);
                    if(msg.error||msg.type==='error')reject(Error(msg.message??msg.error.message??String(msg.error)));
                    else resolve(msg.result);
                });
                socket.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));
            });
        }
        if(firefox)await send('session.new',{capabilities:{}});
        async function tab(){
            if(firefox){
                const {context}=await send('browsingContext.create',{type:'tab'});
                await send('browsingContext.navigate',{context,url:origin+'/__tus_audit',wait:'complete'});
                const evaluate=async expression=>{
                    const response=await send('script.evaluate',{expression:'(async()=>JSON.stringify(await ('+expression+')))()',target:{context},awaitPromise:true});
                    assert.equal(response.type,'success',JSON.stringify(response));
                    return JSON.parse(response.result.value);
                };
                evaluate.close=()=>send('browsingContext.close',{context});
                return evaluate;
            }
            const {targetId}=await send('Target.createTarget',{url:origin+'/__tus_audit'});
            const {sessionId}=await send('Target.attachToTarget',{targetId,flatten:true});
            const evaluate=async expression=>{
                const response=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId);
                assert.equal(response.exceptionDetails,undefined,JSON.stringify(response.exceptionDetails));
                return response.result.value;
            };
            evaluate.close=()=>send('Target.closeTarget',{targetId});
            for(let i=0;i<200;i++){
                if(await evaluate('location.pathname === "/__tus_audit" && document.readyState === "complete"'))return evaluate;
                await new Promise(resolve=>setTimeout(resolve,50));
            }
            throw Error('Chromium navigation did not finish');
        }
        async function close(){
            if(process.exitCode===null&&process.signalCode===null){
                const exited=once(process,'exit');
                void send(firefox?'browser.close':'Browser.close').catch(()=>{});
                const kill=setTimeout(()=>process.kill('SIGTERM'),5000);
                const force=setTimeout(()=>process.kill('SIGKILL'),10000);
                try{await exited;}finally{clearTimeout(kill);clearTimeout(force);}
            }
            socket.close();
        }
        return {tab,close,pid:process.pid};
    } catch(error){socket?.close();process.kill();throw error;}
}

// Sum RSS of only the private browser process tree; shared pages may be
// counted more than once. Sampling is approximate, not system-wide memory.
function browserRss(pid){
    const rows=execFileSync('ps',['-eo','pid=,ppid=,rss='],{encoding:'utf8'}).trim().split('\n').map(line=>line.trim().split(/\s+/).map(Number));
    const tree=new Set([pid]);let changed=true;
    while(changed){changed=false;for(const [id,parent] of rows){if(tree.has(parent)&&!tree.has(id)){tree.add(id);changed=true;}}}
    return Math.round(rows.filter(([id])=>tree.has(id)).reduce((sum,row)=>sum+row[2],0)/1024);
}

for(const [kind,binary] of [['chromium',process.env.CHROME_BIN],['firefox',process.env.FIREFOX_BIN]]){
    test('TUS isolated browser security and bounded performance: '+kind,{skip:!binary,timeout:240000},async()=>{
        const {createServer}=await import('vite');
        const root=path.resolve(import.meta.dirname,'../..');
        const directory=await mkdtemp(path.join(tmpdir(),'roxifile-tus-audit-'+kind+'-'));
        const server=await createServer({configFile:false,root,cacheDir:path.join(directory,'vite'),
            optimizeDeps:{noDiscovery:true},server:{host:'127.0.0.1',port:0,watch:null}});
        server.middlewares.stack.unshift({route:'',handle:(req,res,next)=>{
            if(req.url==='/__tus_audit'){
                res.setHeader('Content-Type','text/html');res.setHeader('Cache-Control','no-store');
                res.end('<!doctype html><html><body>Isolated TUS audit</body></html>');return;
            }
            if(req.url==='/offline/scope'){
                res.setHeader('Content-Type','application/json');res.setHeader('Cache-Control','no-store');
                res.end(JSON.stringify({instance:'a'.repeat(64),account:'b'.repeat(64)}));return;
            }
            next();
        }});
        let browser;
        try{
            await server.listen();
            const origin='http://127.0.0.1:'+server.httpServer.address().port;
            const profile=path.join(directory,'profile');await import('node:fs/promises').then(fs=>fs.mkdir(profile));
            browser=await browserDriver(binary,kind,profile,origin);
            const a=await browser.tab();
            const call=(evaluate,name,...args)=>evaluate("(async()=>{const f=await import('/tests/frontend/tusAuditFixture.mjs');return await f["+JSON.stringify(name)+"]("+args.map(arg=>JSON.stringify(arg)).join(',')+");})()");
            await call(a,'initializeAccount').then(()=>{});
            const checksum=await call(a,'checksumAudit',createHash('sha256').update(Buffer.alloc(8*MiB,91)).digest('hex'));
            assert.deepEqual(checksum,{created:3,terminated:3,abort:true,scopeRevocation:true,fallback:true});
            const evidence=[];
            for(const size of sizes){
                const hash=createHash('sha256');const chunk=Buffer.alloc(MiB,97);
                for(let i=0;i<size;i++)hash.update(chunk);
                const before=browserRss(browser.pid);let peak=before;
                const timer=setInterval(()=>{try{peak=Math.max(peak,browserRss(browser.pid));}catch{}},250);
                let result;
                try{result=await call(a,'benchmark',size,hash.digest('hex'));}
                finally{clearInterval(timer);}
                peak=Math.max(peak,browserRss(browser.pid));
                assert.equal(result.shaVerified,true);
                assert.equal(result.storage,size>32?'OPFS adopted':'IndexedDB');
                assert.equal(result.usesPersistedSnapshot,false);
                assert.equal(result.recoveryWrites,0);assert.equal(result.quotaChecks,0);
                assert.equal(result.offset,result.ciphertextBytes);
                assert.ok(result.maxChunk<=MiB);
                evidence.push({...result,baselineRssMiB:before,peakRssMiB:peak,rssDeltaMiB:peak-before});
                console.log('TUS_AUDIT_BENCH '+JSON.stringify({browser:kind,...evidence.at(-1)}));
            }
            const b=await browser.tab();
            const security=await call(a,'seedSecurity');
            const receipt=security.receipt;
            for(const name of ['projection','plaintextRejected','pointerIsolation','quota','abort','tamper'])assert.equal(security[name],true);
            assert.equal(await call(a,'holdTransfer',receipt),true);
            assert.equal(await call(b,'testCollision',receipt),true);
            assert.equal(await call(a,'releaseTransfer'),true);
            // Await the actual cross-tab Web Lock release.
            let released=false;
            for(let i=0;i<20;i++){try{released=await call(b,'testReleased',receipt);break;}catch{await new Promise(resolve=>setTimeout(resolve,50));}}
            assert.equal(released,true);
            const notices=await Promise.all([call(a,'claim',receipt),call(b,'claim',receipt)]);
            assert.equal(notices.filter(Boolean).length,1);
            assert.equal(await call(b,'testIsolation',receipt),true);
            assert.equal(await call(b,'switchAccount'),true);
            assert.equal(await call(a,'testRevoked',receipt),true);
            assert.equal(await call(a,'cleanup',receipt),true);
            // Stage locks protect live files from GC and exclusive logout,
            // even when a synthetic age would otherwise expire the file.
            const active=await call(a,'holdStage');
            assert.deepEqual(await call(b,'sweepStage',true),{removed:0,names:[active]});
            assert.equal(await call(b,'verifyBusyStage',active),true);
            assert.equal(await call(a,'disposeStage'),true);
            assert.deepEqual(await call(a,'sweepStage',true),{removed:0,names:[]});
            const orphan=await call(b,'holdStage');
            const foreign=await call(a,'seedForeignStaging');
            assert.equal((await call(a,'sweepStage',true)).removed,0);
            await b.close(); // abrupt tab loss, no dispose()
            assert.equal((await call(a,'sweepStage',false)).removed,0);
            let gc;
            for(let i=0;i<40;i++){
                gc=await call(a,'sweepStage',true);
                if(!gc.names.includes(orphan))break;
                await new Promise(resolve=>setTimeout(resolve,100));
            }
            assert.deepEqual(gc.names,[foreign.ownUnknown]);
            assert.equal(await call(a,'verifyForeignStaging',foreign),true);
            // Real account logout policy, with both retained and default paths.
            assert.equal(await call(a,'failedPromotionFixture'),true);
            const data=await call(a,'seedLogout');
            assert.equal(await call(a,'verifyAdoptedGC',data),true);
            assert.equal(await call(a,'retainLogoutFixture',data),true);
            const c=await browser.tab();
            const busyStage=await call(c,'holdStage');
            const busyReceipt=[...data.receipts].sort((a,b)=>a.id.localeCompare(b.id))[0];
            assert.equal(await call(c,'holdTransfer',busyReceipt),true);
            assert.equal(await call(a,'beginLogoutFixture'),true);
            async function waitLogout(predicate){
                for(let i=0;i<80;i++){
                    const state=await call(a,'inspectLogoutFixture',data);
                    if(predicate(state))return state;
                    if(state.state.startsWith('failed:'))assert.fail(state.state);
                    await new Promise(resolve=>setTimeout(resolve,50));
                }
                assert.fail('logout fixture timed out');
            }
            const waiting=await waitLogout(x=>x.pending);
            assert.equal(waiting.state,'pending');
            assert.equal(waiting.ownRows,3);
            assert.ok(waiting.staging.includes(busyStage));
            await call(c,'disposeStage');
            const receiptWait=await waitLogout(x=>x.staging.length===1 && x.staging[0]===data.adopted);
            assert.equal(receiptWait.state,'pending');
            assert.equal(receiptWait.ownRows,3);
            await call(c,'releaseTransfer');
            await waitLogout(x=>x.state==='done');
            assert.equal(await call(a,'verifyErasedLogout',data,foreign),true);
            console.log('TUS_LIFECYCLE_RESULT '+JSON.stringify({browser:kind,activeProtected:true,abruptTabOrphan:true,freshPreserved:true,scopeIsolation:true,retainLogout:true,defaultLogout:true,waitedForLocks:true}));
            console.log('TUS_AUDIT_RESULT '+JSON.stringify({browser:kind,performance:evidence,security:{...security,receipt:undefined,crossTabLock:true,notificationDeduplication:true,accountRevocation:true,serverIsolation:true,cleanup:true}}));
        } finally {await browser?.close();await server.close();await rm(directory,{recursive:true,force:true});}
    });
}

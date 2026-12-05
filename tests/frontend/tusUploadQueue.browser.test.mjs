import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { randomUUID, createHash } from 'node:crypto';

test('File Manager queues TUS and legacy uploads, pauses, reloads and resumes exact sources', {
    skip: !process.env.CHROME_BIN,
    timeout: 180000,
}, async () => {
    const {createServer}=await import('vite');
    const {default:vue}=await import('@vitejs/plugin-vue');
    const root=path.resolve(import.meta.dirname,'../..');
    const directory=await mkdtemp(path.join(tmpdir(),'roxifile-tus-queue-'));
    const scope={instance:'a'.repeat(64),account:'b'.repeat(64)};
    let mode='plain', admissionPaused=false;
    const rows=new Map();
    const requests=[];
    let holdName='one.txt', holdProtected=false;
    const chunk=1024*1024;
    const props=()=>({
        auth:{user:{id:7,name:'Owner',email:'owner@example.test'}},errors:{},locale:'en',offlineScope:scope,
        tus_transfers_enabled:true,tus_admission_paused:admissionPaused,tus_upload_modes:{plaintext:!admissionPaused&&mode==='plain',encrypted:!admissionPaused&&mode==='protected'},
        max_upload_bytes:64*chunk,directory:{id:9,name:'Folder',path:'/Folder'},directories:[],breadcrumbs:[],
        operations:[],workerStatus:null,
        connections:[{id:19,name:'Storage',method:'personal',encryption_mode:mode==='protected'?'contents_and_metadata':'none',vault_envelope:null}],
        vault_connections:[],filter_connections:[{id:19,name:'Storage',chat_title:'Storage'}],
        files:{data:[],current_page:1,last_page:1,total:0},
        filters:{q:null,file_type:null,mime_type:null,tag_ids:[],telegram_connection_id:19,created_after:null,created_before:null,scope:'folder',sort:'updated_at',direction:'desc',trash:false},
    });
    const page=()=>({component:'files/Index',props:props(),url:'/files?telegram_connection_id=19&directory_id=9',version:'test',clearHistory:true,encryptHistory:false});
    const server=await createServer({configFile:false,root,cacheDir:path.join(directory,'vite'),
        plugins:[vue(),{name:'fake-events',enforce:'pre',resolveId(id){if(id.endsWith('/composables/useTelegramEvents'))return '\0fake-events';},
            load(id){if(id==='\0fake-events')return 'export function useTelegramEvents() {}';}}],
        optimizeDeps:{noDiscovery:true,include:['vue','@inertiajs/vue3','@vueuse/core','@lucide/vue','vue-sonner','clsx','class-variance-authority','reka-ui','tailwind-merge']},
        resolve:{alias:{'@':path.join(root,'resources/js')}},server:{host:'127.0.0.1',port:0,watch:null}});
    server.middlewares.stack.unshift({route:'',handle:async(req,res,next)=>{
        if(req.url.startsWith('/__queue')) {
            res.setHeader('Content-Type','text/html');
            res.setHeader('Cache-Control','no-store');
            res.end(await server.transformIndexHtml(req.url,`<!doctype html><html lang="en"><body><div id="app"></div><script type="module">
                import {createApp,h} from 'vue';
                import {createInertiaApp} from '@inertiajs/vue3';
                import Index from '/resources/js/pages/files/Index.vue';
                import {SidebarProvider} from '/resources/js/components/ui/sidebar/index.ts';
                import {bindBrowserScope} from '/resources/js/lib/browserStorageAccount.ts';
                import {setBrowserAccount,logoutBrowserCopies,retainBrowserCopies} from '/resources/js/lib/browserDownloads.ts';
                import {createVault} from '/resources/js/lib/contentsEncryption.ts';
                const page=${JSON.stringify(page())};
                if(page.props.connections[0].encryption_mode!=='none'){
                    let envelope=JSON.parse(sessionStorage.getItem('test-vault-envelope')||'null');
                    if(!envelope){const vault=await createVault('fixture vault password',{userId:7,connectionId:19});envelope=vault.envelope;sessionStorage.setItem('test-vault-envelope',JSON.stringify(envelope));}
                    page.props.connections[0].vault_envelope=envelope;
                    page.props.vault_connections=[page.props.connections[0]];
                }
                window.noticeCalls=[];window.permissionCalls=0;
                class FixtureNotification {
                    static permission='default';
                    static async requestPermission(){window.permissionCalls++;this.permission='granted';return 'granted';}
                    constructor(message,options){window.noticeCalls.push({message,tag:options.tag});}
                }
                Object.defineProperty(window,'Notification',{value:FixtureNotification,configurable:true});
                document.cookie='XSRF-TOKEN=fixture; path=/';
                await createInertiaApp({page,resolve:()=>Index,setup({el,App,props,plugin}){createApp({render:()=>h(SidebarProvider,()=>h(App,props))}).use(plugin).mount(el);}});
                // Deliberately bind after mounting, like AppLayout's first login.
                await bindBrowserScope(7,page.props.offlineScope);setBrowserAccount(7);
                window.selectFiles=(files,drop=false,selector='[data-test=regular-upload-input]')=>{
                    const data=new DataTransfer();
                    for(const [name,size,byte] of files)data.items.add(new File([new Uint8Array(size).fill(byte)],name,{type:'application/octet-stream'}));
                    if(drop)document.querySelector('[data-test=file-manager-header]').dispatchEvent(new DragEvent('drop',{bubbles:true,dataTransfer:data}));
                    else {const input=document.querySelector(selector);input.files=data.files;input.dispatchEvent(new Event('change',{bubbles:true}));}
                };
                const originalFetch=window.fetch.bind(window);
                window.fetch=async(url,options)=>{
                    const response=await originalFetch(url,options);
                    if(window.dropNextPatchResponse&&options?.method==='PATCH'&&String(url).startsWith('/files/tus/')){
                        window.dropNextPatchResponse=false;
                        throw new TypeError('Fixture lost a committed PATCH response');
                    }
                    return response;
                };
                window.switchAccount=()=>setBrowserAccount(8);
                window.localLogout=async()=>{retainBrowserCopies(7,false);await logoutBrowserCopies(7);return true;};
                window.fixtureMode=${JSON.stringify(mode)};
                window.ready=true;
            </script></body></html>`));return;
        }
        if(req.url==='/offline/scope') {res.setHeader('Content-Type','application/json');res.end(JSON.stringify(scope));return;}
        if(req.url.startsWith('/encrypted-copy-plans')){
            const buffers=[];for await(const part of req)buffers.push(part);
            assert.equal(req.headers['x-roxifile-offline-scope'],scope.account);
            res.setHeader('Content-Type','application/json');
            if(req.url==='/encrypted-copy-plans/tree/9'&&req.method==='GET'){
                res.end(JSON.stringify({fingerprint:'a'.repeat(64),name:'Folder',folders:1,files:[{id:73,size:12,source_connection_id:18,mode:'none',integrity_origin:'observed'}]}));return;
            }
            if(req.url==='/encrypted-copy-plans/tree'&&req.method==='POST'){
                requests.push({method:'MIXED_PLAN',payload:JSON.parse(Buffer.concat(buffers))});
                res.statusCode=422;res.end('{}');return;
            }
            res.statusCode=404;res.end('{}');return;
        }
        if(!req.url.startsWith('/files')&&!req.url.startsWith('/tags')) return next();
        const buffers=[]; for await(const part of req) buffers.push(part); const body=Buffer.concat(buffers);
        res.setHeader('Content-Type','application/json');
        if(req.url.startsWith('/files/tus')){
            assert.equal(req.headers['x-roxifile-offline-scope'],scope.account);
            assert.equal(req.headers['tus-resumable'],'1.0.0');
            res.setHeader('Tus-Resumable','1.0.0');
            const method=req.method;
            if(req.url==='/files/tus'&&method==='GET'){
                res.end(JSON.stringify({transfers:[...rows.values()].map(({bytes,meta,...row})=>row),truncated:false}));return;
            }
            if(method==='POST'&&['/files/tus','/files/tus/register'].includes(req.url)){
                if(admissionPaused){
                    requests.push({method:'ADMISSION_DENIED'});
                    res.statusCode=503;res.setHeader('Roxi-Tus-Admission','paused');res.end();return;
                }

                const encrypted=req.url.endsWith('/register');
                const meta=encrypted?JSON.parse(body):Object.fromEntries(req.headers['upload-metadata'].split(',').map(pair=>{const [key,value]=pair.split(' ');return [key,Buffer.from(value,'base64').toString()];}));
                const id=randomUUID(); const length=encrypted?meta.length:Number(req.headers['upload-length']);
                const row={id,name:encrypted?null:meta.filename,encrypted,length,received:0,acknowledged:0,state:'receiving',telegram_state:'waiting',generation:1,expires_at:new Date(Date.now()+3600000).toISOString(),bytes:Buffer.alloc(0),meta};
                rows.set(id,row); requests.push({method:'POST',id,meta,encrypted});
                res.statusCode=201;res.setHeader('Location','/files/tus/'+id);res.setHeader('Upload-Offset','0');res.end();return;
            }
            const id=req.url.split('/')[3]; const row=rows.get(id);
            if(!row){res.statusCode=404;res.end();return;}
            if(method==='HEAD'){requests.push({method,id,offset:row.received});res.statusCode=204;res.setHeader('Upload-Length',row.length);res.setHeader('Upload-Offset',row.received);res.end();return;}
            if(method==='PATCH'){
                const offset=Number(req.headers['upload-offset']);
                requests.push({method,id,offset,length:body.length});
                assert.equal(req.headers['upload-checksum'],'sha256 '+createHash('sha256').update(body).digest('base64'));
                if(offset!==row.received){res.statusCode=409;res.end();return;}
                if(row.received>=chunk&&(row.name===holdName||(row.encrypted&&holdProtected))){res.statusCode=503;res.setHeader('Retry-After','10');res.end();return;}
                row.bytes=Buffer.concat([row.bytes,body]);row.received+=body.length;
                if(row.received===row.length)row.state='received';
                res.statusCode=204;res.setHeader('Upload-Offset',row.received);res.end();return;
            }
            if(method==='DELETE'){
                requests.push({method,id,intent:req.headers['roxi-transfer-action']});
                rows.delete(id);res.statusCode=204;res.setHeader('Roxi-Transfer-Outcome','cancelled');res.end();return;
            }
        }
        if(req.url==='/files/upload'){requests.push({method:'LEGACY',body:body.toString('latin1')});res.statusCode=202;res.end(JSON.stringify({operation_id:10,status:'completed'}));return;}
        if(req.url==='/tags'){res.end(JSON.stringify({tags:[]}));return;}
        if(req.url.startsWith('/files?')||req.url==='/files'){if(req.headers['x-inertia']){res.setHeader('X-Inertia','true');res.end(JSON.stringify(page()));}else res.end(JSON.stringify({files:props().files}));return;}
        res.statusCode=404;res.end('{}');
    }});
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
        const origin='http://127.0.0.1:'+server.httpServer.address().port;
        let navigation=0;
        async function open(){
            const before=await evaluate('performance.timeOrigin');
            await send('Page.navigate',{url:origin+'/__queue?navigation='+ ++navigation},sessionId);
            await waitFor('performance.timeOrigin !== '+before+' && window.ready === true && window.fixtureMode === '+JSON.stringify(mode));
        }
        const byName=name=>[...rows.values()].find(row=>row.name===name);
        const selector=id=>'[data-test="tus-transfer-'+id+'"]';
        async function click(id,label){
            await waitFor('!!Array.from(document.querySelectorAll('+JSON.stringify(selector(id)+' button')+')).find(e=>e.textContent.trim()==='+JSON.stringify(label)+')');
            await evaluate('Array.from(document.querySelectorAll('+JSON.stringify(selector(id)+' button')+')).find(e=>e.textContent.trim()==='+JSON.stringify(label)+').click()');
        }
        async function waitNode(predicate){
            for(let i=0;i<300;i++){if(predicate())return;await new Promise(r=>setTimeout(r,40));}
            assert.fail('Server fixture timed out: '+JSON.stringify(requests.slice(-12)));
        }
        await open();
        // Exercise the real File Manager's consent before any mixed-tree admission.
        await waitFor("Array.from(document.querySelectorAll('button')).some(b=>b.textContent.trim()==='Copy mixed folder tree'&&!b.disabled)");
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim()==='Copy mixed folder tree').click()");
        await waitFor("!!document.querySelector('[data-test=mixed-tree-observed-consent]')");
        await evaluate("document.querySelector('[role=dialog] select').value='19';document.querySelector('[role=dialog] select').dispatchEvent(new Event('change',{bubbles:true}))");
        const submitMixed="Array.from(document.querySelectorAll('[role=dialog] button')).find(b=>b.textContent.trim()==='Copy mixed folder tree')";
        assert.equal(await evaluate(submitMixed+'.disabled'),true);
        await evaluate("document.querySelector('[data-test=mixed-tree-observed-consent]').click()");
        await waitFor('!'+submitMixed+'.disabled');
        await evaluate(submitMixed+'.click()');
        await waitNode(()=>requests.some(r=>r.method==='MIXED_PLAN'));
        assert.equal(requests.find(r=>r.method==='MIXED_PLAN').payload.accept_observed,true);
        await waitFor("!!document.querySelector('[role=dialog] [role=alert]')");
        await evaluate("Array.from(document.querySelectorAll('[role=dialog] button')).find(b=>b.textContent.trim()==='Close').click()");
        await waitFor("!document.querySelector('[role=dialog]')");
        await evaluate("Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim()==='Copy mixed folder tree').click()");
        await waitFor("!!document.querySelector('[data-test=mixed-tree-observed-consent]')");
        assert.equal(await evaluate("document.querySelector('[data-test=mixed-tree-observed-consent]').checked"),false);
        await evaluate("Array.from(document.querySelectorAll('[role=dialog] button')).find(b=>b.textContent.trim()==='Close').click()");
        await waitFor("!document.querySelector('[role=dialog]')");
        await evaluate("window.selectFiles([['one.txt',1048587,41],['two.txt',3,42]])");
        await waitNode(()=>byName('one.txt')?.received===chunk&&requests.some(r=>r.method==='PATCH'&&r.offset===chunk));
        const first=byName('one.txt');
        await click(first.id,'Pause browser upload');
        await waitNode(()=>byName('two.txt')?.received===3);
        assert.equal(first.received,chunk);
        holdName='';
        await click(first.id,'Resume browser upload');
        await waitNode(()=>first.received===first.length);
        assert.deepEqual(first.bytes,Buffer.alloc(first.length,41));
        assert.equal(first.meta.connection_id,'19');assert.equal(first.meta.directory_id,'9');
        assert.equal(requests.filter(r=>r.method==='POST'&&r.id===first.id).length,1);
        assert.ok(requests.some(r=>r.method==='HEAD'&&r.id===first.id&&r.offset===chunk));
        assert.equal(await evaluate('window.permissionCalls'),0);
        await waitFor(`!!document.querySelector('[aria-label="Enable browser transfer notifications"]')`);
        await evaluate(`document.querySelector('[aria-label="Enable browser transfer notifications"]').click()`);
        await waitFor(`window.permissionCalls===1 && !!document.querySelector('[aria-label="Disable browser transfer notifications"]')`);
        await waitFor("!document.querySelector('[data-test=tus-refresh]').disabled");
        // Only hidden opted-in pages issue system notifications. No filename.
        await evaluate("Object.defineProperty(document,'hidden',{value:true,configurable:true})");
        first.telegram_state='published';first.acknowledged=first.length;
        await evaluate("document.querySelector('[data-test=tus-refresh]').click()");
        await waitFor("window.noticeCalls.length===1");
        assert.equal(await evaluate("window.noticeCalls[0].message"),'Telegram transfer completed');
        await waitFor("!document.querySelector('[data-test=tus-refresh]').disabled");
        await evaluate("document.querySelector('[data-test=tus-refresh]').click()");
        await waitFor("!document.querySelector('[data-test=tus-refresh]').disabled");
        assert.equal(await evaluate("window.noticeCalls.length"),1);
        await evaluate("delete document.hidden");
        holdName='reconnect.txt';
        await evaluate("window.selectFiles([['reconnect.txt',1048583,48]])");
        await waitNode(()=>byName('reconnect.txt')?.received===chunk);
        const reconnect=byName('reconnect.txt');
        await waitFor('!!document.querySelector('+JSON.stringify(selector(reconnect.id)+' [data-test=tus-browser-controls]')+')');
        await evaluate("Object.defineProperty(navigator,'onLine',{value:false,configurable:true});window.dispatchEvent(new Event('offline'))");
        await waitFor('document.querySelector('+JSON.stringify(selector(reconnect.id))+')?.innerText.includes("Browser upload paused")');
        holdName='';
        await evaluate("Object.defineProperty(navigator,'onLine',{value:true,configurable:true});window.dispatchEvent(new Event('online'))");
        await waitNode(()=>reconnect.received===reconnect.length);
        assert.equal(requests.filter(r=>r.method==='POST'&&r.id===reconnect.id).length,1);
        await evaluate("delete navigator.onLine");


        await evaluate("window.dropNextPatchResponse=true; window.selectFiles([['lost.txt',1048585,43]],true)");
        await waitNode(()=>byName('lost.txt')?.received===chunk);
        const lost=byName('lost.txt');
        await waitFor('document.body.innerText.includes("Browser upload interrupted")');
        admissionPaused=true;
        const legacyBeforeDrain=requests.filter(r=>r.method==='LEGACY').length;
        await evaluate("window.selectFiles([['stale-page.txt',3,41]])");
        await waitNode(()=>requests.filter(r=>r.method==='ADMISSION_DENIED').length===1);
        await waitFor('document.body.innerText.includes("New resumable uploads are paused. Refresh before selecting a new file.")');
        assert.equal(requests.filter(r=>r.method==='LEGACY').length,legacyBeforeDrain);
        assert.equal(byName('stale-page.txt'),undefined);
        await open();
        await waitFor("!!document.querySelector('[data-test=tus-admission-paused]')");
        await waitFor("!!document.querySelector('[data-test=tus-transfer-manager]')");

        await evaluate("document.querySelector('[data-test=tus-transfer-manager] button[aria-expanded]').click()");
        const input=selector(lost.id)+' input[type=file]';
        await waitFor('!!document.querySelector('+JSON.stringify(input)+')');
        await evaluate('window.selectFiles([["lost.txt",1048585,44]],false,'+JSON.stringify(input)+')');
        await waitFor('document.body.innerText.includes("Upload source does not match the original file.")');
        await evaluate('window.selectFiles([["lost.txt",1048585,43]],false,'+JSON.stringify(input)+')');
        await waitNode(()=>lost.received===lost.length);
        assert.deepEqual(lost.bytes,Buffer.alloc(lost.length,43));
        assert.equal(requests.filter(r=>r.method==='POST'&&r.id===lost.id).length,1);
        const registrationsBeforeDrain=requests.filter(r=>r.method==='POST').length;
        await evaluate("window.selectFiles([['drain-legacy.txt',3,42]])");
        await waitNode(()=>requests.filter(r=>r.method==='LEGACY').length===legacyBeforeDrain+1);
        assert.equal(requests.filter(r=>r.method==='POST').length,registrationsBeforeDrain);
        admissionPaused=false;
        await open();
        await waitFor("document.querySelector('[data-test=tus-admission-paused]')===null");

        holdName='cancel.txt';
        await evaluate("window.selectFiles([['cancel.txt',1048599,45]])");
        await waitNode(()=>byName('cancel.txt')?.received===chunk);
        const cancel=byName('cancel.txt');
        await click(cancel.id,'Cancel transfer');await click(cancel.id,'Confirm cancellation');
        await waitNode(()=>!rows.has(cancel.id));
        await waitFor('document.body.innerText.includes("Cancelled on this browser")');
        assert.ok(requests.some(r=>r.method==='DELETE'&&r.id===cancel.id&&r.intent==='cancel'));
        await open();
        await evaluate("document.querySelector('[data-test=tus-transfer-manager] button[aria-expanded]').click()");
        await waitFor('document.body.innerText.includes("Cancelled on this browser")');

        mode='protected';holdProtected=true;
        await open();
        async function unlock(){
            await waitFor("!!document.querySelector('[data-test=vault-toolbar-trigger]')");
            await evaluate("document.querySelector('[data-test=vault-toolbar-trigger]').click()");
            await waitFor("!!document.getElementById('vault-unlock-19')");
            await evaluate("const p=document.getElementById('vault-unlock-19');p.value='fixture vault password';p.dispatchEvent(new Event('input',{bubbles:true}))");
            await waitFor("!document.querySelector('[data-test=vault-toolbar-unlock]').disabled");
            await evaluate("document.querySelector('[data-test=vault-toolbar-unlock]').click()");
            await waitFor("document.querySelector('[data-test=vault-toolbar-trigger]').dataset.vaultState==='unlocked'");
        }
        await unlock();
        await evaluate("window.selectFiles([['secret-name.txt',1048600,46]])");
        await waitNode(()=>[...rows.values()].some(r=>r.encrypted&&r.received===chunk));
        const protectedRow=[...rows.values()].find(r=>r.encrypted);
        await click(protectedRow.id,'Pause browser upload');
        assert.equal(protectedRow.name,null);
        assert.notEqual(protectedRow.meta.filename,'secret-name.txt');
        assert.equal(protectedRow.meta.plaintext_mime,null);
        assert.ok(protectedRow.meta.protected_metadata);
        await open();await unlock();
        await evaluate("document.querySelector('[data-test=tus-transfer-manager] button[aria-expanded]').click()");
        holdProtected=false;
        await click(protectedRow.id,'Resume browser upload');
        await waitNode(()=>protectedRow.received===protectedRow.length);
        assert.equal(createHash('sha256').update(protectedRow.bytes).digest('hex'),protectedRow.meta.expected_sha256);
        assert.equal(protectedRow.bytes.subarray(0,64).toString('base64'),protectedRow.meta.encryption_header);
        assert.equal(requests.filter(r=>r.method==='POST'&&r.id===protectedRow.id).length,1);

        // Large protected upload adopts the verified recovery snapshot and
        // releases its duplicate staging file before the first PATCH.
        holdProtected=true;
        const knownProtected=new Set([...rows.keys()]);
        const stagingNames="(async()=>{const root=await navigator.storage.getDirectory();try{const dir=await (await root.getDirectoryHandle('roxifile-tus-staging-v1')).getDirectoryHandle("+JSON.stringify(scope.instance+'-'+scope.account)+");const names=[];for await(const entry of dir.values())names.push(entry.name);return names.sort();}catch(e){if(e.name==='NotFoundError')return [];throw e;}})()";
        const previousStaging=await evaluate(stagingNames);
        await evaluate("window.selectFiles([['large-private.bin',34603009,49]])");
        await waitNode(()=>[...rows.values()].some(r=>r.encrypted&&!knownProtected.has(r.id)&&r.received===chunk));
        const largeRow=[...rows.values()].find(r=>r.encrypted&&!knownProtected.has(r.id));
        await click(largeRow.id,'Pause browser upload');
        // A prior abrupt navigation may leave recent scoped staging files.
        // This upload must not retain an additional duplicate.
        const newStages=(await evaluate(stagingNames)).filter(name=>!previousStaging.includes(name));
        assert.equal(newStages.length,1);
        const adopted=await evaluate("(async()=>{const db=await new Promise((resolve,reject)=>{const r=indexedDB.open('roxifile-tus-recovery-v1',1);r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(r.error);});try{return await new Promise((resolve,reject)=>{const r=db.transaction('receipts','readonly').objectStore('receipts').get("+JSON.stringify(scope.instance+':'+scope.account+':'+largeRow.id)+");r.onsuccess=()=>resolve({stageFile:r.result.stageFile,privateFile:!!r.result.privateFile});r.onerror=()=>reject(r.error);});}finally{db.close();}})()");
        assert.deepEqual(adopted,{stageFile:newStages[0],privateFile:false});
        // Reload and recover the same physical file, then cancel from the
        // new page. This must not create another stage or reservation.
        await open();await unlock();
        await evaluate("document.querySelector('[data-test=tus-transfer-manager] button[aria-expanded]').click()");
        holdProtected=false;
        await click(largeRow.id,'Resume browser upload');
        await waitNode(()=>largeRow.received===largeRow.length);
        assert.equal(createHash('sha256').update(largeRow.bytes).digest('hex'),largeRow.meta.expected_sha256);
        await waitFor("(async()=>!(await "+stagingNames+").includes("+JSON.stringify(newStages[0])+"))()");
        assert.equal(requests.filter(r=>r.method==='POST'&&r.id===largeRow.id).length,1);
        holdProtected=true;
        // The real File Manager cooperatively releases a paused stage on
        // logout. Local erasure must not cancel the server reservation.
        const seenBeforeLogout=new Set([...rows.keys()]);
        const deletesBeforeLogout=requests.filter(r=>r.method==='DELETE').length;
        await evaluate("window.selectFiles([['logout-private.bin',1048593,51]])");
        await waitNode(()=>[...rows.values()].some(r=>r.encrypted&&!seenBeforeLogout.has(r.id)&&r.received===chunk));
        const logoutRow=[...rows.values()].find(r=>r.encrypted&&!seenBeforeLogout.has(r.id));
        await click(logoutRow.id,'Pause browser upload');
        assert.equal(await evaluate("window.localLogout()"),true);
        await waitFor("document.querySelector('[data-test=tus-transfer-manager]')===null");
        assert.deepEqual(await evaluate(stagingNames),[]);
        assert.equal(rows.has(logoutRow.id),true);
        assert.equal(logoutRow.received,chunk);
        assert.equal(requests.filter(r=>r.method==='DELETE').length,deletesBeforeLogout);
        holdProtected=false;

        mode='legacy';await open();
        const count=requests.filter(r=>r.method==='POST').length;
        const legacyCount=requests.filter(r=>r.method==='LEGACY').length;
        await evaluate("window.selectFiles([['legacy.txt',3,47]])");
        await waitNode(()=>requests.filter(r=>r.method==='LEGACY').length===legacyCount+1);
        assert.equal(requests.filter(r=>r.method==='POST').length,count);
        // A logout fence invalidates the manager before the account changes.
        await evaluate("localStorage.setItem('roxifile.browser-logout-pending.7','fixture'); window.dispatchEvent(new Event('roxifile-browser-copies'))");
        await waitFor("document.querySelector('[data-test=tus-transfer-manager]')===null");
        await evaluate("localStorage.removeItem('roxifile.browser-logout-pending.7');window.dispatchEvent(new Event('roxifile-browser-copies'))");
        assert.equal(await evaluate("document.querySelector('[data-test=tus-transfer-manager]')===null"),true);
        await open();
        await waitFor("!!document.querySelector('[data-test=tus-transfer-manager]')");
        await evaluate("window.switchAccount()");
        await waitFor("document.querySelector('[data-test=tus-transfer-manager]')===null");
    } finally {
        socket?.close();
        if (chrome && chrome.exitCode === null) {
            chrome.kill();
            await once(chrome, 'exit');
        }
        await server.close();
        await rm(directory, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
});

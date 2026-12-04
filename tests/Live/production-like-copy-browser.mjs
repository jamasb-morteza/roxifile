import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const root=process.env.ROXI_SHARING_QA_ROOT;
assert.ok(root===process.cwd() && /^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root));
const cfg=JSON.parse(readFileSync(0,'utf8'));
assert.match(cfg.origin,/^http:\/\/127\.0\.0\.1:\d+$/);
const w='/workspaces/'+cfg.workspace.id;
const name='roxifile-workspace-qa.txt';
const bytes='RoxiFile workspace QA synthetic fixture.\n';
    let chrome, socket;
    try {
        chrome = spawn(process.env.CHROME_BIN, ['--no-sandbox', '--headless', '--disable-gpu', '--disable-background-networking', '--disable-sync', '--no-first-run',
            '--remote-debugging-port=0', `--user-data-dir=${path.join(root, 'tmp/copy-chromium')}`, 'about:blank'],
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
        let { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
        await send('Runtime.enable', {}, sessionId);
        async function evaluate(expression) {
            const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
            assert.equal(result.exceptionDetails, undefined, JSON.stringify(result.exceptionDetails));
            return result.result.value;
        }
        async function waitFor(expression) {
            for (let attempt = 0; attempt < 900; attempt++) {
                if (await evaluate(expression)) return;
                await new Promise(resolve => setTimeout(resolve, 40));
            }
            assert.fail('Browser condition timed out');
        }

        const contexts = {};
        for (const role of ['sender','recipient','guest']) {
            const { browserContextId } = await send('Target.createBrowserContext');
            const { targetId } = await send('Target.createTarget',{url:'about:blank',browserContextId});
            const attached=await send('Target.attachToTarget',{targetId,flatten:true});
            const sid=attached.sessionId;
            contexts[role]=sid;
            await send('Runtime.enable',{},sid);
            await send('Network.enable',{},sid);
            if (!cfg.sessions[role]) continue;
            const cookies=cfg.sessions[role].Cookie.split('; ').map(pair=>{
                const i=pair.indexOf('=');
                return {name:pair.slice(0,i),value:pair.slice(i+1),url:cfg.origin};
            });
            await send('Network.setCookies',{cookies},sid);
        }
        const use=role=>{sessionId=contexts[role];};
        const nav=async(role,url,selector='h1')=>{
            use(role);
            const previous=await evaluate('performance.timeOrigin');
            await send('Page.navigate',{url:cfg.origin+url},sessionId);
            await waitFor('performance.timeOrigin !== '+previous+' && location.pathname === '+JSON.stringify(url.split('?')[0])+' && !!document.querySelector('+JSON.stringify(selector)+')');
        };
        const expr = (f,...args)=>'('+f.toString()+')('+args.map(v=>JSON.stringify(v)).join(',')+')';
        const has = (label,scope='body')=>evaluate(expr((label,scope)=>Array.from(document.querySelectorAll(scope+' button')).some(e=>e.getAttribute('aria-label')===label||e.textContent.trim()===label),label,scope));
        async function click(label,scope='body'){
            await waitFor(expr((label,scope)=>Array.from(document.querySelectorAll(scope+' button')).some(e=>!e.disabled&&(e.getAttribute('aria-label')===label||e.textContent.trim()===label)),label,scope));
            await evaluate(expr((label,scope)=>Array.from(document.querySelectorAll(scope+' button')).find(e=>!e.disabled&&(e.getAttribute('aria-label')===label||e.textContent.trim()===label)).click(),label,scope));
        }
        const change=(selector,value,event='input')=>evaluate(expr((selector,value,event)=>{const e=document.querySelector(selector);e.value=value;e.dispatchEvent(new Event(event,{bubbles:true}));},selector,value,event));
        const dialog='[data-slot=dialog-content]';
        const api=async(role,url,method='GET',body,expected=200)=>{
            use(role);
            const result=await evaluate(expr(async(url,method,body,token)=>{
                const r=await fetch(url,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:body===null?undefined:JSON.stringify(body),redirect:'manual'});
                return {status:r.status,body:await r.text(),cache:r.headers.get('cache-control')};
            },cfg.origin+url,method,body??null,cfg.sessions[role]?.['X-XSRF-TOKEN'] ?? ''));
            assert.equal(result.status,expected,role+' '+method+' unexpected HTTP status');
            return result;
        };


        async function waitOperation(role,id){
            for(let i=0;i<100;i++){
                const data=JSON.parse((await api(role,'/file-operations?ids[]='+id)).body).operations;
                if(data[0]?.status==='completed')return;
                assert.ok(data[0]&&!['failed','cancelled','needs_review'].includes(data[0].status),'Operation failed');
                await new Promise(r=>setTimeout(r,500));
            }
            assert.fail('Operation timed out');
        }
        await nav('sender',w);
        await evaluate(expr((name,bytes)=>{
            const e=document.querySelector('input[type=file]'), data=new DataTransfer();
            data.items.add(new File([bytes],name,{type:'text/plain'}));e.files=data.files;e.dispatchEvent(new Event('change',{bubbles:true}));
        },name,bytes));
        await waitFor(expr(name=>Array.from(document.querySelectorAll('p')).some(p=>p.textContent.trim()===name),name));
        // Read the actual server page props with the current asset version.
        const sourceId=await evaluate(expr(async(name)=>{
            const doc=new DOMParser().parseFromString(await (await fetch(location.href)).text(),'text/html');
            const page=JSON.parse(doc.querySelector('script[data-page]').textContent);
            return page.props.files.data.find(f=>f.name===name).id;
        },name));
        assert.ok(sourceId);
        const share=JSON.parse((await api('sender','/shares','POST',{name:'Copy QA',kind:'files',file_ids:[sourceId],audience:'link',permission:'downloader',download_limit:1},201)).body).share;
        const sharePath=new URL(share.url).pathname;
        await nav('guest',sharePath);
        assert.equal(await evaluate("!document.querySelector('[data-save-url]')"),true);
        await nav('recipient',sharePath);
        await click('Save to my library');
        await waitFor("!document.querySelector('#save-submit').disabled");
        assert.equal(await evaluate("document.querySelector('#save-connection').options.length"),1);
        assert.equal(await evaluate("Array.from(document.querySelector('#save-folder').options).some(o=>o.textContent==='QA restricted')"),false);
        await change('#save-folder',String(cfg.workspace.destination),'change');
        await change('#save-connection',String(cfg.identities.recipient.connectionId),'change');
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        await click('Save','#save-form');
        await waitFor("document.querySelector('#save-message').textContent.includes('File saved to your library.')");
        const data=JSON.parse((await api('recipient','/file-operations')).body).operations;
        const op=data.find(o=>o.operation==='copy'||o.type==='copy');
        assert.ok(op,'Copy operation missing');
        const copyId=op.file_id;
        assert.ok(copyId&&copyId!==sourceId);
        assert.deepEqual(JSON.parse((await api('sender','/file-operations?ids[]='+op.operation_id)).body).operations,[]);
        assert.deepEqual(JSON.parse((await api('recipient',sharePath+'/quota')).body),{remaining:0});
        await api('sender','/shares/'+share.id,'DELETE',null,204);
        await api('sender',w+'/files/'+sourceId,'DELETE',null,204);
        await nav('recipient','/files?directory_id='+cfg.workspace.destination,'#app');
        await waitFor(expr(name=>document.body.innerText.includes(name),name));
        const download=JSON.parse((await api('recipient','/files/'+copyId+'/prepare-download','POST',{},202)).body);
        await waitOperation('recipient',download.operation_id);
        assert.equal((await api('recipient','/files/'+copyId+'/download?operation_id='+download.operation_id)).body,bytes);
        console.log('PASS actual destination UI, independent copy after source trash and link revocation, exact recipient bytes and scoped operations');
    } finally {
        socket?.close();
        if (chrome && chrome.exitCode === null) {
            chrome.kill();
            await once(chrome,'exit');
        }
    }


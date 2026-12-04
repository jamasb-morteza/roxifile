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
            '--remote-debugging-port=0', `--user-data-dir=${path.join(root, 'tmp/request-chromium')}`, 'about:blank'],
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
        for (const role of ['sender','recipient','guest','other']) {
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

        const settings={name:'QA request literal',description:'QA upload only',expires_at:new Date(Date.now()+86400000).toISOString(),max_files:1,max_file_mib:1,max_total_mib:1,password:'qa-fixture-password'};
        await nav('sender','/file-requests');
        await click('New file request');
        await change(dialog+' input',settings.name);
        await change(dialog+' textarea',settings.description);
        await change(dialog+' select',String(cfg.workspace.root),'change');
        await change(dialog+' input[type=password]',settings.password);
        await evaluate(expr(scope=>{const fields=document.querySelectorAll(scope+' input[type=number]');for(const e of fields){e.value='1';e.dispatchEvent(new Event('input',{bubbles:true}));}},dialog));
        await click('Save',dialog);
        await waitFor(expr(()=>document.body.innerText.includes('File request saved')));
        const requestPath=await evaluate(expr(scope=>new URL(document.querySelector(scope+' input[readonly]').value).pathname,dialog));
        assert.match(requestPath,/^\/r\/[a-f0-9]{64}$/);
        await click('Done',dialog);
        const second=JSON.parse((await api('sender','/file-requests','POST',{...settings,name:'QA secondary',password:null,directory_id:cfg.workspace.root,connection_id:cfg.identities.sender.connectionId},201)).body).request;
        assert.equal(second.id,2,'Fresh database must contain exactly two request IDs');
        const requestId=1;
        await nav('recipient','/file-requests');
        await api('recipient','/file-requests/'+requestId+'/submissions','GET',null,404);
        await api('recipient','/file-requests/'+requestId,'DELETE',null,404);
        await nav('guest',requestPath);
        assert.equal(await evaluate("!!document.querySelector('#unlock')"),true);
        assert.equal(await evaluate("document.body.innerText.includes('QA request')"),false);
        const headers=await evaluate(expr(async p=>{const r=await fetch(p);return Object.fromEntries(['cache-control','referrer-policy','x-frame-options','content-security-policy','x-robots-tag'].map(k=>[k,r.headers.get(k)]));},requestPath));
        assert.match(headers['cache-control'],/no-store/);
        assert.equal(headers['referrer-policy'],'no-referrer');
        assert.equal(headers['x-frame-options'],'DENY');
        assert.match(headers['content-security-policy'],/default-src 'none'/);
        assert.match(headers['x-robots-tag'],/noindex/);
        await change('#password','incorrect-fixture');
        await click('Unlock','#unlock');
        await waitFor(expr(()=>document.querySelector('#message').textContent.includes('Incorrect')));
        await change('#password',settings.password);
        await click('Unlock','#unlock');
        await waitFor("!!document.querySelector('#upload')");
        assert.equal(await evaluate("document.querySelector('h1').textContent.trim()==='QA request literal'"),true);
        assert.equal(await evaluate("document.body.innerText.includes('QA restricted')"),false);
        await nav('other',requestPath);
        assert.equal(await evaluate("!!document.querySelector('#unlock') && !document.querySelector('#upload')"),true);
        await send('Network.setCookies',{cookies:[{name:'locale',value:'fa',url:cfg.origin}]},sessionId);
        await nav('other',requestPath);
        assert.equal(await evaluate("document.documentElement.lang==='fa' && document.documentElement.dir==='rtl'"),true);
        assert.equal(await evaluate("!!document.querySelector('#unlock')"),true);
        use('guest');
        console.log('PASS owner UI creation, guest password/session isolation, headers, Persian RTL and isolated owner access');

        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        await send('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]},sessionId);
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        assert.equal(await evaluate("getComputedStyle(document.documentElement).getPropertyValue('--bg').trim()"),'#10141d');
        await evaluate("window.qaProgressShown=false;new MutationObserver(()=>{if(!document.querySelector('#progress').hidden)window.qaProgressShown=true;}).observe(document.querySelector('#progress'),{attributes:true,attributeFilter:['hidden']})");
        await change('#sender','QA Guest literal');
        await evaluate(expr((name,bytes)=>{
            const e=document.querySelector('#file'), data=new DataTransfer();
            data.items.add(new File([bytes],name,{type:'text/plain'}));e.files=data.files;e.dispatchEvent(new Event('change',{bubbles:true}));
        },name,bytes));
        await click('Submit file','#upload');
        await waitFor("document.querySelector('#message').textContent.includes('File received successfully')");
        assert.equal(await evaluate('window.qaProgressShown'),true);
        await click('Submit another file');
        await waitFor("document.body.innerText.includes('This file request has reached its submission limit.')");
        await nav('sender','/file-requests');
        await evaluate(expr(name=>Array.from(document.querySelectorAll('strong')).find(e=>e.textContent===name).closest('.space-y-2').querySelector('[aria-label=Submissions]').click(),settings.name));
        await waitFor(expr(name=>document.querySelector('[data-slot=dialog-content]')?.innerText.includes(name),name));
        const history=JSON.parse((await api('sender','/file-requests/'+requestId+'/submissions')).body).submissions.data;
        assert.equal(history.length,1);
        assert.equal(history[0].status,'completed');
        assert.equal(history[0].size,41);
        assert.equal(history[0].sender_name,'QA Guest literal');
        const fileId=history[0].file_id;
        const fileUrl=w+'/files/'+fileId;
        await api('sender',fileUrl+'/prepare','POST',{preview:false},202);
        for(let i=0;i<60;i++){
            const ready=JSON.parse((await api('sender',fileUrl+'/status')).body).ready;
            if(ready)break;
            if(i===59)assert.fail('Owner download did not become ready');
            await new Promise(r=>setTimeout(r,500));
        }
        assert.equal((await api('sender',fileUrl+'/download','POST',{preview:false})).body,bytes);
        console.log('PASS guest upload, count limit, owner history, exact downloaded bytes, mobile dark');
        await api('sender','/file-requests/'+requestId,'PUT',{...settings,password:'qa-rotated-password'});
        await nav('guest',requestPath);
        assert.equal(await evaluate("!!document.querySelector('#unlock')"),true);
        await change('#password','qa-rotated-password');
        await click('Unlock','#unlock');
        await waitFor("!document.querySelector('#unlock') && document.body.innerText.includes('submission limit')");
        await api('sender','/file-requests/'+requestId,'DELETE',null,204);
        const denied=await api('guest',requestPath,'GET',null,404);
        assert.match(denied.cache,/no-store/);
        assert.equal(JSON.parse((await api('sender','/file-requests/'+requestId+'/submissions')).body).submissions.data[0].file_id,fileId);
        console.log('PASS password rotation, revocation and original file preservation');
    } finally {
        socket?.close();
        if (chrome && chrome.exitCode === null) {
            chrome.kill();
            await once(chrome,'exit');
        }
    }


import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { readFileSync, mkdirSync, existsSync } from 'node:fs';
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
            '--remote-debugging-port=0', `--user-data-dir=${path.join(root, 'tmp/share-chromium')}`, 'about:blank'],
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
            assert.fail('Browser condition timed out: '+expression);
        }

        const contexts = {}, contextIds = {};
        for (const role of ['sender','recipient','foreign','guest','other']) {
            const { browserContextId } = await send('Target.createBrowserContext');
            const { targetId } = await send('Target.createTarget',{url:'about:blank',browserContextId});
            const attached=await send('Target.attachToTarget',{targetId,flatten:true});
            const sid=attached.sessionId;
            contexts[role]=sid;
            contextIds[role]=browserContextId;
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



        await nav('sender',w);
        await evaluate(expr((name,bytes)=>{
            const e=document.querySelector('input[type=file]'), data=new DataTransfer();
            data.items.add(new File([bytes],name,{type:'text/plain'}));e.files=data.files;e.dispatchEvent(new Event('change',{bubbles:true}));
        },name,bytes));
        await waitFor(expr(name=>Array.from(document.querySelectorAll('p')).some(p=>p.textContent.trim()===name),name));
        const sourceId=await evaluate(expr(async(name)=>{
            const doc=new DOMParser().parseFromString(await (await fetch(location.href)).text(),'text/html');
            return JSON.parse(doc.querySelector('script[data-page]').textContent).props.files.data.find(f=>f.name===name).id;
        },name));
        assert.ok(sourceId);
        const folderPage='/files?directory_id='+cfg.workspace.root;
        await nav('sender',folderPage,'#app');
        await click('List view');
        await waitFor(expr(name=>Array.from(document.querySelectorAll('[data-test=file-row]')).some(e=>e.textContent.includes(name)),name));
        const openShare=async(selector,name)=>{
            await evaluate(expr((selector,name)=>Array.from(document.querySelectorAll(selector)).find(e=>e.textContent.includes(name)).querySelector('[data-test=entry-menu-button]').click(),selector,name));
            await waitFor("Array.from(document.querySelectorAll('[role=menuitem]')).some(e=>e.textContent.trim()==='Share')");
            await evaluate("Array.from(document.querySelectorAll('[role=menuitem]')).find(e=>e.textContent.trim()==='Share').click()");
            await waitFor("!!document.querySelector('[data-slot=dialog-content] input[type=password]')");
        };
        await openShare('[data-test=file-row]',name);
        await change(dialog+' input[maxlength="100"]','QA public file');
        await change(dialog+' select','link','change');
        await change(dialog+' input[type=number]','1');
        await change(dialog+' input[type=password]','qa-fixture-password');
        await click('Save',dialog);
        await waitFor("!!document.querySelector('[data-slot=dialog-content] input[readonly]')");
        const publicPath=await evaluate("new URL(document.querySelector('[data-slot=dialog-content] input[readonly]').value).pathname");
        assert.match(publicPath,/^\/s\/[a-f0-9]{64}$/);
        await click('Done',dialog);
        await nav('guest',publicPath);
        assert.equal(await evaluate("!!document.querySelector('#unlock') && !document.querySelector('[data-transfer]')"),true);
        await change('#password','incorrect-fixture');
        await click('Unlock','#unlock');
        await waitFor("document.querySelector('#message').textContent.includes('Incorrect')");
        await change('#password','qa-fixture-password');
        await click('Unlock','#unlock');
        await waitFor("!!document.querySelector('[data-preview=\"1\"]')");
        await nav('other',publicPath);
        assert.equal(await evaluate("!!document.querySelector('#unlock') && !document.querySelector('[data-transfer]')"),true);
        await send('Network.setCookies',{cookies:[{name:'locale',value:'fa',url:cfg.origin}]},sessionId);
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        await send('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]},sessionId);
        await nav('other',publicPath);
        assert.equal(await evaluate("document.documentElement.dir==='rtl' && document.documentElement.scrollWidth<=innerWidth"),true);
        assert.equal(await evaluate("getComputedStyle(document.documentElement).getPropertyValue('--bg').trim()"),'#10141d');
        use('guest');
        // Real HTTP middleware, with the unlocked guest's exact cookies but
        // cross-site fetch metadata and no CSRF token. Never print cookies.
        const {cookies}=await send('Network.getCookies',{urls:[cfg.origin+publicPath]},sessionId);
        assert.ok(cookies.length);
        const cookieHeader=cookies.map(c=>c.name+'='+c.value).join('; ');
        for(const action of ['prepare','download']){
            const blocked=await fetch(cfg.origin+publicPath+'/files/'+sourceId+'/'+action,{
                method:'POST',redirect:'manual',headers:{Cookie:cookieHeader,Origin:'https://cross-site.invalid','Sec-Fetch-Site':'cross-site',Accept:'application/json','Content-Type':'application/json'},
                body:JSON.stringify({preview:true}),
            });
            assert.equal(blocked.status,419);
            assert.match(blocked.headers.get('cache-control'),/no-store/);
            await blocked.body?.cancel();
        }
        console.log('PASS cross-site HTTP forgery attempts denied even with unlocked guest cookies');
        await click('Preview');
        await waitFor("!!document.querySelector('[data-prepared-submit]')");
        assert.equal(await evaluate("document.querySelector('#remaining-transfers').textContent.trim()"),'1');
        const preview=await evaluate(expr(async()=>{
            const form=document.querySelector('[data-prepared-submit]').form;
            const r=await fetch(form.action,{method:'POST',body:new FormData(form)});
            return {status:r.status,body:await r.text(),disposition:r.headers.get('content-disposition'),cache:r.headers.get('cache-control')};
        }));
        assert.equal(preview.status,200);assert.equal(preview.body,bytes);assert.match(preview.disposition,/^inline;/);assert.match(preview.cache,/no-store/);
        await click('Refresh remaining transfers');
        await waitFor("document.querySelector('#remaining-transfers').textContent.trim()==='0' && Array.from(document.querySelectorAll('[data-transfer]')).every(b=>b.disabled)");
        console.log('PASS actual owner share dialog, public password and session isolation, RTL mobile dark, preview bytes and exhausted UI');
        await nav('sender','/shares');
        await waitFor("document.body.innerText.includes('QA public file')");
        await click('Activity');
        await waitFor("document.querySelector('[data-slot=dialog-content]')?.innerText.includes('preview')");
        await evaluate("document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))");
        await waitFor("!document.querySelector('[data-slot=dialog-content]')");
        await click('Revoke share');
        await click('Revoke share',dialog);
        await waitFor("document.body.innerText.includes('revoked')");
        use('guest');
        await click('Refresh remaining transfers');
        await waitFor("document.querySelector('#quota-message').textContent.includes('Access denied') && document.querySelector('#remaining-transfers').textContent.trim()==='—'");
        await nav('sender','/files','#app');
        await click('List view');
        await waitFor("Array.from(document.querySelectorAll('[data-test=directory-row]')).some(e=>e.textContent.includes('Workspace QA'))");
        await openShare('[data-test=directory-row]','Workspace QA');
        await change(dialog+' input[maxlength="100"]','QA private folder');
        await change(dialog+' input[type=email]',cfg.email);
        await change(dialog+' select:has(option[value=viewer])','viewer','change');
        await click('Save',dialog);
        await waitFor("!!document.querySelector('[data-slot=dialog-content] input[readonly]')");
        const privatePath=await evaluate("new URL(document.querySelector('[data-slot=dialog-content] input[readonly]').value).pathname");
        await click('Done',dialog);
        await nav('guest',privatePath);
        assert.equal(await evaluate("document.body.innerText.includes('Sign in with the invited')"),true);
        await nav('foreign',privatePath);
        assert.equal(await evaluate("document.body.innerText.includes('Sign in with the invited')"),true);
        await nav('recipient',privatePath);
        assert.equal(await evaluate("document.querySelector('h1').textContent.trim()==='QA private folder' && document.body.innerText.includes('Preview access')"),true);
        assert.equal(await evaluate("!document.querySelector('[data-save-url]') && !document.querySelector('[data-preview=\"0\"]')"),true);
        assert.equal(await evaluate(expr(name=>document.body.innerText.includes(name),name)),true);
        assert.equal(await evaluate("!!document.querySelector('[data-preview=\"1\"]')"),true);
        await api('recipient',privatePath+'/files/'+sourceId+'/prepare','POST',{preview:false},403);
        await api('recipient',privatePath+'?directory_id='+cfg.workspace.outside,'GET',null,404);
        await evaluate("Array.from(document.querySelectorAll('a')).find(e=>e.textContent.trim()==='QA open').click()");
        await waitFor("document.body.innerText.includes('QA page 50')");
        assert.equal(await evaluate("document.body.innerText.includes('QA page 51')"),false);
        await evaluate("Array.from(document.querySelectorAll('a')).find(e=>e.textContent.trim()==='Next').click()");
        await waitFor("document.body.innerText.includes('QA page 51')");
        assert.equal(await evaluate("document.body.innerText.includes('QA page 01')"),false);
        await evaluate("Array.from(document.querySelectorAll('a')).find(e=>e.textContent.trim()==='Previous').click()");
        await waitFor("document.body.innerText.includes('QA page 01')");
        await evaluate("Array.from(document.querySelectorAll('a')).find(e=>e.textContent.trim()==='Shared folder').click()");
        await waitFor(expr(name=>document.body.innerText.includes(name),name));
        await nav('sender','/shares');
        await click('Edit share');
        await change(dialog+' input[maxlength="100"]','QA updated folder');
        await change(dialog+' select:has(option[value=viewer])','downloader','change');
        await click('Save',dialog);
        await waitFor("!!document.querySelector('[data-slot=dialog-content] input[readonly]')");
        assert.equal(await evaluate("new URL(document.querySelector('[data-slot=dialog-content] input[readonly]').value).pathname"),privatePath);
        await click('Done',dialog);
        await nav('recipient',privatePath);
        await click('Download');
        await waitFor("!!document.querySelector('[data-prepared-submit]')");
        const downloadPath=path.join(root,'tmp/share-downloads');
        mkdirSync(downloadPath,{recursive:true});
        await send('Browser.setDownloadBehavior',{behavior:'allow',browserContextId:contextIds.recipient,downloadPath});
        const point=await evaluate("(()=>{const b=document.querySelector('[data-prepared-submit]');b.scrollIntoView({block:'center'});const r=b.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2};})()");
        await send('Input.dispatchMouseEvent',{type:'mousePressed',button:'left',clickCount:1,...point},sessionId);
        await send('Input.dispatchMouseEvent',{type:'mouseReleased',button:'left',clickCount:1,...point},sessionId);
        for(let i=0;i<200&&!existsSync(path.join(downloadPath,name));i++)await new Promise(r=>setTimeout(r,50));
        assert.equal(readFileSync(path.join(downloadPath,name),'utf8'),bytes);
        console.log('PASS owner audit/revoke, private populated folder, scoped navigation, 51-directory pagination, edit and actual browser attachment');
    } finally {
        socket?.close();
        if(chrome&&chrome.exitCode===null){chrome.kill();await once(chrome,'exit');}
    }


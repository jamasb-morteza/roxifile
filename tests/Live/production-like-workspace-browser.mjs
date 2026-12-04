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
            '--remote-debugging-port=0', `--user-data-dir=${path.join(root, 'tmp/workspace-chromium')}`, 'about:blank'],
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
            assert.fail('Timed out: ' + expression + '; ' + await evaluate('document.body.innerText'));
        }

        const contexts = {};
        for (const role of ['sender','recipient','foreign']) {
            const { browserContextId } = await send('Target.createBrowserContext');
            const { targetId } = await send('Target.createTarget',{url:'about:blank',browserContextId});
            const attached=await send('Target.attachToTarget',{targetId,flatten:true});
            const sid=attached.sessionId;
            contexts[role]=sid;
            await send('Runtime.enable',{},sid);
            await send('Network.enable',{},sid);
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
            },cfg.origin+url,method,body??null,cfg.sessions[role]['X-XSRF-TOKEN']));
            assert.equal(result.status,expected,role+' '+method+' '+url+' '+result.body.slice(0,200));
            return result;
        };
        async function memberRole(role){
            await api('sender',w+'/members','POST',{email:cfg.email,role},204);
            await nav('recipient',w);
            await waitFor(expr(role=>document.body.innerText.includes(role),role));
        }
        await nav('sender',w);
        await waitFor(expr(()=>document.body.innerText.includes('Workspace QA')));
        assert.equal(await has('Workspace settings'),true);
        assert.equal(await has('New folder'),true);
        await nav('recipient','/workspaces');
        await nav('foreign','/workspaces');
        await api('foreign',w,'GET',null,404);
        await api('recipient',w,'GET',null,404);
        const invited=await api('sender',w+'/members','POST',{email:cfg.email,role:'viewer'},202);
        const invitation=JSON.parse(invited.body).id;
        await api('foreign','/workspaces/invitations/'+invitation+'/respond','POST',{decision:'accept'},404);
        await nav('recipient','/workspaces');
        await click('Accept invitation');
        await waitFor(expr(()=>document.body.innerText.includes('Open workspace')&&!document.body.innerText.includes('Accept invitation')));
        await nav('recipient',w);
        assert.equal(await has('Upload'),false);
        assert.equal(await has('New folder'),false);
        assert.equal(await has('Workspace settings'),false);
        await api('recipient',w+'/folders','POST',{name:'forbidden'},403);
        console.log('PASS real browser invitation acceptance, viewer controls and foreign session isolation');
        await memberRole('downloader');
        assert.equal(await has('Upload'),false);
        await memberRole('uploader');
        await click('New folder');
        await change(dialog+' input','QA created');
        await click('Save',dialog);
        await waitFor(expr(()=>document.body.innerText.includes('QA created')&&!document.querySelector('[data-slot=dialog-content]')));
        await evaluate(expr((name,bytes)=>{
            const e=document.querySelector('input[type=file]'), data=new DataTransfer();
            data.items.add(new File([bytes],name,{type:'text/plain'})); e.files=data.files;e.dispatchEvent(new Event('change',{bubbles:true}));
        },name,bytes));
        await waitFor(expr(()=>document.body.innerText.includes('Upload requested')||document.body.innerText.includes('roxifile-workspace-qa.txt')));
        await waitFor(expr(name=>Array.from(document.querySelectorAll('p')).some(p=>p.textContent.trim()===name),name));
        await click('Download');
        await waitFor(expr(()=>document.body.innerText.includes('Open prepared file')));
        const fileUrl=await evaluate(expr(w=>Array.from(document.querySelectorAll('form')).map(f=>new URL(f.action).pathname).find(p=>p.startsWith(w+'/files/')&&p.endsWith('/download')).replace(/\/download$/,''),w));
        const downloaded=await api('recipient',fileUrl+'/download','POST',{preview:false});
        assert.equal(downloaded.body,bytes);
        assert.match(downloaded.cache,/no-store/);
        await api('recipient',fileUrl+'/download','POST',{preview:true});
        await api('recipient',fileUrl,'PATCH',{name:'Forbidden'},403);
        const quota=await evaluate(expr(async(url,token)=>{
            const f=new FormData();f.append('file',new File(['x'.repeat(256)],'over-quota.txt',{type:'text/plain'}));
            const r=await fetch(url,{method:'POST',headers:{Accept:'application/json','X-XSRF-TOKEN':token},body:f});return r.status;
        },cfg.origin+w+'/files',cfg.sessions.recipient['X-XSRF-TOKEN']));
        assert.equal(quota,422);
        console.log('PASS real upload/download/preview bytes, owner quota and uploader restriction');

        await memberRole('editor');
        await api('recipient',w+'/folders/'+cfg.workspace.movable,'PATCH',{name:'QA renamed'},204);
        await api('recipient',w+'/folders/'+cfg.workspace.movable,'PATCH',{directory_id:cfg.workspace.open},204);
        await api('recipient',w+'/folders/'+cfg.workspace.movable,'PATCH',{directory_id:cfg.workspace.outside},404);
        await api('recipient',fileUrl,'PATCH',{directory_id:cfg.workspace.restricted},204);
        await nav('sender',w+'?directory_id='+cfg.workspace.restricted);
        await click('Folder access');
        await waitFor(expr(()=>document.body.innerText.includes('No explicit folder restrictions.')));
        await change(dialog+' select',String(cfg.identities.recipient.userId),'change');
        await evaluate(expr(scope=>{const e=document.querySelectorAll(scope+' select')[1];e.value='viewer';e.dispatchEvent(new Event('change',{bubbles:true}));},dialog));
        await click('Save',dialog);
        await waitFor(expr(()=>document.body.innerText.includes('Remove restriction')));
        await click('Close',dialog);
        await nav('recipient',w+'?directory_id='+cfg.workspace.restricted);
        await waitFor(expr(name=>document.body.innerText.includes(name),name));
        assert.equal(await has('Download'),false);
        assert.equal(await has('Upload'),false);
        assert.equal(await has('Edit file'),false);
        await api('recipient',fileUrl+'/download','POST',{preview:false},403);
        await click('File discussion');
        await waitFor(expr(()=>!!document.querySelector('[data-slot=dialog-content] textarea')));
        await change(dialog+' textarea','QA <b>literal discussion</b>');
        await click('Post comment',dialog);
        await waitFor(expr(()=>document.body.innerText.includes('QA <b>literal discussion</b>')));
        await nav('recipient',w);
        await api('sender',w+'/folders/'+cfg.workspace.restricted+'/access/'+cfg.identities.recipient.userId,'PUT',{maximum_role:'none'},204);
        await nav('recipient',w);
        await waitFor(expr(()=>!document.body.innerText.includes('QA restricted')));
        await api('recipient',fileUrl+'/comments','GET',null,404);
        await api('recipient',w+'?directory_id='+cfg.workspace.restricted,'GET',null,404);
        await memberRole('manager');
        await evaluate(expr(()=>Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim().startsWith('Members')).click()));
        await waitFor(expr(()=>document.body.innerText.includes('Invite member')));
        await api('recipient',w+'/folders/'+cfg.workspace.restricted+'/access','GET',null,403);
        await api('recipient',w+'/members','POST',{email:'foreign@qa.invalid',role:'manager'},403);
        await api('sender',w+'/folders/'+cfg.workspace.restricted+'/access/'+cfg.identities.recipient.userId,'PUT',{maximum_role:null},204);
        await nav('recipient',w+'?directory_id='+cfg.workspace.restricted);
        await waitFor(expr(name=>document.body.innerText.includes(name),name));
        await api('recipient',w+'/comments','POST',{body:'Workspace QA discussion'},204);
        await nav('sender',w);
        await evaluate(expr(()=>Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim().startsWith('Activity')).click()));
        await waitFor(expr(()=>document.body.innerText.includes('Workspace QA discussion')));
        await click('Mark as read');
        await api('recipient','/locale','POST',{locale:'fa'},0);
        await nav('recipient',w);
        await waitFor("document.documentElement.dir==='rtl'");
        await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
        await evaluate("localStorage.setItem('appearance','dark')");
        await nav('recipient',w);
        await waitFor("document.documentElement.classList.contains('dark')");
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
        console.log('PASS editor folder moves, ACL dialog, denial, discussion, manager ceiling, unread activity and Persian mobile dark');
        await api('sender',w+'/members/'+cfg.identities.recipient.userId,'DELETE',null,204);
        await api('recipient',fileUrl+'/download','POST',{preview:true},404);
        await api('sender',w,'DELETE',null,204);
        await api('sender',w,'GET',null,404);
        console.log('PASS membership revocation and archive');
    } finally {
        socket?.close();
        if (chrome && chrome.exitCode === null) {
            chrome.kill();
            await once(chrome,'exit');
        }
    }


import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile, stat } from 'node:fs/promises';
import path from 'node:path';

const root = process.env.ROXI_SHARING_QA_ROOT;
assert.ok(root === process.cwd() && /^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root));
const url = new URL(process.argv[2]);
assert.match(url.href, /^http:\/\/127\.0\.0\.1:\d+\/p\/[a-f0-9]{64}$/);
const profile = await mkdtemp(path.join(root, 'tmp/guest-player-'));
let chrome, socket;
try {
    chrome = spawn(process.env.CHROME_BIN, ['--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--remote-debugging-port=0', '--autoplay-policy=no-user-gesture-required', '--user-data-dir='+profile, 'about:blank'], {stdio:['ignore','ignore','pipe']});
    const endpoint = await new Promise((resolve, reject) => {
        chrome.once('error', reject);
        chrome.once('exit', () => reject(new Error('Chromium exited')));
        chrome.stderr.on('data', chunk => {
            const match = String(chunk).match(/DevTools listening on (ws:\/\/[^\s]+)/);
            if (match) resolve(match[1]);
        });
    });
    socket = new WebSocket(endpoint);
    await once(socket,'open');
    let sequence=0;
    const pending=new Map();
    socket.addEventListener('message', event=>{
        const response=JSON.parse(event.data);
        if(pending.has(response.id)){pending.get(response.id)(response);pending.delete(response.id);}
    });
    function send(method,params={},sessionId){
        return new Promise((resolve,reject)=>{
            const id=++sequence;
            const timer=setTimeout(()=>{pending.delete(id);reject(new Error(method+' timed out'));},10000);
            pending.set(id,response=>{clearTimeout(timer);if(response.error)reject(new Error(response.error.message));else resolve(response.result);});
            socket.send(JSON.stringify({id,method,params,sessionId}));
        });
    }
    const {targetId}=await send('Target.createTarget',{url:'about:blank'});
    const {sessionId}=await send('Target.attachToTarget',{targetId,flatten:true});
    async function evaluate(expression){
        const result=await send('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true,userGesture:true},sessionId);
        assert.equal(result.exceptionDetails,undefined);
        return result.result.value;
    }
    async function waitFor(expression){
        for(let attempt=0;attempt<200;attempt++){
            if(await evaluate(expression))return;
            await new Promise(resolve=>setTimeout(resolve,40));
        }
        assert.fail('Guest player condition timed out: '+expression);
    }
    await send('Page.navigate',{url:url.href},sessionId);
    await waitFor('!!document.querySelector("[data-track]")');
    await waitFor('document.querySelector("header img")?.naturalWidth===600');
    await evaluate('document.querySelector("[data-track]").click()');
    await waitFor('!document.querySelector("#audio").hidden && document.querySelector("#audio").readyState>=2');
    await waitFor('document.querySelector("#audio").currentTime>0');
    assert.equal(await evaluate('document.querySelector("#audio").duration'),1);
    await evaluate('document.querySelector("#audio").pause();document.querySelector("#audio").currentTime=0.5');
    await waitFor('!document.querySelector("#audio").seeking && Math.abs(document.querySelector("#audio").currentTime-0.5)<0.05');
    assert.equal(await evaluate('document.querySelector("#previous").disabled && document.querySelector("#next").disabled'),true);
    await send('Emulation.setDeviceMetricsOverride',{width:390,height:844,mobile:true,deviceScaleFactor:1},sessionId);
    await send('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]},sessionId);
    assert.equal(await evaluate('document.documentElement.scrollWidth<=innerWidth'),true);
    assert.equal(await evaluate('getComputedStyle(document.documentElement).getPropertyValue("--bg").trim()'),'#10141d');
    console.log('PASS actual anonymous guest player: decoded WAV, playback, seek, artwork, mobile dark and single-track navigation');
    await writeFile(path.join(root,'guest-player-ready'),'ready');
    for(let attempt=0;attempt<200;attempt++){
        if(await stat(path.join(root,'guest-player-revoked')).then(()=>true,()=>false))break;
        if(attempt===199)assert.fail('Revocation checkpoint timed out');
        await new Promise(resolve=>setTimeout(resolve,50));
    }
    await send('Network.enable',{},sessionId);
    await send('Network.setCacheDisabled',{cacheDisabled:true},sessionId);
    await evaluate('document.querySelector("#audio").load()');
    await waitFor('document.querySelector("#audio").error!==null');
    await waitFor('document.querySelector("#message").textContent==="Access denied or file unavailable."');
    await evaluate('document.querySelector("[data-track]").click()');
    await waitFor('document.querySelector("#audio").hidden && document.querySelector("#message").textContent==="Access denied or file unavailable."');
    console.log('PASS open guest player reports native media error and denied prepare after owner revocation');
} finally {
    socket?.close();
    if(chrome&&chrome.exitCode===null){chrome.kill();await once(chrome,'exit');}
    await rm(profile,{recursive:true,force:true});
}


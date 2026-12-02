import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { mkdir, mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const build = path.resolve(import.meta.dirname, '../../public/build');
const engines = [
    ['Chromium', process.env.CHROME_BIN],
    ['Firefox', process.env.FIREFOX_BIN],
    ['WebKitGTK', process.env.WEBKIT_BIN],
];

for (const [engine, executable] of engines) {
    test(engine + ' mounts the built offline shell and enforces its script policy', {
        skip: !executable,
        timeout: 60000,
    }, async () => {
        const directory = await mkdtemp(path.join(tmpdir(), 'roxi-offline-csp-'));
        const profile = path.join(directory, 'profile');
        await mkdir(profile, {mode:0o700});
        const token = randomBytes(24).toString('hex');
        const shell = await readFile(path.join(build,'resources/offline.html'),'utf8');
        assert.match(shell, /http-equiv="Content-Security-Policy"/i, 'build the current application before running this test');
        let report;
        const outcome = new Promise(resolve => { report = resolve; });
        const server = createServer(async (req,res) => {
            try {
                const url = new URL(req.url,'http://127.0.0.1');
                if (url.pathname === '/qa/'+token && req.method === 'GET') {
                    // Only the disposable test response contains these parser-inserted probes.
                    res.setHeader('Content-Type','text/html; charset=UTF-8');
                    res.setHeader('Cache-Control','no-store');
                    res.end(shell.replace('</body>',
                        '<script>window.qaInlineExecuted=true;</script>'+
                        '<button id="qa-handler" onclick="window.qaHandlerExecuted=true">QA</button>'+
                        '<script type="module" src="/probe/'+token+'.js"></script></body>'));
                    return;
                }
                if (url.pathname === '/probe/'+token+'.js' && req.method === 'GET') {
                    res.setHeader('Content-Type','application/javascript');
                    res.end(`const deadline=performance.now()+15000;
                        while(!document.querySelector('#browser-downloads')?.textContent?.trim() && performance.now()<deadline) await new Promise(r=>setTimeout(r,100));
                        document.getElementById('qa-handler').click();
                        await new Promise(r=>setTimeout(r,100));
                        await fetch('/result/${token}',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
                            mounted:document.querySelector('#browser-downloads')?.textContent?.includes('No browser downloads are available')===true,
                            inlineBlocked:window.qaInlineExecuted!==true,
                            handlerBlocked:window.qaHandlerExecuted!==true
                        })});`);
                    return;
                }
                if (url.pathname === '/result/'+token && req.method === 'POST') {
                    let body='';
                    for await(const chunk of req) {
                        body+=chunk;
                        if(body.length>1024) throw new Error('Oversized report');
                    }
                    report(JSON.parse(body));
                    res.end('OK');
                    return;
                }
                // Serve only the already compiled public asset directory.
                if (req.method==='GET' && /^\/build\/assets\/[a-zA-Z0-9._-]+$/.test(url.pathname)) {
                    const filename=path.basename(url.pathname);
                    const ext=path.extname(filename);
                    const mime={'.js':'application/javascript','.css':'text/css','.woff':'font/woff','.woff2':'font/woff2','.png':'image/png','.svg':'image/svg+xml'}[ext]??'application/octet-stream';
                    res.setHeader('Content-Type',mime);
                    res.setHeader('X-Content-Type-Options','nosniff');
                    res.end(await readFile(path.join(build,'assets',filename)));
                    return;
                }
                res.statusCode=404;
                res.end();
            } catch {
                res.statusCode=500;
                res.end();
            }
        });
        let browser, timer, exit;
        try {
            server.listen(0,'127.0.0.1');
            await once(server,'listening');
            const url='http://127.0.0.1:'+server.address().port+'/qa/'+token;
            const args=engine==='Chromium'
                ? ['--headless','--disable-gpu','--no-sandbox','--disable-background-networking','--no-first-run','--user-data-dir='+profile,url]
                : engine==='Firefox'
                    ? ['--headless','--no-remote','--profile',profile,url]
                    : ['--',executable,'--profile-dir='+profile,'--enable-sandbox',url];
            browser=spawn(engine==='WebKitGTK'?'dbus-run-session':executable,args,{
                detached:true,
                stdio:['ignore','ignore','pipe'],
                env:{...process.env,HOME:directory,XDG_CONFIG_HOME:path.join(directory,'config'),
                    XDG_DATA_HOME:path.join(directory,'data'),XDG_CACHE_HOME:path.join(directory,'cache'),
                    WEBKIT_DISABLE_DMABUF_RENDERER:'1',NO_PROXY:'127.0.0.1',no_proxy:'127.0.0.1',
                    HTTP_PROXY:'',HTTPS_PROXY:'',ALL_PROXY:'',http_proxy:'',https_proxy:'',all_proxy:''},
            });
            let diagnostics='';
            browser.stderr.on('data',chunk=>{diagnostics=(diagnostics+chunk).slice(-2000);});
            exit=once(browser,'exit');
            const result=await Promise.race([
                outcome,
                exit.then(([code,signal])=>{throw new Error('Browser exited '+code+'/'+signal+' '+diagnostics);}),
                new Promise((_,reject)=>{timer=setTimeout(()=>reject(new Error('Offline CSP result timed out '+diagnostics)),35000);}),
            ]);
            assert.deepEqual(result,{mounted:true,inlineBlocked:true,handlerBlocked:true});
        } finally {
            clearTimeout(timer);
            if(browser && browser.exitCode===null && browser.signalCode===null) {
                try{process.kill(-browser.pid,'SIGTERM');}catch{}
                const force=setTimeout(()=>{try{process.kill(-browser.pid,'SIGKILL');}catch{}},3000);
                try{await exit;}finally{clearTimeout(force);}
            }
            server.closeAllConnections();
            await new Promise(resolve=>server.close(resolve));
            await rm(directory,{recursive:true,force:true,maxRetries:10,retryDelay:100});
        }
    });
}

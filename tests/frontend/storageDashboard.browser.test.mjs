import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

test('storage dashboard renders quota and cleanup summaries and edits scoped connection limits at desktop and mobile widths', {
    skip: !process.env.CHROME_BIN,
    timeout: 60000,
}, async () => {
    const { createServer } = await import('vite');
    const { default: vue } = await import('@vitejs/plugin-vue');
    const { default: tailwindcss } = await import('@tailwindcss/vite');
    const root = path.resolve(import.meta.dirname, '../..');
    const directory = await mkdtemp(path.join(tmpdir(), 'roxifile-storage-layout-'));
    const server = await createServer({
        configFile: false,
        root,
        cacheDir: path.join(directory, 'vite'),
        plugins: [vue(), tailwindcss(), {
            name: 'preview-test-localization',
            configureServer(server) {
                server.middlewares.use(async (req, res, next) => {
                        if (req.url !== '/__storage_layout') return next();
                        res.setHeader('Content-Type', 'text/html');
                        res.end(await server.transformIndexHtml(req.url, `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="app"></div><script type="module">
                            import { createApp, h, reactive } from 'vue';
                            import '/resources/css/app.css';
                            import StorageDashboard from '/resources/js/pages/files/StorageDashboard.vue';
                            import StoragePlacementPreview from '/resources/js/components/StoragePlacementPreview.vue';
                            import StorageCopies from '/resources/js/components/StorageCopies.vue';
                            import { SidebarProvider } from '/resources/js/components/ui/sidebar';
                            import { pageState } from '@inertiajs/vue3';
                            const row={id:1,label:'Personal storage account with a very long name to test truncation',bytes:800,count:7,trash_bytes:200};
                            const group={rows:[row],remaining_groups:2,remaining_bytes:100,remaining_count:3,remaining_trash_bytes:0};
                            const state=reactive({storage:{
                                generated_at:'2026-12-05T00:00:00Z',
                                connection_quotas:{data:[{id:1,name:'Example storage chat',status:'connected',used_bytes:900,limit_bytes:1000,remaining_bytes:100,effective_remaining_bytes:0,warning_percent:70,revision:2}],current_page:1,last_page:1,total:1,prev_page_url:null,next_page_url:null},
                                quota:{file_bytes:900,import_bytes:100,unpublished_upload_bytes:200,used_bytes:1200,
                                    operation_temp_bytes:120,ingress_temp_bytes:240,temp_bytes:360,active_operations:4,active_file_operations:2,reserved_imports:1,reserved_uploads:1,
                                    limit_bytes:1000,temp_limit_bytes:500,active_limit:10,remaining_bytes:0,remaining_temp_bytes:140},
                                stored:{bytes:600,count:6},trash:{bytes:200,count:2},other:{bytes:100,count:2},
                                accounts:group,connections:group,folders:group,
                                types:{...group,rows:[{...row,id:'pdf',label:'pdf'}]},
                                largest:[{id:7,uuid:'fixture',name:'Very long filename without any spaces '.repeat(8),bytes:600,type:'pdf'}],
                                temporary_operations:[{operation:'download',bytes:120,count:2}],
                                duplicates:{groups:2,extra_files:3,potential_bytes:200}
                            }});
                            const actualFetch=window.fetch.bind(window);
                            window.quotaRequests=[];
                            window.quotaResponse=204;
                            const placement={revision:1,rules:[{name:'Images',encryption_mode:'none',file_type:'image',directory_id:null,min_bytes:null,max_bytes:null,destinations:[1,2]}],connections:[{id:1,name:'Primary chat',available:true,method:'personal',encryption_mode:'none',remaining_bytes:5},{id:2,name:'Fallback chat',available:true,method:'personal',encryption_mode:'none',remaining_bytes:100}],connections_truncated:false,folders:[],folders_truncated:false,remaining_bytes:100,max_upload_bytes:100};
                            const preview=reactive({files:[]});
                            window.placementRequests=[];
                            window.openPlacement=()=>{preview.files=[new File(['123456'],'private-preview.png',{type:'image/png'})];};
                            window.placementConfirmed=null;
                            const copyState=reactive({open:false,files:[]});
                            window.openStorageCopy=()=>{copyState.files=[{id:7,name:'original.txt',size:6,connection_id:1}];copyState.open=true;};
                            window.openStorageHistory=()=>{copyState.files=[];copyState.open=true;};
                            const treePlan={batch:'11111111-1111-4111-8111-111111111111',name:'Large folder',admitted:3,total:21,cancelled:false};
                            window.showTreePlan=false;
                            window.copyCalls=[];
                            const receipt={id:99,batch:'fixture',source_id:7,file_id:8,name:'copy-original.txt',destination:'Fallback chat',status:'completed',progress:100,source_trashed:false,verification_id:null,verification_status:null,readback_completed:false};


                            window.fetch=async (input,options)=>{
                                const url=new URL(typeof input==='string'?input:input.url,location.origin);
                                if(url.pathname.startsWith('/storage-copies')){
                                    window.copyCalls.push({path:url.pathname,method:options.method,scope:options.headers['X-Roxifile-Offline-Scope'],body:options.body?JSON.parse(options.body):null});
                                    if(url.pathname.endsWith('/advance')){treePlan.admitted+=3;return Response.json({copies:[receipt],plans:[treePlan]},{status:202});}
                                    if(url.pathname.endsWith('/cancel')){treePlan.cancelled=true;return new Response(null,{status:204});}
                                    if(url.pathname.endsWith('/verify')){receipt.verification_id=101;receipt.verification_status='completed';receipt.readback_completed=true;return Response.json({operation_id:101},{status:202});}
                                    if(url.pathname.endsWith('/retire')){receipt.source_trashed=true;return new Response(null,{status:204});}
                                    return Response.json({copies:[receipt],...(window.showTreePlan?{plans:[treePlan]}:{})},{status:options.method==='POST'?202:200});
                                }
                                if(url.pathname==='/storage-placement'){
                                    window.placementRequests.push({method:options.method,scope:options.headers['X-Roxifile-Offline-Scope'],body:options.body?JSON.parse(options.body):null});
                                    if(options.method==='PUT'){Object.assign(placement,JSON.parse(options.body));placement.revision++;return new Response(null,{status:204});}
                                    return Response.json(placement);
                                }
                                if(url.pathname!=='/storage-dashboard/connections/1/quota')return actualFetch(input,options);
                                window.quotaRequests.push({method:options.method,scope:options.headers['X-Roxifile-Offline-Scope'],body:JSON.parse(options.body)});
                                return new Response(null,{status:window.quotaResponse});
                            };
                            window.switchAccount=()=>{const id=pageState.auth.user.id+1;pageState.auth={user:{id}};pageState.offlineScope={instance:'a'.repeat(64),account:(id===2?'c':'d').repeat(64)};};
                            window.setRtl=()=>{pageState.locale='fa';document.documentElement.dir='rtl';document.documentElement.lang='fa';};
                            window.setEmpty=()=>{
                                state.storage={...state.storage,connection_quotas:{data:[],current_page:1,last_page:1,total:0},quota:{...state.storage.quota,file_bytes:0,import_bytes:0,unpublished_upload_bytes:0,used_bytes:0,operation_temp_bytes:0,ingress_temp_bytes:0,temp_bytes:0,active_operations:0,active_file_operations:0,reserved_imports:0,reserved_uploads:0,remaining_bytes:1000,remaining_temp_bytes:500},stored:{count:0,bytes:0},trash:{count:0,bytes:0},other:{count:0,bytes:0},
                                accounts:{rows:[],remaining_groups:0,remaining_bytes:0,remaining_count:0,remaining_trash_bytes:0},connections:{rows:[],remaining_groups:0,remaining_bytes:0,remaining_count:0,remaining_trash_bytes:0},folders:{rows:[],remaining_groups:0,remaining_bytes:0,remaining_count:0,remaining_trash_bytes:0},types:{rows:[],remaining_groups:0,remaining_bytes:0,remaining_count:0,remaining_trash_bytes:0},largest:[],temporary_operations:[],duplicates:{groups:0,extra_files:0,potential_bytes:0}};
                            };
                            createApp({render:()=>h(SidebarProvider,{},()=>h('main',{class:'min-w-0 w-full'},[h(StorageDashboard,state),h(StoragePlacementPreview,{files:preview.files,directoryId:null,unlocked:[],maxUploadBytes:100,connectedIds:[1,2],onClose:()=>preview.files=[],onConfirm:(files,decisions,mode)=>{window.placementConfirmed={decisions,mode};preview.files=[];}}),h(StorageCopies,{open:copyState.open,files:copyState.files,directoryId:null,onClose:()=>copyState.open=false,onChanged:()=>{}})]))}).mount('#app');
                            window.ready=true;
                        </script></body></html>`));
                    });
            },
            enforce: 'pre',
            resolveId(id) {
                if (id === '@inertiajs/vue3') return '\0storage-test-inertia';
            },
            load(id) {
                if (id === '\0storage-test-inertia') return `
                    import { reactive, h } from 'vue';
                    export const pageState=reactive({locale:'en',auth:{user:{id:1}},offlineScope:{instance:'a'.repeat(64),account:'b'.repeat(64)}});
                    export const usePage=()=>({props:pageState});
                    export const Head=()=>null;
                    export const Link={props:['href'],setup(props,{slots}){return ()=>h('a',{href:typeof props.href==='string'?props.href:props.href?.url},slots.default?.());}};
                    export const router={reload(options){window.refreshProps=options.only;options.onFinish?.();}};
                `;
            },
        }],
        optimizeDeps: {
            noDiscovery: true,
            include: ['vue', '@inertiajs/vue3', '@lucide/vue', 'vue-sonner', '@vueuse/core', 'clsx', 'class-variance-authority', 'reka-ui', 'tailwind-merge'],
        },
        resolve: { alias: { '@': path.join(root, 'resources/js') } },
        server: { host: '127.0.0.1', port: 0 },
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
        await send('Page.navigate', { url: `http://127.0.0.1:${server.httpServer.address().port}/__storage_layout` }, sessionId);
        await waitFor('window.ready === true');
        await waitFor('!!document.querySelector("[data-test=storage-dashboard]")');
        for (const viewport of [{ width: 1280, height: 900, mobile: false }, { width: 390, height: 844, mobile: true }]) {
            await send('Emulation.setDeviceMetricsOverride', { ...viewport, deviceScaleFactor: 1 }, sessionId);
            await evaluate('new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))');
            assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth+1'),true,JSON.stringify(await evaluate(`({width:innerWidth,scrollWidth:document.documentElement.scrollWidth,overflow:Array.from(document.querySelectorAll('body *')).map(el=>({tag:el.tagName,cls:el.getAttribute('class'),left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width})).filter(el=>el.right>innerWidth+2||el.left < -2).slice(0,20)})`)));
            assert.equal(await evaluate('document.body.innerText.includes("A storage or transfer quota has been reached.")'),true);
        }
        assert.equal(await evaluate('Array.from(document.querySelectorAll("a")).some(a=>a.href.includes("duplicates_only=1"))'),true);
        assert.equal(await evaluate('Array.from(document.querySelectorAll("a")).some(a=>a.href.includes("file=fixture"))'),true);
        await evaluate('Array.from(document.querySelectorAll("button")).find(button=>button.textContent.trim()==="Refresh").click()');
        assert.deepEqual(await evaluate('window.refreshProps'),['storage']);
        assert.equal(await evaluate('document.body.innerText.includes("Connection quota warning")'),true);
        const clickText=label=>evaluate(`Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim()===${JSON.stringify(label)}).click()`);
        await clickText('Edit quota');
        await waitFor('!!document.querySelector("#quota-amount")');
        await evaluate(`(() => {const input=document.querySelector('#quota-amount');input.value='1500';input.dispatchEvent(new Event('input',{bubbles:true}));})()`);
        await clickText('Save');
        await waitFor('window.quotaRequests.length===1');
        assert.deepEqual(await evaluate('window.quotaRequests[0]'),{method:'PUT',scope:'b'.repeat(64),body:{limit_bytes:1500,warning_percent:70,revision:2}});
        await waitFor('!document.querySelector("#quota-amount")');
        await evaluate('window.quotaResponse=409');
        await clickText('Edit quota');
        await waitFor('!!document.querySelector("#quota-amount")');
        await clickText('Save');
        await waitFor('document.body.innerText.includes("Quota settings changed. Close this dialog and refresh.")');
        await evaluate('window.switchAccount()');
        await waitFor('!document.querySelector("#quota-amount")');
        await clickText('Manage rules');
        await waitFor(`!!document.querySelector('input[aria-label="Rule name"]')`);
        await evaluate(`(() => {const input=document.querySelector('input[aria-label="Rule name"]');input.value='Images first';input.dispatchEvent(new Event('input',{bubbles:true}));})()`);
        await clickText('Save');
        await waitFor('window.placementRequests.some(request=>request.method==="PUT")');
        assert.equal(await evaluate('window.placementRequests.find(request=>request.method==="PUT").scope'), 'c'.repeat(64));
        assert.equal(await evaluate('window.placementRequests.find(request=>request.method==="PUT").body.rules[0].name'),'Images first');
        await waitFor(`!document.querySelector('input[aria-label="Rule name"]')`);
        await evaluate('window.openPlacement()');
        await waitFor('Array.from(document.querySelectorAll("select")).some(select=>Array.from(select.options).some(option=>option.text==="Choose encryption mode"))');
        assert.equal(await evaluate('Array.from(document.querySelectorAll("button")).find(b=>b.textContent.trim()==="Confirm destinations and upload").disabled'),true);
        await evaluate(`(() => {const select=Array.from(document.querySelectorAll('select')).find(select=>Array.from(select.options).some(option=>option.text==='Choose encryption mode'));select.value='none';select.dispatchEvent(new Event('change',{bubbles:true}));})()`);
        await waitFor('document.body.innerText.includes("Fallback destination")&&document.body.innerText.includes("Fallback chat")');
        await clickText('Confirm destinations and upload');
        await waitFor('window.placementConfirmed!==null');
        assert.equal(await evaluate('window.placementConfirmed.decisions[0].connectionId'),2);
        assert.equal(await evaluate('window.placementConfirmed.mode'),'none');
        assert.equal(await evaluate('JSON.stringify(window.placementRequests).includes("private-preview.png")'),false);
        // Clear success status by simulating an account change.
        await evaluate('window.openPlacement();');
        await waitFor('document.body.innerText.includes("Choose encryption mode")');
        await evaluate('window.switchAccount();');
        await waitFor('!document.body.innerText.includes("Choose encryption mode")');
        await evaluate('window.openStorageCopy()');
        await waitFor('Array.from(document.querySelectorAll("select")).some(select=>Array.from(select.options).some(option=>option.text==="Fallback chat"))');
        await evaluate(`(() => {const select=Array.from(document.querySelectorAll('select')).find(select=>Array.from(select.options).some(option=>option.text==='Fallback chat'));select.value='2';select.dispatchEvent(new Event('change',{bubbles:true}));})()`);
        await clickText('Queue independent copies');
        await waitFor('document.body.innerText.includes("Recent storage copies")');
        assert.equal(await evaluate('window.copyCalls.find(call=>call.method==="POST").body.connection_id'),2);
        assert.equal(await evaluate('window.copyCalls.find(call=>call.method==="POST").body.entries[0].source_id'),7);
        assert.equal(await evaluate('Array.from(document.querySelectorAll("button")).some(b=>b.textContent.trim()==="Retire original to Trash")'),false);
        await clickText('Verify destination');
        await waitFor('document.body.innerText.includes("Destination readback completed")');
        await evaluate('window.confirm=()=>false');
        await clickText('Retire original to Trash');
        assert.equal(await evaluate('window.copyCalls.some(call=>call.path.endsWith("/retire"))'),false);
        await evaluate('window.confirm=()=>true');
        await clickText('Retire original to Trash');
        await waitFor('document.body.innerText.includes("Original previously moved to Trash")');
        assert.equal(await evaluate('window.copyCalls.find(call=>call.path.endsWith("/retire")).body.verification_id'),101);
        await evaluate('document.querySelector("[data-test=close-storage-copies]").click()');
        await waitFor('!document.body.innerText.includes("Recent storage copies")');
        await evaluate('window.showTreePlan=true;window.openStorageHistory()');
        await waitFor('document.body.innerText.includes("Recent folder migrations")');
        await clickText('Open migration');
        await waitFor('document.body.innerText.includes("3/21 Files admitted")');
        await clickText('Continue folder migration');
        await waitFor('document.body.innerText.includes("6/21 Files admitted")');
        assert.equal(await evaluate('window.copyCalls.find(call=>call.path.endsWith("/advance")).body.cursor'),3);
        await clickText('Cancel remaining entries');
        await waitFor('document.body.innerText.includes("Remaining entries cancelled")');
        await evaluate('document.querySelector("[data-test=close-storage-copies]").click()');
        await waitFor('!document.body.innerText.includes("Recent storage copies")');
        await evaluate('window.setRtl()');
        await waitFor('document.documentElement.dir==="rtl"&&document.body.innerText.includes("نمای کلی ذخیره‌سازی")');
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth+1'),true);
        await evaluate('window.setEmpty()');
        await waitFor('!document.querySelector("[role=status]")');
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth+1'),true);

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

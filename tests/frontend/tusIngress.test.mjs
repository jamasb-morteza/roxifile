import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { createTusIngress, identifyTusSource, sameTusScope, TUS_CHUNK_BYTES, TusIngressError, takeRegisteredTusSource } from '../../resources/js/lib/tusIngress.ts';

const id = '4a8292cc-7ff8-4a46-9550-a97d408942e7';
const scope = {instance:'a'.repeat(64),account:'b'.repeat(64)};
const destination = {connectionId:7,directoryId:9,filename:'نام.txt',mode:'none'};
const signal = () => new AbortController().signal;
const headers = extra => ({'Tus-Resumable':'1.0.0',...extra});
const response = (status,extra) => new Response(null,{status,headers:headers(extra)});
const sha = bytes => createHash('sha256').update(bytes).digest('hex');
const client = (check=()=>{}) => createTusIngress({scope,cookie:()=> 'XSRF-TOKEN=fixture%20token',check});

test('known-length creation encodes UTF-8 metadata and rejects redirects and foreign paths', async t => {
    const source = new Blob(['hello']);
    const calls=[];
    t.mock.method(globalThis,'fetch',async (path,options)=>{
        calls.push({path,options});
        return response(201,{Location:'/files/tus/'+id,'Upload-Offset':'0'});
    });
    const receipt=await client().create(source,destination,signal());
    assert.deepEqual(receipt,{id,length:5,sha256:sha('hello'),encrypted:false,scope});
    const {path,options}=calls[0];
    assert.equal(path,'/files/tus');
    assert.equal(options.headers['Upload-Length'],'5');
    assert.equal(options.headers['Upload-Metadata'],'connection_id Nw==,filename '+Buffer.from(destination.filename).toString('base64')+',directory_id OQ==');
    assert.equal(options.headers['X-Roxifile-Offline-Scope'],scope.account);
    assert.equal(options.headers['X-XSRF-TOKEN'],'fixture token');
    assert.equal(options.credentials,'same-origin');
    assert.equal(options.redirect,'error');
    assert.equal(options.body,undefined);
    globalThis.fetch.mock.mockImplementation(async ()=>response(201,{Location:'https://evil.example/files/tus/'+id,'Upload-Offset':'0'}));
    await assert.rejects(client().create(source,destination,signal()));
});

test('resume verifies source, uses HEAD, sends bounded checksummed chunks and reconciles a committed conflict', async t => {
    const data=Buffer.alloc(TUS_CHUNK_BYTES*2+17,42);
    const source=new Blob([data]);
    const receipt={id,scope,encrypted:false,...await identifyTusSource(source,()=>{})};
    let committed=256;
    let conflict=true;
    const offsets=[], progress=[];
    t.mock.method(globalThis,'fetch',async (path,o)=>{
        assert.equal(path,'/files/tus/'+id);
        if(o.method==='HEAD') return response(204,{'Upload-Length':String(data.length),'Upload-Offset':String(committed)});
        assert.equal(o.method,'PATCH');
        const offset=Number(o.headers['Upload-Offset']);
        assert.equal(offset,committed);
        const bytes=Buffer.from(o.body);
        assert.ok(bytes.length<=TUS_CHUNK_BYTES);
        assert.deepEqual(bytes,data.subarray(offset,offset+bytes.length));
        assert.equal(o.headers['Upload-Checksum'],'sha256 '+createHash('sha256').update(bytes).digest('base64'));
        offsets.push(offset);
        committed+=bytes.length;
        if(conflict){conflict=false;return response(409,{});}
        return response(204,{'Upload-Offset':String(committed)});
    });
    await client().resume(receipt,source,signal(),offset=>progress.push(offset));
    assert.deepEqual(offsets,[256,256+TUS_CHUNK_BYTES]);
    assert.deepEqual(progress,[256,256+TUS_CHUNK_BYTES,data.length]);
});

test('network loss never recreates receipt; explicit resume after disconnect starts at committed HEAD', async t => {
    const data=Buffer.alloc(TUS_CHUNK_BYTES+10,7);
    const source=new Blob([data]);
    const receipt={id,scope,encrypted:false,...await identifyTusSource(source,()=>{})};
    let committed=0, disconnect=true;
    const methods=[];
    t.mock.method(globalThis,'fetch',async (_,o)=>{
        methods.push(o.method);
        if(o.method==='HEAD') return response(204,{'Upload-Length':String(data.length),'Upload-Offset':String(committed)});
        assert.equal(Number(o.headers['Upload-Offset']),committed);
        committed+=o.body.byteLength;
        if(disconnect){disconnect=false;throw new TypeError('network lost');}
        return response(204,{'Upload-Offset':String(committed)});
    });
    const uploader=client();
    await assert.rejects(uploader.resume(receipt,source,signal()));
    await uploader.resume(receipt,source,signal());
    assert.deepEqual(methods,['HEAD','PATCH','HEAD','PATCH']);
    assert.equal(committed,data.length);
});

test('wrong same-length bytes, changed account, malformed HEAD and aborted request fail closed', async t => {
    const source=new Blob(['hello']);
    const receipt={id,scope,encrypted:false,...await identifyTusSource(source,()=>{})};
    let calls=0;
    t.mock.method(globalThis,'fetch',async ()=>{calls++;return response(204,{'Upload-Length':'5','Upload-Offset':'6'});});
    await assert.rejects(client().resume(receipt,new Blob(['world']),signal()),/does not match/);
    await assert.rejects(client().resume({...receipt,scope:{...scope,account:'c'.repeat(64)}},source,signal()),/scope changed/);
    const abort=new AbortController();abort.abort();
    await assert.rejects(client().resume(receipt,source,abort.signal),{name:'AbortError'});
    assert.equal(calls,0);
    await assert.rejects(client().resume(receipt,source,signal()),/Invalid upload offset/);
    assert.equal(calls,1);
    assert.equal(sameTusScope(scope,{...scope,instance:'d'.repeat(64)}),false);
});

test('encrypted registration uses exact ciphertext digest and does not send plaintext metadata', async t => {
    const bytes=Buffer.alloc(80,19); bytes.write('ROXIF001');
    bytes.writeBigUInt64BE(0n,40); bytes.writeBigUInt64BE(7n,48); bytes.writeUInt32BE(TUS_CHUNK_BYTES,56); bytes.writeUInt32BE(0,60);
    const source=new Blob([bytes]);
    let body;
    t.mock.method(globalThis,'fetch',async (path,o)=>{
        assert.equal(path,'/files/tus/register'); body=JSON.parse(o.body);
        return response(201,{Location:'/files/tus/'+id,'Upload-Offset':'0'});
    });
    const metadata={version:1,salt:'opaque',iv:'opaque',ciphertext:'opaque'};
    const receipt=await client().create(source,{...destination,mode:'contents_and_metadata',filename:'opaque-id',metadata},signal());
    assert.equal(receipt.encrypted,true);
    assert.deepEqual(body,{length:80,connection_id:7,directory_id:9,filename:'opaque-id',encryption_header:bytes.subarray(0,64).toString('base64'),expected_sha256:sha(bytes),protected_metadata:metadata,plaintext_mime:null});
    await assert.rejects(client().create(source,{...destination,mode:'contents_and_metadata',filename:'opaque-id'},signal()),/Protected metadata required/);
    await assert.rejects(client().create(new Blob([Buffer.alloc(80)]),{...destination,mode:'contents'},signal()),/Invalid encrypted/);
});

test('server rejection and failed registration never downgrade or replay creation', async t=>{
    let calls=0;
    t.mock.method(globalThis,'fetch',async ()=>{calls++;return response(403,{});});
    await assert.rejects(client().create(new Blob(['hello']),destination,signal()),e=>e instanceof TusIngressError && e.status===403);
    assert.equal(calls,1);
});

test('explicit admission pause is distinct from ambiguous registration and never retries creation', async t=>{
    const methods=[];
    t.mock.method(globalThis,'fetch',async(path,o)=>{
        methods.push([path,o.method]);
        return response(503,{'Roxi-Tus-Admission':'paused'});
    });
    await assert.rejects(client().create(new Blob(['hello']),destination,signal()),e=>e instanceof TusIngressError && e.status===503 && e.admissionPaused===true);
    assert.deepEqual(methods,[['/files/tus','POST']]);
    globalThis.fetch.mock.mockImplementation(async()=>response(503,{}));
    await assert.rejects(client().create(new Blob(['hello']),destination,signal()),e=>e instanceof TusIngressError && !e.admissionPaused);
});

test('pause aborts only browser ingress and a new signal resumes from HEAD', async t => {
    const source=new Blob([Buffer.alloc(TUS_CHUNK_BYTES+10,7)]);
    const receipt={id,scope,encrypted:false,...await identifyTusSource(source,()=>{})};
    const pause=new AbortController();
    let committed=0, calls=[];
    t.mock.method(globalThis,'fetch',async (_,o)=>{
        calls.push(o.method);
        if(o.method==='HEAD') return response(204,{'Upload-Length':String(source.size),'Upload-Offset':String(committed)});
        assert.equal(o.method,'PATCH');
        assert.equal(Number(o.headers['Upload-Offset']),committed);
        committed+=o.body.byteLength;
        if(committed===TUS_CHUNK_BYTES) pause.abort();
        return response(204,{'Upload-Offset':String(committed)});
    });
    const uploader=client();
    await assert.rejects(uploader.resume(receipt,source,pause.signal),{name:'AbortError'});
    await uploader.resume(receipt,source,signal());
    assert.deepEqual(calls,['HEAD','PATCH','HEAD','PATCH']);
    assert.equal(committed,source.size);
});

test('capacity retry honors a bounded delay, reconciles HEAD and never repeats registration', async t=>{
    const source=new Blob(['hello']);
    const receipt={id,scope,encrypted:false,...await identifyTusSource(source,()=>{})};
    let patch=0,committed=0;const calls=[],waits=[];
    t.mock.method(globalThis,'fetch',async(_,o)=>{
        calls.push(o.method);
        if(o.method==='HEAD')return response(204,{'Upload-Length':'5','Upload-Offset':String(committed)});
        if(++patch===1)return response(503,{'Retry-After':'0'});
        committed=5;return response(204,{'Upload-Offset':'5'});
    });
    await client().resume(receipt,source,signal(),()=>{},until=>waits.push(until));
    assert.deepEqual(calls,['HEAD','PATCH','HEAD','PATCH']);
    assert.equal(typeof waits[0],'number');assert.equal(waits[1],null);
});

test('registered source proof is exact, scoped and one-use; no proof for arbitrary blobs or failed registration', async t=>{
    const bytes=Buffer.alloc(80,19);bytes.write('ROXIF001');
    bytes.writeBigUInt64BE(0n,40);bytes.writeBigUInt64BE(7n,48);bytes.writeUInt32BE(TUS_CHUNK_BYTES,56);bytes.writeUInt32BE(0,60);
    const source=new Blob([bytes]);
    t.mock.method(globalThis,'fetch',async()=>response(201,{Location:'/files/tus/'+id,'Upload-Offset':'0'}));
    const receipt=await client().create(source,{...destination,mode:'contents'},signal());
    assert.equal(takeRegisteredTusSource(receipt,new Blob([bytes])),false);
    assert.equal(takeRegisteredTusSource({...receipt,scope:{...scope,account:'c'.repeat(64)}},source),false);
    assert.equal(takeRegisteredTusSource({...receipt,sha256:'c'.repeat(64)},source),false);
    assert.equal(takeRegisteredTusSource(receipt,source),true);
    assert.equal(takeRegisteredTusSource(receipt,source),false);
    globalThis.fetch.mock.mockImplementation(async()=>response(503,{}));
    await assert.rejects(client().create(source,{...destination,mode:'contents'},signal()));
    assert.equal(takeRegisteredTusSource(receipt,source),false);
});

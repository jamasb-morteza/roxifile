import test from 'node:test';
import assert from 'node:assert/strict';
import { crc32, deflateRawSync } from 'node:zlib';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';
import { inspectZip, extractZipSelection, zipPreviewable, ARCHIVE_MAX_BYTES, ARCHIVE_MAX_OUTPUT } from '../../resources/js/lib/zipArchive.ts';
import { buildZipCollection } from '../../resources/js/lib/zipCollection.ts';

const signal=()=>new AbortController().signal;
const encoder=new TextEncoder();
const payload=(s)=>Buffer.from(s);

// Independent ZIP32 fixture writer using node:zlib for CRC and deflate.
// Can generate descriptor records and intentionally contradictory headers.
function fixture(items,{comment='',suffix=Buffer.alloc(0)}={}){
    const records=[],directory=[];
    let offset=0;
    for(const entry of items){
        const name=Buffer.from(entry.name);
        const data=payload(entry.content??'');
        const method=entry.method??0;
        const compressed=entry.compressed??(method===8?deflateRawSync(data):data);
        const size=entry.size??data.length,crc=entry.crc??crc32(data);
        const flags=entry.flags??(0x800|(entry.descriptor?8:0));
        const local=Buffer.alloc(30),central=Buffer.alloc(46);
        local.writeUInt32LE(0x04034b50,0);
        local.writeUInt16LE(20,4);
        local.writeUInt16LE(flags,6);
        local.writeUInt16LE(method,8);
        if(!entry.descriptor){
            local.writeUInt32LE(crc,14);
            local.writeUInt32LE(compressed.length,18);
            local.writeUInt32LE(size,22);
        }
        local.writeUInt16LE(name.length,26);
        const extra=entry.extra??Buffer.alloc(0);
        local.writeUInt16LE(extra.length,28);
        central.writeUInt32LE(0x02014b50,0);
        central.writeUInt16LE(0x314,4);
        central.writeUInt16LE(20,6);
        central.writeUInt16LE(flags,8);
        central.writeUInt16LE(method,10);
        central.writeUInt32LE(crc,16);
        central.writeUInt32LE(compressed.length,20);
        central.writeUInt32LE(size,24);
        central.writeUInt16LE(name.length,28);
        central.writeUInt16LE(extra.length,30);
        central.writeUInt32LE(entry.external??((entry.name.endsWith('/')?0x41ed0000:0x81a40000)>>>0),38);
        central.writeUInt32LE(offset,42);
        let desc=Buffer.alloc(0);
        if(entry.descriptor){
            desc=Buffer.alloc(entry.descriptor==='unsigned'?12:16);
            const start=desc.length===16?4:0;
            if(start)desc.writeUInt32LE(0x08074b50,0);
            desc.writeUInt32LE(crc,start);
            desc.writeUInt32LE(compressed.length,start+4);
            desc.writeUInt32LE(size,start+8);
        }
        const record=Buffer.concat([local,name,extra,compressed,desc]);
        records.push(record);
        directory.push(Buffer.concat([central,name,extra]));
        offset+=record.length;
    }
    const central=Buffer.concat(directory);
    const end=Buffer.alloc(22),note=Buffer.from(comment);
    end.writeUInt32LE(0x06054b50,0);
    end.writeUInt16LE(items.length,8);end.writeUInt16LE(items.length,10);
    end.writeUInt32LE(central.length,12);end.writeUInt32LE(offset,16);end.writeUInt16LE(note.length,20);
    return Uint8Array.from(Buffer.concat([...records,central,end,note,suffix]));
}

test('reads ordinary ZIP32 stored and deflated entries, descriptors, Unicode names and nested selected folders',async()=>{
    const bytes=fixture([
        {name:'docs/'},{name:'docs/متن.txt',content:'سلام',method:8,descriptor:true},
        {name:'docs/nested/empty/'},{name:'docs/nested/notes.txt',content:'notes',method:8,descriptor:'unsigned'},
        {name:'other.txt',content:'not selected'},{name:'zero.txt',content:''},
    ],{comment:'ordinary archive comment'});
    const manifest=inspectZip(bytes);
    assert.equal(manifest.entries.length,6);
    assert.equal(manifest.totalSize,Buffer.byteLength('سلامnotesnot selected'));
    const progress=[];
    const plan=await extractZipSelection(bytes,[0,1,2,3],signal(),(done,total)=>progress.push([done,total]));
    assert.deepEqual(plan.paths,['docs','docs/nested','docs/nested/empty']);
    assert.deepEqual(await Promise.all(plan.files.map(async({file,directory})=>[file.name,directory,await file.text()])),[
        ['متن.txt','docs','سلام'],['notes.txt','docs/nested','notes'],
    ]);
    assert.deepEqual(progress,[[1,4],[2,4],[3,4],[4,4]]);
    const unchecked=await extractZipSelection(bytes,[0,2,3],signal());
    assert.deepEqual(unchecked.files.map(({file})=>file.name),['notes.txt']);
    const folderOnly=await extractZipSelection(bytes,[0],signal());
    assert.deepEqual(folderOnly.paths,['docs']);
    assert.equal(folderOnly.files.length,0);
    const zero=await extractZipSelection(bytes,[5],signal());
    assert.equal(zero.files[0].file.size,0);
    assert.deepEqual(zero.paths,[]);
});

test('accepts existing RoxiFile collection downloads and an empty archive',async()=>{
    const bytes=new Uint8Array(await buildZipCollection([{name:'hello.txt',bytes:encoder.encode('hello')}]).arrayBuffer());
    const plan=await extractZipSelection(bytes,[0],signal());
    assert.equal(await plan.files[0].file.text(),'hello');
    assert.deepEqual(inspectZip(fixture([])).entries,[]);
});

test('rejects traversal, Windows aliases, ambiguous normalized paths and file-directory collisions',()=>{
    for(const names of [
        ['../escape.txt'],['/absolute.txt'],['C:/drive.txt'],['dir\\escape.txt'],
        ['dir/../x'],['dir//x'],['dir/./x'],['dir/CON.txt'],['dir/trailing.'],
        ['dir/x','DIR/y'],['é.txt','e\u0301.txt'],['a','a/b'],['same.txt','same.txt'],
        ['a/','a/'],['a/b','a'],['a\u202e.txt'],['x'.repeat(129)+'.txt'],
    ]){
        assert.throws(()=>inspectZip(fixture(names.map(name=>({name,content:name.endsWith('/')?'':'x'})))),names.join(','));
    }
});

test('rejects symlinks, encryption, ZIP64, unsupported compression, legacy non-ASCII and bad descriptors',()=>{
    for(const entry of [
        {name:'link',content:'../target',external:0xa1ff0000},
        {name:'x',flags:0x801,content:'secret'},
        {name:'x',method:99,content:'x'},
        {name:'é.txt',flags:0,content:'x'},
        {name:'x',extra:Buffer.from([1,0,0,0]),content:'x'},
        {name:'x',extra:Buffer.from([0x75,0x70,0,0]),content:'x'},
    ])assert.throws(()=>inspectZip(fixture([entry])));
    const bytes=fixture([{name:'x',method:8,descriptor:true,content:'abc'}]);
    const entry=inspectZip(bytes).entries[0];
    bytes[entry.offset+entry.compressedSize+4]^=1;
    assert.throws(()=>inspectZip(bytes));
});

test('rejects header mismatches, malformed central directory, overlapping local entries and trailing data',()=>{
    const bytes=fixture([{name:'a.txt',content:'a'},{name:'b.txt',content:'b'}]);
    const change=(mutator)=>{
        const copy=bytes.slice(),v=new DataView(copy.buffer);
        mutator(v,copy);
        assert.throws(()=>inspectZip(copy));
    };
    const central=new DataView(bytes.buffer).getUint32(bytes.length-6,true);
    change((v)=>v.setUint32(18,999,true));
    change((v,b)=>{b[30]=0x7a;});
    change(v=>v.setUint32(central+46+5+42,0,true));
    change(v=>v.setUint32(bytes.length-6,central+1,true));
    change(v=>v.setUint16(bytes.length-22+4,1,true));
    assert.throws(()=>inspectZip(fixture([{name:'x',content:'x'}],{suffix:Buffer.from('extra')})));
    assert.throws(()=>inspectZip(bytes.subarray(0,bytes.length-1)));
});

test('bounds archive bytes, entries, paths, expansion ratio, total declared output and actual decompression',async()=>{
    assert.throws(()=>inspectZip(new Uint8Array(ARCHIVE_MAX_BYTES+1)));
    assert.throws(()=>inspectZip(fixture(Array.from({length:101},(_,i)=>({name:'x'+i,content:''})))));
    assert.throws(()=>inspectZip(fixture([{name:'x',method:8,content:'x'.repeat(100000)}])));
    const block=Buffer.alloc(65536,1);
    assert.throws(()=>inspectZip(fixture(Array.from({length:6},(_,i)=>({name:'big'+i,method:8,compressed:block,size:12*1024*1024})))));
    assert.equal(ARCHIVE_MAX_OUTPUT,64*1024*1024);
    // Declared size is smaller than the real inflation result.
    const bomb=fixture([{name:'x',method:8,content:'0123456789',size:1}]);
    assert.equal(inspectZip(bomb).entries[0].size,1);
    await assert.rejects(extractZipSelection(bomb,[0],signal()));
});

test('never returns a partial extraction if CRC is invalid, selection is invalid or cancelled',async()=>{
    const bytes=fixture([{name:'ok',content:'ok'},{name:'bad',content:'bad',crc:0}]);
    await assert.rejects(extractZipSelection(bytes,[0,1],signal()));
    assert.equal((await extractZipSelection(bytes,[0],signal())).files.length,1);
    for(const ids of [[],[9],[0,0],[-1],[0.5]])await assert.rejects(extractZipSelection(bytes,ids,signal()));
    const abort=new AbortController();
    await assert.rejects(extractZipSelection(bytes,[0,1],abort.signal,()=>abort.abort()),{name:'AbortError'});
});

test('archive eligibility is limited to ZIP MIME, extension and bounded byte size',()=>{
    assert.equal(zipPreviewable({name:'folder.ZIP',size:22,mime_type:'application/zip'}),true);
    for(const file of [
        {name:'x.rar',size:100,mime_type:'application/zip'},
        {name:'x.zip',size:21,mime_type:'application/zip'},
        {name:'x.zip',size:ARCHIVE_MAX_BYTES+1,mime_type:'application/zip'},
        {name:'x.zip',size:100,mime_type:'image/png'},
    ])assert.equal(zipPreviewable(file),false);
});

test('extraction queues only verified files into the original folder and chat, not current picker',async()=>{
    const source=await readFile(new URL('../../resources/js/pages/files/Index.vue',import.meta.url),'utf8');
    const start=source.indexOf('async function enqueueArchivePlan(');
    const end=source.indexOf('\n}',start)+2;
    const script=ts.transpileModule(source.slice(start,end)+'\nthis.enqueueArchivePlan=enqueueArchivePlan;', {compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText;
    let active=true,requests=0,processed=0;
    const cards=[];
    const context={
        archiveFileId:{value:8},folderImportAllowed:()=>true,isUploadScopeActive:()=>active,
        props:{connections:[{id:2,encryption_mode:'none',method:'personal'},{id:3,encryption_mode:'contents'}],max_upload_bytes:100},
        uploadKey:0,uploadCards:{value:cards},uploadScope:{},useTusUpload:()=>true,AbortController,
        vaultUserId:1,offlineScopeHeaders:()=>({'X-Roxifile-Offline-Scope':'scope'}),
        directoriesRoutes:{importMethod:{url:()=>'/directories/import'}},csrfToken:()=>'',refetch:()=>{},toast:{success:()=>{}},t:x=>x,
        processUploadQueue:()=>{processed++;},
        fetch:async(url,options)=>{
            requests++;
            assert.equal(url,'/directories/import');
            assert.equal(options.headers['X-Roxifile-Offline-Scope'],'scope');
            assert.deepEqual(JSON.parse(options.body),{parent_id:7,paths:['nested']});
            return {ok:true,json:async()=>({directories:[{path:'nested',id:10}]})};
        },
    };
    runInNewContext(script,context);
    const plan={paths:['nested'],files:[{file:new File(['abc'],'a.txt'),directory:'nested'},{file:new File(['def'],'b.txt'),directory:null}]};
    assert.equal(await context.enqueueArchivePlan(plan,{id:8,directory_id:7,connection_id:2},signal()),2);
    assert.deepEqual(cards.map(c=>[c.connectionId,c.directoryId,c.name]),[[2,10,'a.txt'],[2,7,'b.txt']]);
    assert.equal(processed,1);
    assert.ok(cards.every(card=>card.archiveScope==='scope'));
    await assert.rejects(context.enqueueArchivePlan(plan,{id:8,directory_id:7,connection_id:3},signal()));
    active=false;
    await assert.rejects(context.enqueueArchivePlan(plan,{id:8,directory_id:7,connection_id:2},signal()));
    assert.equal(cards.length,2);
    assert.equal(requests,1);
    active=true;
    context.fetch=async()=>({ok:true,json:async()=>({directories:[]})});
    await assert.rejects(context.enqueueArchivePlan(plan,{id:8,directory_id:7,connection_id:2},signal()));
    assert.equal(cards.length,2);
    context.fetch=async()=>{active=false;return {ok:true,json:async()=>({directories:[{path:'nested',id:10}]})};};
    await assert.rejects(context.enqueueArchivePlan(plan,{id:8,directory_id:7,connection_id:2},signal()));
    assert.equal(cards.length,2);
});

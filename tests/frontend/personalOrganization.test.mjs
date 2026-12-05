import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';

const helper=await readFile(new URL('../../resources/js/lib/personalOrganization.ts',import.meta.url),'utf8');
const manager=await readFile(new URL('../../resources/js/pages/files/Index.vue',import.meta.url),'utf8');
const dialog=await readFile(new URL('../../resources/js/components/AddToCollection.vue',import.meta.url),'utf8');
const sidebar=await readFile(new URL('../../resources/js/components/AppSidebar.vue',import.meta.url),'utf8');
const load=(source,name,ctx)=>{
    const at=source.indexOf('function '+name+'(');
    const start=source.slice(at-6,at)==='async '?at-6:at;
    const end=source.indexOf('\n}',at)+2;
    assert.ok(at>=0);
    runInNewContext(ts.transpileModule(source.slice(start,end)+'\nthis.'+name+'='+name+';',{compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText,ctx);
    return ctx[name];
};
test('only uploaded plaintext files with storage identity may be organized or recorded in recent history',()=>{
    const eligible={status:'uploaded',encryption_mode:'none',encryption_header:null,metadata_protected:false,connection_id:1};
    const check=load(helper,'canOrganizeFile',{});
    assert.equal(check(eligible),true);
    for(const override of [{status:'pending'},{encryption_mode:'contents'},{encryption_mode:'contents_and_metadata'},{encryption_header:'encrypted'},{metadata_protected:true},{connection_id:null}]){
        assert.equal(check({...eligible,...override}),false);
    }
});
test('organization mutations use the captured server account scope and explicit command, not browser storage or implicit toggles',async()=>{
    const calls=[];
    const context={AbortSignal,document:{cookie:'XSRF-TOKEN=fixture'},store:{url:()=>'/file-organizer'},fetch:async(url,options)=>{
        calls.push([url,{...options.headers},JSON.parse(options.body)]);
        return {ok:true,json:async()=>({organization:{starred_file_ids:[3],starred_directory_ids:[],pins:[],collections:[]}})};
    }};
    const change=load(helper,'changeOrganization',context);
    const signal=new AbortController().signal;
    await assert.rejects(change({operation:'clear_recent'},'bad',signal));
    assert.equal(calls.length,0);
    const scope='a'.repeat(64);
    await change({operation:'star_files',file_ids:[3],enabled:true},scope,signal);
    assert.deepEqual(calls[0],['/file-organizer',{'Accept':'application/json','Content-Type':'application/json','X-XSRF-TOKEN':'fixture','X-Roxifile-Offline-Scope':scope},{operation:'star_files',file_ids:[3],enabled:true}]);
});
test('collection dialog creates a collection and adds the frozen selection in one request',async()=>{
    const events=[],commands=[];
    const ctx={valid:{value:true},props:{fileIds:[2,4],submit:async command=>{commands.push(JSON.parse(JSON.stringify(command)));return true;}},existing:{value:'new'},name:{value:'  Research  '},error:{value:false},emit:(...args)=>events.push(args)};
    await load(dialog,'save',ctx)();
    assert.deepEqual(commands,[{operation:'create_collection',name:'Research',file_ids:[2,4]}]);
    assert.deepEqual(events,[['changed'],['close']]);
    events.length=0;ctx.existing.value='7';
    ctx.props.submit=async command=>{commands.push(JSON.parse(JSON.stringify(command)));ctx.props.fileIds=[];return true;};
    await ctx.save();
    assert.deepEqual(commands[1],{operation:'add_files',collection_id:7,file_ids:[2,4]});
    assert.deepEqual(events,[]);
});
test('file manager integrates organization into both layout menus, bulk actions and explicit opens',()=>{
    assert.equal((manager.match(/@star="toggleFileFavorite\(file\)"/g)||[]).length,2);
    assert.equal((manager.match(/@pin="toggleFolderMark\(dir,'pin_directory'\)"/g)||[]).length,2);
    assert.match(manager,/data-test="bulk-favorite-files"/);
    assert.match(manager,/data-test="bulk-add-collection"/);
    assert.match(manager,/recordRecentFile\(file\);\s*void preview\(file\)/);
    assert.match(sidebar,/pinnedLocations/);
    assert.match(sidebar,/collectionLocations/);
    assert.match(sidebar,/view:'recent'/);
});

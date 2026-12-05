import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';
import { defaultFileManagerView, readFileManagerView, writeFileManagerView, selectFileRange, nextEntry } from '../../resources/js/lib/fileManagerView.ts';

test('display preferences are allowlisted, persisted separately per account, resilient to corrupt or unavailable storage',()=>{
    const values=new Map();
    const storage={getItem:key=>values.get(key)??null,setItem:(key,value)=>values.set(key,value)};
    assert.deepEqual(readFileManagerView(storage,1),defaultFileManagerView());
    writeFileManagerView(storage,1,{view:'list',density:'compact',columns:['size','chat','unknown','size']});
    assert.deepEqual(readFileManagerView(storage,1),{view:'list',density:'compact',columns:['chat','size']});
    assert.deepEqual(readFileManagerView(storage,2),defaultFileManagerView());
    storage.setItem('roxifile.files.view.v2.1','{"view":"invalid","density":9,"columns":["wrong"]}');
    assert.deepEqual(readFileManagerView(storage,1),{view:'grid',density:'comfortable',columns:[]});
    storage.setItem('roxifile.files.view.v2.1','bad JSON');
    assert.deepEqual(readFileManagerView(storage,1),defaultFileManagerView());
    const broken={getItem:()=>{throw new Error('blocked')},setItem:()=>{throw new Error('quota')}};
    assert.deepEqual(readFileManagerView(broken,1),defaultFileManagerView());
    assert.doesNotThrow(()=>writeFileManagerView(broken,1,defaultFileManagerView()));
    assert.deepEqual(readFileManagerView(storage,0),defaultFileManagerView());
});

test('selection follows displayed order, supports shift and additive range, excludes stale IDs and toggles individual files',()=>{
    const page=[20,9,15,3,7];
    assert.deepEqual(selectFileRange(page,[999],null,9,false,false,true),[9]);
    assert.deepEqual(selectFileRange(page,[9,999],9,3,true,false),[9,15,3]);
    assert.deepEqual(selectFileRange(page,[7,20],3,9,true,true),[7,20,9,15,3]);
    assert.deepEqual(selectFileRange(page,[9,3],3,9,false,true),[3]);
    assert.deepEqual(selectFileRange(page,[9],9,3,false,true,true),[9,3]);
    assert.deepEqual(selectFileRange(page,[9,999],99,15,true,false),[15]);
    assert.deepEqual(selectFileRange(page,[9,999],9,999,true,false),[9]);
});

test('list navigation preserves boundaries and grid arrows follow physical geometry in LTR and RTL',()=>{
    const entries=[{key:'d:1',left:0,top:0,width:100,height:100},{key:'f:2',left:110,top:0,width:100,height:100},{key:'f:3',left:0,top:110,width:100,height:100},{key:'f:4',left:110,top:110,width:100,height:100}];
    assert.equal(nextEntry(entries,'d:1','ArrowUp',false,false),'d:1');
    assert.equal(nextEntry(entries,'f:2','ArrowDown',false,false),'f:3');
    assert.equal(nextEntry(entries,'f:4','ArrowDown',false,false),'f:4');
    assert.equal(nextEntry(entries,'f:2','Home',false,false),'d:1');
    assert.equal(nextEntry(entries,'d:1','End',true,false),'f:4');
    assert.equal(nextEntry(entries,'f:2','ArrowDown',true,false),'f:4');
    assert.equal(nextEntry(entries,'f:3','ArrowUp',true,false),'d:1');
    assert.equal(nextEntry(entries,'f:2','ArrowLeft',true,false),'d:1');
    assert.equal(nextEntry(entries,'f:2','ArrowRight',true,true),'d:1');
    assert.equal(nextEntry(entries,'f:2','ArrowLeft',true,true),'f:3');
    assert.equal(nextEntry(entries,'f:99','End',true,false),null);
    assert.equal(nextEntry(entries,'f:2','Enter',true,false),null);
});

const source=await readFile(new URL('../../resources/js/pages/files/Index.vue',import.meta.url),'utf8');
function fn(name,ctx){
    const at=source.indexOf('function '+name+'(');
    const end=source.indexOf('\n}',at)+2;
    assert.ok(at>=0);
    runInNewContext(ts.transpileModule(source.slice(at,end)+'\nthis.'+name+'='+name+';',{compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText,ctx);
    return ctx[name];
}
test('keyboard commands apply only to focused entries and never purge from trash or hijack form controls',()=>{
    class Element {constructor(key){this.dataset=key?{entryKey:key}:{};} getBoundingClientRect(){return {left:0,top:0,width:10,height:10};}}
    const file={id:2},dir={id:1,purging:false};
    const rows=[new Element('d:1'),new Element('f:2')],calls=[];
    const ctx={HTMLElement:Element,props:{filters:{trash:false},directories:[dir]},entryKeys:{value:['d:1','f:2']},listingRegion:{value:{contains:target=>rows.includes(target),querySelectorAll:()=>rows}},
        fileListing:{value:{data:[file]}},selectedIds:{value:[]},selectionAnchor:{value:null},view:{value:'list'},bulkDeleteForm:{processing:false},
        togglePageSelection:checked=>calls.push(['all',checked]),selectFile:id=>calls.push(['select',id]),resetListingSelection:()=>calls.push(['clear']),
        focusEntry:key=>calls.push(['focus',key]),openEntryContext:key=>calls.push(['menu',key]),openDetails:f=>calls.push(['open',f.id]),openDirectory:id=>calls.push(['dir',id]),openRename:(entry,kind)=>calls.push(['rename',entry.id,kind]),
        deleteSelectedFiles:()=>calls.push(['trash']),getComputedStyle:()=>({direction:'ltr'}),nextEntry};
    const handler=fn('onListingKeydown',ctx);
    const press=(key,target,modifiers={})=>{
        const event={key,target,preventDefault(){this.defaultPrevented=true;},...modifiers};
        handler(event);return event.defaultPrevented===true;
    };
    assert.equal(press('a',new Element(),{ctrlKey:true}),false);
    assert.equal(press('a',rows[1],{ctrlKey:true}),true);
    assert.equal(press('Enter',rows[0]),true);
    assert.equal(press('F2',rows[1]),true);
    assert.equal(press('F10',rows[1],{shiftKey:true}),true);
    assert.equal(press('ArrowDown',rows[0],{shiftKey:true}),true);
    assert.equal(press('Delete',rows[1]),true);
    ctx.props.filters.trash=true;
    assert.equal(press('Delete',rows[1]),false);
    assert.equal(press('a',rows[1],{ctrlKey:true}),false);
    assert.deepEqual(calls,[['all',true],['dir',1],['rename',2,'file'],['menu','f:2'],['select',2],['focus','f:2'],['trash']]);
});
test('bulk trash requires confirmation and only current listing IDs; permanent delete confirmation is explicit',()=>{
    const calls=[];let confirm=false;
    const ctx={selectedIds:{value:[1,2]},selectablePageIds:{value:[1,2]},props:{filters:{trash:false}},bulkDeleteForm:{processing:false,post:(url,opts)=>calls.push([url,...ctx.bulkDeleteForm.file_ids])},window:{confirm:()=>confirm},t:x=>x,filesRoutes:{bulkDelete:{url:()=>'/bulk'}},refetch:()=>{}};
    const remove=fn('deleteSelectedFiles',ctx);
    remove();assert.equal(calls.length,0);
    confirm=true;ctx.selectedIds.value=[1,99];remove();assert.equal(calls.length,0);
    ctx.selectedIds.value=[1,2];remove();assert.deepEqual(calls,[['/bulk',1,2]]);
    assert.match(source,/function purgeEntry[\s\S]*?if \(!window\.confirm\(/);
});
test('each list/grid file and folder renders a keyboard target and right-click opens its existing menu',()=>{
    for(const kind of ['file-row','file-card','directory-row','directory-card']){
        const start=source.indexOf('data-test="'+kind+'"');
        const tag=source.slice(start,source.indexOf('>',start));
        assert.match(tag,/:data-entry-key=/);
        assert.match(tag,/:tabindex=/);
        assert.match(tag,/@contextmenu="openEntryContext/);
    }
    assert.equal((source.match(/:context-open="contextEntry === /g)||[]).length,4);
    assert.match(source,/watch\(\(\) => JSON\.stringify\(\[preferenceAccount\.value, props\.directory\?\.id, props\.filters/);
});

test('compact density is an independent pressed toggle alongside both layout buttons',()=>{
    const start=source.indexOf('data-test="view-toggle"');
    const end=source.indexOf('<Sheet v-model:open="filtersOpen">',start);
    const group=source.slice(start,end);
    assert.match(group,/@click="setView\('list'\)"/);
    assert.match(group,/@click="setView\('grid'\)"/);
    assert.match(group,/data-test="compact-view-toggle"/);
    assert.match(group,/:aria-pressed="viewPreferences\.density === 'compact'"/);
    assert.match(group,/@click="setDensity\(viewPreferences\.density !== 'compact'\)"/);
    const ctx={viewPreferences:{value:defaultFileManagerView()},persistView:()=>{}};
    fn('setDensity',ctx)(true);
    assert.equal(ctx.viewPreferences.value.view,'grid');
    assert.equal(ctx.viewPreferences.value.density,'compact');
});

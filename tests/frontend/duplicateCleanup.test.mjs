import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/components/DuplicateCleanup.vue', import.meta.url), 'utf8');
function loadFunction(name, context) {
    const at = source.indexOf('function '+name+'(');
    assert.ok(at >= 0);
    const start = source.slice(at-6,at)==='async '?at-6:at;
    const end = source.indexOf('\n}',at)+2;
    runInNewContext(ts.transpileModule(source.slice(start,end)+'\nthis.'+name+'='+name+';', {compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText,context);
    return context[name];
}

test('retained copy and protected copies cannot be selected, and changing selection clears confirmation',()=>{
    const ctx = {busy:{value:false},snapshot:{value:{truncated:false,files:[{id:1,can_keep:true,can_trash:true},{id:2,can_keep:true,can_trash:true},{id:3,can_keep:true,can_trash:false}]}},keep:{value:1},selected:{value:[]},confirmed:{value:true}};
    ctx.selectable={get value(){return ctx.snapshot.value.files.filter(row=>row.can_trash&&row.id!==ctx.keep.value).map(row=>row.id);}};
    const toggle=loadFunction('toggle',ctx),choose=loadFunction('chooseKeep',ctx),all=loadFunction('selectEligible',ctx);
    toggle(3,true);toggle(1,true);
    assert.equal(ctx.selected.value.length,0);
    toggle(2,true);
    assert.deepEqual(Array.from(ctx.selected.value),[2]);
    assert.equal(ctx.confirmed.value,false);
    ctx.confirmed.value=true;
    choose(2);
    assert.equal(ctx.keep.value,2);
    assert.equal(ctx.selected.value.length,0);
    assert.equal(ctx.confirmed.value,false);
    all();
    assert.deepEqual(Array.from(ctx.selected.value),[1]);
});
test('confirmation submits exact reviewed ids and fingerprint; conflicts invalidate the preview',async()=>{
    const calls=[],events=[];
    const ctx={props:{fileId:7},snapshot:{value:{fingerprint:'reviewed-hash'}},canSubmit:{value:true},owner:10,account:{value:10},epoch:'epoch',browserLogoutEpoch:()=> 'epoch',
        keep:{value:9},selected:{value:[7,8]},confirmed:{value:true},busy:{value:false},error:{value:''},
        requireOfflineWrite:()=>{},offlineScopeHeaders:()=>({'X-Roxifile-Offline-Scope':'scope'}),
        document:{cookie:'XSRF-TOKEN=fixture'},routes:{store:{url:id=>'/files/'+id+'/duplicates'}},AbortSignal,
        start:()=>({signal:new AbortController().signal,valid:()=>true}),t:x=>x,emit:(...args)=>events.push(args),
        close:()=>events.push(['close']),fetch:async(url,options)=>{calls.push([url,JSON.parse(options.body),options.headers]);return {status:409,ok:false};}};
    await loadFunction('cleanup',ctx)();
    assert.equal(calls[0][0],'/files/7/duplicates');
    assert.deepEqual(calls[0][1],{keep_id:9,file_ids:[7,8],fingerprint:'reviewed-hash',confirmed:true});
    assert.equal(calls[0][2]['X-Roxifile-Offline-Scope'],'scope');
    assert.equal(ctx.snapshot.value,undefined);
    assert.equal(ctx.confirmed.value,false);
    assert.equal(ctx.selected.value.length,0);
    assert.deepEqual(events,[['changed',0]]);
    assert.equal(ctx.error.value,'Duplicate group changed. Review it again.');
});

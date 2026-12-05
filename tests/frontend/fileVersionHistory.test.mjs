import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/components/FileVersionHistory.vue', import.meta.url), 'utf8');

function evaluateFunction(name, context) {
    const start = source.indexOf('function ' + name + '(');
    assert.ok(start >= 0);
    const end = source.indexOf('\n}', start) + 2;
    const prefix = source.slice(start - 6, start) === 'async ' ? 'async ' : '';
    const fn = prefix + source.slice(start,end);
    runInNewContext(ts.transpileModule(fn + '\nthis.' + name + ' = ' + name + ';', {
        compilerOptions: {target: ts.ScriptTarget.ES2022},
    }).outputText,context);
    return context[name];
}

test('version comparison uses stored checksum and exact byte size and does not infer a match without a checksum', () => {
    const context = { current: {value:{id:1,size:5,checksum:'hash'}}, t: value=>value };
    const compare = evaluateFunction('compare',context);
    assert.equal(compare({id:1,size:5,checksum:'hash'}),'');
    assert.equal(compare({id:2,size:5,checksum:'hash'}),'Same stored checksum and size');
    assert.equal(compare({id:2,size:6,checksum:'hash'}),'Different stored checksum or size');
    assert.equal(compare({id:2,size:5,checksum:null}),'Checksum comparison unavailable');
});

test('restore and append submit the exact observed revision and current ID; stale responses reload', async () => {
    const payloads = [];
    let conflict = false;
    let loaded = 0;
    let changed = 0;
    const updated = {revision:8,current_file_id:2,versions:[],candidates:[]};
    const context = {
        history: {value:{revision:7,current_file_id:1,versions:[],candidates:[]}},
        busy:{value:false}, selected:{value:'2'}, restoreTarget:{value:null},
        open:{value:true}, error:{value:''}, props:{fileId:1},
        start:()=>({signal:new AbortController().signal,valid:()=>true}),
        routes:{update:{url:id=>'/files/'+id+'/versions'}},
        document:{cookie:'XSRF-TOKEN=fixture'},
        fetch:async (url,options)=>{
            payloads.push([url,JSON.parse(options.body)]);
            return conflict ? {status:409,ok:false} : {status:200,ok:true,json:async()=>updated};
        },
        load:async()=>{loaded++;}, emit:()=>{changed++;}, t:value=>value,
    };
    const change = evaluateFunction('change',context);
    await change('append',2);
    assert.deepEqual(payloads[0],['/files/1/versions',{operation:'append',file_id:2,expected_revision:7,expected_current_file_id:1}]);
    assert.equal(context.history.value,updated);
    assert.equal(changed,1);
    conflict=true;
    await change('restore',1);
    assert.deepEqual(payloads[1][1],{operation:'restore',file_id:1,expected_revision:8,expected_current_file_id:2});
    assert.equal(loaded,1);
    assert.equal(changed,1);
    assert.equal(context.error.value,'Version history changed. Refresh and try again.');
});

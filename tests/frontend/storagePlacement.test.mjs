import test from 'node:test';
import assert from 'node:assert/strict';
import { planPlacement,filePlacementType } from '../../resources/js/lib/storagePlacement.ts';
const rule=(override={})=>({name:'images',encryption_mode:'none',file_type:'image',directory_id:null,min_bytes:null,max_bytes:null,destinations:[1,2],...override});
const chat=(id,override={})=>({id,name:'chat'+id,available:true,method:'personal',encryption_mode:'none',remaining_bytes:100,...override});
const snapshot=(override={})=>({revision:1,rules:[rule()],connections:[chat(1),chat(2)],connections_truncated:false,folders:[{id:7,path:'Photos'}],folders_truncated:false,remaining_bytes:200,max_upload_bytes:1000,...override});
const file=(size,type='image/png')=>({name:'fixture',size,type});
const plan=(s,files,folder=null,mode='none',unlocked=[])=>planPlacement(s,files,folder,mode,unlocked,size=>size+16);
test('first matching rule wins; exact folder and inclusive sizes; ordered fallback accounts for entire batch',()=>{
 const s=snapshot({rules:[rule({directory_id:7,min_bytes:50,max_bytes:70}),rule({destinations:[2]})]});
 assert.deepEqual(plan(s,[file(60),file(60),file(40)],7).map(d=>[d.connectionId,d.reason,d.ruleIndex]),[[1,'matched',0],[2,'fallback',0],[2,'matched',1]]);
 assert.equal(plan(s,[file(60)],null)[0].connectionId,2);
 assert.equal(plan(s,[file(70)],7)[0].connectionId,1);
});
test('no fallthrough to a later rule, foreign or mismatched chat, locked vault or insufficient global quota',()=>{
 assert.equal(plan(snapshot({rules:[rule({destinations:[3]}),rule()]}),[file(10)])[0].reason,'unavailable');
 assert.equal(plan(snapshot({remaining_bytes:9}),[file(10)])[0].reason,'capacity');
 assert.equal(plan(snapshot(),[file(10,'text/plain')])[0].reason,'no-rule');
 assert.equal(plan(snapshot({connections_truncated:true}),[file(10)])[0].reason,'invalid');
 assert.equal(plan(snapshot(),[file(10)],99)[0].reason,'invalid');
 const s=snapshot({rules:[rule({encryption_mode:'contents',destinations:[1,2]})],connections:[chat(1,{encryption_mode:'contents',remaining_bytes:20}),chat(2)]});
 assert.equal(plan(s,[file(10)],null,'contents',[])[0].reason,'unavailable');
 assert.equal(plan(s,[file(10)],null,'contents',[1,2])[0].reason,'capacity');
 assert.equal(plan(s,[file(4)],null,'contents',[1])[0].bytes,20);
});
test('browser MIME matches server categories without filename inference and bot limits apply',()=>{
 assert.equal(filePlacementType('text/csv'),'spreadsheet');
 assert.equal(filePlacementType('application/pdf; x=y'),'pdf');
 assert.equal(filePlacementType(''),'other');
 const s=snapshot({max_upload_bytes:100*1024**2,remaining_bytes:100*1024**2,connections:[chat(1,{method:'bot',remaining_bytes:null}),chat(2,{remaining_bytes:null})]});
 assert.equal(plan(s,[file(21*1024**2)])[0].connectionId,2);
});

import { readFile } from 'node:fs/promises';
import { runInNewContext } from 'node:vm';
import ts from 'typescript';
test('confirmed destinations are queued atomically without changing the manual selection; stale scope or mode never queues',async()=>{
 const source=await readFile(new URL('../../resources/js/pages/files/Index.vue',import.meta.url),'utf8');
 const start=source.indexOf('function enqueuePlacement(');
 const end=source.indexOf('\n}',start)+2;
 const files=[file(60),file(60)];
 const calls=[];
 const ctx={folderImportAllowed:()=>true,isUploadScopeActive:()=>true,uploadScope:{account:'scope'},placementScope:{value:'scope'},placementDirectory:{value:7},placementFiles:{value:files},props:{directory:{id:7},connections:[chat(1),chat(2)],max_upload_bytes:1000,tus_upload_modes:{}},vaultKeys:new Map(),encryptedSize:n=>n+16,useTusUpload:()=>true,AbortController,uploadKey:0,uploadCards:{value:[]},closePlacement:()=>calls.push('close'),processUploadQueue:()=>calls.push('process'),toast:{error:()=>calls.push('error')},t:v=>v};
 runInNewContext(ts.transpileModule(source.slice(start,end)+'\nthis.enqueuePlacement=enqueuePlacement;',{compilerOptions:{target:ts.ScriptTarget.ES2022}}).outputText,ctx);
 const decisions=plan(snapshot(),files,7);
 ctx.placementScope.value='stale';
 ctx.enqueuePlacement(files,decisions,'none');assert.equal(ctx.uploadCards.value.length,0);
 ctx.placementScope.value='scope';
 ctx.props.connections[1].encryption_mode='contents';
 ctx.enqueuePlacement(files,decisions,'none');assert.equal(ctx.uploadCards.value.length,0);
 ctx.props.connections[1].encryption_mode='none';
 ctx.enqueuePlacement(files,decisions,'none');
 assert.deepEqual(ctx.uploadCards.value.map(c=>[c.connectionId,c.directoryId,c.encryptionMode,c.archiveScope]),[[1,7,'none','scope'],[2,7,'none','scope']]);
 assert.deepEqual(calls,['error','close','process']);
 assert.doesNotMatch(source.slice(start,end),/connectionId\.value\s*=/);
});

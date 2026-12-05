import test from 'node:test';
import assert from 'node:assert/strict';
import { encryptFile, decryptFile, encryptMetadata, decryptMetadata } from '../../resources/js/lib/contentsEncryption.ts';
import { prepareEncryptedStorageCopy, blobDigest } from '../../resources/js/lib/encryptedStorageCopy.ts';
const key=async value=>crypto.subtle.importKey('raw',new Uint8Array(32).fill(value),'HKDF',false,['deriveKey']);
test('encrypted cross-connection copy re-authenticates bytes and protected metadata with a new vault',async()=>{
 const sourceContext={userId:7,connectionId:11},dest={userId:7,connectionId:12};
 const from=await key(1),to=await key(2);
 const plain=new Blob(['migration fixture']);
 const original=await encryptFile(plain,from,sourceContext);
 const metadata=await encryptMetadata({name:'secret.txt',mime:'text/plain',tags:['private'],description:'notes'},from,sourceContext,'original-id');
 const header=Buffer.from(await original.file.slice(0,64).arrayBuffer()).toString('base64');
 const source={id:1,size:original.file.size,connection_id:11,encryption_mode:'contents_and_metadata',encryption_header:header,checksum:await blobDigest(original.file),storage_name:'original-id',name:'original-id',mime_type:'application/octet-stream',protected_metadata:metadata,metadata_protected:true};
 const result=await prepareEncryptedStorageCopy(source,new Response(original.file),from,to,dest,()=>{},new AbortController().signal);
 try{
  assert.notEqual(result.digest,source.checksum);
  assert.notEqual(result.name,'secret.txt');
  assert.equal(result.mime,null);
  assert.equal(await blobDigest(result.staged.file),result.digest);
  await assert.rejects(decryptFile(result.staged.file,from,sourceContext));
  const decoded=await decryptFile(result.staged.file,to,dest);
  try{assert.equal(await decoded.file.text(),'migration fixture');}finally{await decoded.dispose();}
  assert.deepEqual(await decryptMetadata(result.metadata,to,dest,result.name),{name:'secret.txt',mime:'text/plain',tags:['private'],description:'notes'});
  await assert.rejects(prepareEncryptedStorageCopy({...source,checksum:'0'.repeat(64)},new Response(original.file),from,to,dest,()=>{},new AbortController().signal));
  const cancelled=new AbortController();cancelled.abort();
  await assert.rejects(prepareEncryptedStorageCopy(source,new Response(original.file),from,to,dest,()=>cancelled.signal.throwIfAborted(),cancelled.signal));
 }finally{await result.staged.dispose();await original.dispose();}
});

test('multi-chunk migration above the former 16 MiB ceiling uses exact authenticated bytes',async()=>{
 const sourceContext={userId:7,connectionId:11},dest={userId:7,connectionId:12};
 const from=await key(3),to=await key(4);
 const size=17*1024*1024+3;
 const plain=new Blob([new Uint8Array(size).fill(93)]);
 const original=await encryptFile(plain,from,sourceContext);
 const source={id:1,size:original.file.size,connection_id:11,encryption_mode:'contents',encryption_header:Buffer.from(await original.file.slice(0,64).arrayBuffer()).toString('base64'),checksum:await blobDigest(original.file),storage_name:'large.bin',name:'large.bin',mime_type:'application/octet-stream',protected_metadata:null,metadata_protected:false};
 try{
  const result=await prepareEncryptedStorageCopy(source,new Response(original.file),from,to,dest,()=>{},new AbortController().signal,32*1024*1024);
  try{
   assert.equal(result.staged.file.size,original.file.size);
   assert.notEqual(result.digest,source.checksum);
   const decoded=await decryptFile(result.staged.file,to,dest);
   try{assert.equal(await blobDigest(decoded.file),await blobDigest(plain));}finally{await decoded.dispose();}
  }finally{await result.staged.dispose();}
  await assert.rejects(prepareEncryptedStorageCopy(source,new Response(original.file),from,to,dest,()=>{},new AbortController().signal,16*1024*1024));
 }finally{await original.dispose();}
});

test('encrypted group processes exactly one file at a time and stops on uncertain publication',async()=>{
 const {runEncryptedCopyBatch}=await import('../../resources/js/lib/encryptedStorageCopy.ts');
 const files=[{id:1},{id:2},{id:3}], calls=[];
 let running=0;
 await assert.rejects(runEncryptedCopyBatch(files,()=>{},async(file,index,total)=>{
  assert.equal(++running,1);assert.equal(total,3);calls.push([file.id,index]);
  if(file.id===1)files.push({id:4});
  await Promise.resolve();
  running--;
  if(file.id===2)throw Error('uncertain');
 }),/uncertain/);
 assert.deepEqual(calls,[[1,0],[2,1]]);
 let revoked=false;calls.length=0;
 await assert.rejects(runEncryptedCopyBatch([{id:1},{id:2}],()=>{if(revoked)throw Error('vault locked')},async file=>{calls.push(file.id);revoked=true;}),/vault locked/);
 assert.deepEqual(calls,[1]);
 await assert.rejects(runEncryptedCopyBatch(Array.from({length:21}),()=>{},async()=>{}));
});

test('resumed copy authenticates and compares both vault plaintexts and protected metadata',async()=>{
 const {compareResumedEncryptedCopy}=await import('../../resources/js/lib/encryptedStorageCopy.ts');
 const from=await key(1),to=await key(2),a={userId:7,connectionId:11},b={userId:7,connectionId:12};
 const original=await encryptFile(new Blob(['same content']),from,a);
 const target=await encryptFile(new Blob(['same content']),to,b);
 const changed=await encryptFile(new Blob(['fake content']),to,b);
 const snap=async(staged,context)=>({id:context.connectionId,connection_id:context.connectionId,size:staged.file.size,encryption_mode:'contents',encryption_header:Buffer.from(await staged.file.slice(0,64).arrayBuffer()).toString('base64'),checksum:await blobDigest(staged.file),storage_name:'opaque',name:'opaque',mime_type:'application/octet-stream',metadata_protected:false,protected_metadata:null});
 const src=await snap(original,a),dst=await snap(target,b),wrong=await snap(changed,b),signal=new AbortController().signal;
 try{
  await compareResumedEncryptedCopy(src,original.file,from,dst,target.file,to,7,()=>{},signal);
  await assert.rejects(compareResumedEncryptedCopy(src,original.file,from,wrong,changed.file,to,7,()=>{},signal),/plaintext mismatch/);
  await assert.rejects(compareResumedEncryptedCopy(src,original.file,from,dst,target.file,from,7,()=>{},signal));
  const meta={name:'private.txt',mime:'text/plain',description:'private',tags:['a']};
  const sourceMeta={...src,encryption_mode:'contents_and_metadata',metadata_protected:true,protected_metadata:await encryptMetadata(meta,from,a,'opaque')};
  const targetMeta={...dst,encryption_mode:'contents_and_metadata',metadata_protected:true,protected_metadata:await encryptMetadata(meta,to,b,'opaque')};
  await compareResumedEncryptedCopy(sourceMeta,original.file,from,targetMeta,target.file,to,7,()=>{},signal);
  targetMeta.protected_metadata=await encryptMetadata({...meta,name:'other.txt'},to,b,'opaque');
  await assert.rejects(compareResumedEncryptedCopy(sourceMeta,original.file,from,targetMeta,target.file,to,7,()=>{},signal),/metadata mismatch/);
 }finally{await original.dispose();await target.dispose();await changed.dispose();}
});

test('legacy observation uses only a scoped digest and still authenticates every chunk and metadata',async()=>{
 const {observedMigrationSnapshot,compareResumedEncryptedCopy}=await import('../../resources/js/lib/encryptedStorageCopy.ts');
 const from=await key(1),to=await key(2),a={userId:7,connectionId:11},b={userId:7,connectionId:12};
 const plain=new Blob([new Uint8Array(1048583).fill(41)]);
 const original=await encryptFile(plain,from,a);
 const header=Buffer.from(await original.file.slice(0,64).arrayBuffer()).toString('base64');
 const meta={name:'private.txt',mime:'text/plain',description:'private',tags:['a']};
 const metadata=await encryptMetadata(meta,from,a,'opaque');
 const source={id:1,size:original.file.size,connection_id:11,encryption_mode:'contents_and_metadata',encryption_header:header,checksum:null,storage_name:'opaque',name:'opaque',mime_type:'application/octet-stream',metadata_protected:true,protected_metadata:metadata};
 const signal=new AbortController().signal,check=()=>{};
 const digest=await blobDigest(original.file);
 const response=new Response(original.file,{headers:{'X-Roxi-Observed-Sha256':digest}});
 try{
  const verified=observedMigrationSnapshot(source,response);
  assert.equal(verified.checksum,digest);assert.equal(source.checksum,null);
  assert.throws(()=>observedMigrationSnapshot(source,new Response(original.file)),/receipt/);
  assert.throws(()=>observedMigrationSnapshot(source,response,'0'.repeat(64)),/receipt/);
  assert.throws(()=>observedMigrationSnapshot({...source,checksum:digest},response),/receipt/);
  await assert.rejects(prepareEncryptedStorageCopy(source,new Response(original.file),from,to,b,check,signal));
  const result=await prepareEncryptedStorageCopy(verified,response,from,to,b,check,signal);
  try{
   const target={...source,id:2,connection_id:12,encryption_header:Buffer.from(await result.staged.file.slice(0,64).arrayBuffer()).toString('base64'),checksum:result.digest,storage_name:result.name,protected_metadata:result.metadata};
   await compareResumedEncryptedCopy(verified,original.file,from,target,result.staged.file,to,7,check,signal);
   assert.deepEqual(await decryptMetadata(result.metadata,to,b,result.name),meta);
   const tampered=new Uint8Array(await original.file.arrayBuffer());tampered[tampered.length-1]^=1;
   const bad=new Response(tampered,{headers:{'X-Roxi-Observed-Sha256':await blobDigest(new Blob([tampered]))}});
   // Even a server observation of the exact tampered ciphertext cannot bypass AES-GCM.
   await assert.rejects(prepareEncryptedStorageCopy(observedMigrationSnapshot(source,bad),bad,from,to,b,check,signal));
   await assert.rejects(prepareEncryptedStorageCopy(verified,new Response(original.file),to,to,b,check,signal));
  }finally{await result.staged.dispose();}
 }finally{await original.dispose();}
});

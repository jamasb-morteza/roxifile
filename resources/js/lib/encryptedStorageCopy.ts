import type { TusStagingOwnership } from './tusStaging.ts';
import { reencryptFile, decryptFileStream, decryptMetadata, encryptMetadata, stageDownload, type MetadataEnvelope, type StagedFile, type VaultContext } from './contentsEncryption.ts';
import { sha256TusFile } from './tusChecksum.ts';
const MEMORY_LIMIT = 32 * 1024 * 1024;
export function encryptedStorageCopySupported(size:number, maximum:number):boolean {
    return Number.isSafeInteger(size) && size >= 80 && size <= maximum &&
        (size <= MEMORY_LIMIT || typeof globalThis.navigator?.storage?.getDirectory === 'function');
}
type Snapshot = {id:number;size:number;connection_id:number|null;encryption_mode:string;encryption_header:string|null;checksum?:string|null;storage_name:string;name:string;mime_type:string;protected_metadata:MetadataEnvelope|null;metadata_protected:boolean};
/** Only use a digest from the dedicated, plan-scoped observed-bytes response.
 * This temporary snapshot never changes the original file's historical checksum.
 * The existing re-encryption/comparison functions must still authenticate AES-GCM.
 */
export function observedMigrationSnapshot<T extends Snapshot>(source:T,response:Response,pinned?:string|null):T {
    const digest=response.headers.get('X-Roxi-Observed-Sha256');
    if(!response.ok||!source.encryption_header||!['contents','contents_and_metadata'].includes(source.encryption_mode)||
       /^[a-f0-9]{64}$/.test(source.checksum??'')||!digest||!/^[a-f0-9]{64}$/.test(digest)||(pinned&&pinned!==digest))throw Error('Invalid observed ciphertext receipt');
    return {...source,checksum:digest};
}

export async function blobDigest(blob:Blob, check:()=>void=()=>{}, signal?:AbortSignal):Promise<string>{
    return sha256TusFile(blob,check,signal);
}
export async function prepareEncryptedStorageCopy(source:Snapshot,response:Response,sourceKey:CryptoKey,destinationKey:CryptoKey,context:VaultContext,check:()=>void,signal:AbortSignal, maximum=MEMORY_LIMIT,ownership?:TusStagingOwnership):Promise<{staged:StagedFile;name:string;mime:string|null;metadata:MetadataEnvelope|null;digest:string}>{
    check();
    if(source.connection_id===null||source.connection_id===context.connectionId||!source.encryption_header||
       !['contents','contents_and_metadata'].includes(source.encryption_mode)||source.metadata_protected!==(source.encryption_mode==='contents_and_metadata')||
       !source.checksum||!/^[a-f0-9]{64}$/.test(source.checksum)||!encryptedStorageCopySupported(source.size,maximum))throw Error('Invalid encrypted copy source');
    const original={userId:context.userId,connectionId:source.connection_id};
    let encrypted:StagedFile|undefined,staged:StagedFile|undefined;
    try{
        encrypted=await stageDownload(response,source.size,signal);check();
        if(await blobDigest(encrypted.file,check,signal)!==source.checksum)throw Error('Original ciphertext checksum mismatch');
        check();
        let name=source.name,mime:string|null=source.mime_type||'application/octet-stream',metadata:MetadataEnvelope|null=null;
        if(source.metadata_protected){
            if(!source.protected_metadata)throw Error('Protected metadata unavailable');
            const details=await decryptMetadata(source.protected_metadata,sourceKey,original,source.storage_name);check();
            name=crypto.randomUUID();mime=null;
            metadata=await encryptMetadata(details,destinationKey,context,name);check();
        }
        staged=await reencryptFile(encrypted.file,sourceKey,original,destinationKey,context,source.encryption_header,check,signal,ownership);check();
        const digest=await blobDigest(staged.file,check,signal);check();
        const result={staged,name,mime,metadata,digest};staged=undefined;return result;
    }finally{
        await encrypted?.dispose();await staged?.dispose();
    }
}

/** On Resume, independently authenticate and compare both vault plaintexts.
 * Ciphertext is staged by the caller; plaintext never leaves bounded buffers.
 */
export async function compareResumedEncryptedCopy(source:Snapshot,sourceBytes:Blob,sourceKey:CryptoKey,target:Snapshot,targetBytes:Blob,targetKey:CryptoKey,userId:number,check:()=>void,signal:AbortSignal):Promise<void>{
    check();
    if(source.connection_id===null||target.connection_id===null||source.connection_id===target.connection_id||source.encryption_mode!==target.encryption_mode||source.size!==target.size||!source.encryption_header||!target.encryption_header||!source.checksum||!target.checksum)throw Error('Invalid migration verification identity');
    if(await blobDigest(sourceBytes,check,signal)!==source.checksum||await blobDigest(targetBytes,check,signal)!==target.checksum)throw Error('Ciphertext digest mismatch');
    const from={userId,connectionId:source.connection_id},to={userId,connectionId:target.connection_id};
    if(source.metadata_protected!==target.metadata_protected)throw Error('Metadata mode changed');
    if(source.metadata_protected){
        if(!source.protected_metadata||!target.protected_metadata)throw Error('Missing metadata');
        const a=await decryptMetadata(source.protected_metadata,sourceKey,from,source.storage_name);check();
        const b=await decryptMetadata(target.protected_metadata,targetKey,to,target.storage_name);check();
        // Compare semantic fields in canonical key order, not ciphertext envelopes.
        const canonical=(value:unknown):string=>JSON.stringify(value,(_key,item)=>item&&typeof item==='object'&&!Array.isArray(item)?Object.fromEntries(Object.keys(item).sort().map(key=>[key,item[key]])):item);
        if(canonical(a)!==canonical(b))throw Error('Protected metadata mismatch');
    }
    const a=(await decryptFileStream(sourceBytes,sourceKey,from,signal,source.encryption_header)).getReader();
    let b:ReadableStreamDefaultReader<Uint8Array<ArrayBuffer>>|undefined;
    try{
        b=(await decryptFileStream(targetBytes,targetKey,to,signal,target.encryption_header)).getReader();
        for(;;){
            check();const left=await a.read();
            try{
                check();const right=await b.read();
                try{
                    check();
                    if(left.done&&right.done)return;
                    if(left.done||right.done||left.value.length!==right.value.length||left.value.some((byte,index)=>byte!==right.value[index]))throw Error('Resumed plaintext mismatch');
                }finally{right.value?.fill(0);}
            }finally{left.value?.fill(0);}
        }
    }finally{
        await Promise.allSettled([a.cancel(),b?.cancel()]);
        a.releaseLock();b?.releaseLock();
    }
}

/** Freeze the requested order; stop on the first failure or account/vault invalidation. */
export async function runEncryptedCopyBatch<T>(sources:readonly T[], guard:()=>void, copy:(source:T,index:number,total:number)=>Promise<void>,limit=20):Promise<void>{
    if(sources.length<1||sources.length>Math.min(limit,1000))throw Error('Invalid encrypted batch size');
    const frozen=[...sources];
    for(const [index,source] of frozen.entries()){
        guard();
        await copy(source,index,frozen.length);
        guard();
    }
}

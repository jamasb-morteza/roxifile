import { crc32 } from './zipCollection.ts';
import type { FolderImportPlan } from './folderImport';

export const ARCHIVE_MAX_BYTES = 32 * 1024 * 1024;
export const ARCHIVE_MAX_OUTPUT = 64 * 1024 * 1024;
export const ARCHIVE_MAX_ENTRIES = 100;
const MAX_RATIO = 200;
const MAX_PATHS = 500;

export type ArchiveEntry = Readonly<{
    id: number;
    path: string;
    directory: boolean;
    method: number;
    size: number;
    compressedSize: number;
    crc: number;
    offset: number;
}>;
export type ArchiveManifest = Readonly<{entries: readonly ArchiveEntry[]; totalSize: number}>;

function invalid(): never { throw new Error('Unsupported or unsafe ZIP archive'); }

export function zipPreviewable(file: {name:string;size:number;mime_type:string}): boolean {
    return /\.zip$/i.test(file.name) && Number.isSafeInteger(file.size) && file.size >= 22 && file.size <= ARCHIVE_MAX_BYTES &&
        ['application/zip','application/x-zip','application/x-zip-compressed','application/octet-stream'].includes(file.mime_type);
}

function safePath(raw: string): {path:string;directory:boolean} {
    const directory = raw.endsWith('/');
    const path = directory ? raw.slice(0,-1) : raw;
    const segments = path.split('/');
    if (!path || [...path].length > 255 || segments.length > (directory ? 16 : 17) ||
        segments.some(name => !name || name !== name.trim() || name === '.' || name === '..' ||
            [...name].length > 128 || /[<>:"\\|?*\x00-\x1f\x7f-\x9f\u202a-\u202e\u2066-\u2069]/u.test(name) ||
            /[. ]$/u.test(name) || /^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/iu.test(name))) invalid();
    return {path,directory};
}

function extraFields(view: DataView, start: number, end: number): void {
    while (start < end) {
        if (end-start < 4) invalid();
        const id=view.getUint16(start,true);
        const length=view.getUint16(start+2,true);
        // No ZIP64, alternate Unicode path, or encryption extra fields.
        if ([0x0001,0x7075,0x9901,0x0017].includes(id) || length > end-start-4) invalid();
        start+=4+length;
    }
}

export function inspectZip(bytes: Uint8Array<ArrayBuffer>): ArchiveManifest {
    if (bytes.length < 22 || bytes.length > ARCHIVE_MAX_BYTES) invalid();
    const view=new DataView(bytes.buffer,bytes.byteOffset,bytes.byteLength);
    const u16=(at:number)=>view.getUint16(at,true);
    const u32=(at:number)=>view.getUint32(at,true);
    let end=-1;
    for(let i=bytes.length-22;i>=Math.max(0,bytes.length-22-65535);i--){
        if(u32(i)===0x06054b50 && i+22+u16(i+20)===bytes.length){end=i;break;}
    }
    if(end<0 || u16(end+4)!==0 || u16(end+6)!==0 || u16(end+8)!==u16(end+10)) invalid();
    const count=u16(end+10), centralSize=u32(end+12), centralStart=u32(end+16);
    if(count>ARCHIVE_MAX_ENTRIES || centralStart+centralSize!==end) invalid();
    const entries:ArchiveEntry[]=[];
    const ranges:{start:number;end:number}[]=[];
    const paths=new Map<string,{name:string;directory:boolean;explicit:boolean}>();
    let totalSize=0;
    let at=centralStart;
    const decoder=new TextDecoder('utf-8',{fatal:true,ignoreBOM:true});
    for(let index=0;index<count;index++){
        if(at+46>end || u32(at)!==0x02014b50) invalid();
        const madeBy=u16(at+4)>>>8, version=u16(at+6), flags=u16(at+8), method=u16(at+10);
        const crc=u32(at+16), compressedSize=u32(at+20), size=u32(at+24);
        const nameLength=u16(at+28), extraLength=u16(at+30), commentLength=u16(at+32);
        const external=u32(at+38), local=u32(at+42);
        const next=at+46+nameLength+extraLength+commentLength;
        if(next>end || !nameLength || nameLength>1024 || u16(at+34)!==0 || version>20 ||
            (flags & ~0x080e)!==0 || ![0,8].includes(method) ||
            (method===0 && (compressedSize!==size || (flags&6)!==0)) ||
            size>ARCHIVE_MAX_OUTPUT || size>MAX_RATIO*Math.max(1,compressedSize) || (method===8 && compressedSize===0)) invalid();
        extraFields(view,at+46+nameLength,at+46+nameLength+extraLength);
        const nameBytes=bytes.subarray(at+46,at+46+nameLength);
        // Without UTF-8 flag accept ASCII only; no ambiguous legacy codepage.
        if(!(flags&0x800) && nameBytes.some(byte=>byte>=128)) invalid();
        const {path,directory}=safePath(decoder.decode(nameBytes));
        const unixType=external>>>16 & 0xf000;
        if((madeBy===3 || madeBy===19) && unixType!==0 && unixType!==(directory?0x4000:0x8000)) invalid();
        if((external&0x10)!==0 && !directory) invalid();
        if(directory && (size!==0 || crc!==0)) invalid();
        totalSize+=size;
        if(totalSize>ARCHIVE_MAX_OUTPUT) invalid();
        const segments=path.split('/');
        for(let i=1;i<=segments.length;i++){
            const name=segments.slice(0,i).join('/');
            const key=name.normalize('NFC').toLowerCase();
            const leaf=i===segments.length, dir=!leaf||directory;
            const prior=paths.get(key);
            if(prior && (prior.name!==name || prior.directory!==dir || (leaf && prior.explicit))) invalid();
            paths.set(key,{name,directory:dir,explicit:leaf||prior?.explicit===true});
            if(paths.size>MAX_PATHS) invalid();
        }

        if(local+30>centralStart || u32(local)!==0x04034b50 || u16(local+4)!==version ||
            u16(local+6)!==flags || u16(local+8)!==method || u16(local+26)!==nameLength) invalid();
        const localExtra=u16(local+28), offset=local+30+nameLength+localExtra;
        if(offset>centralStart || compressedSize>centralStart-offset ||
            !nameBytes.every((byte,i)=>bytes[local+30+i]===byte)) invalid();
        extraFields(view,local+30+nameLength,offset);
        const localCrc=u32(local+14), localCompressed=u32(local+18), localSize=u32(local+22);
        let rangeEnd=offset+compressedSize;
        if(flags&8){
            if((localCrc!==0 && localCrc!==crc) || (localCompressed!==0 && localCompressed!==compressedSize) ||
                (localSize!==0 && localSize!==size)) invalid();
            if(rangeEnd+12>centralStart) invalid();
            if(u32(rangeEnd)===0x08074b50 && rangeEnd+16<=centralStart &&
                u32(rangeEnd+4)===crc && u32(rangeEnd+8)===compressedSize && u32(rangeEnd+12)===size) rangeEnd+=4;
            if(u32(rangeEnd)!==crc || u32(rangeEnd+4)!==compressedSize || u32(rangeEnd+8)!==size) invalid();
            rangeEnd+=12;
        }else if(localCrc!==crc || localCompressed!==compressedSize || localSize!==size) invalid();
        ranges.push({start:local,end:rangeEnd});
        entries.push(Object.freeze({id:index,path,directory,method,size,compressedSize,crc,offset}));
        at=next;
    }
    if(at!==end) invalid();
    // Reject overlapping local records, prefixes, gaps and hidden payloads.
    let cursor=0;
    for(const range of ranges.sort((a,b)=>a.start-b.start)){
        if(range.start!==cursor) invalid();
        cursor=range.end;
    }
    if(cursor!==centralStart) invalid();
    return Object.freeze({entries:Object.freeze(entries),totalSize});
}

async function unpack(bytes:Uint8Array<ArrayBuffer>, entry:ArchiveEntry, signal:AbortSignal):Promise<Uint8Array<ArrayBuffer>> {
    signal.throwIfAborted();
    const source=bytes.subarray(entry.offset,entry.offset+entry.compressedSize);
    let output:Uint8Array<ArrayBuffer>;
    if(entry.method===0) output=source.slice();
    else {
        // Feed small chunks to the native inflater so cancellation and
        // backpressure can stop unexpectedly expansive compressed input.
        let compressedOffset=0;
        const input=new ReadableStream<Uint8Array<ArrayBuffer>>({
            pull(controller){
                if(compressedOffset===source.length){controller.close();return;}
                const end=Math.min(source.length,compressedOffset+4096);
                controller.enqueue(source.subarray(compressedOffset,end));
                compressedOffset=end;
            },
        });
        const stream=input.pipeThrough(new DecompressionStream('deflate-raw'));
        const reader=stream.getReader();
        output=new Uint8Array(entry.size);
        let offset=0;
        const abort=()=>{void reader.cancel(signal.reason).catch(()=>{});};
        signal.addEventListener('abort',abort,{once:true});
        try {
            signal.throwIfAborted();
            while(true){
                const {done,value}=await reader.read();
                signal.throwIfAborted();
                if(done) break;
                if(value.byteLength>output.length-offset) invalid();
                output.set(value,offset);offset+=value.byteLength;
            }
            if(offset!==entry.size) invalid();
        }finally{
            signal.removeEventListener('abort',abort);
            await reader.cancel().catch(()=>{});
            reader.releaseLock();
        }
    }
    signal.throwIfAborted();
    if(output.length!==entry.size || crc32(output)!==entry.crc) invalid();
    return output;
}

export async function extractZipSelection(bytes:Uint8Array<ArrayBuffer>, selectedIds:readonly number[], signal:AbortSignal, progress:(done:number,total:number)=>void=()=>{}):Promise<FolderImportPlan> {
    // Reparse trusted in-memory bytes, never accept offsets or sizes from UI.
    const manifest=inspectZip(bytes);
    const selected=new Set(selectedIds);
    if(!selected.size || selected.size!==selectedIds.length || [...selected].some(id=>!Number.isInteger(id)||!manifest.entries[id])) invalid();
    // Folder checkboxes expand to explicit IDs in the UI. Honor the exact
    // final selection, including descendants subsequently unchecked by the user.
    const entries=manifest.entries.filter(e=>selected.has(e.id));
    const paths=new Set<string>();
    const files:FolderImportPlan['files']=[];
    function addParents(path:string):void {
        const segments=path.split('/');
        for(let i=1;i<=segments.length;i++) paths.add(segments.slice(0,i).join('/'));
        if(paths.size>MAX_PATHS) invalid();
    }
    let done=0;
    for(const entry of entries){
        signal.throwIfAborted();
        const content=await unpack(bytes,entry,signal);
        if(entry.directory) addParents(entry.path);
        else {
            const segments=entry.path.split('/');
            const name=segments.pop()!;
            const directory=segments.length?segments.join('/'):null;
            if(directory) addParents(directory);
            files.push({file:new File([content],name,{type:'application/octet-stream'}),directory});
        }
        progress(++done,entries.length);
        // Yield between entries for cancel and UI refresh.
        await new Promise<void>(resolve=>setTimeout(resolve,0));
    }
    signal.throwIfAborted();
    return {paths:[...paths],files};
}

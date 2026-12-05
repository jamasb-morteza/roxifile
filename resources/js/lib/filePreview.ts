export const TEXT_PREVIEW_BYTES = 1024 * 1024;
export const THUMBNAIL_SOURCE_BYTES = 2 * 1024 * 1024;
export const THUMBNAIL_BATCH = 8;
const MAX_PIXELS = 8_000_000;
const imageTypes = ['image/jpeg','image/png','image/gif','image/webp','image/avif'];
const textTypes = ['application/json','application/xml','application/javascript','application/x-httpd-php','application/x-sh','application/x-shellscript','application/x-yaml'];
export type PreviewSource = {id:number;name:string;mime_type:string;size?:number};
export type ImageSource = PreviewSource & {size:number;status:string;encryption_mode:string;encryption_header:string|null;metadata_protected:boolean;flagged?:boolean;deleted_at?:string|null};
export function previewKind(mime:string):'image'|'audio'|'video'|'pdf'|'text'|null {
    const base=mime.split(';',1)[0].trim().toLowerCase();
    if(imageTypes.includes(base))return 'image';
    if(['audio/mpeg','audio/ogg','audio/wav','audio/webm'].includes(base))return 'audio';
    if(['video/mp4','video/webm'].includes(base))return 'video';
    if(base==='application/pdf')return 'pdf';
    if(base.startsWith('text/')||textTypes.includes(base))return 'text';
    return null;
}
export function textPreviewable(file:PreviewSource):boolean {
    return previewKind(file.mime_type)==='text' && (file.size===undefined || (Number.isSafeInteger(file.size)&&file.size>=0&&file.size<=TEXT_PREVIEW_BYTES));
}
export function galleryEligible(file:ImageSource):boolean {
    return previewKind(file.mime_type)==='image' && file.status==='uploaded' && file.encryption_mode==='none' && file.encryption_header===null && !file.metadata_protected && !file.flagged && !file.deleted_at;
}
export function thumbnailEligible(file:ImageSource):boolean {
    return galleryEligible(file)&&['image/png','image/jpeg'].includes(file.mime_type)&&Number.isSafeInteger(file.size)&&file.size>0&&file.size<=THUMBNAIL_SOURCE_BYTES;
}
export function adjacentImage(ids:readonly number[],current:number,step:-1|1):number|null {
    const index=ids.indexOf(current);
    return index<0?null:ids[index+step]??null;
}
export function galleryKey(event:Pick<KeyboardEvent,'key'|'altKey'|'ctrlKey'|'metaKey'|'shiftKey'|'isComposing'|'defaultPrevented'>,rtl:boolean): -1|1|null {
    if(event.altKey||event.ctrlKey||event.metaKey||event.shiftKey||event.isComposing||event.defaultPrevented)return null;
    if(event.key==='ArrowRight')return rtl?-1:1;
    if(event.key==='ArrowLeft')return rtl?1:-1;
    return null;
}
export async function readPreviewBytes(response:Response,limit:number,signal:AbortSignal,expected?:number):Promise<Uint8Array<ArrayBuffer>> {
    if(response.status!==200||!response.body||(expected!==undefined&&(!Number.isSafeInteger(expected)||expected<0||expected>limit))){
        await response.body?.cancel().catch(()=>{});throw new Error('Unavailable preview');
    }
    const reader=response.body.getReader(),bytes=new Uint8Array(expected??limit);
    const cancel=()=>{void reader.cancel(signal.reason).catch(()=>{});};
    signal.addEventListener('abort',cancel,{once:true});
    let size=0;
    try{
        signal.throwIfAborted();
        while(true){
            const {done,value}=await reader.read();signal.throwIfAborted();
            if(done)break;
            if(value.byteLength>bytes.length-size)throw new Error('Preview exceeds limit');
            bytes.set(value,size);size+=value.byteLength;
        }
        if(expected!==undefined&&size!==expected)throw new Error('Incomplete preview');
        return bytes.subarray(0,size);
    }finally{
        signal.removeEventListener('abort',cancel);
        await reader.cancel().catch(()=>{});reader.releaseLock();
    }
}
export function decodePreviewText(bytes:Uint8Array):string {
    if(bytes.length>TEXT_PREVIEW_BYTES)throw new Error('Text exceeds limit');
    const text=new TextDecoder('utf-8',{fatal:true}).decode(bytes);
    if(/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u.test(text))throw new Error('Binary text');
    return text.replace(/\r\n|\r/g,'\n');
}
export function safePreviewUrl(value:string,origin:string):boolean {
    try{
        const url=new URL(value,origin);
        return (url.protocol==='blob:'||url.protocol==='http:'||url.protocol==='https:')&&url.origin===origin&&!url.username&&!url.password;
    }catch{return false;}
}
export function rasterDimensions(bytes:Uint8Array,mime:string):{width:number;height:number} {
    const fail=()=>{throw new Error('Unsupported or oversized raster');};
    const view=new DataView(bytes.buffer,bytes.byteOffset,bytes.byteLength);
    let width=0,height=0;
    if(mime==='image/png'){
        if(bytes.length<33||view.getUint32(0)!==0x89504e47||view.getUint32(4)!==0x0d0a1a0a||view.getUint32(8)!==13||view.getUint32(12)!==0x49484452)fail();
        width=view.getUint32(16);height=view.getUint32(20);
        // Reject animated PNG, malformed chunks and multiple image headers.
        let offset=8,headers=0,ended=false;
        while(offset+12<=bytes.length){
            const size=view.getUint32(offset),kind=view.getUint32(offset+4);
            if(size>bytes.length-offset-12||kind===0x6163544c||kind===0x6663544c||kind===0x66644154)fail();
            if(kind===0x49484452&&++headers!==1)fail();
            offset+=size+12;
            if(kind===0x49454e44){ended=size===0&&offset===bytes.length;break;}
        }
        if(!ended)fail();
    }else if(mime==='image/jpeg'){
        if(bytes.length<4||view.getUint16(0)!==0xffd8)fail();
        let offset=2,found=false;
        while(offset<bytes.length){
            if(bytes[offset++]!==0xff)fail();
            while(offset<bytes.length&&bytes[offset]===0xff)offset++;
            const marker=bytes[offset++];
            if(marker===0xda||marker===0xd9)break;
            if(offset+2>bytes.length||marker===0||marker===0xd8||marker===1||(marker>=0xd0&&marker<=0xd7))fail();
            const size=view.getUint16(offset);
            if(size<2||offset+size>bytes.length)fail();
            if([0xc0,0xc1,0xc2].includes(marker)){
                if(found||size<8||bytes[offset+2]!==8)fail();
                height=view.getUint16(offset+3);width=view.getUint16(offset+5);found=true;
            }else if(marker>=0xc0&&marker<=0xcf&&![0xc4,0xc8,0xcc].includes(marker))fail();
            offset+=size;
        }
        if(!found)fail();
    }else fail();
    if(!width||!height||width>8192||height>8192||width*height>MAX_PIXELS)fail();
    return {width,height};
}
export async function makeThumbnail(bytes:Uint8Array<ArrayBuffer>,mime:string,signal:AbortSignal):Promise<Blob>{
    if(bytes.length>THUMBNAIL_SOURCE_BYTES)throw new Error('Thumbnail source exceeds limit');
    const {width,height}=rasterDimensions(bytes,mime);
    signal.throwIfAborted();
    const scale=Math.min(1,240/Math.max(width,height));
    const bitmap=await createImageBitmap(new Blob([bytes],{type:mime}),{resizeWidth:Math.max(1,Math.round(width*scale)),resizeHeight:Math.max(1,Math.round(height*scale)),resizeQuality:'medium'});
    try{
        signal.throwIfAborted();
        if(bitmap.width>240||bitmap.height>240||!bitmap.width||!bitmap.height)throw new Error('Thumbnail resize failed');
        const canvas=document.createElement('canvas');canvas.width=bitmap.width;canvas.height=bitmap.height;
        const ctx=canvas.getContext('2d');if(!ctx)throw new Error('Canvas unavailable');
        ctx.drawImage(bitmap,0,0);
        const result=await new Promise<Blob>((resolve,reject)=>canvas.toBlob(blob=>blob?resolve(blob):reject(new Error('Thumbnail encode failed')),'image/webp',0.75));
        canvas.width=0;canvas.height=0;
        signal.throwIfAborted();
        if(result.size>256*1024)throw new Error('Thumbnail exceeds limit');
        return result;
    }finally{bitmap.close();}
}

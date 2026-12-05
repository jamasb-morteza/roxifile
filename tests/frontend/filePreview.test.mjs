import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { previewKind, textPreviewable, galleryEligible, thumbnailEligible, adjacentImage, galleryKey, safePreviewUrl, readPreviewBytes, decodePreviewText, rasterDimensions, TEXT_PREVIEW_BYTES, THUMBNAIL_SOURCE_BYTES } from '../../resources/js/lib/filePreview.ts';

const signal=()=>new AbortController().signal;
const file={id:1,name:'photo.png',mime_type:'image/png',size:1024,status:'uploaded',encryption_mode:'none',encryption_header:null,metadata_protected:false};
test('preview formats, thumbnails and gallery fail closed for unsupported or protected records',()=>{
    for(const mime of ['image/png','image/jpeg','image/webp','image/avif'])assert.equal(previewKind(mime),'image');
    assert.equal(previewKind('image/svg+xml'),null);
    assert.equal(previewKind('video/webm;codecs=vp8'),'video');
    assert.equal(previewKind('audio/webm;codecs=opus'),'audio');
    assert.equal(previewKind('application/pdf'),'pdf');
    assert.equal(previewKind('text/html'),'text');
    assert.equal(previewKind('application/json'),'text');
    assert.equal(previewKind('application/zip'),null);
    assert.ok(textPreviewable({...file,mime_type:'text/plain',size:TEXT_PREVIEW_BYTES}));
    assert.ok(!textPreviewable({...file,mime_type:'text/plain',size:TEXT_PREVIEW_BYTES+1}));
    assert.ok(galleryEligible(file));assert.ok(thumbnailEligible(file));
    for(const override of [{encryption_mode:'contents'},{encryption_mode:'contents_and_metadata'},{metadata_protected:true},{encryption_header:'cipher'},{status:'pending'},{deleted_at:'2026-12-05'},{flagged:true}]){
        assert.ok(!galleryEligible({...file,...override}));assert.ok(!thumbnailEligible({...file,...override}));
    }
    assert.ok(!thumbnailEligible({...file,size:THUMBNAIL_SOURCE_BYTES+1}));
    assert.ok(!thumbnailEligible({...file,mime_type:'image/gif'}));
});
test('gallery adjacency is page-local, never wraps and keyboard obeys RTL and modifiers',()=>{
    assert.equal(adjacentImage([8,2,9],2,1),9);assert.equal(adjacentImage([8,2,9],2,-1),8);
    assert.equal(adjacentImage([8,2,9],9,1),null);assert.equal(adjacentImage([8,2,9],8,-1),null);
    assert.equal(adjacentImage([8,2,9],99,1),null);
    assert.equal(galleryKey({key:'ArrowRight'},false),1);
    assert.equal(galleryKey({key:'ArrowRight'},true),-1);
    assert.equal(galleryKey({key:'ArrowLeft'},true),1);
    for(const event of [{key:'ArrowLeft',ctrlKey:true},{key:'ArrowRight',isComposing:true},{key:'ArrowLeft',defaultPrevented:true},{key:'Enter'}])assert.equal(galleryKey(event,false),null);
});
test('preview text decodes strict UTF-8 and mixed endings without interpreting markup',()=>{
    const source='<script>alert(1)</script>\r\nسلام\n\tvalue\r';
    assert.equal(decodePreviewText(new TextEncoder().encode(source)),source.replace(/\r\n|\r/g,'\n'));
    assert.equal(decodePreviewText(new Uint8Array()),'');
    assert.throws(()=>decodePreviewText(Uint8Array.from([0xff])));
    assert.throws(()=>decodePreviewText(Uint8Array.from([65,0,66])));
    assert.throws(()=>decodePreviewText(new Uint8Array(TEXT_PREVIEW_BYTES+1)));
});
test('text preview permits only same-origin HTTP or blob URLs',()=>{
    const origin='https://roxifile.example';
    for(const url of ['/files/5/download','https://roxifile.example/files/5/download','blob:https://roxifile.example/uuid'])assert.ok(safePreviewUrl(url,origin));
    for(const url of ['https://other.example/x','blob:https://other.example/x','data:text/html,x','javascript:alert(1)','https://user@roxifile.example/x','//other.example/x'])assert.ok(!safePreviewUrl(url,origin));
});
test('bounded preview reader rejects overlong, incomplete, partial and aborted responses',async()=>{
    assert.deepEqual(await readPreviewBytes(new Response('abc'),3,signal(),3),new Uint8Array([97,98,99]));
    await assert.rejects(readPreviewBytes(new Response('abcd'),3,signal()));
    await assert.rejects(readPreviewBytes(new Response('abc'),4,signal(),4));
    await assert.rejects(readPreviewBytes(new Response('abc',{status:206}),4,signal()));
    const aborted=new AbortController();aborted.abort();
    await assert.rejects(readPreviewBytes(new Response('abc'),3,aborted.signal));
});
function png(width,height,extra=[]) {
    const header=Buffer.alloc(13);header.writeUInt32BE(width);header.writeUInt32BE(height,4);
    header[8]=8;header[9]=2;
    const chunk=(type,data)=>{const h=Buffer.alloc(8);h.writeUInt32BE(data.length);h.write(type,4);return Buffer.concat([h,data,Buffer.alloc(4)]);};
    return Buffer.concat([Buffer.from('89504e470d0a1a0a','hex'),chunk('IHDR',header),...extra.map(type=>chunk(type,Buffer.alloc(0))),chunk('IEND',Buffer.alloc(0))]);
}
test('thumbnail header checks reject wrong formats, animated PNG, oversized dimensions and malformed segments before decode',()=>{
    assert.deepEqual(rasterDimensions(png(100,50),'image/png'),{width:100,height:50});
    assert.throws(()=>rasterDimensions(png(8000,8000),'image/png'));
    assert.throws(()=>rasterDimensions(png(100,50,['acTL']),'image/png'));
    assert.throws(()=>rasterDimensions(png(100,50,['IHDR']),'image/png'));
    assert.throws(()=>rasterDimensions(png(100,50).subarray(0,20),'image/png'));
    const jpeg=Buffer.from('ffd8ffc0000b080050006403011100ffd9','hex');
    assert.deepEqual(rasterDimensions(jpeg,'image/jpeg'),{width:100,height:80});
    assert.throws(()=>rasterDimensions(jpeg,'image/png'));
    assert.throws(()=>rasterDimensions(jpeg.subarray(0,8),'image/jpeg'));
});
test('viewer renders text without HTML execution and retains PDF sandbox',async()=>{
    const viewer=await readFile(new URL('../../resources/js/components/MediaViewer.vue',import.meta.url),'utf8');
    const text=await readFile(new URL('../../resources/js/components/FileTextPreview.vue',import.meta.url),'utf8');
    assert.match(viewer,/<template v-else-if="kind === 'pdf'"[\s\S]*?<iframe[\s\S]*?sandbox=""/);
    assert.match(viewer,/<FileTextPreview v-else-if="kind==='text'"/);
    assert.doesNotMatch(text,/v-html|innerHTML|<iframe/);
    assert.match(text,/readPreviewBytes\(response,TEXT_PREVIEW_BYTES,signal,props.file.size\)/);
    assert.match(text,/onBeforeUnmount\(release\)/);
});

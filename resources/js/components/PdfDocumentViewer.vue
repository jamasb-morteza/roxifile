<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowReactive } from 'vue';
import { ChevronLeft, ChevronRight, RotateCw, ZoomIn, ZoomOut, Search, Image as ImageIcon, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import { pdfPreview } from '@/routes/files';
import { readPreviewBytes, type PreviewSource } from '@/lib/filePreview';
import { normalizePage, validPdfInfo, resumeDocument, rememberDocument, searchDocument, PDF_MAX_TEXT_BYTES, PDF_THUMBNAIL_BATCH, type PdfInfo } from '@/lib/documentPreview';

const props=defineProps<{file:PreviewSource;operationId:number;accountScope:string;accountId:number}>();
const emit=defineEmits<{native:[]}>();
const {t}=useLocalization();
const info=ref<PdfInfo>();
const page=ref(1);
const pageDraft=ref('1');
const loadedPage=ref<number|null>(null);
const image=ref('');
const dimensions=ref({width:1,height:1});
const zoom=ref(100);
const rotation=ref(0);
const busy=ref(false);
const progress=ref('');
const error=ref('');
const textPages=ref<string[]|null>(null);
const query=ref('');
const showSearch=ref(false);
const remember=ref(true);
const thumbnails=shallowReactive(new Map<number,string>());
const thumbnailOffset=ref(1);
let controller:AbortController|undefined;
let disposed=false;
const results=computed(()=>textPages.value?searchDocument(textPages.value,query.value):[]);
const hasText=computed(()=>textPages.value?.some(text=>text.trim())??false);
const thumbPages=computed(()=>Array.from({length:Math.max(0,Math.min(PDF_THUMBNAIL_BATCH,(info.value?.pages??0)-thumbnailOffset.value+1))},(_,i)=>thumbnailOffset.value+i));
const sideways=computed(()=>rotation.value%180!==0);
const aspect=computed(()=>dimensions.value.width/dimensions.value.height);
const pageStyle=computed(()=>({width:zoom.value+'%',aspectRatio:String(sideways.value?1/aspect.value:aspect.value)}));
const imageStyle=computed(()=>({width:(sideways.value?aspect.value*100:100)+'%',transform:'translate(-50%, -50%) rotate('+rotation.value+'deg)'}));

function revokePage():void{
    if(image.value)URL.revokeObjectURL(image.value);
    image.value='';loadedPage.value=null;dimensions.value={width:1,height:1};
}
function release():void{
    disposed=true;controller?.abort();controller=undefined;
    revokePage();
    for(const url of thumbnails.values())URL.revokeObjectURL(url);
    thumbnails.clear();textPages.value=null;query.value='';
}
onBeforeUnmount(release);
function begin(label:string):AbortController{
    controller?.abort();
    const next=new AbortController();controller=next;busy.value=true;error.value='';progress.value=label;
    return next;
}
function valid(request:AbortController):boolean{return !disposed&&controller===request&&!request.signal.aborted;}
function finish(request:AbortController):void{
    if(controller===request){controller=undefined;busy.value=false;progress.value='';}
}
function setFailure(cause:unknown,request:AbortController):void{
    if(valid(request))error.value=cause instanceof Error&&cause.message==='busy'
        ?t('Document renderer is busy. Retry shortly.')
        :t('Advanced PDF preview is unavailable or exceeded its limits. Use the native viewer or retry.');
}
async function fetchResult(mode:'info'|'page'|'thumbnail'|'text',request:AbortController,target?:number):Promise<Uint8Array<ArrayBuffer>>{
    if(!/^[a-f0-9]{64}$/.test(props.accountScope))throw new Error('Missing account scope');
    const signal=AbortSignal.any([request.signal,AbortSignal.timeout(30000)]);
    const response=await fetch(pdfPreview.url(props.file.id,{query:{operation_id:props.operationId,mode,page:target,checksum:mode==='info'?undefined:info.value?.checksum}}),{
        headers:{Accept:mode==='page'||mode==='thumbnail'?'image/jpeg':'application/json','X-Roxifile-Offline-Scope':props.accountScope},
        cache:'no-store',redirect:'error',signal,
    });
    if(response.status===429){await response.body?.cancel().catch(()=>{});throw new Error('busy');}
    const expected=mode==='page'||mode==='thumbnail'?'image/jpeg':'application/json';
    if(response.headers.get('Content-Type')?.split(';',1)[0]!==expected){await response.body?.cancel().catch(()=>{});throw new Error('Invalid response');}
    return readPreviewBytes(response,mode==='info'?4096:mode==='text'?PDF_MAX_TEXT_BYTES*6+4096:mode==='thumbnail'?256*1024:4*1024*1024,signal);
}
async function render(target:number,request:AbortController):Promise<void>{
    const bytes=await fetchResult('page',request,target);
    if(!valid(request))return;
    if(bytes.length<4||bytes[0]!==0xff||bytes[1]!==0xd8)throw new Error('Invalid page');
    revokePage();
    page.value=target;pageDraft.value=String(target);
    image.value=URL.createObjectURL(new Blob([bytes],{type:'image/jpeg'}));
}
function pageLoaded(event:Event):void{
    const element=event.target as HTMLImageElement;
    if(!image.value||element.src!==image.value)return;
    dimensions.value={width:element.naturalWidth||1,height:element.naturalHeight||1};
    loadedPage.value=page.value;
    if(info.value&&remember.value)try{rememberDocument(window.localStorage,props.accountId,props.file.id,info.value,page.value);}catch{/* optional */}
}
function pageError():void{revokePage();error.value=t('PDF page could not be displayed.');}
async function load():Promise<void>{
    if(busy.value||disposed)return;
    const request=begin(t('Reading document…'));
    try{
        const result:unknown=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(await fetchResult('info',request)));
        if(!valid(request))return;
        if(!validPdfInfo(result))throw new Error('Invalid info');
        info.value=result;
        let target=1;
        if(remember.value)try{target=resumeDocument(window.localStorage,props.accountId,props.file.id,result);}catch{/* optional */}
        thumbnailOffset.value=Math.floor((target-1)/PDF_THUMBNAIL_BATCH)*PDF_THUMBNAIL_BATCH+1;
        progress.value=t('Rendering page…');
        await render(target,request);
    }catch(cause){setFailure(cause,request);}
    finally{finish(request);}
}
async function go(target:unknown):Promise<void>{
    if(busy.value||!info.value)return;
    const normalized=normalizePage(target,info.value.pages);
    if(normalized===null){pageDraft.value=String(page.value);return;}
    if(normalized===loadedPage.value)return;
    const request=begin(t('Rendering page…'));
    try{await render(normalized,request);}
    catch(cause){setFailure(cause,request);pageDraft.value=String(page.value);}
    finally{finish(request);}
}
async function loadThumbnails():Promise<void>{
    if(busy.value||!info.value)return;
    const request=begin(t('Rendering page thumbnails…'));
    try{
        // Cache only the visible batch, with no background prefetch.
        for(const [number,url] of thumbnails){
            if(!thumbPages.value.includes(number)){URL.revokeObjectURL(url);thumbnails.delete(number);}
        }
        for(const number of thumbPages.value){
            if(thumbnails.has(number))continue;
            const bytes=await fetchResult('thumbnail',request,number);
            if(!valid(request))return;
            if(bytes.length<4||bytes[0]!==0xff||bytes[1]!==0xd8)throw new Error('Invalid thumbnail');
            thumbnails.set(number,URL.createObjectURL(new Blob([bytes],{type:'image/jpeg'})));
        }
    }catch(cause){setFailure(cause,request);}
    finally{finish(request);}
}
function moveThumbnailBatch(step:number):void{
    if(busy.value||!info.value)return;
    thumbnailOffset.value=Math.max(1,Math.min(Math.floor((info.value.pages-1)/PDF_THUMBNAIL_BATCH)*PDF_THUMBNAIL_BATCH+1,thumbnailOffset.value+step*PDF_THUMBNAIL_BATCH));
    for(const url of thumbnails.values())URL.revokeObjectURL(url);
    thumbnails.clear();
}
async function loadText():Promise<void>{
    if(busy.value||!info.value)return;
    showSearch.value=true;
    if(textPages.value)return;
    const request=begin(t('Extracting document text…'));
    try{
        const result=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(await fetchResult('text',request))) as {pages:unknown};
        if(!valid(request))return;
        if(!Array.isArray(result.pages)||result.pages.length!==info.value.pages||!result.pages.every(text=>typeof text==='string')||
            result.pages.reduce((total,text)=>total+new TextEncoder().encode(text).length,0)>PDF_MAX_TEXT_BYTES)throw new Error('Invalid text');
        textPages.value=result.pages;
    }catch(cause){setFailure(cause,request);}
    finally{finish(request);}
}
function setRemember(enabled:boolean):void{
    remember.value=enabled;
    if(info.value)try{rememberDocument(window.localStorage,props.accountId,props.file.id,info.value,enabled?loadedPage.value:null);}catch{/* optional */}
}
onMounted(()=>{void load();});
</script>

<template>
    <div class="min-w-0 space-y-3" data-test="advanced-pdf-viewer">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-medium">{{ t('Advanced PDF viewer') }}</span>
            <Button size="sm" variant="outline" @click="emit('native')">{{ t('Native PDF viewer') }}</Button>
        </div>
        <p v-if="busy" class="text-muted-foreground text-xs" role="status">{{ progress }}</p>
        <p v-if="error" class="text-destructive text-sm" role="alert">{{ error }}</p>
        <Button v-if="error" size="sm" variant="outline" :disabled="busy" @click="load">{{ t('Retry') }}</Button>
        <template v-if="info">
            <div class="flex flex-wrap items-center gap-1">
                <Button size="icon" variant="outline" :aria-label="t('Previous page')" :disabled="busy||page<=1" @click="go(page-1)"><ChevronLeft class="size-4 rtl:rotate-180"/></Button>
                <form class="flex items-center gap-1" @submit.prevent="go(pageDraft)">
                    <input v-model="pageDraft" type="number" inputmode="numeric" min="1" :max="info.pages" :disabled="busy" class="bg-background w-16 rounded border p-1.5 text-center text-sm" :aria-label="t('Page number')"/>
                    <span class="text-muted-foreground text-xs">/ {{ info.pages }}</span>
                    <Button type="submit" size="sm" variant="ghost" :disabled="busy">{{ t('Go') }}</Button>
                </form>
                <Button size="icon" variant="outline" :aria-label="t('Next page')" :disabled="busy||page>=info.pages" @click="go(page+1)"><ChevronRight class="size-4 rtl:rotate-180"/></Button>
                <div class="ms-auto flex items-center gap-1">
                    <Button size="icon" variant="outline" :aria-label="t('Zoom out')" :disabled="zoom<=50" @click="zoom=Math.max(50,zoom-25)"><ZoomOut class="size-4"/></Button>
                    <Button size="sm" variant="outline" :aria-label="t('Fit width')" @click="zoom=100">{{ zoom }}%</Button>
                    <Button size="icon" variant="outline" :aria-label="t('Zoom in')" :disabled="zoom>=200" @click="zoom=Math.min(200,zoom+25)"><ZoomIn class="size-4"/></Button>
                    <Button size="icon" variant="outline" :aria-label="t('Rotate page')" @click="rotation=(rotation+90)%360"><RotateCw class="size-4"/></Button>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" :disabled="busy" @click="loadThumbnails"><ImageIcon class="size-4"/>{{ t('Page thumbnails') }}</Button>
                <Button size="sm" variant="outline" :disabled="busy" @click="loadText"><Search class="size-4"/>{{ t('Search document') }}</Button>
                <label class="ms-auto flex items-center gap-1 text-xs"><input type="checkbox" :checked="remember" @change="setRemember(($event.target as HTMLInputElement).checked)"/>{{ t('Remember page on this device') }}</label>
            </div>
            <div v-if="thumbnails.size||thumbnailOffset!==1" class="flex items-center gap-1">
                <Button size="icon" variant="ghost" :aria-label="t('Previous thumbnail group')" :disabled="busy||thumbnailOffset===1" @click="moveThumbnailBatch(-1)"><ChevronLeft class="size-4 rtl:rotate-180"/></Button>
                <div class="flex flex-1 gap-1 overflow-x-auto">
                    <Button v-for="number in thumbPages" :key="number" variant="outline" class="h-20 w-14 shrink-0 flex-col gap-0.5 p-1" :class="number===page?'border-primary':''" :disabled="busy" :aria-label="t('Page number')+' '+number" @click="go(number)">
                        <img v-if="thumbnails.has(number)" :src="thumbnails.get(number)" alt="" class="h-12 w-full object-contain"/><span class="text-xs">{{ number }}</span>
                    </Button>
                </div>
                <Button size="icon" variant="ghost" :aria-label="t('Next thumbnail group')" :disabled="busy||thumbnailOffset+PDF_THUMBNAIL_BATCH>info.pages" @click="moveThumbnailBatch(1)"><ChevronRight class="size-4 rtl:rotate-180"/></Button>
            </div>
            <div v-if="showSearch" class="space-y-2 rounded-md border p-2 text-sm">
                <div class="flex items-center gap-1"><input v-model="query" maxlength="128" class="bg-background min-w-0 flex-1 rounded border p-2 text-sm" :placeholder="t('Search extracted text')" :aria-label="t('Search extracted text')"/><Button size="icon" variant="ghost" :aria-label="t('Close')" @click="showSearch=false"><X class="size-4"/></Button></div>
                <p v-if="textPages&&!hasText" class="text-muted-foreground text-xs">{{ t('No embedded text was found. Scanned pages require OCR.') }}</p>
                <p v-else-if="textPages&&query.trim()&&!results.length" class="text-muted-foreground text-xs">{{ t('No matching pages') }}</p>
                <div v-if="results.length" class="flex max-h-32 flex-wrap gap-1 overflow-auto">
                    <Button v-for="result in results" :key="result.page" size="sm" variant="outline" :disabled="busy" @click="go(result.page)">{{ t('Page number') }} {{ result.page }} · {{ result.matches }}{{ result.matches===1000?'+':'' }}</Button>
                </div>
                <pre v-if="textPages&&hasText" dir="auto" class="max-h-40 overflow-auto whitespace-pre-wrap break-words rounded border bg-background p-2 text-xs">{{ textPages[page-1] }}</pre>
            </div>
            <div v-if="image" class="max-h-[70dvh] overflow-auto rounded-md border bg-muted p-2" data-test="pdf-page-scroll">
                <div class="relative mx-auto overflow-hidden bg-white" :style="pageStyle">
                    <img :key="image" :src="image" :alt="t('Page number')+' '+page" class="absolute top-1/2 left-1/2 h-auto max-w-none" :style="imageStyle" @load="pageLoaded" @error="pageError" data-test="pdf-page"/>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import MediaControls from '@/components/MediaControls.vue';
import FileTextPreview from '@/components/FileTextPreview.vue';
import PdfDocumentViewer from '@/components/PdfDocumentViewer.vue';
import { download as fileDownload } from '@/routes/files';
import { pdfOperationId, PDF_MAX_BYTES } from '@/lib/documentPreview';
import { ChevronLeft, ChevronRight, Maximize, Minimize, ZoomIn, ZoomOut } from '@lucide/vue';
import { previewKind, adjacentImage, galleryKey, type PreviewSource } from '@/lib/filePreview';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';

const props = defineProps<{
    open: boolean;
    file: PreviewSource | null;
    accountScope?:string;
    accountId?:number;
    advancedPdfEnabled?:boolean;
    gallery?: readonly {id:number;name:string;thumbnail?:string}[];
    url: string;
    stream?: ReadableStream<Uint8Array> | null;
    error: string;
}>();
const emit = defineEmits<{
    'update:open': [boolean];
    retry: [];
    download: [];
    navigate: [id:number];
}>();
const { t } = useLocalization();
const media = ref<HTMLMediaElement | null>(null);
const playbackError = ref('');
let streamReader: ReadableStreamDefaultReader<Uint8Array> | undefined;
let streamUrl = '';
let streamGeneration = 0;
let releasePendingWait: (() => void) | undefined;
const kind = computed(() => previewKind(props.file?.mime_type ?? ''));
const advancedPdf = ref(false);
const pdfOperation = computed(() => {
    if(!props.advancedPdfEnabled||kind.value!=='pdf'||!props.file||!props.accountScope||!props.accountId||!props.url||typeof window==='undefined'||
        props.file.size===undefined||props.file.size<1||props.file.size>PDF_MAX_BYTES)return null;
    return pdfOperationId(props.url,fileDownload.url(props.file.id),window.location.origin);
});
watch(()=>[props.open,props.file?.id,props.url,props.accountId,props.accountScope,props.advancedPdfEnabled],()=>{advancedPdf.value=false;},{flush:'sync'});
const wide = ref(false);
const zoomed = ref(false);
const galleryIndex = computed(() => props.gallery?.findIndex(row=>row.id===props.file?.id) ?? -1);
const galleryActive = computed(() => kind.value==='image' && galleryIndex.value>=0 && (props.gallery?.length??0)>1);
const previous = computed(() => galleryActive.value && props.file ? adjacentImage(props.gallery!.map(row=>row.id),props.file.id,-1):null);
const next = computed(() => galleryActive.value && props.file ? adjacentImage(props.gallery!.map(row=>row.id),props.file.id,1):null);
function navigate(id:number|null):void { if(id!==null && props.open && props.gallery?.some(row=>row.id===id))emit('navigate',id); }
function onGalleryKey(event:KeyboardEvent):void {
    if(!galleryActive.value || event.target!==event.currentTarget)return;
    const rtl=getComputedStyle(event.currentTarget as HTMLElement).direction==='rtl';
    const step=galleryKey(event,rtl);
    if(step!==null){event.preventDefault();navigate(step<0?previous.value:next.value);}
}
watch(()=>props.file?.id,()=>{zoomed.value=false;});
watch(()=>props.open,open=>{if(!open){wide.value=false;zoomed.value=false;}});

function release(): void {
    streamGeneration++;
    releasePendingWait?.();
    releasePendingWait = undefined;
    void streamReader?.cancel().catch(() => {});
    streamReader = undefined;
    if (streamUrl) URL.revokeObjectURL(streamUrl);
    streamUrl = '';
    if (!media.value) return;
    media.value.pause();
    media.value.removeAttribute('src');
    media.value.load();
}
async function playStream(
    stream: ReadableStream<Uint8Array>,
    mime: string,
    generation: number,
): Promise<void> {
    const sourceMime = mime;
    if (!window.MediaSource) {
        throw new Error(
            t('This browser cannot stream protected media. Use Download.'),
        );
    }
    if (!MediaSource.isTypeSupported(sourceMime)) {
        throw new Error(
            t(
                'This protected media format cannot stream in this browser. Use Download.',
            ),
        );
    }
    if (!media.value) {
        throw new Error(t('The media viewer is not ready. Close and retry.'));
    }
    const source = new MediaSource();
    streamUrl = URL.createObjectURL(source);
    media.value.src = streamUrl;
    const opened = await new Promise<boolean>((resolve, reject) => {
        const cleanup = (): void => {
            source.removeEventListener('sourceopen', onOpen);
            source.removeEventListener('sourceclose', onClose);
            source.removeEventListener('error', onError);
            releasePendingWait = undefined;
        };
        const onOpen = (): void => {
            cleanup();
            resolve(true);
        };
        const onClose = (): void => {
            cleanup();
            resolve(false);
        };
        const onError = (): void => {
            cleanup();
            reject(new Error(t('Streaming playback failed. Use Download.')));
        };
        releasePendingWait = onClose;
        source.addEventListener('sourceopen', onOpen, { once: true });
        source.addEventListener('sourceclose', onClose, { once: true });
        source.addEventListener('error', onError, { once: true });
    });
    if (!opened) return;
    if (generation !== streamGeneration || !media.value) return;
    const buffer = source.addSourceBuffer(sourceMime);
    const reader = stream.getReader();
    streamReader = reader;
    const waitForBuffer = (): Promise<void> =>
        new Promise((resolve, reject) => {
            const cleanup = (): void => {
                buffer.removeEventListener('updateend', complete);
                buffer.removeEventListener('error', failed);
                buffer.removeEventListener('abort', complete);
                if (releasePendingWait === complete) releasePendingWait = undefined;
            };
            const complete = (): void => { cleanup(); resolve(); };
            const failed = (): void => { cleanup(); reject(new Error(t('Media could not be decoded.'))); };
            releasePendingWait = complete;
            buffer.addEventListener('updateend', complete, {once:true});
            buffer.addEventListener('error', failed, {once:true});
            buffer.addEventListener('abort', complete, {once:true});
        });
    const waitForPlayback = (): Promise<void> =>
        new Promise((resolve) => {
            const element = media.value;
            if (!element) {
                resolve();
                return;
            }
            const complete = (): void => {
                element.removeEventListener('timeupdate', complete);
                element.removeEventListener('emptied', complete);
                releasePendingWait = undefined;
                resolve();
            };
            releasePendingWait = complete;
            element.addEventListener('timeupdate', complete, { once: true });
            element.addEventListener('emptied', complete, { once: true });
        });
    try {
        while (generation === streamGeneration) {
            const { done, value } = await reader.read();
            if (done) break;
            if (generation !== streamGeneration) break;
            if (buffer.updating) await waitForBuffer();
            if (generation !== streamGeneration) break;
            const mediaBytes = new Uint8Array(value.byteLength);
            mediaBytes.set(value);
            buffer.appendBuffer(mediaBytes.buffer);
            await waitForBuffer();
            if (generation !== streamGeneration) break;
            const currentTime = media.value?.currentTime ?? 0;
            if (buffer.buffered.length) {
                const start = buffer.buffered.start(0);
                const end = buffer.buffered.end(buffer.buffered.length - 1);
                if (start < currentTime - 30 && !buffer.updating) {
                    buffer.remove(start, currentTime - 30);
                    await waitForBuffer();
                }
                if (generation !== streamGeneration) break;
                if (end - currentTime > 30) await waitForPlayback();
            }
        }
        if (generation === streamGeneration && source.readyState === 'open')
            source.endOfStream();
    } finally {
        await reader.cancel().catch(() => {});
        reader.releaseLock();
        if (streamReader === reader) streamReader = undefined;
    }
}
watch(
    () => [props.open, props.file?.id, props.url, props.stream],
    async () => {
        release();
        playbackError.value = '';
        if (props.open && props.stream && props.file) {
            const generation = streamGeneration;
            try {
                await nextTick();
                if (generation !== streamGeneration) return;
                await playStream(
                    props.stream,
                    props.file.mime_type,
                    generation,
                );
            } catch (error) {
                if (generation === streamGeneration)
                    playbackError.value =
                        error instanceof Error &&
                        error.name === 'OperationError'
                            ? t(
                                  'Protected media could not be authenticated. The vault key may be wrong or the encrypted file may be damaged.',
                              )
                            : error instanceof Error
                              ? error.message
                              : t('Playback failed. Use Download.');
            }
        }
    },
    { flush: 'sync' },
);
onBeforeUnmount(release);
</script>

<template>
    <Sheet :open="open" @update:open="emit('update:open', $event)">
        <SheetContent
            class="w-full sm:max-w-none"
            :class="wide ? 'sm:w-[min(98vw,90rem)]' : 'sm:w-[min(80vw,48rem)]'"
            data-test="media-viewer"
        >
            <SheetHeader class="pe-12">
                <SheetTitle class="break-words">{{ file?.name }}</SheetTitle>
                <SheetDescription>{{
                    t('Preview file contents and details.')
                }}</SheetDescription>
            </SheetHeader>
            <div class="flex shrink-0 flex-wrap items-center justify-between gap-2 px-4">
                <div v-if="galleryActive" class="flex items-center gap-1" role="group" :aria-label="t('Image gallery')" tabindex="0" @keydown="onGalleryKey" data-test="gallery-navigation">
                    <Button size="icon" variant="outline" :disabled="previous===null" :aria-label="t('Previous image')" @click="navigate(previous)"><ChevronLeft class="size-4 rtl:rotate-180"/></Button>
                    <span class="px-2 text-xs tabular-nums" aria-live="polite">{{ galleryIndex+1 }} / {{ gallery?.length }}</span>
                    <Button size="icon" variant="outline" :disabled="next===null" :aria-label="t('Next image')" @click="navigate(next)"><ChevronRight class="size-4 rtl:rotate-180"/></Button>
                </div>
                <div class="ms-auto flex items-center gap-1">
                    <Button v-if="kind==='image'&&url&&!error&&!playbackError" size="icon" variant="outline" :aria-label="zoomed?t('Fit image'):t('Actual size')" :aria-pressed="zoomed" @click="zoomed=!zoomed"><ZoomOut v-if="zoomed" class="size-4"/><ZoomIn v-else class="size-4"/></Button>
                    <Button size="icon" variant="outline" :aria-label="wide?t('Restore viewer size'):t('Expand viewer')" :aria-pressed="wide" @click="wide=!wide"><Minimize v-if="wide" class="size-4"/><Maximize v-else class="size-4"/></Button>
                </div>
            </div>
            <div v-if="galleryActive && gallery?.some(row=>row.thumbnail)" class="flex shrink-0 gap-1 overflow-x-auto px-4" data-test="gallery-thumbnails">
                <Button v-for="row in gallery" :key="row.id" variant="outline" class="size-12 shrink-0 overflow-hidden p-0" :aria-label="row.name" :aria-current="row.id===file?.id?'true':undefined" :class="row.id===file?.id?'border-primary ring-1 ring-primary':''" @click="navigate(row.id)">
                    <img v-if="row.thumbnail" :src="row.thumbnail" alt="" class="size-full object-contain"/><span v-else class="truncate px-1 text-[10px]">{{ row.name }}</span>
                </Button>
            </div>
            <div class="min-h-0 flex-1 space-y-6 overflow-auto px-4">
                <div
                    class="bg-muted/60 flex min-w-0 min-h-64 flex-col items-stretch justify-center gap-4 overflow-hidden rounded-2xl border p-4"
                    data-test="media-preview-frame"
                >
                    <p v-if="error || playbackError" role="alert">
                        {{ error || playbackError }}
                    </p>
                    <p v-else-if="!kind" role="alert">
                        {{
                            t(
                                'Preview is unavailable for this format. Use Download.',
                            )
                        }}
                    </p>
                    <p
                        v-else-if="!url && !stream"
                        class="animate-pulse"
                        role="status"
                    >
                        {{ t('Preparing preview…') }}
                    </p>
                    <template v-else-if="open && file">
                        <div v-if="kind === 'image'" class="min-w-0 overflow-auto" :class="zoomed?'max-h-[65dvh]':'flex justify-center'">
                        <img
                            :key="url"
                            :src="url || undefined"
                            :alt="file.name"
                            class="block h-auto w-auto object-contain" :class="zoomed ? 'max-w-none max-h-none' : 'max-h-[50dvh] max-w-full self-center'"
                            @error="
                                playbackError = t(
                                    'Preview is unavailable or the saved copy may be corrupt. Refresh it online or use Download.',
                                )
                            "
                        />
                        </div>
                        <MediaControls
                            v-else-if="kind === 'video' || kind === 'audio'"
                            :media="media"
                            :video="kind === 'video'"
                        >
                            <component
                                :is="kind"
                                :key="url"
                                ref="media"
                                :src="url || undefined"
                                playsinline
                                preload="metadata"
                                class="max-h-[50vh]"
                                @error="
                                    playbackError = t(
                                        'Playback is unavailable or the saved copy may be corrupt. Refresh it online or download.',
                                    )
                                "
                            />
                        </MediaControls>
                        <template v-else-if="kind === 'pdf'">
                            <PdfDocumentViewer v-if="advancedPdf && pdfOperation!==null && accountId && accountScope"
                                :key="file.id+':'+pdfOperation+':'+accountScope"
                                :file="file" :operation-id="pdfOperation" :account-id="accountId" :account-scope="accountScope" @native="advancedPdf=false"/>
                            <template v-else>
                                <Button v-if="pdfOperation!==null" size="sm" variant="outline" class="self-start" @click="advancedPdf=true">{{ t('Advanced PDF viewer') }}</Button>
                        <iframe
                            :key="url"
                            :src="url"
                            sandbox=""
                            :title="file.name"
                            class="w-full rounded-md border" :class="wide?'h-[72dvh]':'h-[55dvh] min-h-64'"
                        />
                            </template>
                        </template>
                        <FileTextPreview v-else-if="kind==='text'" :key="file.id+':'+url" :file="file" :url="url" :account-scope="accountScope"/>
                    </template>
                </div>
                <slot />
            </div>
            <div v-if="file" class="flex shrink-0 gap-2 p-4">
                <Button variant="outline" @click="emit('retry')">{{
                    t('Prepare again')
                }}</Button>
                <Button @click="emit('download')">{{ t('Download') }}</Button>
            </div>
        </SheetContent>
    </Sheet>
</template>

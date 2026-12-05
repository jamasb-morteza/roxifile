<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as versions from '@/routes/files/versions';
import * as edits from '@/routes/files/text-edits';
import * as operations from '@/routes/file-operations';
import { preparedDownloadUrl } from '@/lib/browserDownloadTransfer';
import { browserAccount, browserLogoutEpoch } from '@/lib/browserStorageAccount';
import { onBrowserCopiesChanged } from '@/lib/browserDownloads';
import { textEditable, readTextSource, encodeText, markdownBlocks, markdownInline, codeTokens, TEXT_EDITOR_PREVIEW_CHARS, type TextDocument, type TextSource, type TextToken } from '@/lib/textEditor';

type Source = TextSource & {id:number; checksum:string; available:boolean};
type History = {revision:number;current_file_id:number|null;can_append:boolean;versions:Source[]};
type Receipt = {operation_id:number;file_id:number|null;status:string;published:boolean};
type Submission = {id:string;bytes:Uint8Array<ArrayBuffer>;revision:number;checksum:string;name:string};

const props = defineProps<{fileId:number|null}>();
const emit = defineEmits<{close:[];saved:[]}>();
const { t } = useLocalization();
const page = usePage();
const account = computed(()=>Number(page.props.auth.user?.id));
const source = shallowRef<Source>();
const original = shallowRef<TextDocument>();
const revision = ref(0);
const draft = ref('');
const submission = shallowRef<Submission>();
const receipt = shallowRef<Receipt>();
const busy = ref(false);
const progress = ref(0);
const message = ref('');
const mode = ref<'edit'|'split'|'preview'>('split');
let request:AbortController|undefined;
let editorEpoch:string|null=null;
const draftUrls=new Set<string>();
const dirty = computed(()=>original.value !== undefined && draft.value !== original.value.text);
const markdown = computed(()=>/\.(md|markdown)$/i.test(source.value?.name ?? ''));
const blocks = computed(()=>markdown.value && mode.value !== 'edit' ? markdownBlocks(draft.value) : []);
const tokens = computed(()=>!markdown.value && mode.value !== 'edit' ? codeTokens(draft.value) : []);
const previewLimited = computed(()=>draft.value.length > TEXT_EDITOR_PREVIEW_CHARS);
const byteCount = computed(()=>{
    if (!original.value) return 0;
    try { return encodeText(original.value,draft.value).byteLength; } catch { return -1; }
});
const tokenClass:Record<TextToken['kind'],string> = {
    plain:'',keyword:'text-violet-600 dark:text-violet-300',string:'text-emerald-700 dark:text-emerald-300',
    number:'text-sky-700 dark:text-sky-300',comment:'text-muted-foreground italic',strong:'font-bold',emphasis:'italic',code:'rounded bg-muted px-1 font-mono',
};

function reset():void {
    request?.abort();
    request=undefined;
    for (const url of draftUrls) URL.revokeObjectURL(url);
    draftUrls.clear();
    editorEpoch=null;
    busy.value=false;
    source.value=undefined;
    original.value=undefined;
    draft.value='';
    submission.value=undefined;
    receipt.value=undefined;
    progress.value=0;
    message.value='';
    revision.value=0;
}

function start():{signal:AbortSignal;valid:()=>boolean} {
    request?.abort();
    const controller=new AbortController();
    request=controller;
    const owner=account.value;
    const file=props.fileId;
    const epoch=browserLogoutEpoch(owner);
    editorEpoch=epoch;
    busy.value=true;
    message.value='';
    return {signal:controller.signal,valid:()=>request===controller && !controller.signal.aborted &&
        props.fileId===file && account.value===owner && browserLogoutEpoch(owner)===epoch};
}

function csrf():string {
    return decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) ?? '');
}

async function load():Promise<void> {
    const id=props.fileId;
    if (!id) return;
    const {signal,valid}=start();
    try {
        const deadline=AbortSignal.any([signal,AbortSignal.timeout(300_000)]);
        const response=await fetch(versions.index.url(id),{headers:{Accept:'application/json'},cache:'no-store',signal:deadline,redirect:'error'});
        if (!response.ok) throw new Error('Unavailable');
        const history=await response.json() as History;
        const file=history.versions.find(item=>item.id===id);
        if (!file?.available || !textEditable(file) || !/^[a-f0-9]{64}$/.test(file.checksum ?? '')) throw new Error('Unsupported file');
        if (history.current_file_id!==id) {
            if (valid()) message.value=t('Open the current version before editing.');
            return;
        }
        if (!history.can_append) { if(valid()) message.value=t('No more versions can be added to this group.'); return; }
        const url=await preparedDownloadUrl(id,deadline,false,null);
        if (!valid()) return;
        const download=await fetch(url,{signal:deadline,cache:'no-store',redirect:'error'});
        const document=await readTextSource(download,file.size,file.checksum,deadline);
        if (!valid()) return;
        source.value=file;
        original.value=document;
        revision.value=history.revision;
        draft.value=document.text;
    } catch {
        if (valid()) message.value=t('Could not open verified UTF-8 text. Binary, mixed line endings and unsupported files are not editable.');
    } finally { if (valid()) busy.value=false; }
}

function pause(signal:AbortSignal):Promise<void> {
    return new Promise((resolve,reject)=>{
        const abort=()=>{clearTimeout(timer);reject(signal.reason);};
        const timer=setTimeout(()=>{signal.removeEventListener('abort',abort);resolve();},1500);
        signal.addEventListener('abort',abort,{once:true});
        if(signal.aborted) abort();
    });
}

async function save():Promise<void> {
    const id=props.fileId;
    if (!id || busy.value || !original.value || !source.value || !dirty.value || byteCount.value<1) return;
    if (browserLogoutEpoch(account.value)!==editorEpoch) { reset(); emit('close'); return; }
    if (!submission.value) {
        try {
            submission.value={id:crypto.randomUUID(),bytes:encodeText(original.value,draft.value),revision:revision.value,checksum:source.value.checksum,name:source.value.name};
        } catch { message.value=t('Only supported non-empty UTF-8 text files up to 256 KiB can be edited.'); return; }
    }
    const edit=submission.value;
    const {signal,valid}=start();
    const deadline=AbortSignal.any([signal,AbortSignal.timeout(300_000)]);
    try {
        if (!receipt.value) {
            const body=new FormData();
            body.append('file',new File([edit.bytes],edit.name,{type:'text/plain'}));
            body.append('request_id',edit.id);
            body.append('expected_revision',String(edit.revision));
            body.append('expected_checksum',edit.checksum);
            const response=await fetch(edits.store.url(id),{method:'POST',headers:{Accept:'application/json','X-XSRF-TOKEN':csrf()},body,signal:deadline,redirect:'error'});
            if (response.status===409 || response.status===422 || response.status===403 || response.status===404) {
                if(valid()) message.value=response.status===409?t('Version history changed. Refresh and try again.'):t('The text edit was rejected. Your draft has not been discarded.');
                return;
            }
            if (!response.ok) throw new Error('Reservation unavailable');
            const result=await response.json() as Receipt;
            if (!valid()) return;
            if (!Number.isSafeInteger(result.operation_id) || result.operation_id<1 || !Number.isSafeInteger(result.file_id) || !result.file_id) throw new Error('Invalid receipt');
            receipt.value=result;
        }
        if (!receipt.value.published) {
            while (receipt.value.status!=='completed') {
                if (['failed','cancelled','needs_review'].includes(receipt.value.status)) {
                    if(valid()) message.value=t('Upload needs attention. Check Transfer Manager, then resume this save.');
                    return;
                }
                await pause(deadline);
                if(!valid()) return;
                const response=await fetch(operations.index({query:{ids:[receipt.value.operation_id]}}).url,
                    {headers:{Accept:'application/json'},cache:'no-store',signal:deadline,redirect:'error'});
                if(!response.ok) throw new Error('Status unavailable');
                const result=await response.json() as {operations:{operation_id:number;file_id:number|null;status:string;progress:number}[]};
                if(!valid()) return;
                const row=result.operations.find(item=>item.operation_id===receipt.value?.operation_id && item.file_id===receipt.value?.file_id);
                if(!row) throw new Error('Missing receipt');
                receipt.value={...receipt.value,status:row.status};
                progress.value=row.progress;
            }
            if(!valid()) return;
            const response=await fetch(edits.publish.url({file:id,operation:receipt.value.operation_id}),
                {method:'POST',headers:{Accept:'application/json','X-XSRF-TOKEN':csrf()},signal:deadline,redirect:'error'});
            if(response.status===409 || response.status===422 || response.status===404) {
                if(valid()) message.value=t('The edited file is stored separately. Version linking was blocked; use Version history to resolve the conflict.');
                return;
            }
            if(!response.ok) throw new Error('Publication unavailable');
            const result=await response.json() as Receipt;
            if(!valid()) return;
            if(!result.published || result.file_id!==receipt.value.file_id || result.operation_id!==receipt.value.operation_id) throw new Error('Publication not confirmed');
            receipt.value=result;
        }
        if(valid()) {
            original.value={...original.value,text:draft.value};
            submission.value=undefined;
            emit('saved');
            emit('close');
        }
    } catch {
        if(valid()) message.value=t('Save interrupted. Resume using the same request; your draft is still here.');
    } finally { if(valid()) busy.value=false; }
}

function resume():void {
    // Recheck the same durable receipt even after a worker retry; never
    // allocate another upload just because its previous response was lost.
    if(receipt.value && ['failed','cancelled','needs_review'].includes(receipt.value.status)) receipt.value={...receipt.value,status:'pending'};
    void save();
}

function discard():boolean {
    return !dirty.value && !submission.value || window.confirm(t('Discard unsaved text? An upload already accepted by the server may still finish.'));
}

function close():void {
    if(!discard()) return;
    reset();
    emit('close');
}

function exportDraft():void {
    if(!original.value || !source.value || byteCount.value<1) return;
    const url=URL.createObjectURL(new Blob([encodeText(original.value,draft.value)],{type:'text/plain;charset=utf-8'}));
    const anchor=document.createElement('a');
    anchor.href=url;
    anchor.download=source.value.name;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    draftUrls.add(url);
    setTimeout(()=>{URL.revokeObjectURL(url);draftUrls.delete(url);},60_000);
}

function beforeUnload(event:BeforeUnloadEvent):void {
    if(dirty.value || submission.value) { event.preventDefault(); event.returnValue=''; }
}

let removeBefore:(()=>void)|undefined;
let removeAccountListener:(()=>void)|undefined;
onMounted(()=>{
    window.addEventListener('beforeunload',beforeUnload);
    removeAccountListener=onBrowserCopiesChanged(()=>{
        if(props.fileId && editorEpoch!==null && (browserLogoutEpoch(account.value)!==editorEpoch || browserAccount()!==account.value)) {reset();emit('close');}
    });
    removeBefore=router.on('before',event=>{
        if(!props.fileId || (!dirty.value && !submission.value)) return;
        if(event.detail.visit.url.href===window.location.href && event.detail.visit.method==='get') return;
        if(!discard()) return false;
        reset();
        emit('close');
    });
});
onBeforeUnmount(()=>{window.removeEventListener('beforeunload',beforeUnload);removeBefore?.();removeAccountListener?.();reset();});
watch(()=>props.fileId, id=>{ reset(); if(id) void load(); },{immediate:true});
watch(account,()=>{ reset(); emit('close'); },{flush:'sync'});
</script>

<template>
    <Dialog :open="fileId !== null" @update:open="value => { if (!value) close(); }">
        <DialogContent class="max-h-[92dvh] w-[96vw] overflow-y-auto sm:max-w-5xl" @keydown.ctrl.s.prevent="resume" @keydown.meta.s.prevent="resume">
            <DialogTitle>{{ t('Edit text file') }}<span v-if="source" class="ms-2 break-all text-muted-foreground text-sm">{{ source.name }}</span></DialogTitle>
            <DialogDescription>{{ t('Save creates a new file version. Existing file-specific share links stay unchanged; shared folders may include the new file.') }}</DialogDescription>
            <p v-if="message" role="alert" class="rounded-md border p-2 text-sm text-muted-foreground">{{ message }}</p>
            <p v-if="busy && !original" role="status" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
            <template v-if="original">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-1">
                        <Button size="sm" :variant="mode === 'edit' ? 'default' : 'outline'" @click="mode = 'edit'">{{ t('Edit') }}</Button>
                        <Button size="sm" :variant="mode === 'split' ? 'default' : 'outline'" @click="mode = 'split'">{{ t('Split view') }}</Button>
                        <Button size="sm" :variant="mode === 'preview' ? 'default' : 'outline'" @click="mode = 'preview'">{{ t('Preview') }}</Button>
                    </div>
                    <div class="text-xs text-muted-foreground" role="status">
                        <span v-if="dirty">{{ t('Unsaved changes') }} · </span>
                        <span v-if="byteCount >= 0">{{ byteCount.toLocaleString() }} B</span><span v-else>{{ t('Invalid or oversized text') }}</span>
                        · {{ original.newline === '\r\n' ? 'CRLF' : original.newline === '\r' ? 'CR' : 'LF' }} · UTF-8<span v-if="original.bom"> BOM</span>
                    </div>
                </div>
                <div class="grid min-w-0 gap-3" :class="mode === 'split' ? 'md:grid-cols-2' : 'grid-cols-1'">
                    <textarea v-if="mode !== 'preview'" v-model="draft" :disabled="busy || !!submission" :aria-label="t('Edit text file')" spellcheck="false"
                        class="bg-background min-h-[45dvh] w-full resize-y rounded-md border p-3 font-mono text-sm leading-6" dir="auto" maxlength="262144" />
                    <div v-if="mode !== 'edit'" class="bg-muted/20 min-w-0 max-h-[50dvh] overflow-auto rounded-md border p-3" dir="auto">
                        <p v-if="previewLimited" class="mb-2 text-xs text-muted-foreground">{{ t('Preview limited to the first 32 Ki characters.') }}</p>
                        <template v-if="markdown">
                            <template v-for="(block,index) in blocks" :key="index">
                                <hr v-if="block.kind==='rule'" class="my-3" />
                                <div v-else-if="block.kind==='space'" class="h-3"></div>
                                <pre v-else-if="block.kind==='code'" class="bg-muted my-2 whitespace-pre-wrap break-words rounded p-2 font-mono text-sm">{{ block.text }}</pre>
                                <div v-else class="whitespace-pre-wrap break-words" :class="block.kind==='heading' ? (block.level===1 ? 'my-2 text-2xl font-bold' : 'my-2 text-lg font-semibold') : block.kind==='quote' ? 'my-1 border-s-2 ps-3 text-muted-foreground' : block.kind==='list' ? 'ps-3' : 'leading-6'">
                                    <span v-if="block.kind==='list'" aria-hidden="true">• </span><span v-for="(token,i) in markdownInline(block.text)" :key="i" :class="tokenClass[token.kind]">{{ token.text }}</span>
                                </div>
                            </template>
                        </template>
                        <pre v-else class="whitespace-pre-wrap break-words font-mono text-sm leading-6" dir="ltr"><span v-for="(token,index) in tokens" :key="index" :class="tokenClass[token.kind]">{{ token.text }}</span></pre>
                    </div>
                </div>
                <div v-if="receipt" class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground" role="status">
                    <span>{{ t('Upload operation') }} #{{ receipt.operation_id }} · {{ receipt.status }} · {{ t('File') }} #{{ receipt.file_id }}</span>
                    <progress :value="progress" max="100" />
                </div>
            </template>
            <DialogFooter class="flex-wrap gap-2">
                <Button v-if="original" variant="outline" :disabled="byteCount<1" @click="exportDraft">{{ t('Download draft') }}</Button>
                <Button v-if="original" :disabled="busy || !dirty || byteCount<1" @click="resume">{{ submission ? t('Resume save') : t('Save as new version') }}</Button>
                <Button v-else-if="!busy" variant="outline" @click="load">{{ t('Retry') }}</Button>
                <Button variant="ghost" @click="close">{{ t('Close') }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { FileArchive, Folder, FileIcon } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as files from '@/routes/files';
import { preparedDownloadUrl } from '@/lib/browserDownloadTransfer';
import { browserLogoutEpoch, browserAccount, offlineScopeHeaders, requireOfflineWrite } from '@/lib/browserStorageAccount';
import { onBrowserCopiesChanged } from '@/lib/browserDownloads';
import { readZipEntry } from '@/lib/zipCollection';
import { inspectZip, extractZipSelection, zipPreviewable, type ArchiveManifest } from '@/lib/zipArchive';
import type { FolderImportPlan } from '@/lib/folderImport';

type Source = {id:number;name:string;size:number;mime_type:string;checksum:string;directory_id:number|null;directory_path:string;connection_id:number|null;encryption_mode:string;encryption_header:string|null;metadata_protected:boolean;flagged:boolean;status:string;telegram:{connection:string|null}};
const props=defineProps<{fileId:number|null; enqueue:(plan:FolderImportPlan,source:Source,signal:AbortSignal)=>Promise<number>}>();
const emit=defineEmits<{close:[]}>();
const {t}=useLocalization();
const page=usePage();
const account=computed(()=>Number(page.props.auth.user?.id));
const source=shallowRef<Source>();
const archive=shallowRef<Uint8Array<ArrayBuffer>>();
const manifest=shallowRef<ArchiveManifest>();
const selected=ref<number[]>([]);
const busy=ref(false);
const progress=ref('');
const error=ref('');
let request:AbortController|undefined;
let epoch:string|null=null;
let owner:number|null=null;

const folders=computed(()=>{
    const paths=new Map<string,number[]>();
    for(const entry of manifest.value?.entries??[]){
        const parts=entry.path.split('/');
        const depth=entry.directory?parts.length:parts.length-1;
        for(let i=1;i<=depth;i++){
            const path=parts.slice(0,i).join('/');
            const ids=paths.get(path)??[];
            ids.push(entry.id);
            paths.set(path,ids);
        }
    }
    return [...paths].sort(([a],[b])=>a.localeCompare(b)).map(([path,ids])=>({path,ids}));
});
const selectedCount=computed(()=>selected.value.length);
const totalSelected=computed(()=>manifest.value?.entries.filter(entry=>selected.value.includes(entry.id)).reduce((sum,entry)=>sum+entry.size,0)??0);
const formatBytes=(size:number)=>size<1024?size+' B':size<1024**2?(size/1024).toFixed(1)+' KiB':(size/1024**2).toFixed(1)+' MiB';

function reset():void {
    request?.abort();request=undefined;
    owner=null;epoch=null;
    source.value=undefined;archive.value=undefined;manifest.value=undefined;
    selected.value=[];busy.value=false;progress.value='';error.value='';
}
function close():void { reset();emit('close'); }
function start():{signal:AbortSignal;valid:()=>boolean}{
    request?.abort();
    const controller=new AbortController();request=controller;
    const id=props.fileId;
    owner=account.value;epoch=browserLogoutEpoch(owner);
    const capturedOwner=owner,capturedEpoch=epoch;
    busy.value=true;error.value='';progress.value='';
    return {signal:controller.signal,valid:()=>request===controller&&!controller.signal.aborted&&props.fileId===id&&account.value===capturedOwner&&browserLogoutEpoch(capturedOwner)===capturedEpoch};
}
async function snapshot(id:number,signal:AbortSignal):Promise<Source>{
    const response=await fetch(files.index.url({query:{file:id,offline_snapshot:1}}),{headers:{Accept:'application/json',...offlineScopeHeaders(account.value)},cache:'no-store',redirect:'error',signal});
    if(!response.ok) throw new Error('Unavailable');
    const {selected_file:file}=await response.json() as {selected_file:Source};
    if(!file || file.id!==id || file.status!=='uploaded'||file.encryption_mode!=='none'||file.encryption_header!==null||file.metadata_protected||file.flagged||
        !zipPreviewable(file)||!/^[a-f0-9]{64}$/.test(file.checksum??'')) throw new Error('Unsupported source');
    return file;
}
async function load():Promise<void>{
    const id=props.fileId;
    if(!id)return;
    const {signal,valid}=start();
    try{
        const deadline=AbortSignal.any([signal,AbortSignal.timeout(300000)]);
        progress.value=t('Preparing archive…');
        requireOfflineWrite(account.value);
        const file=await snapshot(id,deadline);
        const url=await preparedDownloadUrl(id,deadline,false,account.value);
        if(!valid())return;
        const response=await fetch(url,{headers:offlineScopeHeaders(account.value),cache:'no-store',redirect:'error',signal:deadline});
        const bytes=await readZipEntry(response,file.size,deadline);
        const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes)),b=>b.toString(16).padStart(2,'0')).join('');
        if(digest!==file.checksum)throw new Error('Checksum mismatch');
        const parsed=inspectZip(bytes);
        if(!valid())return;
        source.value=file;archive.value=bytes;manifest.value=parsed;selected.value=[];
    }catch{if(valid())error.value=t('Could not open this ZIP. The archive is unsupported, unsafe, damaged or too large.');}
    finally{if(valid()){busy.value=false;progress.value='';}}
}
function toggle(ids:number[],checked:boolean):void{
    if(busy.value)return;
    const next=new Set(selected.value);
    for(const id of ids)checked?next.add(id):next.delete(id);
    selected.value=[...next];
}
async function extract():Promise<void>{
    const file=source.value,bytes=archive.value;
    if(!file||!bytes||busy.value||!selectedCount.value||!file.connection_id)return;
    if(owner!==account.value||epoch!==browserLogoutEpoch(account.value)){close();return;}
    const {signal,valid}=start();
    try{
        const deadline=AbortSignal.any([signal,AbortSignal.timeout(120000)]);
        const plan=await extractZipSelection(bytes,[...selected.value],deadline,(done,total)=>{if(valid())progress.value=t('Verifying archive entries')+' '+done+'/'+total;});
        if(!valid())return;
        requireOfflineWrite(account.value);
        const fresh=await snapshot(file.id,deadline);
        if(!valid())return;
        if(fresh.checksum!==file.checksum||fresh.size!==file.size||fresh.directory_id!==file.directory_id||fresh.connection_id!==file.connection_id)throw new Error('Source changed');
        progress.value=t('Creating folders and queueing files…');
        const count=await props.enqueue(plan,fresh,deadline);
        if(!valid())return;
        if(count!==plan.files.length)throw new Error('Queue incomplete');
        close();
    }catch{if(valid())error.value=t('Extraction was not completed. Check the source, destination and Transfer Manager before retrying.');}
    finally{if(valid()){busy.value=false;progress.value='';}}
}
function cancel():void{
    request?.abort();
    busy.value=false;progress.value='';
    error.value=t('Archive operation cancelled. Check Transfer Manager for any already queued files.');
}
let unsubscribe:(()=>void)|undefined;
onMounted(()=>{unsubscribe=onBrowserCopiesChanged(()=>{
    if(props.fileId&&owner!==null&&(browserLogoutEpoch(owner)!==epoch||browserAccount()!==owner))close();
});});
onBeforeUnmount(()=>{unsubscribe?.();reset();});
watch(()=>props.fileId,id=>{reset();if(id)void load();},{immediate:true});
watch(account,()=>{if(props.fileId)close();},{flush:'sync'});
</script>

<template>
    <Dialog :open="fileId !== null" @update:open="value=>{if(!value)close();}">
        <DialogContent class="max-h-[90dvh] w-[96vw] overflow-y-auto sm:max-w-3xl">
            <DialogTitle class="flex items-center gap-2"><FileArchive class="size-5 shrink-0" />{{ t('Archive preview') }}</DialogTitle>
            <DialogDescription>{{ t('Extract selected entries beside the original ZIP using its storage chat. Existing folders are reused; the archive stays unchanged. Extracted files are independent uploads and may appear in shared folders.') }}</DialogDescription>
            <p v-if="error" class="text-destructive text-sm" role="alert">{{ error }}</p>
            <p v-if="busy" class="text-muted-foreground text-sm" role="status">{{ progress || t('Loading…') }}</p>
            <template v-if="manifest && source">
                <div class="space-y-1 rounded-md border p-3 text-sm">
                    <p class="break-all font-medium">{{ source.name }}</p>
                    <p class="text-muted-foreground break-all text-xs">{{ source.directory_path || '/' }} · {{ source.telegram.connection || t('Unknown chat') }}</p>
                    <p class="text-muted-foreground text-xs">{{ manifest.entries.length }} {{ t('Archive entries') }} · {{ formatBytes(manifest.totalSize) }}</p>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <div class="flex gap-2">
                        <Button size="sm" variant="outline" :disabled="busy || !manifest.entries.length" @click="toggle(manifest.entries.map(e=>e.id),true)">{{ t('Select all') }}</Button>
                        <Button size="sm" variant="ghost" :disabled="busy || !selectedCount" @click="selected=[]">{{ t('Clear selection') }}</Button>
                    </div>
                    <span class="text-muted-foreground">{{ selectedCount }} / {{ manifest.entries.length }} · {{ formatBytes(totalSelected) }}</span>
                </div>
                <div class="max-h-[45dvh] space-y-1 overflow-auto rounded-md border p-2 text-sm">
                    <label v-for="folder in folders" :key="'folder:'+folder.path" class="flex items-center gap-2 rounded p-2 hover:bg-muted/50">
                        <input type="checkbox" :checked="folder.ids.every(id=>selected.includes(id))" :indeterminate="folder.ids.some(id=>selected.includes(id))&&!folder.ids.every(id=>selected.includes(id))" :disabled="busy" @change="toggle(folder.ids,($event.target as HTMLInputElement).checked)" />
                        <Folder class="text-muted-foreground size-4 shrink-0" /><span class="min-w-0 flex-1 break-all" dir="auto">{{ folder.path }}/</span>
                    </label>
                    <label v-for="entry in manifest.entries.filter(e=>!e.directory)" :key="entry.id" class="flex items-center gap-2 rounded p-2 hover:bg-muted/50">
                        <input type="checkbox" :checked="selected.includes(entry.id)" :disabled="busy" @change="toggle([entry.id],($event.target as HTMLInputElement).checked)" />
                        <FileIcon class="text-muted-foreground size-4 shrink-0" /><span class="min-w-0 flex-1 break-all" dir="auto">{{ entry.path }}</span>
                        <span class="text-muted-foreground shrink-0 text-xs">{{ formatBytes(entry.size) }}</span>
                    </label>
                    <p v-if="!manifest.entries.length" class="text-muted-foreground p-3">{{ t('This archive is empty.') }}</p>
                </div>
            </template>
            <DialogFooter class="flex-wrap gap-2">
                <Button v-if="busy" variant="outline" @click="cancel">{{ t('Cancel') }}</Button>
                <Button v-else-if="!manifest" variant="outline" @click="load">{{ t('Retry') }}</Button>
                <Button v-if="manifest" :disabled="busy || !selectedCount || !source?.connection_id" @click="extract">{{ t('Extract selected') }}</Button>
                <Button variant="ghost" @click="close">{{ t('Close') }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

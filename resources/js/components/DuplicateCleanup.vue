<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/files/duplicates';
import { browserAccount, browserLogoutEpoch, offlineScopeHeaders, requireOfflineWrite } from '@/lib/browserStorageAccount';
import { onBrowserCopiesChanged } from '@/lib/browserDownloads';

type Candidate = {id:number;name:string;directory:string|null;connection:string|null;size:number;updated_at:string|null;can_keep:boolean;can_trash:boolean;blockers:string[]};
type Snapshot = {checksum:string;size:number;count:number;truncated:boolean;files:Candidate[];recommended_keep_id:number|null;potential_bytes:number;fingerprint:string};
const props=defineProps<{fileId:number|null}>();
const emit=defineEmits<{close:[];changed:[count:number]}>();
const {t}=useLocalization();
const page=usePage();
const account=computed(()=>Number(page.props.auth.user?.id));
const snapshot=shallowRef<Snapshot>();
const keep=ref<number|null>(null);
const selected=ref<number[]>([]);
const confirmed=ref(false);
const busy=ref(false);
const error=ref('');
let request:AbortController|undefined;
let owner:number|null=null,epoch:string|null=null;
const selectable=computed(()=>snapshot.value?.files.filter(row=>row.can_trash&&row.id!==keep.value).map(row=>row.id)??[]);
const estimate=computed(()=>selected.value.length*(snapshot.value?.size??0));
const canSubmit=computed(()=>!busy.value&&!!snapshot.value&&!snapshot.value.truncated&&snapshot.value.files.some(row=>row.id===keep.value&&row.can_keep)&&selected.value.length>0&&selected.value.every(id=>selectable.value.includes(id))&&confirmed.value);
const blockerLabels={
    shared:'Existing share or grant',version:'Version history',workspace:'Workspace activity',
    playlist:'Playlist membership or cover',media_history:'Playback history or preference',request:'File request submission',
    import:'Telegram import record',copy:'Shared copy reference',transfer:'Transfer or edit dependency',
    unverified:'Unavailable or inconsistent storage',remote_reference:'Shared Telegram message reference',
    shared_folder:'Shared folder or workspace',metadata:'Tags or description',favorite:'Favorite file',collection:'Collection membership',
} as const;
function reason(value:string):string {return t(blockerLabels[value as keyof typeof blockerLabels]??'Protected dependency');}
function formatBytes(n:number):string {return n<1024?n+' B':n<1024**2?(n/1024).toFixed(1)+' KiB':(n/1024**2).toFixed(1)+' MiB';}
function reset():void {
    request?.abort();request=undefined;owner=null;epoch=null;
    snapshot.value=undefined;keep.value=null;selected.value=[];confirmed.value=false;busy.value=false;error.value='';
}
function close():void {reset();emit('close');}
function start(){
    request?.abort();
    const controller=new AbortController();request=controller;
    const id=props.fileId;owner=account.value;epoch=browserLogoutEpoch(owner);
    const capturedOwner=owner,capturedEpoch=epoch;
    busy.value=true;error.value='';
    return {signal:controller.signal,valid:()=>request===controller&&!controller.signal.aborted&&props.fileId===id&&account.value===capturedOwner&&browserLogoutEpoch(capturedOwner)===capturedEpoch};
}
async function load():Promise<void>{
    const id=props.fileId;
    if(!id)return;
    const {signal,valid}=start();
    snapshot.value=undefined;selected.value=[];keep.value=null;confirmed.value=false;
    try{
        const response=await fetch(routes.index.url(id),{headers:{Accept:'application/json',...offlineScopeHeaders(account.value)},cache:'no-store',redirect:'error',signal:AbortSignal.any([signal,AbortSignal.timeout(30000)])});
        if(!response.ok)throw new Error('Unavailable');
        const result=await response.json() as Snapshot;
        if(valid()){snapshot.value=result;keep.value=result.recommended_keep_id;}
    }catch{if(valid())error.value=t('Could not inspect duplicates. The file may not have an eligible checksum or storage connection.');}
    finally{if(valid())busy.value=false;}
}
function chooseKeep(id:number):void{
    if(busy.value||!snapshot.value?.files.some(row=>row.id===id&&row.can_keep))return;
    keep.value=id;selected.value=selected.value.filter(value=>value!==id);confirmed.value=false;
}
function toggle(id:number,checked:boolean):void{
    if(busy.value||!selectable.value.includes(id))return;
    selected.value=checked?[...new Set([...selected.value,id])]:selected.value.filter(value=>value!==id);
    confirmed.value=false;
}
function selectEligible():void{
    if(busy.value||snapshot.value?.truncated)return;
    selected.value=[...selectable.value];confirmed.value=false;
}
async function cleanup():Promise<void>{
    const id=props.fileId, reviewed=snapshot.value;
    if(!id||!reviewed||!canSubmit.value)return;
    if(owner!==account.value||epoch!==browserLogoutEpoch(account.value)){close();return;}
    const {signal,valid}=start();
    try{
        requireOfflineWrite(account.value);
        const headers=offlineScopeHeaders(account.value);
        if(!headers['X-Roxifile-Offline-Scope'])throw new Error('Scope unavailable');
        const csrf=decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)??'');
        const response=await fetch(routes.store.url(id),{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf,...headers},body:JSON.stringify({keep_id:keep.value,file_ids:[...selected.value],fingerprint:reviewed.fingerprint,confirmed:true}),redirect:'error',signal:AbortSignal.any([signal,AbortSignal.timeout(30000)])});
        if(!valid())return;
        if(response.status===409||response.status===422||response.status===404){
            snapshot.value=undefined;selected.value=[];confirmed.value=false;
            error.value=t('Duplicate group changed. Review it again.');
            emit('changed',0);
            return;
        }
        if(!response.ok)throw new Error('Unavailable');
        const result=await response.json() as {trashed:number};
        if(valid()){emit('changed',result.trashed);close();}
    }catch{
        if(valid()){
            snapshot.value=undefined;selected.value=[];confirmed.value=false;
            error.value=t('Cleanup outcome is uncertain. Check Trash and refresh before retrying.');
            emit('changed',0);
        }
    }finally{if(valid())busy.value=false;}
}
let unsubscribe:(()=>void)|undefined;
onMounted(()=>{unsubscribe=onBrowserCopiesChanged(()=>{if(props.fileId&&owner!==null&&(browserLogoutEpoch(owner)!==epoch||browserAccount()!==owner))close();});});
onBeforeUnmount(()=>{unsubscribe?.();reset();});
watch(()=>props.fileId,id=>{reset();if(id)void load();},{immediate:true});
watch(account,()=>{if(props.fileId)close();},{flush:'sync'});
</script>

<template>
    <Dialog :open="fileId !== null" @update:open="value=>{if(!value&&!busy)close();}">
        <DialogContent class="max-h-[90dvh] w-[96vw] overflow-y-auto sm:max-w-3xl" @escape-key-down="event=>{if(busy)event.preventDefault();}" @pointer-down-outside="event=>{if(busy)event.preventDefault();}">
            <DialogTitle>{{ t('Review duplicate files') }}</DialogTitle>
            <DialogDescription>{{ t('Matches use stored SHA-256 and size, not a fresh remote content check. Keep one file and explicitly select other eligible copies to move to Trash. No Telegram messages are deleted by this action.') }}</DialogDescription>
            <p v-if="busy" class="text-muted-foreground text-sm" role="status">{{ t('Loading…') }}</p>
            <p v-if="error" class="text-destructive text-sm" role="alert">{{ error }}</p>
            <template v-if="snapshot">
                <div class="grid grid-cols-2 gap-3 rounded-md border p-3 text-sm">
                    <div><p class="text-muted-foreground text-xs">{{ t('Matching files') }}</p><p class="font-semibold">{{ snapshot.count }}</p></div>
                    <div><p class="text-muted-foreground text-xs">{{ t('Potential space after permanent deletion') }}</p><p class="font-semibold">{{ formatBytes(snapshot.potential_bytes) }}</p></div>
                    <p class="col-span-2 break-all font-mono text-xs text-muted-foreground">SHA-256: {{ snapshot.checksum }}</p>
                </div>
                <p v-if="snapshot.truncated" class="text-sm text-muted-foreground">{{ t('This group exceeds 100 files. Automatic group cleanup is unavailable.') }}</p>
                <p v-else-if="snapshot.count<2" class="text-sm text-muted-foreground">{{ t('No other eligible matching files were found.') }}</p>
                <div class="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" :disabled="busy||snapshot.truncated||!selectable.length||keep===null" @click="selectEligible">{{ t('Select eligible copies') }}</Button>
                    <Button size="sm" variant="ghost" :disabled="busy||!selected.length" @click="selected=[];confirmed=false">{{ t('Clear selection') }}</Button>
                </div>
                <div class="max-h-[42dvh] space-y-2 overflow-auto">
                    <div v-for="row in snapshot.files" :key="row.id" class="rounded-md border p-3 text-sm">
                        <p class="font-medium break-all" dir="auto">{{ row.name }} <span class="text-muted-foreground font-normal text-xs">#{{ row.id }}</span></p>
                        <p class="text-muted-foreground break-all text-xs">{{ row.directory||'/' }} · {{ row.connection||'—' }}</p>
                        <p v-if="row.blockers.length" class="mt-1 text-xs text-muted-foreground">{{ row.blockers.map(reason).join(' · ') }}</p>
                        <div class="mt-2 flex flex-wrap gap-4">
                            <label class="flex items-center gap-2"><input type="radio" name="duplicate-keeper" :checked="keep===row.id" :disabled="busy||!row.can_keep||snapshot.truncated" @change="chooseKeep(row.id)" />{{ t('Keep this file') }}</label>
                            <label class="flex items-center gap-2"><input type="checkbox" :checked="selected.includes(row.id)" :disabled="busy||snapshot.truncated||keep===null||!row.can_trash||keep===row.id" @change="toggle(row.id,($event.target as HTMLInputElement).checked)" />{{ t('Move to Trash') }}</label>
                        </div>
                    </div>
                </div>
                <div class="rounded-md border p-3 text-sm">
                    <p>{{ selected.length }} · {{ formatBytes(estimate) }} — {{ t('Potential space after permanent deletion') }}</p>
                    <p class="text-muted-foreground text-xs">{{ t('Moving files to Trash does not free storage quota. Restore is available until permanent deletion. Browser-only references are not included in this check.') }}</p>
                    <label class="mt-2 flex items-start gap-2"><input v-model="confirmed" type="checkbox" class="mt-1" :disabled="busy||!selected.length" />{{ t('I confirm moving only these selected copies to Trash.') }}</label>
                </div>
            </template>
            <DialogFooter class="flex-wrap gap-2">
                <Button variant="outline" :disabled="busy" @click="load">{{ t('Refresh') }}</Button>
                <Button variant="destructive" :disabled="!canSubmit" @click="cleanup">{{ t('Move selected duplicates to Trash') }}</Button>
                <Button variant="ghost" :disabled="busy" @click="close">{{ t('Close') }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

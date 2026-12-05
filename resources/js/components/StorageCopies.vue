<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { validScope } from '@/lib/browserStorageAccount';
import { index, store, verify, retire, relocate, tree, advance, cancelTree, review } from '@/routes/storage-copies';
import { index as placementIndex } from '@/routes/storage-placement';
import { formatFileSize } from '@/lib/localization.js';
import type { PlacementSnapshot } from '@/lib/storagePlacement';
type CopyPlan={batch:string;name:string;admitted:number;total:number;cancelled:boolean};
type Source={id:number;name:string;size:number;connection_id:number|null};
type CopyRow={id:number;batch:string;source_id:number;file_id:number|null;name:string;destination:string|null;status:string;progress:number;source_trashed:boolean;verification_id:number|null;verification_status:string|null;readback_completed:boolean;integrity_origin?:string;relocated?:boolean;archived_file_id?:number|null;purge_status?:string|null;can_purge_archive?:boolean;can_review_retirement?:boolean;retirement_observation?:string|null;retirement_review_attempts?:number|null;retirement_review_limit?:number|null;retirement_review_next_at?:string|null};
const props=defineProps<{open:boolean;files:Source[];directoryId:number|null;sourceDirectoryId?:number|null}>();
const emit=defineEmits<{close:[];changed:[]}>();
const {t,locale}=useLocalization();
const page=usePage();
const account=computed(()=>Number(page.props.auth?.user?.id));
const scope=computed(()=>validScope(page.props.offlineScope)?page.props.offlineScope.account:null);
const snapshot=ref<PlacementSnapshot|null>(null);
const rows=ref<CopyRow[]>([]);
const plans=ref<CopyPlan[]>([]);
const currentPlan=computed(()=>plans.value.find(p=>p.batch===batch.value));
const pendingPlan=computed(()=>!!currentPlan.value&&!currentPlan.value.cancelled&&currentPlan.value.admitted<currentPlan.value.total);
const treePlan=ref<{fingerprint:string;folders:number;files:Source[];bytes:number;name:string}|null>(null);
const treeName=ref('');
const sourceFiles=computed(()=>props.sourceDirectoryId?treePlan.value?.files??[]:props.files);
const creating=computed(()=>!!props.sourceDirectoryId||props.files.length>0);
const entries=ref<{source_id:number;name:string}[]>([]);
const destination=ref<number|null>(null),folder=ref<number|null>(null);
const acceptObserved=ref(false);
const busy=ref(false),error=ref(''),submitted=ref(false),uncertain=ref(false),batch=ref('');
let request:AbortController|undefined;
let frozen:object|null=null;
const total=computed(()=>sourceFiles.value.reduce((sum,file)=>sum+file.size,0));
const choices=computed(()=>snapshot.value?.connections.filter(c=>c.available&&c.encryption_mode==='none'&&!sourceFiles.value.some(f=>f.connection_id===c.id))??[]);
const chosen=computed(()=>choices.value.find(c=>c.id===destination.value));
const canSubmit=computed(()=>!!scope.value&&!busy.value&&!!chosen.value&&!!snapshot.value&&!snapshot.value.connections_truncated&&sourceFiles.value.length>0&&sourceFiles.value.length<=(props.sourceDirectoryId?1000:20)&&(props.sourceDirectoryId?!!treePlan.value&&!!treeName.value.trim():entries.value.every(e=>e.name.trim().length>0))&&total.value<=snapshot.value.remaining_bytes&&(chosen.value.remaining_bytes===null||total.value<=chosen.value.remaining_bytes));
function clear(){request?.abort();request=undefined;busy.value=false;error.value='';snapshot.value=null;rows.value=[];plans.value=[];entries.value=[];destination.value=null;folder.value=null;submitted.value=false;uncertain.value=false;batch.value='';frozen=null;acceptObserved.value=false;treePlan.value=null;treeName.value='';}
function close(){clear();emit('close');}
watch([account,scope],close,{flush:'sync'});onBeforeUnmount(clear);
async function run(action:(send:(url:string,method?:string,body?:object)=>Promise<Response>,current:()=>boolean)=>Promise<void>):Promise<void>{
    if(busy.value||!scope.value||!props.open)return;
    const captured=scope.value,owner=account.value,controller=new AbortController();request=controller;busy.value=true;error.value='';
    const current=()=>request===controller&&!controller.signal.aborted&&scope.value===captured&&account.value===owner&&props.open;
    const send=async(url:string,method='GET',body?:object)=>{
        const headers:Record<string,string>={Accept:'application/json','X-Roxifile-Offline-Scope':captured};
        if(method!=='GET'){headers['Content-Type']='application/json';headers['X-XSRF-TOKEN']=decodeURIComponent(document.cookie.split('; ').find(v=>v.startsWith('XSRF-TOKEN='))?.slice(11)??'');}
        const response=await fetch(url,{method,headers,body:body===undefined?undefined:JSON.stringify(body),cache:'no-store',redirect:'error',signal:AbortSignal.any([controller.signal,AbortSignal.timeout(30000)])});
        if(!current())throw Error('Closed');
        return response;
    };
    try{await action(send,current);}
    catch{if(current())error.value=t('Storage copy request failed. Refresh or retry the same request.');}
    finally{if(request===controller){request=undefined;busy.value=false;}}
}
async function refresh(){await run(async (send,current)=>{const response=await send(index.url({query:batch.value?{batch:batch.value}:props.files.length===1?{source_id:props.files[0].id}:{}}));if(!response.ok)throw Error('Read failed');const body=await response.json();if(current()){rows.value=body.copies;plans.value=body.plans??[];}});}
async function initialize(){
    clear();
    if(!props.open)return;
    folder.value=props.sourceDirectoryId?null:props.directoryId;
    entries.value=props.files.map(file=>({source_id:file.id,name:('copy-'+file.name).slice(0,255)}));
    await run(async (send,current)=>{
        if(creating.value){
            if(props.sourceDirectoryId){const preview=await send(tree.url(props.sourceDirectoryId));if(!preview.ok)throw Error('Tree unavailable');const plan=await preview.json();if(!current())return;treePlan.value=plan;treeName.value=('copy-'+plan.name).slice(0,128);}
            const response=await send(placementIndex.url());if(!response.ok)throw Error('Read failed');const body=await response.json();if(current())snapshot.value=body;}
        else{const response=await send(index.url());if(!response.ok)throw Error('Read failed');const body=await response.json();if(current()){rows.value=body.copies;plans.value=body.plans??[];}}
    });
}
watch(()=>props.open,()=>{void initialize();},{immediate:true,flush:'sync'});
async function submit(){
    if(!frozen&&!canSubmit.value)return;
    if(!frozen){batch.value=crypto.randomUUID();frozen={connection_id:destination.value,directory_id:folder.value,request_id:batch.value,accept_observed:acceptObserved.value,...(props.sourceDirectoryId?{source_directory_id:props.sourceDirectoryId,tree_fingerprint:treePlan.value?.fingerprint,tree_name:treeName.value}:{entries:entries.value.map(e=>({...e}))})};}
    await run(async (send,current)=>{
        uncertain.value=true;
        const response=await send(store.url(),'POST',frozen!);
        if(response.status===422||response.status===404||response.status===403){uncertain.value=false;frozen=null;batch.value='';error.value=t('Storage copy was rejected. Check destination quota, names and file eligibility.');return;}
        if(!response.ok)throw Error('Uncertain request');
        const body=await response.json();
        if(!current())return;
        rows.value=body.copies;plans.value=body.plans??[];submitted.value=true;uncertain.value=false;emit('changed');
    });
}
async function openPlan(plan:CopyPlan){
    batch.value=plan.batch;submitted.value=true;await refresh();
}
async function advancePlan(plan:CopyPlan){
    if(busy.value||plan.cancelled||plan.admitted>=plan.total)return;
    await run(async(send,current)=>{
        const response=await send(advance.url(plan.batch),'POST',{cursor:plan.admitted});
        if(response.status===409||response.status===422){error.value=t('Cannot continue this tree. Check active transfers, capacity and whether the source or destination changed.');return;}
        if(!response.ok)throw Error('Tree continuation failed');
        const body=await response.json();if(!current())return;
        rows.value=body.copies;plans.value=body.plans??[];emit('changed');
    });
}
async function cancelPlan(plan:CopyPlan){
    if(!window.confirm(t('Cancel remaining tree entries? Already admitted transfers and copied folders are preserved.')))return;
    await run(async send=>{
        const response=await send(cancelTree.url(plan.batch),'POST',{confirmed:true});
        if(response.status!==204)throw Error('Tree cancellation failed');
        emit('changed');
    });
    if(!error.value)await refresh();
}
async function verifyRow(row:CopyRow){await run(async (send,current)=>{const response=await send(verify.url(row.id),'POST',{});if(!response.ok)throw Error('Verification failed');});if(!error.value)await refresh();}
async function retireRow(row:CopyRow, permanent=false){
    if(!row.readback_completed||!row.verification_id||!window.confirm(t(permanent?'Permanently delete the original after verification? This cannot be undone. Quota is released only after remote deletion succeeds.':'Move the original file to Trash? Existing shares and other references may block this action. No permanent deletion will occur.')))return;
    const observed=row.integrity_origin==='observed';
    if(observed&&(!permanent||!window.confirm(t('No original upload checksum exists. Independently reread the source and compare it with the verified destination before irreversible deletion? Historical original bytes cannot be proved.'))))return;
    await run(async (send,current)=>{
        const response=await send(retire.url(row.id),'POST',{verification_id:row.verification_id,confirmed:true,...(permanent?{permanent:true,permanent_confirmed:true,accept_observed_retirement:observed}:{})});
        if(response.status===422||response.status===409){error.value=t('Source retirement blocked by a changed file, expired verification or protected references.');return;}
        if(response.status!==204)throw Error('Retirement failed');
        emit('changed');
    });
    if(!error.value)await refresh();
}
async function reviewRetirement(row:CopyRow){
    if(!row.verification_id||!row.readback_completed)return;
    await run(async send=>{
        const response=await send(review.url(row.id),'POST',{verification_id:row.verification_id,retry_inconclusive:true});
        if(!response.ok&&response.status!==204)throw Error('Retirement review failed');
        emit('changed');
    });
    if(!error.value)await refresh();
}
async function relocateRow(row:CopyRow){
    if(!row.readback_completed||!row.verification_id||!window.confirm(t('Keep the original file identity and compatible references? The unused copy record will be replaced and the old remote bytes will remain in Trash.')))return;
    await run(async send=>{
        const response=await send(relocate.url(row.id),'POST',{verification_id:row.verification_id,confirmed:true});
        if(response.status===422||response.status===409){error.value=t('Source retirement blocked by a changed file, expired verification or protected references.');return;}
        if(response.status!==204)throw Error('Relocation failed');
        emit('changed');
    });
    if(!error.value)await refresh();
}
</script>
<template>
    <Dialog :open="open" @update:open="value=>{if(!value)close();}">
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
            <DialogTitle>{{ t('Storage migration and copy') }}</DialogTitle>
            <DialogDescription>{{ t('Create independent copies in another Storage Chat. Verify the destination before optionally moving the original to Trash.') }}</DialogDescription>
            <p v-if="busy" role="status" class="text-xs">{{ t('Loading…') }}</p>
            <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
            <template v-if="creating&&!submitted">
                <fieldset :disabled="busy||uncertain" class="min-w-0 space-y-3">
                    <label class="block text-sm">{{ t('Destination Storage Chat') }}<select v-model="destination" class="mt-1 w-full rounded border bg-background p-2"><option :value="null">{{ t('Choose a storage chat') }}</option><option v-for="c in choices" :key="c.id" :value="c.id">{{ c.name }}</option></select></label>
                    <label class="block text-sm">{{ t('Destination folder') }}<select v-model="folder" class="mt-1 w-full rounded border bg-background p-2"><option :value="null">{{ t('Root') }}</option><option v-if="folder!==null&&!snapshot?.folders.some(f=>f.id===folder)" :value="folder">{{ t('Current folder') }}</option><option v-for="dir in snapshot?.folders??[]" :key="dir.id" :value="dir.id">{{ dir.path }}</option></select></label>
                    <div v-if="treePlan" class="space-y-2"><label class="block text-xs">{{ t('New folder name') }}<input v-model="treeName" maxlength="128" class="mt-1 w-full rounded border bg-background p-2 text-sm"/></label><p class="text-xs">{{ treePlan.folders }} {{ t('Folders') }} · {{ treePlan.files.length }} {{ t('Files') }}</p><p class="text-xs text-muted-foreground">{{ t('The complete live folder tree will be copied, including empty subfolders.') }}</p></div>
                    <div v-else class="max-h-52 space-y-2 overflow-auto">
                        <label v-for="(entry,i) in entries" :key="entry.source_id" class="block text-xs"><span class="block truncate">{{ files[i]?.name }}</span><input v-model="entry.name" maxlength="255" class="mt-1 w-full rounded border bg-background p-2 text-sm"/></label>
                    </div>
                    <p class="text-xs text-muted-foreground">{{ t('Total copy bytes') }}: {{ formatFileSize(total,locale) }}<template v-if="chosen?.remaining_bytes!==null&&chosen">{{ ' · '+t('Remaining capacity')+': '+formatFileSize(chosen.remaining_bytes,locale) }}</template></p>
                    <label class="flex items-start gap-2 text-xs"><input v-model="acceptObserved" type="checkbox"/>{{ t('Allow copying files without a valid original checksum using an observed digest. Retirement requires independent source verification and separate consent.') }}</label>
                    <p class="text-xs text-muted-foreground">{{ t('Copies consume additional quota. Temporary space, active transfer limits and exact file integrity are checked by the server.') }}</p>
                </fieldset>
                <Button :disabled="busy||(!uncertain&&!canSubmit)" @click="submit">{{ uncertain?t('Retry same batch'):t('Queue independent copies') }}</Button>
                <Button v-if="!snapshot&&!busy&&!uncertain" variant="outline" @click="initialize">{{ t('Retry') }}</Button>
            </template>
            <template v-if="!creating||submitted">
                <div v-if="!batch&&plans.length" class="space-y-2">
                    <p class="text-sm font-medium">{{ t('Recent folder migrations') }}</p>
                    <div v-for="plan in plans" :key="plan.batch" class="flex flex-wrap items-center justify-between gap-2 rounded border p-2">
                        <span class="break-words text-sm">{{ plan.name }} · {{ plan.admitted }}/{{ plan.total }}</span>
                        <Button size="sm" variant="outline" :disabled="busy" @click="openPlan(plan)">{{ t('Open migration') }}</Button>
                    </div>
                </div>
                <div v-if="currentPlan" class="space-y-2 rounded border p-3">
                    <p class="text-sm font-medium">{{ currentPlan.name }} · {{ currentPlan.admitted }}/{{ currentPlan.total }} {{ t('Files admitted') }}</p>
                    <p class="text-xs text-muted-foreground">{{ t('Only admitted files reserve quota. Admission is not transfer completion. Continue in waves as capacity becomes available.') }}</p>
                    <div v-if="pendingPlan" class="flex flex-wrap gap-2">
                        <Button size="sm" :disabled="busy" @click="advancePlan(currentPlan)">{{ t('Continue folder migration') }}</Button>
                        <Button size="sm" variant="outline" :disabled="busy" @click="cancelPlan(currentPlan)">{{ t('Cancel remaining entries') }}</Button>
                    </div>
                    <p v-else-if="currentPlan.cancelled" class="text-xs">{{ t('Remaining entries cancelled') }}</p>
                </div>
                <div class="flex items-center justify-between gap-2"><span class="text-sm font-medium">{{ t('Recent storage copies') }}</span><Button variant="outline" size="sm" :disabled="busy" @click="refresh">{{ t('Refresh') }}</Button></div>
                <p v-if="!rows.length" class="text-xs text-muted-foreground">{{ t('No storage copy receipts.') }}</p>
                <div class="max-h-[48dvh] divide-y overflow-auto">
                    <div v-for="row in rows" :key="row.id" class="space-y-2 py-2">
                        <p class="break-words text-sm font-medium">{{ row.name }}</p>
                        <p class="text-xs text-muted-foreground">{{ row.destination??'—' }} · {{ row.status }} · {{ row.progress }}%</p>
                        <p v-if="row.integrity_origin==='observed'" class="text-xs text-muted-foreground">{{ t('Observed integrity only; original checksum unavailable.') }}</p>
                        <p v-if="row.relocated&&!row.purge_status" class="text-xs">{{ t('Original identity preserved; old bytes retained in Trash.') }}</p>
                        <p v-else-if="row.purge_status" class="text-xs">{{ t('Permanent deletion') }}: {{ row.purge_status }}</p>
                        <p v-else-if="row.source_trashed" class="text-xs">{{ t('Original previously moved to Trash') }}</p>
                        <p v-else-if="row.readback_completed" class="text-xs">{{ t('Destination readback completed') }}</p>
                        <p v-else-if="row.verification_status" class="text-xs">{{ t('Verification') }}: {{ row.verification_status }}</p>
                        <p v-if="row.retirement_review_next_at" class="text-xs text-muted-foreground">{{ t('Read-only remote checks scheduled; no deletion will be repeated.') }} · {{ row.retirement_review_attempts }}/{{ row.retirement_review_limit }} · <span dir="ltr">{{ new Date(row.retirement_review_next_at).toLocaleString(locale) }}</span></p>
                        <p v-if="row.can_review_retirement" class="text-xs text-muted-foreground">{{ t('Remote deletion outcome is uncertain. Check the original message without deleting again.') }}<template v-if="row.retirement_observation"> · {{ t(row.retirement_observation==='present'?'Original still observed': 'Remote result inconclusive') }}</template></p>
                        <div class="flex flex-wrap gap-2">
                            <Button v-if="row.can_review_retirement&&row.readback_completed" size="sm" variant="outline" :disabled="busy" @click="reviewRetirement(row)">{{ t('Check remote deletion outcome') }}</Button>
                            <Button v-if="row.status==='completed'&&((!row.source_trashed&&!row.relocated)||row.can_purge_archive||row.can_review_retirement)" size="sm" variant="outline" :disabled="busy" @click="verifyRow(row)">{{ t('Verify destination') }}</Button>
                            <Button v-if="!pendingPlan&&row.readback_completed&&!row.source_trashed&&!row.relocated&&row.integrity_origin!=='observed'" size="sm" variant="outline" :disabled="busy" @click="retireRow(row)">{{ t('Retire original to Trash') }}</Button>
                            <Button v-if="!pendingPlan&&row.readback_completed&&!row.source_trashed&&!row.relocated&&row.integrity_origin!=='observed'" size="sm" variant="outline" :disabled="busy" @click="relocateRow(row)">{{ t('Move and preserve references') }}</Button>
                            <Button v-if="!pendingPlan&&row.readback_completed&&((!row.source_trashed&&!row.relocated)||row.can_purge_archive)&&!row.can_review_retirement" size="sm" variant="destructive" :disabled="busy" @click="retireRow(row,true)">{{ t('Permanently delete original') }}</Button>
                        </div>
                    </div>
                </div>
                <p class="text-xs text-muted-foreground">{{ t('Use Transfer Manager to retry or cancel transfers. Refresh here to review their current state.') }}</p>
            </template>
            <DialogFooter><Button variant="outline" data-test="close-storage-copies" @click="close">{{ t('Close') }}</Button></DialogFooter>
        </DialogContent>
    </Dialog>
</template>

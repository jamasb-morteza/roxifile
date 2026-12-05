<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { Pencil, HardDrive } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { formatFileSize, formatNumber } from '@/lib/localization.js';
import { validScope } from '@/lib/browserStorageAccount';
import { connectionQuota } from '@/routes/storage-dashboard';
import { storageDashboard } from '@/routes';
import { connectionQuotaState, quotaBytes, usagePercent, type ConnectionQuota, type ConnectionQuotaPage, type QuotaUnit } from '@/lib/storageDashboard';
const props=defineProps<{quotas:ConnectionQuotaPage}>();
const {t,locale}=useLocalization();
const page=usePage();
const account=computed(()=>Number(page.props.auth?.user?.id));
const scope=computed(()=>validScope(page.props.offlineScope)?page.props.offlineScope.account:null);
const editing=ref<ConnectionQuota|null>(null);
const limited=ref(false);
const amount=ref('');
const unit=ref<QuotaUnit>('GiB');
const warning=ref('80');
const busy=ref(false);
const error=ref('');
let request:AbortController|undefined;
const bytes=(value:number)=>formatFileSize(value,locale.value);
const draftBytes=computed(()=>limited.value?quotaBytes(amount.value,unit.value):null);
const valid=computed(()=>!!editing.value&&!!scope.value&&Number.isSafeInteger(account.value)&&account.value>0&&(!limited.value||draftBytes.value!==null)&&/^\d+$/.test(warning.value)&&Number(warning.value)>=1&&Number(warning.value)<=100&&!busy.value);
function close():void {
    request?.abort();request=undefined;editing.value=null;busy.value=false;error.value='';
}
watch([account,scope],close,{flush:'sync'});
watch(()=>props.quotas.current_page,close,{flush:'sync'});
onBeforeUnmount(close);
function edit(row:ConnectionQuota):void {
    if(busy.value||!scope.value)return;
    editing.value={...row};limited.value=row.limit_bytes!==null;warning.value=String(row.warning_percent);error.value='';
    const limit=row.limit_bytes??1024**3;
    unit.value=limit%(1024**3)===0?'GiB':limit%(1024**2)===0?'MiB':'bytes';
    amount.value=String(limit/(unit.value==='GiB'?1024**3:unit.value==='MiB'?1024**2:1));
}
async function save():Promise<void> {
    if(!valid.value||!editing.value||!scope.value)return;
    const row=editing.value,owner=account.value,capturedScope=scope.value;
    const controller=new AbortController();request=controller;busy.value=true;error.value='';
    const payload={limit_bytes:draftBytes.value,warning_percent:Number(warning.value),revision:row.revision};
    const current=()=>request===controller&&!controller.signal.aborted&&account.value===owner&&scope.value===capturedScope;
    try {
        const csrf=decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length)??'');
        const response=await fetch(connectionQuota.url(row.id),{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf,'X-Roxifile-Offline-Scope':capturedScope},body:JSON.stringify(payload),cache:'no-store',redirect:'error',signal:AbortSignal.any([controller.signal,AbortSignal.timeout(30000)])});
        if(!current())return;
        if(response.status===409){error.value=t('Quota settings changed. Close this dialog and refresh.');return;}
        if(response.status!==204)throw new Error('Quota update failed');
        close();router.reload({only:['storage']});
    }catch{if(current())error.value=t('Could not save Storage Chat quota. Refresh and retry.');}
    finally{if(request===controller){request=undefined;busy.value=false;}}
}
</script>
<template>
    <section class="min-w-0 space-y-3 rounded-xl border bg-card p-4" data-test="connection-quota-settings">
        <div><h2 class="flex items-center gap-2 text-sm font-semibold"><HardDrive class="size-4 text-muted-foreground"/>{{ t('Storage Chat quotas') }}</h2><p class="text-muted-foreground text-xs">{{ t('Optional logical limits per destination, including reserved uploads and Trash. Your account quota always applies.') }}</p></div>
        <div v-if="quotas.data.length" class="divide-y">
            <div v-for="row in quotas.data" :key="row.id" class="min-w-0 space-y-2 py-3" data-test="connection-quota-row">
                <div class="flex min-w-0 items-center gap-2">
                    <div class="min-w-0 flex-1"><p class="truncate text-sm font-medium" :title="row.name" dir="auto">{{ row.name }}</p><p class="text-xs text-muted-foreground">{{ row.status==='connected'?t('Connected'):t('Not connected') }}</p></div>
                    <Button size="sm" variant="outline" :disabled="!scope||busy" :aria-label="t('Edit quota')+' '+row.name" @click="edit(row)"><Pencil class="size-4"/>{{ t('Edit quota') }}</Button>
                </div>
                <div class="flex flex-wrap justify-between gap-1 text-xs"><span>{{ bytes(row.used_bytes) }} / {{ row.limit_bytes===null?t('No connection limit'):bytes(row.limit_bytes) }}</span><span v-if="connectionQuotaState(row)!=='normal'" :class="connectionQuotaState(row)==='full'?'text-destructive':'text-amber-600 dark:text-amber-400'">{{ connectionQuotaState(row)==='full'?t('Connection quota reached'):t('Connection quota warning') }}</span></div>
                <div v-if="row.limit_bytes!==null" class="h-2 overflow-hidden rounded-full bg-muted"><div class="h-full" :class="connectionQuotaState(row)==='full'?'bg-destructive':connectionQuotaState(row)==='near'?'bg-amber-500':'bg-primary'" :style="{width:usagePercent(row.used_bytes,row.limit_bytes)+'%'}"/></div>
                <div class="flex flex-wrap justify-between gap-1 text-xs text-muted-foreground"><span>{{ t('Effective remaining storage') }}: {{ bytes(row.effective_remaining_bytes) }}</span><span v-if="row.limit_bytes!==null">{{ t('Warning threshold') }}: {{ formatNumber(row.warning_percent,locale) }}%</span></div>
            </div>
        </div>
        <p v-else class="text-sm text-muted-foreground">{{ t('No Storage Chats on this page.') }}</p>
        <div v-if="quotas.last_page>1" class="flex flex-wrap items-center gap-3 text-xs">
            <Link v-if="quotas.current_page>1" :href="storageDashboard({query:{quota_page:quotas.current_page-1}})" class="hover:underline">{{ t('Previous') }}</Link>
            <span>{{ formatNumber(quotas.current_page,locale) }} / {{ formatNumber(quotas.last_page,locale) }}</span>
            <Link v-if="quotas.current_page<quotas.last_page" :href="storageDashboard({query:{quota_page:quotas.current_page+1}})" class="hover:underline">{{ t('Next') }}</Link>
        </div>
        <Dialog :open="editing!==null" @update:open="value=>{if(!value&&!busy)close();}">
            <DialogContent class="sm:max-w-md" @escape-key-down="event=>{if(busy)event.preventDefault();}" @pointer-down-outside="event=>{if(busy)event.preventDefault();}">
                <DialogTitle>{{ t('Edit quota') }}</DialogTitle>
                <DialogDescription>{{ editing?.name }} · {{ editing?bytes(editing.used_bytes):'' }}</DialogDescription>
                <form class="space-y-3" @submit.prevent="save">
                    <label class="flex items-center gap-2 text-sm"><input v-model="limited" type="checkbox" :disabled="busy"/>{{ t('Set a connection limit') }}</label>
                    <div v-if="limited" class="space-y-2">
                        <label class="block text-sm" for="quota-amount">{{ t('Storage quota') }}</label>
                        <div class="flex min-w-0 gap-2">
                            <input id="quota-amount" v-model="amount" inputmode="numeric" class="min-w-0 flex-1 rounded border bg-background p-2 text-sm" :disabled="busy"/>
                            <select v-model="unit" class="rounded border bg-background p-2 text-sm" :disabled="busy" :aria-label="t('Quota unit')"><option value="GiB">GiB</option><option value="MiB">MiB</option><option value="bytes">{{ t('Bytes') }}</option></select>
                        </div>
                        <p v-if="draftBytes!==null" class="text-xs text-muted-foreground">{{ bytes(draftBytes) }}</p>
                        <p v-if="editing&&draftBytes!==null&&draftBytes<editing.used_bytes" class="text-xs text-muted-foreground">{{ t('New growth will be blocked. Existing files and accepted transfers are not cancelled.') }}</p>
                    </div>
                    <label class="block space-y-1 text-sm">{{ t('Warning threshold') }} (%)<input v-model="warning" inputmode="numeric" class="block w-full rounded border bg-background p-2 text-sm" :disabled="busy"/></label>
                    <p class="text-xs text-muted-foreground">{{ t('Warnings are shown in this dashboard; no background notifications are sent.') }}</p>
                    <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                    <DialogFooter><Button type="button" variant="outline" :disabled="busy" @click="close">{{ t('Cancel') }}</Button><Button type="submit" :disabled="!valid">{{ t('Save') }}</Button></DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </section>
</template>

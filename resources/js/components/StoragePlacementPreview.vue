<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { useStoragePlacement } from '@/composables/useStoragePlacement';
import { encryptedSize } from '@/lib/contentsEncryption';
import { placementModes, planPlacement, type PlacementMode, type PlacementDecision } from '@/lib/storagePlacement';
const props=defineProps<{files:File[];directoryId:number|null;unlocked:number[];maxUploadBytes:number;connectedIds:number[]}>();
const emit=defineEmits<{close:[];confirm:[files:File[],decisions:PlacementDecision[],mode:PlacementMode]}>();
const {t}=useLocalization();
const {snapshot,busy,error,load,clear,account,scope}=useStoragePlacement();
const mode=ref<PlacementMode|null>(null);
const open=computed(()=>props.files.length>0);
const decisions=computed(()=>snapshot.value&&mode.value!==null?planPlacement({...snapshot.value,max_upload_bytes:Math.min(snapshot.value.max_upload_bytes,props.maxUploadBytes),connections:snapshot.value.connections.map(c=>({...c,available:c.available&&props.connectedIds.includes(c.id)}))},props.files,props.directoryId,mode.value,props.unlocked,encryptedSize):[]);
const canConfirm=computed(()=>!busy.value&&!error.value&&!!scope.value&&mode.value!==null&&decisions.value.length===props.files.length&&props.files.length>0&&decisions.value.every(d=>d.connectionId!==null));
const reasons={matched:'Matched rule',fallback:'Fallback destination', 'no-rule':'No matching rule',unavailable:'No available destination',capacity:'Insufficient capacity or file size limit',invalid:'Placement unavailable'} as const;
watch([()=>props.files,()=>props.directoryId],()=>{clear();mode.value=null;if(open.value)void load();},{immediate:true,flush:'sync'});
watch([account,scope],()=>{clear();mode.value=null;emit('close');},{flush:'sync'});
function close(){clear();mode.value=null;emit('close');}
function confirm(){if(canConfirm.value&&mode.value!==null)emit('confirm',[...props.files],decisions.value.map(d=>({...d})),mode.value);}
</script>
<template>
    <Dialog :open="open" @update:open="value=>{if(!value)close();}">
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
            <DialogTitle>{{ t('Upload with placement rules') }}</DialogTitle>
            <DialogDescription>{{ t('Review the exact destination of every file. Quotas are estimates until admission; no automatic rerouting after confirmation.') }}</DialogDescription>
            <p v-if="busy" role="status" class="text-sm">{{ t('Loading…') }}</p>
            <p v-if="error" role="alert" class="text-sm text-destructive">{{ t('Could not load or save placement rules.') }}</p>
            <Button v-if="error" variant="outline" size="sm" :disabled="busy" @click="load">{{ t('Retry') }}</Button>
            <template v-if="snapshot">
                <label class="block text-sm">{{ t('Encryption mode') }}<select v-model="mode" class="mt-1 w-full rounded border bg-background p-2"><option :value="null">{{ t('Choose encryption mode') }}</option><option v-for="value in placementModes" :key="value" :value="value">{{ value }}</option></select></label>
                <p v-if="!snapshot.rules.length" class="text-sm text-muted-foreground">{{ t('No placement rules configured. Manage rules in Storage overview.') }}</p>
                <div v-if="decisions.length" class="max-h-64 divide-y overflow-auto rounded border">
                    <div v-for="row in decisions" :key="row.index" class="space-y-1 p-2 text-sm">
                        <p class="truncate font-medium" dir="auto">{{ files[row.index].name }}</p>
                        <p class="break-words text-xs" :class="row.connectionId===null?'text-destructive':'text-muted-foreground'">{{ row.connectionId===null?t(reasons[row.reason]):snapshot.connections.find(c=>c.id===row.connectionId)?.name }} · {{ row.ruleIndex===null?'':snapshot.rules[row.ruleIndex].name }} · {{ t(reasons[row.reason]) }}</p>
                    </div>
                </div>
                <p class="text-xs text-muted-foreground">{{ t('Locked encrypted destinations are excluded. Cancel and unlock the vault or use manual upload if needed.') }}</p>
            </template>
            <DialogFooter><Button variant="outline" @click="close">{{ t('Cancel') }}</Button><Button :disabled="!canConfirm" @click="confirm">{{ t('Confirm destinations and upload') }}</Button></DialogFooter>
        </DialogContent>
    </Dialog>
</template>

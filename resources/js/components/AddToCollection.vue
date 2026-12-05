<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useLocalization } from '@/composables/useLocalization';
import type { Collection, OrganizationCommand } from '@/lib/personalOrganization';

const props=defineProps<{fileIds:number[];collections:Collection[];busy:boolean;submit:(command:OrganizationCommand)=>Promise<boolean>}>();
const emit=defineEmits<{close:[];changed:[]}>();
const {t}=useLocalization();
const existing=ref('');
const name=ref('');
const error=ref(false);
const open=computed(()=>props.fileIds.length>0);
const valid=computed(()=>!props.busy&&props.fileIds.length>0&&props.fileIds.length<=100&&(existing.value==='new'?name.value.trim().length>0:props.collections.some(c=>String(c.id)===existing.value)));
watch(()=>props.fileIds,()=>{existing.value=props.collections.length?String(props.collections[0].id):'new';name.value='';error.value=false;},{immediate:true});
async function save():Promise<void>{
    if(!valid.value)return;
    const ids=[...props.fileIds];
    const command:OrganizationCommand=existing.value==='new'
        ?{operation:'create_collection',name:name.value.trim(),file_ids:ids}
        :{operation:'add_files',collection_id:Number(existing.value),file_ids:ids};
    const ok=await props.submit(command);
    if(!props.fileIds.length||ids.join(',')!==props.fileIds.join(','))return;
    if(ok){emit('changed');emit('close');}
    else error.value=true;
}
</script>
<template>
    <Dialog :open="open" @update:open="value=>{if(!value&&!busy)emit('close');}">
        <DialogContent class="sm:max-w-md" @escape-key-down="event=>{if(busy)event.preventDefault();}" @pointer-down-outside="event=>{if(busy)event.preventDefault();}">
            <DialogTitle>{{ t('Add to collection') }}</DialogTitle>
            <DialogDescription>{{ t('Collections reference existing files without copying their contents.') }} ({{ fileIds.length }})</DialogDescription>
            <label class="space-y-1 text-sm">
                <span>{{ t('Collection') }}</span>
                <select v-model="existing" class="bg-background w-full rounded-md border p-2" :disabled="busy">
                    <option v-for="collection in collections" :key="collection.id" :value="String(collection.id)">{{ collection.name }}</option>
                    <option value="new">{{ t('New collection') }}</option>
                </select>
            </label>
            <Input v-if="existing==='new'" v-model="name" maxlength="100" :placeholder="t('Collection name')" :aria-label="t('Collection name')" :disabled="busy" />
            <p v-if="error" role="alert" class="text-destructive text-sm">{{ t('Could not update personal organization. Refresh and try again.') }}</p>
            <DialogFooter><Button variant="outline" :disabled="busy" @click="emit('close')">{{ t('Cancel') }}</Button><Button :disabled="!valid" @click="save">{{ t('Add to collection') }}</Button></DialogFooter>
        </DialogContent>
    </Dialog>
</template>

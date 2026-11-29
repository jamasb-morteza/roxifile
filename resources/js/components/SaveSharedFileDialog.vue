<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { workspaceRequest } from '@/lib/workspaces';
import * as routes from '@/routes/shared-copies';
import { save as saveTrack } from '@/routes/shared-playlist-extras';
import { index as filesIndex } from '@/routes/files';
const props=defineProps<{open:boolean;workspace?:number;playlistToken?:string;file:{id:number;name:string}|null}>();
const emit=defineEmits<{'update:open':[boolean];saved:[]}>();
const {t}=useLocalization();
const name=ref(''),directory=ref<number|null>(null),connection=ref<number|null>(null),requestId=ref('');
const folders=ref<{id:number;path:string}[]>([]),connections=ref<{id:number;name:string}[]>([]);
const loading=ref(false),pending=ref(false),accepted=ref(false),error=ref('');
let generation=0;
const target=computed(()=>filesIndex.url({query:{directory_id:directory.value??undefined}}));
watch(()=>props.open,async open=>{
    const current=++generation;
    if(!open)return;
    name.value=props.file?.name??'';directory.value=null;connection.value=null;requestId.value='';folders.value=[];connections.value=[];accepted.value=false;error.value='';loading.value=true;
    try{
        const result=await workspaceRequest<{request_id:string;directories:{id:number;path:string}[];connections:{id:number;name:string}[]}>(routes.options.url());
        if(current===generation){requestId.value=result.request_id;folders.value=result.directories;connections.value=result.connections;connection.value=result.connections[0]?.id??null;}
    }catch(reason){if(current===generation)error.value=reason instanceof Error?reason.message:t('Could not load folders.');}
    finally{if(current===generation)loading.value=false;}
},{immediate:true});
async function save():Promise<void>{
    if(!props.file||connection.value===null||!requestId.value||pending.value)return;
    pending.value=true;error.value='';
    try{
        const url=props.playlistToken?saveTrack.url([props.playlistToken,props.file.id]):props.workspace?routes.workspace.url([props.workspace,props.file.id]):null;
        if(!url)return;
        await workspaceRequest(url,'POST',{connection_id:connection.value,directory_id:directory.value,name:name.value,request_id:requestId.value});
        accepted.value=true;emit('saved');
    }catch(reason){error.value=reason instanceof Error?reason.message:t('Could not save your change.');}
    finally{pending.value=false;}
}
</script>
<template>
    <Dialog :open="open" @update:open="value=>!pending&&emit('update:open',value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
            <DialogTitle>{{ t('Save to my library') }}</DialogTitle>
            <DialogDescription>{{ t('Create an independent copy in your own Telegram storage. Your storage and temporary transfer quotas apply.') }}</DialogDescription>
            <div v-if="accepted" class="space-y-3">
                <p class="text-sm">{{ t('Copy accepted. Track progress in File Manager.') }}</p>
                <DialogFooter><Button variant="outline" @click="emit('update:open',false)">{{ t('Done') }}</Button><Button as-child><Link :href="target">{{ t('Open File Manager') }}</Link></Button></DialogFooter>
            </div>
            <form v-else class="space-y-3" @submit.prevent="save">
                <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="name" maxlength="255" required/></label>
                <label class="grid gap-1 text-sm">{{ t('Destination folder') }}<select v-model="directory" class="h-9 rounded-md border bg-background px-2"><option :value="null">{{ t('Root folder') }}</option><option v-for="item in folders" :key="item.id" :value="item.id">{{ item.path }}</option></select></label>
                <label class="grid gap-1 text-sm">{{ t('Upload storage source') }}<select v-model="connection" required class="h-9 rounded-md border bg-background px-2"><option :value="null" disabled>{{ t('Select a storage source') }}</option><option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
                <p class="text-xs text-muted-foreground">{{ t('Only connected, unencrypted destinations are supported.') }}</p>
                <p v-if="!loading&&!connections.length" class="text-sm text-muted-foreground">{{ t('A connected, unencrypted storage source is required.') }}</p>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                <DialogFooter><Button type="button" variant="outline" :disabled="pending" @click="emit('update:open',false)">{{ t('Cancel') }}</Button><Button type="submit" :disabled="loading||pending||!name.trim()||connection===null||!requestId">{{ t('Save') }}</Button></DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

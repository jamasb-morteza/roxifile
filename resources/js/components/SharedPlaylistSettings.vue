<script setup lang="ts">
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { localDateTime } from '@/lib/fileShares';
import { workspaceRequest } from '@/lib/workspaces';
import type { SharedPlaylist, SourcePlaylist } from '@/lib/sharedPlaylists';
import * as routes from '@/routes/shared-playlists';
const props=defineProps<{open:boolean;sources:SourcePlaylist[];initialSource?:number|null;editing?:SharedPlaylist|null;token?:string}>();
const emit=defineEmits<{'update:open':[boolean];saved:[SharedPlaylist]}>();
const {t}=useLocalization();
const source=ref<number|null>(null), name=ref(''), description=ref(''), visibility=ref<SharedPlaylist['visibility']>('private'), expiry=ref(''), guests=ref(false), consent=ref(false), pending=ref(false), error=ref('');
watch(()=>props.open,open=>{
    if(!open)return;
    source.value=props.initialSource??null;name.value=props.editing?.name??props.sources.find(item=>item.id===source.value)?.name??'';
    guests.value=props.editing?.allow_guests??false;description.value=props.editing?.description??'';visibility.value=props.editing?.visibility??'private';
    expiry.value=props.editing?.expires_at?localDateTime(new Date(props.editing.expires_at)):'';consent.value=false;error.value='';
},{immediate:true});
function choose():void{if(!name.value)name.value=props.sources.find(item=>item.id===source.value)?.name??'';}
async function save():Promise<void>{
    if(pending.value||!consent.value||(!props.editing&&source.value===null))return;
    pending.value=true;error.value='';
    try{
        const data={name:name.value,description:description.value||null,visibility:visibility.value,allow_guests:visibility.value!=='private'&&guests.value,expires_at:expiry.value?new Date(expiry.value).toISOString():null,may_share:consent.value};
        const result=props.editing&&props.token?await workspaceRequest<{playlist:SharedPlaylist}>(routes.update.url(props.token),'PUT',data):await workspaceRequest<{playlist:SharedPlaylist}>(routes.store.url(),'POST',{...data,source_playlist_id:source.value});
        emit('update:open',false);emit('saved',result.playlist);
    }catch(reason){error.value=reason instanceof Error?reason.message:t('Could not save your change.');}
    finally{pending.value=false;}
}
</script>
<template>
    <Dialog :open="open" @update:open="value=>!pending&&emit('update:open',value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
            <DialogTitle>{{ editing?t('Shared playlist settings'):t('Share playlist') }}</DialogTitle>
            <DialogDescription>{{ t('Publish a separate collaborative collection. Only explicitly added, eligible tracks can be played.') }}</DialogDescription>
            <form class="space-y-3" @submit.prevent="save">
                <label v-if="!editing" class="grid gap-1 text-sm">{{ t('Source playlist') }}<select v-model="source" required class="h-9 rounded-md border bg-background px-2" @change="choose"><option :value="null" disabled>{{ t('Select playlist') }}</option><option v-for="item in sources" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
                <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="name" required maxlength="100" /></label>
                <label class="grid gap-1 text-sm">{{ t('Description') }}<textarea v-model="description" maxlength="500" class="min-h-16 rounded-md border bg-background p-2" /></label>
                <label class="grid gap-1 text-sm">{{ t('Visibility') }}<select v-model="visibility" class="h-9 rounded-md border bg-background px-2"><option value="private">{{ t('Invited members only') }}</option><option value="unlisted">{{ t('Verified users with the link') }}</option><option value="public">{{ t('Public discovery for verified users') }}</option></select></label>
                <label v-if="visibility!=='private'" class="flex items-start gap-2 text-sm"><input v-model="guests" type="checkbox" class="mt-1"/>{{ t('Allow guest listening without a RoxiFile account') }}</label>
                <p v-if="guests&&visibility!=='private'" class="text-xs text-muted-foreground">{{ t('Anyone with the guest link can listen and view the artwork. Telegram may cache previews.') }}</p>
                <label class="grid gap-1 text-sm">{{ t('Expires at') }}<Input v-model="expiry" type="datetime-local" /></label>
                <p v-if="!editing" class="rounded-md border bg-muted/30 p-2 text-xs text-muted-foreground">{{ t('Copies up to 1,000 eligible tracks. Smart playlists create a separate manual snapshot; encrypted tracks and future rule matches are not published automatically.') }}</p>
                <label class="flex items-start gap-2 text-sm"><input v-model="consent" type="checkbox" required class="mt-1" />{{ t('I have permission to share these tracks with the selected audience.') }}</label>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                <DialogFooter><Button type="button" variant="outline" :disabled="pending" @click="emit('update:open',false)">{{ t('Cancel') }}</Button><Button type="submit" :disabled="pending||!consent||!name.trim()||(!editing&&source===null)">{{ t('Save') }}</Button></DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

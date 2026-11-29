<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ArrowDown, ArrowLeft, ArrowUp, Copy, Heart, Music2, Play, Plus, Settings, ShieldOff, Trash2, UserPlus, Users, Bookmark, SkipForward, SkipBack } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import SaveSharedFileDialog from '@/components/SaveSharedFileDialog.vue';
import SharedPlaylistSettings from '@/components/SharedPlaylistSettings.vue';
import { useLocalization } from '@/composables/useLocalization';
import { workspaceRequest } from '@/lib/workspaces';
import { moveSharedEntry, type SharedPlaylistDetail, type SharedCandidate, type SharedEntry, type SourcePlaylist } from '@/lib/sharedPlaylists';
import * as routes from '@/routes/shared-playlists';
import { playback as sharedPlayback, copyPermission } from '@/routes/shared-playlist-extras';
import * as coverRoutes from '@/routes/shared-playlist-extras/cover';
import { listenedMilliseconds, type PlaybackSample } from '@/lib/mediaPlaybackHistory';
import * as entriesRoutes from '@/routes/shared-playlists/entries';
import * as membersRoutes from '@/routes/shared-playlists/members';
import { index as mediaIndex } from '@/routes/media';
const props=defineProps<{playlist:SharedPlaylistDetail;entries:SharedEntry[];members:{id:number;name:string;email:string;role:'listener'|'collaborator'}[];sources:SourcePlaylist[];actor_id:number;token:string;unavailable_count:number}>();
const {t}=useLocalization();
const settings=ref(false),pending=ref(false),error=ref(''),notice=ref('');
const dialog=ref<'add'|'members'|'revoke'|'leave'|'remove'|'clone'|'prune'|'copy-permission'|null>(null);
const coverFile=ref<HTMLInputElement|null>(null),coverVersion=ref(0),guestConsent=ref(false);
const coverUrl=computed(()=>props.playlist.cover_url?props.playlist.cover_url+'?v='+coverVersion.value:null);
async function uploadCover(event:Event):Promise<void>{const input=event.target as HTMLInputElement;const file=input.files?.[0];if(!file)return;const data=new FormData();data.append('cover',file);await mutate(coverRoutes.store.url(props.token),'POST',data,()=>{coverVersion.value++;refresh();});input.value='';}
const saveOpen=ref(false),saveTarget=ref<SharedEntry|null>(null);
const permissionTarget=ref<SharedEntry|null>(null);
const removeTarget=ref<SharedEntry|null>(null), email=ref(''), role=ref<'listener'|'collaborator'>('listener');
const source=ref<number|null>(null), candidates=ref<SharedCandidate[]>([]), chosen=ref<string[]>([]), consent=ref(false), loading=ref(false), search=ref('');
let loadGeneration=0;
const filtered=computed(()=>candidates.value.filter(item=>item.name.toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
const canEdit=computed(()=>!props.playlist.expired&&['owner','collaborator'].includes(props.playlist.role));
const ownCount=computed(()=>props.entries.filter(item=>item.contributor_id===props.actor_id).length);
const player=ref<HTMLMediaElement|null>(null), current=ref<SharedEntry|null>(null), streamUrl=ref(''), preparing=ref(false), playbackError=ref('');
let controller:AbortController|undefined; let playGeneration=0;
const currentIndex=computed(()=>props.entries.findIndex(item=>item.id===current.value?.id));
let session:{entry:number;id:string;total:number;sent:number;sample:PlaybackSample|null;started:boolean}|null=null;
function flushListening():void{
    if(!session||!session.started||Math.floor(session.total)===session.sent)return;
    const snapshot=session, amount=Math.min(86400000,Math.floor(snapshot.total));
    snapshot.sent=amount;
    const token=decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice(11)??'');
    void fetch(sharedPlayback.url([props.token,snapshot.entry]),{method:'POST',credentials:'same-origin',keepalive:true,headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':token},body:JSON.stringify({event_id:snapshot.id,listened_ms:amount})}).then(response=>{if(!response.ok&&snapshot.sent===amount)snapshot.sent=-1;}).catch(()=>{if(snapshot.sent===amount)snapshot.sent=-1;});
}
function sampleListening(event?:Event):void{
    const media=player.value;
    if(!session||!media||!current.value||session.entry!==current.value.id||(event&&event.target!==media))return;
    const next:PlaybackSample={position:media.currentTime,clock:performance.now(),rate:media.playbackRate,playing:!media.paused&&!media.ended&&media.readyState>=2,seeking:media.seeking};
    session.total=Math.min(86400000,session.total+listenedMilliseconds(session.sample,next));session.sample=next;
    if(session.total-session.sent>=15000)flushListening();
}
function startListening(event:Event):void{
    if(event.target!==player.value||!current.value)return;
    if(!session||session.entry!==current.value.id){session={entry:current.value.id,id:crypto.randomUUID(),total:0,sent:-1,sample:null,started:true};flushListening();}
    sampleListening(event);
}
function pauseListening(event?:Event):void{sampleListening(event);if(session){session.sample=null;flushListening();}}
function endListening():void{pauseListening();session=null;step(1);}
function stop():void{pauseListening();session=null;++playGeneration;controller?.abort();player.value?.pause();streamUrl.value='';current.value=null;preparing.value=false;}
const flushOnHide=()=>pauseListening();
onMounted(()=>window.addEventListener('pagehide',flushOnHide));
onBeforeUnmount(()=>{window.removeEventListener('pagehide',flushOnHide);stop();});
watch(()=>props.entries,entries=>{if(current.value&&!entries.some(item=>item.id===current.value?.id))stop();});
function refresh():void{router.reload({only:['playlist','entries','members','sources','unavailable_count']});}
usePoll(20000,{only:['playlist','entries','members','sources','unavailable_count']});
async function mutate(url:string,method:string,data?:object,after?:()=>void):Promise<void>{
    if(pending.value)return;pending.value=true;error.value='';notice.value='';
    try{await workspaceRequest(url,method,data);if(after)after();else refresh();notice.value=t('Playlist updated');}
    catch(reason){error.value=reason instanceof Error?reason.message:t('Could not save your change.');}
    finally{pending.value=false;}
}
async function copy():Promise<void>{try{await navigator.clipboard.writeText(props.playlist.guest_url??props.playlist.url);toast.success(t('Link copied'));}catch{toast.error(t('Select and copy the link manually.'));}}
function beginAdd():void{source.value=null;candidates.value=[];chosen.value=[];consent.value=false;guestConsent.value=false;search.value='';error.value='';dialog.value='add';}
async function loadCandidates():Promise<void>{
    const generation=++loadGeneration;chosen.value=[];candidates.value=[];error.value='';
    if(source.value===null){loading.value=false;return;}
    loading.value=true;
    try{const result=await workspaceRequest<{tracks:SharedCandidate[]}>(routes.candidates.url({query:{source_playlist_id:source.value}}));if(generation===loadGeneration)candidates.value=result.tracks;}
    catch(reason){if(generation===loadGeneration)error.value=reason instanceof Error?reason.message:t('Could not load activity.');}
    finally{if(generation===loadGeneration)loading.value=false;}
}
function add():void{if(!consent.value||source.value===null)return;void mutate(entriesRoutes.store.url(props.token),'POST',{source_playlist_id:source.value,file_ids:chosen.value.filter(key=>key.startsWith('file:')).map(key=>Number(key.slice(5))),chat_track_ids:chosen.value.filter(key=>key.startsWith('chat:')).map(key=>Number(key.slice(5))),may_share:true,...(props.playlist.allow_guests?{may_share_with_guests:guestConsent.value}:{})},()=>{dialog.value=null;refresh();});}
function reorder(id:number,delta:-1|1):void{void mutate(entriesRoutes.order.url(props.token),'PUT',{entry_ids:moveSharedEntry(props.entries.map(item=>item.id),id,delta),revision:props.playlist.revision});}
function invite():void{void mutate(membersRoutes.store.url(props.token),'POST',{email:email.value,role:role.value},()=>{email.value='';refresh();});}
function changeMember(member:{email:string},value:string):void{void mutate(membersRoutes.store.url(props.token),'POST',{email:member.email,role:value});}
function confirm():void{
    if(dialog.value==='revoke')void mutate(routes.revoke.url(props.token),'DELETE',undefined,()=>{stop();router.get(routes.index.url());});
    if(dialog.value==='leave')void mutate(membersRoutes.destroy.url([props.token,props.actor_id]),'DELETE',undefined,()=>{stop();router.get(routes.index.url());});
    if(dialog.value==='remove'&&removeTarget.value)void mutate(entriesRoutes.destroy.url([props.token,removeTarget.value.id]),'DELETE',undefined,()=>{dialog.value=null;refresh();});
    if(dialog.value==='copy-permission'&&permissionTarget.value)void mutate(copyPermission.url([props.token,permissionTarget.value.id]),'PUT',{allow_copy:!permissionTarget.value.allow_copy},()=>{dialog.value=null;refresh();});
    if(dialog.value==='prune')void mutate(entriesRoutes.prune.url(props.token),'DELETE',undefined,()=>{dialog.value=null;refresh();});
    if(dialog.value==='clone')void mutate(routes.clone.url(props.token),'POST',{},()=>router.get(mediaIndex.url()));
}
async function play(entry:SharedEntry):Promise<void>{
    stop();const generation=++playGeneration;controller=new AbortController();const signal=controller.signal;current.value=entry;preparing.value=true;playbackError.value='';
    const args:[string,number]=[props.token,entry.id];
    try{
        let state=await workspaceRequest<{ready:boolean;status:string|null}>(entriesRoutes.prepare.url(args),'POST',{},signal);
        for(let attempt=0;!state.ready&&attempt<60&&!signal.aborted;attempt++){
            if(['failed','cancelled','needs_review'].includes(state.status??''))break;
            await new Promise(resolve=>setTimeout(resolve,2500));
            if(signal.aborted)return;
            state=await workspaceRequest(entriesRoutes.status.url(args),'GET',undefined,signal);
        }
        if(generation!==playGeneration)return;
        if(!state.ready)throw new Error(t('File is not ready. Try again later.'));
        streamUrl.value=entriesRoutes.stream.url(args);await nextTick();
        try{await player.value?.play();}catch{/* Browser may require a second click on native controls. */}
    }catch(reason){if(generation===playGeneration)playbackError.value=reason instanceof Error?reason.message:t('Access denied or file unavailable.');}
    finally{if(generation===playGeneration)preparing.value=false;}
}
function step(delta:-1|1):void{const item=props.entries[currentIndex.value+delta];if(item)void play(item);}
function mediaError():void{playbackError.value=t('Access denied or file unavailable.');}
const confirmTitle=computed(()=>dialog.value==='revoke'?t('Revoke shared playlist'):dialog.value==='leave'?t('Leave shared playlist'):dialog.value==='clone'?t('Clone my tracks'):dialog.value==='prune'?t('Remove unavailable tracks'):dialog.value==='copy-permission'?t(permissionTarget.value?.allow_copy?'Disable permanent copies':'Allow permanent copies'):t('Remove track'));
</script>
<template>
    <Head :title="playlist.name"/>
    <div class="space-y-4 p-4 pb-36 md:p-6 md:pb-36">
        <header class="flex flex-wrap items-start gap-3 rounded-xl border bg-card p-4">
            <Button variant="ghost" size="icon" as-child><Link :href="routes.index()" :aria-label="t('Shared playlists')"><ArrowLeft class="size-4"/></Link></Button>
            <div class="grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl bg-primary/10 text-primary"><img v-if="coverUrl" :src="coverUrl" alt="" class="size-full object-cover"/><Music2 v-else class="size-8"/></div>
            <div class="min-w-0 flex-1"><h1 class="break-words text-xl font-semibold">{{ playlist.name }}</h1><p class="text-sm text-muted-foreground">{{ playlist.description }}</p><div class="mt-1 flex flex-wrap gap-2"><Badge variant="outline">{{ t(playlist.role) }}</Badge><Badge variant="outline">{{ entries.length }} {{ t('Tracks') }}</Badge><span class="text-xs text-muted-foreground">{{ playlist.likes }} {{ t('Likes') }} · {{ playlist.followers }} {{ t('Followers') }}</span></div></div>
            <div class="flex flex-wrap gap-1">
                <Button size="icon" variant="ghost" :aria-label="t('Copy link')" @click="copy"><Copy class="size-4"/></Button>
                <Button v-if="!playlist.expired" size="icon" variant="ghost" :aria-label="t('Like playlist')" :aria-pressed="playlist.liked" :disabled="pending" @click="mutate(routes.reaction.url(token),'POST',{liked:!playlist.liked})"><Heart class="size-4" :class="playlist.liked?'fill-red-500 text-red-500':''"/></Button>
                <Button v-if="!playlist.expired" size="sm" variant="outline" :disabled="pending" @click="mutate(routes.reaction.url(token),'POST',{following:!playlist.following})"><Bookmark class="size-4" :class="playlist.following?'fill-current':''"/>{{ t(playlist.following?'Unfollow playlist':'Follow playlist') }}</Button>
                <Button v-if="playlist.role==='owner'" size="icon" variant="ghost" :aria-label="t('Shared playlist settings')" @click="settings=true"><Settings class="size-4"/></Button>
            </div>
        </header>
        <p v-if="playlist.expired" class="rounded-md border p-3 text-sm text-muted-foreground">{{ t('This playlist has expired.') }}</p>
        <div class="flex flex-wrap items-center gap-2">
            <input ref="coverFile" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="uploadCover"/>
            <Button v-if="playlist.role==='owner'" variant="outline" size="sm" :disabled="pending" @click="coverFile?.click()">{{ t('Change shared artwork') }}</Button>
            <Button v-if="playlist.role==='owner'&&playlist.cover_url" variant="ghost" size="sm" :disabled="pending" @click="mutate(coverRoutes.destroy.url(token),'DELETE')">{{ t('Remove shared artwork') }}</Button>
            <Button v-if="playlist.guest_url&&!playlist.expired" as-child variant="outline" size="sm"><a :href="playlist.guest_url" target="_blank" rel="noopener noreferrer">{{ t('Guest listening') }}</a></Button>
            <Button v-if="canEdit" size="sm" @click="beginAdd"><Plus class="size-4"/>{{ t('Add tracks') }}</Button>
            <Button v-if="playlist.role==='owner'" size="sm" variant="outline" @click="dialog='members';error=''"><Users class="size-4"/>{{ t('Members') }} · {{ members.length }}</Button>
            <Button v-if="!playlist.expired&&ownCount" size="sm" variant="outline" @click="dialog='clone';error=''">{{ t('Clone my tracks') }}</Button>
            <Button v-if="playlist.member&&playlist.role!=='owner'" size="sm" variant="outline" @click="dialog='leave';error=''">{{ t('Leave shared playlist') }}</Button>
            <Button v-if="playlist.role==='owner'" size="sm" variant="ghost" class="text-destructive" @click="dialog='revoke';error=''"><ShieldOff class="size-4"/>{{ t('Revoke shared playlist') }}</Button>
            <Button v-if="!playlist.expired" as-child size="sm" variant="ghost"><a :href="'https://t.me/share/url?url='+encodeURIComponent(playlist.guest_url??playlist.url)+'&text='+encodeURIComponent(playlist.name+(playlist.description?'\n'+playlist.description:''))" target="_blank" rel="noopener noreferrer">{{ t('Send via Telegram') }}</a></Button>
        </div>
        <p v-if="error&&!dialog" role="alert" class="text-sm text-destructive">{{ error }}</p><p v-if="notice" role="status" class="text-sm text-muted-foreground">{{ notice }}</p>
        <div v-if="playlist.role==='owner'&&unavailable_count>0" class="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm"><span class="flex-1 text-muted-foreground">{{ unavailable_count }} {{ t('Unavailable tracks') }}</span><Button variant="outline" size="sm" @click="dialog='prune';error=''">{{ t('Remove unavailable tracks') }}</Button></div>
        <div class="divide-y rounded-xl border bg-card">
            <div v-for="(entry,index) in entries" :key="entry.id" class="flex flex-wrap items-center gap-2 p-3" :class="current?.id===entry.id?'bg-primary/5':''">
                <span class="w-6 text-center text-xs tabular-nums text-muted-foreground">{{ index+1 }}</span>
                <Button size="icon" variant="ghost" :aria-label="t('Play')" @click="play(entry)"><Play class="size-4"/></Button>
                <div class="min-w-0 flex-1"><p class="break-all text-sm font-medium">{{ entry.name }}</p><p class="text-xs text-muted-foreground">{{ entry.contributor }} · {{ entry.kind==='chat'?'Telegram':'File' }}</p></div>
                <Button v-if="entry.allow_copy||entry.contributor_id===actor_id" size="sm" variant="ghost" :title="t('Save to my library')" @click="saveTarget=entry;saveOpen=true"><Copy class="size-4"/><span class="hidden sm:inline">{{ t('Save to my library') }}</span></Button>
                <Button v-if="entry.contributor_id===actor_id" size="sm" :variant="entry.allow_copy?'secondary':'outline'" @click="permissionTarget=entry;dialog='copy-permission';error=''">{{ t(entry.allow_copy?'Disable permanent copies':'Allow permanent copies') }}</Button>
                <div v-if="canEdit||entry.contributor_id===actor_id" class="flex gap-0.5">
                    <Button v-if="canEdit" size="icon" variant="ghost" :disabled="pending||index===0" :aria-label="t('Move track up')" @click="reorder(entry.id,-1)"><ArrowUp class="size-4"/></Button>
                    <Button v-if="canEdit" size="icon" variant="ghost" :disabled="pending||index===entries.length-1" :aria-label="t('Move track down')" @click="reorder(entry.id,1)"><ArrowDown class="size-4"/></Button>
                    <Button size="icon" variant="ghost" class="text-destructive" :aria-label="t('Remove track')" @click="removeTarget=entry;dialog='remove';error=''"><Trash2 class="size-4"/></Button>
                </div>
            </div>
            <p v-if="!entries.length" class="p-8 text-center text-sm text-muted-foreground">{{ t('No available tracks.') }}</p>
        </div>
        <div v-if="current" class="sticky bottom-2 z-10 space-y-2 rounded-xl border bg-card p-3 shadow-lg">
            <div class="flex items-center gap-2"><Music2 class="size-5 text-primary"/><span class="min-w-0 flex-1 truncate text-sm font-medium">{{ current.name }}</span><Button size="icon" variant="ghost" :disabled="currentIndex<=0" :aria-label="t('Previous')" @click="step(-1)"><SkipBack class="size-4"/></Button><Button size="icon" variant="ghost" :disabled="currentIndex>=entries.length-1" :aria-label="t('Next')" @click="step(1)"><SkipForward class="size-4"/></Button><Button size="sm" variant="outline" @click="stop">{{ t('Cancel') }}</Button></div>
            <p v-if="preparing" class="text-xs text-muted-foreground">{{ t('Preparing file…') }}</p>
            <p v-if="playbackError" role="alert" class="text-sm text-destructive">{{ playbackError }}</p>
            <video v-if="streamUrl&&current.mime_type.startsWith('video/')" :key="streamUrl" ref="player" :src="streamUrl" controls controlslist="nodownload" class="max-h-48 w-full" @playing="startListening" @timeupdate="sampleListening" @pause="pauseListening" @waiting="pauseListening" @seeking="pauseListening" @seeked="sampleListening" @ended="endListening" @error="mediaError"/>
            <audio v-else-if="streamUrl" :key="streamUrl" ref="player" :src="streamUrl" controls controlslist="nodownload" class="w-full" @playing="startListening" @timeupdate="sampleListening" @pause="pauseListening" @waiting="pauseListening" @seeking="pauseListening" @seeked="sampleListening" @ended="endListening" @error="mediaError"/>
        </div>
        <SaveSharedFileDialog v-model:open="saveOpen" :playlist-token="token" :file="saveTarget" @saved="refresh"/>
        <SharedPlaylistSettings v-model:open="settings" :editing="playlist" :token="token" :sources="sources" @saved="refresh"/>
        <Dialog :open="dialog!==null" @update:open="value=>{if(!value&&!pending){dialog=null;loadGeneration++;}}">
            <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-xl">
                <DialogTitle>{{ dialog==='add'?t('Add tracks'):dialog==='members'?t('Members'):confirmTitle }}</DialogTitle><DialogDescription>{{ playlist.name }}</DialogDescription>
                <form v-if="dialog==='add'" class="space-y-3" @submit.prevent="add">
                    <label class="grid gap-1 text-sm">{{ t('Source playlist') }}<select v-model="source" class="h-9 rounded-md border bg-background px-2" @change="loadCandidates"><option :value="null">{{ t('Select playlist') }}</option><option v-for="item in sources" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
                    <Input v-model="search" :placeholder="t('Search')" />
                    <p v-if="loading" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
                    <div class="max-h-64 divide-y overflow-auto rounded-md border">
                        <label v-for="item in filtered" :key="item.kind+':'+item.id" class="flex items-center gap-2 p-2 text-sm"><input v-model="chosen" type="checkbox" :value="item.kind+':'+item.id"/><span class="min-w-0 flex-1 truncate">{{ item.name }}</span><span class="text-xs text-muted-foreground">{{ item.kind==='chat'?'Telegram':'File' }}</span></label>
                        <p v-if="!loading&&!filtered.length" class="p-3 text-sm text-muted-foreground">{{ t('No available tracks.') }}</p>
                    </div>
                    <label class="flex items-start gap-2 text-sm"><input v-model="consent" type="checkbox" required class="mt-1"/>{{ t('I have permission to share these tracks with the selected audience.') }}</label>
                    <label v-if="playlist.allow_guests" class="flex items-start gap-2 text-sm"><input v-model="guestConsent" type="checkbox" required class="mt-1"/>{{ t('Confirm anonymous listening access before contributing tracks.') }}</label>
                    <DialogFooter><Button type="submit" :disabled="pending||loading||!chosen.length||!consent||(playlist.allow_guests&&!guestConsent)">{{ t('Add tracks') }} · {{ chosen.length }}</Button></DialogFooter>
                </form>
                <template v-else-if="dialog==='members'">
                    <form class="flex flex-wrap gap-2" @submit.prevent="invite"><Input v-model="email" type="email" required :placeholder="t('Recipient email')" class="min-w-40 flex-1"/><select v-model="role" class="h-9 rounded-md border bg-background px-2"><option value="listener">{{ t('listener') }}</option><option value="collaborator">{{ t('collaborator') }}</option></select><Button type="submit" :disabled="pending"><UserPlus class="size-4"/>{{ t('Invite member') }}</Button></form>
                    <div class="divide-y"><div v-for="member in members" :key="member.id" class="flex flex-wrap items-center gap-2 py-2"><div class="min-w-0 flex-1"><p class="text-sm font-medium">{{ member.name }}</p><p class="truncate text-xs text-muted-foreground">{{ member.email }}</p></div><select :value="member.role" :disabled="pending" class="h-9 rounded-md border bg-background px-2 text-sm" @change="changeMember(member,($event.target as HTMLSelectElement).value)"><option value="listener">{{ t('listener') }}</option><option value="collaborator">{{ t('collaborator') }}</option></select><Button size="icon" variant="ghost" :disabled="pending" :aria-label="t('Remove member')" @click="mutate(membersRoutes.destroy.url([token,member.id]),'DELETE')"><Trash2 class="size-4"/></Button></div></div>
                    <p class="text-xs text-muted-foreground">{{ t('Removing a member also removes their contributed tracks. Public or unlisted listeners may still access the playlist.') }}</p>
                </template>
                <template v-else>
                    <p class="text-sm">{{ dialog==='clone'?t('Only your own eligible tracks will be copied to your library. Follow to retain access to other tracks.'):dialog==='leave'?t('Leaving removes your contributed tracks.'):dialog==='remove'?removeTarget?.name:dialog==='prune'?t('Remove hidden unavailable references without deleting original tracks.'):dialog==='copy-permission'?t('Allowing copies lets verified listeners save independent files. Disabling copies stops future transfers, not completed copies.'):t('Revoking stops future shared playback and preserves the source playlists.') }}</p>
                    <DialogFooter><Button variant="outline" :disabled="pending" @click="dialog=null">{{ t('Cancel') }}</Button><Button :variant="dialog==='clone'?'default':'destructive'" :disabled="pending" @click="confirm">{{ confirmTitle }}</Button></DialogFooter>
                </template>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
            </DialogContent>
        </Dialog>
    </div>
</template>

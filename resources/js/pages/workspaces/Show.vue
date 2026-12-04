<script setup lang="ts">
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Archive, Copy, ArrowLeft, Bell, Download, Eye, File, Folder, FolderPlus, History, MessageSquare, Pencil, Settings, Trash2, Upload, Users, UserPlus } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { ContextMenuRoot, ContextMenuContent, ContextMenuItem, ContextMenuTrigger, ContextMenuPortal } from 'reka-ui';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import SaveSharedFileDialog from '@/components/SaveSharedFileDialog.vue';
import WorkspaceFileCommentsDialog from '@/components/WorkspaceFileCommentsDialog.vue';
import WorkspaceSettingsDialog from '@/components/WorkspaceSettingsDialog.vue';
import WorkspaceFolderAccessDialog from '@/components/WorkspaceFolderAccessDialog.vue';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/workspaces';
import * as filesRoutes from '@/routes/workspaces/files';
import * as membersRoutes from '@/routes/workspaces/members';
import { destroy as revokeInvitation } from '@/routes/workspaces/invitations';
import { store as createFolder, update as updateFolder, destroy as destroyFolder, destinations as folderDestinations } from '@/routes/workspaces/folders';
import { store as createComment } from '@/routes/workspaces/comments';
import { workspaceRequest, roles, permitsWorkspace, type Workspace, type WorkspaceRole, type WorkspaceMember, type WorkspaceEvent, type WorkspaceFolder, type WorkspaceFile, type WorkspaceConnection, type WorkspacePage, type PendingWorkspaceInvitation } from '@/lib/workspaces';

const props = defineProps<{
    workspace: Pick<Workspace,'id'|'name'|'description'|'role'|'connection_id'> & {root_id:number;last_read_event_id:number};
    directory: WorkspaceFolder & {parent_id:number|null}; files: WorkspacePage<WorkspaceFile>; folders: WorkspacePage<WorkspaceFolder>;
    uploads: {id:number;name:string|null;status:string;progress:number}[]; unread_count:number;
    members: WorkspaceMember[]; invitations: PendingWorkspaceInvitation[]; events: WorkspaceEvent[]; actor_id:number; connections:WorkspaceConnection[]; csrf:string;
}>();
const { t, locale, direction } = useLocalization();
const tab = ref<'files'|'members'|'activity'>('files');
const pending = ref(false);
const error = ref('');
const notice = ref('');
const settingsOpen = ref(false);
const accessOpen = ref(false);
const saveOpen=ref(false);
const discussionOpen = ref(false);
const discussionFile = ref<WorkspaceFile | null>(null);
watch(() => props.files.data, files => {
    if (discussionFile.value && !files.some(file => file.id === discussionFile.value?.id)) {
        discussionOpen.value = false;
        discussionFile.value = null;
    }
});

const saveTarget=ref<WorkspaceFile|null>(null);
const dialog = ref<'folder'|'edit'|'trash'|'rename-folder'|'move-folder'|'trash-folder'|'member'|'remove'|'archive'|null>(null);
const selected = ref<WorkspaceFile|null>(null);
const selectedFolder = ref<WorkspaceFolder|null>(null);
type DestinationPage = { directory: WorkspaceFolder & {parent_id:number|null}; folders: WorkspacePage<WorkspaceFolder> };
const destinationPage = ref<DestinationPage|null>(null);
const destinationBusy = ref(false);
let destinationController: AbortController | undefined;
watch(dialog, value => {
    if (value !== 'move-folder') {
        destinationController?.abort(); destinationPage.value = null; destinationBusy.value = false;
    }
});
onBeforeUnmount(() => destinationController?.abort());
const member = ref<WorkspaceMember|null>(null);
const name = ref('');
const description = ref('');
const destination = ref<number|null>(null);
const email = ref('');
const role = ref<Exclude<WorkspaceRole,'owner'>>('viewer');
const comment = ref('');
const uploadPicker = ref<HTMLInputElement|null>(null);
const transferReady = ref<{file:WorkspaceFile;preview:boolean}|null>(null);
const transferBusy = ref(false);
let controller: AbortController | undefined;
const canUpload = computed(() => permitsWorkspace(props.directory.effective_role ?? props.workspace.role,'uploader'));
const canEdit = computed(() => permitsWorkspace(props.directory.effective_role ?? props.workspace.role,'editor'));
const canDownload = computed(() => permitsWorkspace(props.directory.effective_role ?? props.workspace.role,'downloader'));
function canEditFolder(folder:WorkspaceFolder):boolean { return canEdit.value && permitsWorkspace(folder.effective_role ?? props.workspace.role,'editor'); }
watch([canDownload, () => props.files.data], ([allowed, files]) => {
    if (!allowed) saveOpen.value = false;
    if (transferReady.value && (!files.some(file => file.id === transferReady.value?.file.id) || (!allowed && !transferReady.value.preview))) transferReady.value = null;
});
const canManage = computed(() => permitsWorkspace(props.workspace.role,'manager'));
const inviteRoles = computed(() => roles.filter(value => value !== 'owner' && (props.workspace.role === 'owner' || value !== 'manager')) as Exclude<WorkspaceRole,'owner'>[]);
const unread = computed(() => props.unread_count);
const latest = computed(() => props.events[0]?.id ?? 0);
function refresh(): void { router.reload({only:['workspace','directory','files','folders','members','invitations','events','connections','uploads','unread_count']}); }
usePoll(15000, {only:['workspace','directory','files','folders','members','invitations','events','connections','uploads','unread_count']});
onBeforeUnmount(() => controller?.abort());
function navigate(id: number|null, page = 1, foldersPage = 1): void {
    router.get(routes.show.url(props.workspace.id), {directory_id:id ?? undefined,page,folders_page:foldersPage}, {preserveState:false,preserveScroll:true});
}
function beginFolder(): void { name.value = ''; error.value = ''; dialog.value = 'folder'; }
function beginFolderAction(folder: WorkspaceFolder, action: 'rename-folder'|'move-folder'|'trash-folder'): void {
    selectedFolder.value = folder; name.value = folder.name; destination.value = null; error.value = ''; dialog.value = action;
    if (action === 'move-folder') void loadDestinations(null);
}
async function loadDestinations(parentId:number|null, page=1): Promise<void> {
    if (!selectedFolder.value) return;
    destinationController?.abort();
    const request = new AbortController(); destinationController = request;
    destinationBusy.value = true; destinationPage.value = null; destination.value = null; error.value = '';
    try {
        const result = await workspaceRequest<DestinationPage>(folderDestinations.url([props.workspace.id,selectedFolder.value.id],{query:{directory_id:parentId ?? undefined,page}}),'GET',undefined,request.signal);
        if (!request.signal.aborted) { destinationPage.value = result; destination.value = permitsWorkspace(result.directory.effective_role ?? props.workspace.role,'editor') ? result.directory.id : null; }
    } catch (reason) {
        if (!request.signal.aborted) error.value = reason instanceof Error ? reason.message : t('Access denied or file unavailable.');
    } finally { if (!request.signal.aborted) destinationBusy.value = false; }
}
function beginEdit(file: WorkspaceFile): void { selected.value = file; name.value = file.name; description.value = file.description ?? ''; destination.value = props.directory.id; error.value = ''; dialog.value = 'edit'; }
function beginMember(item:WorkspaceMember|null = null): void { member.value = item; email.value = item?.email ?? ''; role.value = item && item.role !== 'owner' ? item.role : 'viewer'; error.value = ''; dialog.value = 'member'; }
function manageMember(item: WorkspaceMember): boolean { return item.role !== 'owner' && (item.id === props.actor_id || (canManage.value && (props.workspace.role === 'owner' || item.role !== 'manager'))); }
async function mutate(url:string, method:string, data?:object|FormData, after?:()=>void): Promise<void> {
    if (pending.value) return;
    pending.value = true; error.value = ''; notice.value = '';
    try { await workspaceRequest(url, method, data); dialog.value = null; notice.value = t('Workspace updated'); if (after) after(); else refresh(); }
    catch (reason) { error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { pending.value = false; }
}
function saveDialog(): void {
    const id = props.workspace.id;
    switch(dialog.value) {
        case 'folder': void mutate(createFolder.url(id),'POST',{name:name.value,directory_id:props.directory.id}); break;
        case 'rename-folder': if (selectedFolder.value) void mutate(updateFolder.url([id,selectedFolder.value.id]),'PATCH',{name:name.value}); break;
        case 'move-folder': if (selectedFolder.value && destination.value !== null) void mutate(updateFolder.url([id,selectedFolder.value.id]),'PATCH',{directory_id:destination.value}); break;
        case 'trash-folder': if (selectedFolder.value) void mutate(destroyFolder.url([id,selectedFolder.value.id]),'DELETE'); break;
        case 'edit': if (selected.value) void mutate(filesRoutes.update.url([id,selected.value.id]),'PATCH',{name:name.value,description:description.value || null,directory_id:destination.value}); break;
        case 'trash': if (selected.value) void mutate(filesRoutes.destroy.url([id,selected.value.id]),'DELETE'); break;
        case 'member': void mutate(membersRoutes.store.url(id),'POST',{email:email.value,role:role.value}); break;
        case 'remove': if (member.value) void mutate(membersRoutes.destroy.url([id,member.value.id]),'DELETE',undefined,member.value.id === props.actor_id ? () => router.get(routes.index.url()) : undefined); break;
        case 'archive': void mutate(routes.archive.url(id),'DELETE',undefined,() => router.get(routes.index.url())); break;
    }
}
async function upload(event:Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0]; input.value = '';
    if (!file || pending.value) return;
    const data = new FormData(); data.append('file',file); data.append('directory_id',String(props.directory.id));
    await mutate(filesRoutes.upload.url(props.workspace.id),'POST',data,() => { notice.value = t('Upload requested. Refresh to see stored files.'); refresh(); });
}
async function prepare(file:WorkspaceFile, preview:boolean): Promise<void> {
    if (transferBusy.value) return;
    controller = new AbortController(); const signal = controller.signal;
    transferBusy.value = true; transferReady.value = null; error.value = ''; notice.value = t('Preparing file…');
    const args:[number,number] = [props.workspace.id,file.id];
    try {
        await workspaceRequest(filesRoutes.prepare.url(args),'POST',{preview},signal);
        for (let attempt=0; attempt<60 && !signal.aborted; attempt++) {
            const state = await workspaceRequest<{ready:boolean;status:string|null}>(filesRoutes.status.url(args,{query:{preview:preview?1:0}}),'GET',undefined,signal);
            if (state.ready) { transferReady.value = {file,preview}; notice.value = t('File ready.'); return; }
            if (['failed','cancelled','needs_review'].includes(state.status ?? '')) break;
            await new Promise(resolve => setTimeout(resolve,2500));
        }
        if (!signal.aborted) error.value = t('File is not ready. Try again later.');
    } catch(reason) { if (!signal.aborted) error.value = reason instanceof Error ? reason.message : t('Access denied or file unavailable.'); }
    finally { transferBusy.value = false; if (!transferReady.value) notice.value = ''; }
}
function sendComment(): void { if (comment.value.trim()) void mutate(createComment.url(props.workspace.id),'POST',{body:comment.value},() => { comment.value = ''; refresh(); }); }
function markRead(): void { void mutate(routes.read.url(props.workspace.id),'POST',{through:latest.value}); }
const title = computed(() => dialog.value === 'folder' ? t('New folder') : dialog.value === 'rename-folder' ? t('Rename folder') : dialog.value === 'move-folder' ? t('Move folder') : dialog.value === 'trash-folder' ? t('Move to trash') : dialog.value === 'edit' ? t('Edit file') : dialog.value === 'trash' ? t('Move to trash') : dialog.value === 'member' ? t('Manage member') : dialog.value === 'remove' ? t('Remove member') : t('Archive workspace'));
</script>
<template>
    <Head :title="workspace.name" />
    <div class="space-y-4 p-4 md:p-6">
        <header class="flex flex-wrap items-start gap-3">
            <Button variant="ghost" size="icon" as-child><Link :href="routes.index()" :aria-label="t('Workspaces')"><ArrowLeft class="size-4" /></Link></Button>
            <div class="min-w-0 flex-1"><div class="flex flex-wrap items-center gap-2"><h1 class="text-xl font-semibold">{{ workspace.name }}</h1><Badge variant="outline">{{ t(workspace.role) }}</Badge></div><p class="text-sm text-muted-foreground">{{ workspace.description }}</p></div>
            <Button v-if="workspace.role === 'owner'" variant="outline" size="sm" @click="settingsOpen = true"><Settings class="size-4" />{{ t('Workspace settings') }}</Button>
            <Button v-if="workspace.role === 'owner'" variant="ghost" size="icon" :aria-label="t('Archive workspace')" @click="dialog = 'archive'; error = ''"><Archive class="size-4" /></Button>
        </header>
        <div class="flex flex-wrap gap-1 border-b pb-2">
            <Button :variant="tab === 'files' ? 'default' : 'ghost'" size="sm" @click="tab='files'"><Folder class="size-4" />{{ t('Files') }}</Button>
            <Button :variant="tab === 'members' ? 'default' : 'ghost'" size="sm" @click="tab='members'"><Users class="size-4" />{{ t('Members') }} · {{ members.length }}</Button>
            <Button :variant="tab === 'activity' ? 'default' : 'ghost'" size="sm" @click="tab='activity'"><History class="size-4" />{{ t('Activity') }}<Badge v-if="unread" variant="secondary">{{ unread }}</Badge></Button>
        </div>
        <p v-if="error && !dialog" role="alert" class="rounded-md border border-destructive/30 p-3 text-sm text-destructive">{{ error }}</p>
        <p v-if="notice" role="status" class="text-sm text-muted-foreground">{{ notice }}</p>
        <div v-if="transferReady" class="flex flex-wrap items-center gap-2 rounded-lg border bg-muted/30 p-3">
            <span class="min-w-0 flex-1 text-sm">{{ transferReady.file.name }}</span>
            <form :action="filesRoutes.download.url([workspace.id,transferReady.file.id])" method="post" target="_blank" rel="noopener noreferrer" @submit="refresh">
                <input type="hidden" name="_token" :value="csrf"><input type="hidden" name="preview" :value="transferReady.preview ? '1' : '0'">
                <Button type="submit" size="sm">{{ t('Open prepared file') }}</Button>
            </form>
            <Button variant="ghost" size="sm" @click="transferReady=null">{{ t('Cancel') }}</Button>
        </div>
        <section v-if="tab === 'files'" class="space-y-3">
            <div v-if="uploads.length" class="space-y-2 rounded-lg border bg-muted/20 p-3">
                <h2 class="text-sm font-medium">{{ t('Workspace uploads') }}</h2>
                <div v-for="operation in uploads" :key="operation.id" class="space-y-1">
                    <div class="flex items-center gap-2 text-xs"><span class="min-w-0 flex-1 truncate">{{ operation.name }}</span><span>{{ operation.status }}</span><span>{{ operation.progress }}%</span></div>
                    <progress class="h-1.5 w-full accent-primary" :value="operation.progress" max="100" :aria-label="operation.name ?? t('Upload')" />
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button variant="ghost" size="sm" @click="navigate(null)">{{ t('Workspace folder') }}</Button>
                <span v-if="directory.parent_id !== null" class="text-muted-foreground">/ {{ directory.name }}</span>
                <Button v-if="directory.parent_id !== null" size="sm" variant="outline" @click="navigate(directory.parent_id)"><ArrowLeft class="size-4" />{{ t('Parent folder') }}</Button>
                <Badge v-if="directory.effective_role && directory.effective_role !== workspace.role" variant="outline">{{ t(directory.effective_role) }}</Badge>
                <div class="ms-auto flex flex-wrap gap-2">
                    <Button v-if="workspace.role === 'owner' && directory.id !== workspace.root_id" size="sm" variant="outline" @click="accessOpen=true"><Settings class="size-4" />{{ t('Folder access') }}</Button>
                    <Button v-if="canUpload" size="sm" variant="outline" :disabled="pending" @click="beginFolder"><FolderPlus class="size-4" />{{ t('New folder') }}</Button>
                    <Button v-if="canUpload" size="sm" :disabled="pending" @click="uploadPicker?.click()"><Upload class="size-4" />{{ t('Upload') }}</Button>
                    <input ref="uploadPicker" type="file" class="hidden" @change="upload">
                </div>
            </div>
            <div class="divide-y rounded-xl border bg-card">
                <ContextMenuRoot :dir="direction" v-for="folder in folders.data" :key="'d'+folder.id">
                    <ContextMenuTrigger as-child :disabled="!canEditFolder(folder)">
                        <div class="flex items-center gap-1 p-2 hover:bg-muted/50">
                            <button type="button" class="flex min-w-0 flex-1 items-center gap-3 p-1 text-start" @click="navigate(folder.id)"><Folder class="size-5 shrink-0 text-primary" /><span class="truncate text-sm font-medium">{{ folder.name }}</span></button>
                            <template v-if="canEditFolder(folder)">
                                <Button size="icon" variant="ghost" :disabled="pending" :aria-label="t('Rename folder')" :title="t('Rename folder')" @click="beginFolderAction(folder,'rename-folder')"><Pencil class="size-4" /></Button>
                                <Button size="sm" variant="ghost" :disabled="pending" @click="beginFolderAction(folder,'move-folder')">{{ t('Move folder') }}</Button>
                                <Button size="icon" variant="ghost" class="text-destructive" :disabled="pending" :aria-label="t('Move to trash')" :title="t('Move to trash')" @click="beginFolderAction(folder,'trash-folder')"><Trash2 class="size-4" /></Button>
                            </template>
                        </div>
                    </ContextMenuTrigger>
                    <ContextMenuPortal v-if="canEditFolder(folder)"><ContextMenuContent class="z-50 min-w-36 rounded-md border bg-popover p-1 text-popover-foreground shadow-md">
                        <ContextMenuItem class="cursor-default rounded-sm px-2 py-1.5 text-sm outline-none data-[highlighted]:bg-accent data-[disabled]:opacity-50" :disabled="pending" @select="beginFolderAction(folder,'rename-folder')">{{ t('Rename folder') }}</ContextMenuItem>
                        <ContextMenuItem class="cursor-default rounded-sm px-2 py-1.5 text-sm outline-none data-[highlighted]:bg-accent data-[disabled]:opacity-50" :disabled="pending" @select="beginFolderAction(folder,'move-folder')">{{ t('Move folder') }}</ContextMenuItem>
                        <ContextMenuItem class="cursor-default rounded-sm px-2 py-1.5 text-sm outline-none data-[highlighted]:bg-accent data-[disabled]:opacity-50" :disabled="pending" @select="beginFolderAction(folder,'trash-folder')">{{ t('Move to trash') }}</ContextMenuItem>
                    </ContextMenuContent></ContextMenuPortal>
                </ContextMenuRoot>
                <div v-for="file in files.data" :key="'f'+file.id" class="flex flex-wrap items-center gap-3 p-3">
                    <File class="size-5 shrink-0 text-muted-foreground" />
                    <div class="min-w-0 flex-1"><p class="break-all text-sm font-medium" dir="auto">{{ file.name }}</p><p class="text-xs text-muted-foreground">{{ (file.size/1024).toLocaleString(locale,{maximumFractionDigits:1}) }} KiB · {{ file.mime_type }}</p><p v-if="file.description" class="line-clamp-2 text-xs text-muted-foreground">{{ file.description }}</p></div>
                    <div class="flex gap-1">
                        <Button size="icon" variant="ghost" :title="t('File discussion')" :aria-label="t('File discussion')" @click="discussionFile=file;discussionOpen=true"><MessageSquare class="size-4" /></Button>
                        <Button v-if="file.can_preview" size="icon" variant="ghost" :disabled="transferBusy" :title="t('Preview')" :aria-label="t('Preview')" @click="prepare(file,true)"><Eye class="size-4" /></Button>
                        <Button v-if="canDownload" size="icon" variant="ghost" :disabled="transferBusy" :title="t('Download')" :aria-label="t('Download')" @click="prepare(file,false)"><Download class="size-4" /></Button>
                        <Button v-if="canDownload" size="icon" variant="ghost" :title="t('Save to my library')" :aria-label="t('Save to my library')" @click="saveTarget=file;saveOpen=true"><Copy class="size-4"/></Button>
                        <Button v-if="canEdit" size="icon" variant="ghost" :title="t('Edit file')" :aria-label="t('Edit file')" @click="beginEdit(file)"><Pencil class="size-4" /></Button>
                        <Button v-if="canEdit" size="icon" variant="ghost" class="text-destructive" :title="t('Move to trash')" :aria-label="t('Move to trash')" @click="selected=file;dialog='trash';error=''"><Trash2 class="size-4" /></Button>
                    </div>
                </div>
                <p v-if="!files.data.length && !folders.data.length" class="p-8 text-center text-sm text-muted-foreground">{{ t('No available files.') }}</p>
            </div>
            <div v-if="folders.last_page > 1" class="flex items-center gap-2 text-sm"><span>{{ t('Folders') }} {{ folders.current_page }}/{{ folders.last_page }}</span><Button size="sm" variant="outline" :disabled="folders.current_page<=1" @click="navigate(directory.id,files.current_page,folders.current_page-1)">{{ t('Previous') }}</Button><Button size="sm" variant="outline" :disabled="folders.current_page>=folders.last_page" @click="navigate(directory.id,files.current_page,folders.current_page+1)">{{ t('Next') }}</Button></div>
            <div v-if="files.last_page > 1" class="flex items-center gap-2 text-sm"><span>{{ t('Files') }} {{ files.current_page }}/{{ files.last_page }}</span><Button size="sm" variant="outline" :disabled="files.current_page<=1" @click="navigate(directory.id,files.current_page-1,folders.current_page)">{{ t('Previous') }}</Button><Button size="sm" variant="outline" :disabled="files.current_page>=files.last_page" @click="navigate(directory.id,files.current_page+1,folders.current_page)">{{ t('Next') }}</Button></div>
        </section>
        <section v-else-if="tab === 'members'" class="space-y-3">
            <div class="flex justify-between items-center"><h2 class="font-semibold">{{ t('Members') }}</h2><Button v-if="canManage" size="sm" @click="beginMember()"><UserPlus class="size-4" />{{ t('Invite member') }}</Button></div>
            <div class="divide-y rounded-xl border bg-card">
                <div v-for="item in members" :key="item.id" class="flex flex-wrap items-center gap-3 p-3">
                    <div class="grid size-9 place-items-center rounded-full bg-muted"><Users class="size-4" /></div><div class="min-w-0 flex-1"><p class="text-sm font-medium">{{ item.name }}</p><p v-if="item.email" class="text-xs text-muted-foreground">{{ item.email }}</p></div><Badge variant="outline">{{ t(item.role) }}</Badge>
                    <Button v-if="canManage && manageMember(item) && item.id !== actor_id" variant="ghost" size="icon" :aria-label="t('Manage member')" @click="beginMember(item)"><Pencil class="size-4" /></Button>
                    <Button v-if="manageMember(item)" variant="ghost" size="sm" class="text-destructive" @click="member=item;dialog='remove';error=''">{{ item.id === actor_id ? t('Leave workspace') : t('Remove member') }}</Button>
                </div>
            </div>
            <section v-if="canManage && invitations.length" class="space-y-2 rounded-lg border p-3" data-test="pending-workspace-invitations">
                <h3 class="text-sm font-medium">{{ t('Pending invitations') }}</h3>
                <div v-for="invitation in invitations" :key="invitation.id" class="flex flex-wrap items-center gap-2 border-t pt-2">
                    <div class="min-w-0 flex-1"><p class="break-words text-sm">{{ invitation.name }}</p><p class="break-all text-xs text-muted-foreground">{{ invitation.email }} · {{ t('Expires at') }} {{ new Date(invitation.expires_at).toLocaleDateString(locale) }}</p></div>
                    <Badge variant="outline">{{ t(invitation.role) }}</Badge>
                    <Button v-if="workspace.role === 'owner' || invitation.role !== 'manager'" variant="ghost" size="sm" class="text-destructive" :disabled="pending" @click="mutate(revokeInvitation.url([workspace.id,invitation.id]),'DELETE')">{{ t('Revoke invitation') }}</Button>
                </div>
            </section>
            <p class="text-xs text-muted-foreground">{{ t('Roles are cumulative: viewer, downloader, uploader, editor, manager and owner. Only the owner manages managers and workspace settings.') }}</p>
        </section>
        <section v-else class="space-y-3">
            <div class="flex items-center justify-between"><h2 class="flex items-center gap-2 font-semibold"><Bell class="size-4" />{{ t('Activity') }}</h2><Button variant="outline" size="sm" :disabled="pending || latest <= workspace.last_read_event_id" @click="markRead">{{ t('Mark as read') }}</Button></div>
            <form class="space-y-2 rounded-lg border p-3" @submit.prevent="sendComment"><label class="flex gap-2 text-sm font-medium"><MessageSquare class="size-4" />{{ t('Workspace discussion') }}</label><textarea v-model="comment" maxlength="2000" class="min-h-20 w-full rounded-md border bg-background p-2 text-sm" :placeholder="t('Write a comment…')" /><Button size="sm" type="submit" :disabled="pending || !comment.trim()">{{ t('Post comment') }}</Button></form>
            <div class="divide-y rounded-xl border bg-card">
                <div v-for="event in events" :key="event.id" class="space-y-1 p-3" :class="event.id > workspace.last_read_event_id ? 'bg-primary/5' : ''"><div class="flex flex-wrap items-center gap-2 text-sm"><strong>{{ event.actor || t('Guest') }}</strong><span class="text-muted-foreground">{{ t(event.event) }}</span><span class="ms-auto text-xs text-muted-foreground">{{ new Date(event.created_at).toLocaleString(locale) }}</span></div><p v-if="event.body" class="whitespace-pre-wrap break-words text-sm">{{ event.body }}</p></div>
            </div>
            <p class="text-xs text-muted-foreground">{{ t('Showing the latest 100 workspace events.') }}</p>
        </section>
        <WorkspaceFileCommentsDialog v-model:open="discussionOpen" :workspace="workspace.id" :file="discussionFile" @posted="refresh" />
        <SaveSharedFileDialog v-model:open="saveOpen" :workspace="workspace.id" :file="saveTarget" @saved="refresh"/>
        <WorkspaceFolderAccessDialog v-if="workspace.role === 'owner' && directory.id !== workspace.root_id" v-model:open="accessOpen" :workspace="workspace.id" :folder="directory" :members="members" @saved="refresh" />
        <WorkspaceSettingsDialog v-model:open="settingsOpen" :editing="workspace" :connections="connections" @saved="refresh" />
        <Dialog :open="dialog !== null" @update:open="value => !value && !pending && (dialog=null)">
            <DialogContent class="sm:max-w-md"><DialogTitle>{{ title }}</DialogTitle><DialogDescription>{{ workspace.name }}</DialogDescription>
                <form class="space-y-3" @submit.prevent="saveDialog">
                    <template v-if="dialog === 'folder' || dialog === 'rename-folder' || dialog === 'edit'"><label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="name" required :maxlength="dialog === 'edit' ? 255 : 128" /></label></template>
                    <template v-if="dialog === 'edit'"><label class="grid gap-1 text-sm">{{ t('Description') }}<textarea v-model="description" maxlength="2000" class="min-h-20 rounded-md border bg-background p-2" /></label><label class="grid gap-1 text-sm">{{ t('Move to folder') }}<select v-model="destination" class="h-9 rounded-md border bg-background px-2"><option :value="directory.id">{{ directory.name }}</option><option v-if="directory.parent_id !== null" :value="directory.parent_id">{{ t('Parent folder') }}</option><option v-if="workspace.root_id !== directory.id && workspace.root_id !== directory.parent_id" :value="workspace.root_id">{{ t('Workspace folder') }}</option><option v-for="folder in folders.data.filter(canEditFolder)" :key="folder.id" :value="folder.id">{{ folder.name }}</option></select></label></template>
                    <template v-if="dialog === 'member'"><label class="grid gap-1 text-sm">{{ t('Recipient email') }}<Input v-model="email" type="email" required :readonly="!!member" /></label><label class="grid gap-1 text-sm">{{ t('Role') }}<select v-model="role" class="h-9 rounded-md border bg-background px-2"><option v-for="item in inviteRoles" :key="item" :value="item">{{ t(item) }}</option></select></label><p class="text-xs text-muted-foreground">{{ t(member ? 'Role changes take effect immediately for existing members.' : 'The recipient must accept the invitation before gaining access. Invitations expire after seven days.') }}</p></template>
                    <div v-if="dialog === 'move-folder'" class="space-y-2">
                        <p class="text-sm">{{ selectedFolder?.name }} — {{ t('Move to folder') }}</p>
                        <p v-if="destinationBusy" role="status" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
                        <template v-if="destinationPage">
                            <div class="flex items-center gap-2"><Button v-if="destinationPage.directory.parent_id !== null" type="button" size="sm" variant="outline" @click="loadDestinations(destinationPage.directory.parent_id)"><ArrowLeft class="size-4" />{{ t('Parent folder') }}</Button><span class="min-w-0 truncate text-sm font-medium">{{ destinationPage.directory.name }}</span></div>
                            <div class="max-h-48 overflow-auto rounded-md border">
                                <button v-for="folder in destinationPage.folders.data" :key="folder.id" type="button" class="flex w-full items-center gap-2 border-b p-2 text-start text-sm last:border-b-0 hover:bg-muted" @click="loadDestinations(folder.id)"><Folder class="size-4 shrink-0" /><span class="truncate">{{ folder.name }}</span></button>
                                <p v-if="!destinationPage.folders.data.length" class="p-3 text-sm text-muted-foreground">{{ t('No available files.') }}</p>
                            </div>
                            <div v-if="destinationPage.folders.last_page > 1" class="flex items-center gap-2">
                                <Button type="button" size="sm" variant="outline" :disabled="destinationPage.folders.current_page <= 1" @click="loadDestinations(destinationPage.directory.id,destinationPage.folders.current_page-1)">{{ t('Previous') }}</Button>
                                <span class="text-sm">{{ destinationPage.folders.current_page }}/{{ destinationPage.folders.last_page }}</span>
                                <Button type="button" size="sm" variant="outline" :disabled="destinationPage.folders.current_page >= destinationPage.folders.last_page" @click="loadDestinations(destinationPage.directory.id,destinationPage.folders.current_page+1)">{{ t('Next') }}</Button>
                            </div>
                        </template>
                    </div>
                    <p v-if="dialog === 'trash-folder'" class="text-sm">{{ selectedFolder?.name }} — {{ t('The owner can restore the folder and its files from Trash.') }}</p>
                    <p v-if="dialog === 'trash'" class="text-sm">{{ selected?.name }} — {{ t('The owner can restore the file from Trash.') }}</p>
                    <p v-if="dialog === 'remove'" class="text-sm">{{ member?.name }} — {{ t('This member will lose future workspace access.') }}</p>
                    <p v-if="dialog === 'archive'" class="text-sm">{{ t('Archiving revokes workspace access but does not delete the original files or folder.') }}</p>
                    <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                    <DialogFooter><Button type="button" variant="outline" :disabled="pending" @click="dialog=null">{{ t('Cancel') }}</Button><Button type="submit" :disabled="pending || (dialog === 'move-folder' && (destinationBusy || destination === null))">{{ dialog === 'move-folder' ? t('Move folder') : t('Save') }}</Button></DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>

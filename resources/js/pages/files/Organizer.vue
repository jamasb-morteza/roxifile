<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Star, Folder, Pin, Clock, FolderOpen, File as FileIcon, Plus, Pencil, X, Trash2 } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useLocalization } from '@/composables/useLocalization';
import { usePersonalOrganization } from '@/composables/usePersonalOrganization';
import type { Organization, Collection, OrganizationCommand, PinnedFolder } from '@/lib/personalOrganization';
import { index as filesIndex } from '@/routes/files';
import { index as organizerIndex } from '@/routes/file-organizer';

type Row={id:number;uuid:string;name:string;size:number;path:string};
type Page<T>={data:T[];current_page:number;last_page:number;total:number;prev_page_url:string|null;next_page_url:string|null};
const props=defineProps<{organization:Organization;view:'favorites'|'recent'|'collection';collection:Collection|null;folders:Page<PinnedFolder>|[];files:Page<Row>}>();
const {t}=useLocalization();
const {busy,submit,account}=usePersonalOrganization();
const dialog=ref<'create'|'rename'|null>(null);
const name=ref('');
const error=ref('');
const selected=ref<number[]>([]);
const folders=computed(()=>Array.isArray(props.folders)?[]:props.folders.data);
const heading=computed(()=>props.view==='collection'?props.collection?.name??t('Collections'):props.view==='recent'?t('Recent files'):t('Favorites'));
const allSelected=computed(()=>props.files.data.length>0&&props.files.data.every(row=>selected.value.includes(row.id)));
watch([()=>props.view,()=>props.collection?.id,()=>props.files.current_page,account],()=>{selected.value=[];dialog.value=null;error.value='';},{flush:'sync'});
watch(()=>props.files.data,rows=>{selected.value=selected.value.filter(id=>rows.some(row=>row.id===id));});
function formatSize(bytes:number):string{return bytes<1024?bytes+' B':bytes<1024**2?(bytes/1024).toFixed(1)+' KiB':(bytes/1024**2).toFixed(1)+' MiB';}
async function change(command:OrganizationCommand,after?:()=>void):Promise<void>{
    if(busy.value)return;
    error.value='';
    const owner=account.value;
    const ok=await submit(command);
    if(account.value!==owner)return;
    if(!ok){error.value=t('Could not update personal organization. Refresh and try again.');return;}
    dialog.value=null;selected.value=[];
    if(after)after();else router.reload();
}
function editName(mode:'create'|'rename'):void{
    if(busy.value)return;
    name.value=mode==='rename'?props.collection?.name??'':'';
    dialog.value=mode;error.value='';
}
function saveName():void{
    if(!name.value.trim()||busy.value)return;
    if(dialog.value==='create')void change({operation:'create_collection',name:name.value.trim()});
    else if(props.collection)void change({operation:'rename_collection',collection_id:props.collection.id,name:name.value.trim()});
}
function deleteCollection():void{
    if(props.collection&&window.confirm(t('Delete this collection? Original files will remain.')))void change({operation:'delete_collection',collection_id:props.collection.id},()=>router.get(organizerIndex.url()));
}
function clearRecent():void{
    if(window.confirm(t('Clear recent file history?')))void change({operation:'clear_recent'});
}
function removeFiles(ids:number[]):void{
    if(!ids.length)return;
    if(props.view==='collection'&&props.collection)void change({operation:'remove_files',collection_id:props.collection.id,file_ids:ids});
    else if(props.view==='favorites')void change({operation:'star_files',file_ids:ids,enabled:false});
}
</script>
<template>
    <Head :title="heading" />
    <div class="space-y-4 p-4 md:p-6">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2"><SidebarTrigger/><Heading variant="small" :title="heading" :description="t('Personal organization')"/></div>
            <Button size="sm" variant="outline" @click="editName('create')" :disabled="busy"><Plus class="size-4"/>{{ t('New collection') }}</Button>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <Button size="sm" :variant="view==='favorites'?'secondary':'outline'" as-child><Link :href="organizerIndex({query:{view:'favorites'}})"><Star class="size-4"/>{{ t('Favorites') }}</Link></Button>
            <Button size="sm" :variant="view==='recent'?'secondary':'outline'" as-child><Link :href="organizerIndex({query:{view:'recent'}})"><Clock class="size-4"/>{{ t('Recent files') }}</Link></Button>
            <Link v-for="item in organization.collections" :key="item.id" class="hover:bg-muted max-w-48 truncate rounded-md border px-3 py-1.5 text-sm" :class="collection?.id===item.id?'bg-muted font-medium':''" :href="organizerIndex({query:{view:'collection',collection_id:item.id}})">{{ item.name }}</Link>
        </div>
        <div v-if="collection" class="flex flex-wrap items-center gap-2">
            <Button size="sm" variant="outline" :disabled="busy" @click="editName('rename')"><Pencil class="size-4"/>{{ t('Rename') }}</Button>
            <Button size="sm" variant="outline" :disabled="busy" @click="deleteCollection"><Trash2 class="size-4"/>{{ t('Delete collection') }}</Button>
        </div>
        <Button v-if="view==='recent'&&files.total" size="sm" variant="outline" :disabled="busy" @click="clearRecent">{{ t('Clear recent history') }}</Button>
        <p v-if="error&&!dialog" role="alert" class="text-destructive text-sm">{{ error }}</p>
        <section v-if="view==='favorites'&&folders.length" class="space-y-2">
            <h2 class="text-sm font-medium">{{ t('Starred folders') }}</h2>
            <div class="rounded-md border divide-y">
                <div v-for="folder in folders" :key="folder.id" class="flex min-w-0 items-center gap-2 p-2">
                    <Folder class="size-4 shrink-0 text-amber-500"/>
                    <Link class="min-w-0 flex-1 truncate text-sm hover:underline" :href="filesIndex({query:{directory_id:folder.id}})" :title="folder.path">{{ folder.name }} <span class="text-muted-foreground text-xs">{{ folder.path }}</span></Link>
                    <Button size="icon" variant="ghost" :disabled="busy" :aria-label="t('Remove from favorites')" :title="t('Remove from favorites')" @click="change({operation:'star_directory',directory_id:folder.id,enabled:false})"><Star class="size-4 fill-current"/></Button>
                    <Button size="icon" variant="ghost" :disabled="busy" :aria-label="t('Pin folder')" :aria-pressed="organization.pins.some(p=>p.id===folder.id)" @click="change({operation:'pin_directory',directory_id:folder.id,enabled:!organization.pins.some(p=>p.id===folder.id)})"><Pin class="size-4" :class="organization.pins.some(p=>p.id===folder.id)?'fill-current':''"/></Button>
                </div>
            </div>
            <div v-if="!Array.isArray(props.folders)&&props.folders.last_page>1" class="flex gap-2 text-sm"><Link v-if="props.folders.prev_page_url" :href="props.folders.prev_page_url">{{ t('Previous') }}</Link><span>{{ props.folders.current_page }} / {{ props.folders.last_page }}</span><Link v-if="props.folders.next_page_url" :href="props.folders.next_page_url">{{ t('Next') }}</Link></div>
        </section>
        <section v-if="view==='favorites'&&organization.pins.length" class="space-y-2">
            <h2 class="text-sm font-medium">{{ t('Pinned locations') }}</h2>
            <div class="rounded-md border divide-y">
                <div v-for="folder in organization.pins" :key="folder.id" class="flex items-center gap-2 p-2">
                    <FolderOpen class="size-4 shrink-0"/>
                    <Link class="min-w-0 flex-1 truncate text-sm hover:underline" :href="filesIndex({query:{directory_id:folder.id}})" :title="folder.path">{{ folder.path }}</Link>
                    <Button size="icon" variant="ghost" :disabled="busy" :aria-label="t('Unpin folder')" :title="t('Unpin folder')" @click="change({operation:'pin_directory',directory_id:folder.id,enabled:false})"><X class="size-4"/></Button>
                </div>
            </div>
        </section>
        <section class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-medium">{{ t('Files') }} ({{ files.total }})</h2>
                <Button v-if="view!=='recent'&&selected.length" size="sm" variant="outline" :disabled="busy" @click="removeFiles([...selected])">{{ view==='collection'?t('Remove from collection'):t('Remove from favorites') }} ({{ selected.length }})</Button>
            </div>
            <label v-if="view!=='recent'&&files.data.length" class="flex items-center gap-2 text-xs"><input type="checkbox" :checked="allSelected" @change="selected=($event.target as HTMLInputElement).checked?files.data.map(row=>row.id):[]" />{{ t('Select all files on this page') }}</label>
            <div v-if="files.data.length" class="rounded-md border divide-y">
                <div v-for="file in files.data" :key="file.id" class="flex min-w-0 items-center gap-2 p-2">
                    <input v-if="view!=='recent'" v-model="selected" type="checkbox" :value="file.id" :aria-label="t('Select')+' '+file.name" />
                    <FileIcon class="size-4 shrink-0 text-muted-foreground"/>
                    <Link class="min-w-0 flex-1" :href="filesIndex({query:{file:file.uuid}})"><div class="truncate text-sm font-medium hover:underline">{{ file.name }}</div><div class="text-muted-foreground truncate text-xs">{{ file.path }} · {{ formatSize(file.size) }}</div></Link>
                    <Button v-if="view==='recent'" size="icon" variant="ghost" :disabled="busy" :aria-label="t('Add to favorites')" :aria-pressed="organization.starred_file_ids.includes(file.id)" @click="change({operation:'star_files',file_ids:[file.id],enabled:!organization.starred_file_ids.includes(file.id)})"><Star class="size-4" :class="organization.starred_file_ids.includes(file.id)?'fill-current':''"/></Button>
                    <Button v-else size="icon" variant="ghost" :disabled="busy" :aria-label="view==='collection'?t('Remove from collection'):t('Remove from favorites')" @click="removeFiles([file.id])"><X class="size-4"/></Button>
                </div>
            </div>
            <p v-else class="text-muted-foreground rounded-md border border-dashed p-6 text-sm">{{ t('No files in this view.') }}</p>
            <div v-if="files.last_page>1" class="flex items-center gap-3 text-sm"><Link v-if="files.prev_page_url" :href="files.prev_page_url">{{ t('Previous') }}</Link><span>{{ files.current_page }} / {{ files.last_page }}</span><Link v-if="files.next_page_url" :href="files.next_page_url">{{ t('Next') }}</Link></div>
        </section>
        <Dialog :open="dialog!==null" @update:open="value=>{if(!value&&!busy)dialog=null;}">
            <DialogContent><DialogTitle>{{ dialog==='create'?t('New collection'):t('Rename collection') }}</DialogTitle><DialogDescription>{{ t('Collections reference existing files without copying their contents.') }}</DialogDescription>
                <Input v-model="name" maxlength="100" :aria-label="t('Collection name')" :placeholder="t('Collection name')" @keydown.enter.prevent="saveName"/>
                <p v-if="error" role="alert" class="text-destructive text-sm">{{ error }}</p>
                <DialogFooter><Button variant="outline" :disabled="busy" @click="dialog=null">{{ t('Cancel') }}</Button><Button :disabled="busy||!name.trim()" @click="saveName">{{ t('Save') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

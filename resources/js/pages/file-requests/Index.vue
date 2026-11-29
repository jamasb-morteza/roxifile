<script setup lang="ts">
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import { Copy, ExternalLink, FileUp, Folder, History, Lock, Pencil, Plus, ShieldOff } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import { workspaceRequest, type WorkspacePage } from '@/lib/workspaces';
import { localDateTime } from '@/lib/fileShares';
import { fileRequestStatus, type FileRequestLink, type FileRequestSubmission, type RequestConnection } from '@/lib/fileRequests';
import * as routes from '@/routes/file-requests';
import { index as filesIndex } from '@/routes/files';

const props = defineProps<{requests:WorkspacePage<FileRequestLink>;directories:{id:number;path:string}[];connections:RequestConnection[];max_file_mib:number}>();
const { t, locale } = useLocalization();
const page = usePage();
const open = ref(false);
const editing = ref<FileRequestLink|null>(null);
const result = ref<FileRequestLink|null>(null);
const revoking = ref<FileRequestLink|null>(null);
const activity = ref<FileRequestLink|null>(null);
const submissions = ref<WorkspacePage<FileRequestSubmission>|null>(null);
const pending = ref(false);
const loading = ref(false);
const error = ref('');
const activityError = ref('');
const name = ref('');
const description = ref('');
const directory = ref<number|null>(null);
const connection = ref<number|null>(null);
const expiry = ref('');
const maxFiles = ref(20);
const maxFile = ref(20);
const maxTotal = ref(400);
const password = ref('');
const clearPassword = ref(false);
let generation = 0;
const source = computed(() => props.connections.find(item => item.id === connection.value));
const maxSize = computed(() => Math.min(props.max_file_mib, source.value?.method === 'bot' ? 20 : props.max_file_mib));
usePoll(20000, {only:['requests']});
onMounted(() => {
    const id = Number(new URLSearchParams(page.url.split('?')[1] ?? '').get('directory_id'));
    if (props.directories.some(item => item.id === id)) begin(null, id);
});
function begin(item:FileRequestLink|null = null, initial:number|null = null):void {
    editing.value = item; result.value = null; error.value = ''; name.value = item?.name ?? ''; description.value = item?.description ?? '';
    directory.value = item?.directory_id ?? initial; connection.value = item?.connection_id ?? props.connections[0]?.id ?? null;
    expiry.value = localDateTime(item ? new Date(Math.max(Date.parse(item.expires_at),Date.now()+60000)) : new Date(Date.now()+7*86400000));
    maxFiles.value = item?.max_files ?? 20; maxFile.value = item?.max_file_mib ?? Math.min(20,maxSize.value); maxTotal.value = item?.max_total_mib ?? 400;
    password.value = ''; clearPassword.value = false;
    if (initial && !item) name.value = props.directories.find(folder => folder.id === initial)?.path.split('/').pop()?.slice(0,100) ?? '';
    open.value = true;
}
function refresh():void { router.reload({only:['requests','directories','connections']}); }
async function save():Promise<void> {
    if (pending.value || directory.value === null || connection.value === null) return;
    pending.value = true; error.value = '';
    try {
        const data = {name:name.value,description:description.value||null,expires_at:new Date(expiry.value).toISOString(),max_files:Number(maxFiles.value),max_file_mib:Number(maxFile.value),max_total_mib:Number(maxTotal.value),password:password.value||null,clear_password:clearPassword.value};
        const body = editing.value
            ? await workspaceRequest<{request:FileRequestLink}>(routes.update.url(editing.value.id),'PUT',data)
            : await workspaceRequest<{request:FileRequestLink}>(routes.store.url(),'POST',{...data,directory_id:directory.value,connection_id:connection.value});
        result.value = body.request; password.value = ''; refresh();
    } catch(reason) { error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { pending.value = false; }
}
async function copy(item:FileRequestLink):Promise<void> {
    if (!item.url) return;
    try { await navigator.clipboard.writeText(item.url); toast.success(t('Link copied')); }
    catch { toast.error(t('Select and copy the link manually.')); }
}
async function revoke():Promise<void> {
    if (!revoking.value || pending.value) return;
    pending.value = true; error.value = '';
    try { await workspaceRequest(routes.revoke.url(revoking.value.id),'DELETE'); revoking.value = null; refresh(); }
    catch(reason) { error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { pending.value = false; }
}
async function showSubmissions(item:FileRequestLink, next=1):Promise<void> {
    const current = ++generation; activity.value = item; submissions.value = null; loading.value = true; activityError.value = '';
    try {
        const body = await workspaceRequest<{submissions:WorkspacePage<FileRequestSubmission>}>(routes.submissions.url(item.id,{query:{page:next}}));
        if (current === generation) submissions.value = body.submissions;
    } catch(reason) { if (current === generation) activityError.value = reason instanceof Error ? reason.message : t('Could not load activity.'); }
    finally { if (current === generation) loading.value = false; }
}
function changePage(next:number):void { router.get(routes.index.url(),{page:next},{preserveScroll:true}); }
function formatBytes(bytes:number):string { return (bytes/1048576).toLocaleString(locale.value,{maximumFractionDigits:2}) + ' MiB'; }
</script>
<template>
    <Head :title="t('File requests')" />
    <div class="space-y-4 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 class="flex items-center gap-2 text-xl font-semibold"><FileUp class="size-5 text-primary" />{{ t('File requests') }}</h1><p class="text-sm text-muted-foreground">{{ t('Collect files without giving recipients access to your storage.') }}</p></div>
            <Button @click="begin()"><Plus class="size-4" />{{ t('New file request') }}</Button>
        </header>
        <div class="divide-y rounded-xl border bg-card">
            <div v-for="item in requests.data" :key="item.id" class="space-y-2 p-4">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><FileUp class="size-5" /></div>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2"><strong class="truncate text-sm">{{ item.name }}</strong><Badge variant="outline">{{ t(fileRequestStatus(item)) }}</Badge><Lock v-if="item.password_protected" class="size-3.5 text-muted-foreground" /></div>
                        <p class="text-xs text-muted-foreground">{{ directories.find(dir=>dir.id===item.directory_id)?.path ?? t('Unavailable reference') }} · {{ new Date(item.expires_at).toLocaleString(locale) }}</p>
                        <p class="text-xs text-muted-foreground">{{ item.submission_count }} / {{ item.max_files }} {{ t('Submissions') }} · {{ formatBytes(item.submitted_bytes) }} / {{ item.max_total_mib }} MiB</p>
                    </div>
                    <div class="flex items-center gap-1">
                        <Button v-if="item.url" size="icon" variant="ghost" as-child><a :href="item.url" target="_blank" rel="noopener noreferrer" :aria-label="t('Open file request')"><ExternalLink class="size-4" /></a></Button>
                        <Button v-if="item.url" size="icon" variant="ghost" :aria-label="t('Copy link')" @click="copy(item)"><Copy class="size-4" /></Button>
                        <Button size="icon" variant="ghost" :aria-label="t('Submissions')" @click="showSubmissions(item)"><History class="size-4" /></Button>
                        <Button v-if="!item.revoked_at" size="icon" variant="ghost" :aria-label="t('Edit file request')" @click="begin(item)"><Pencil class="size-4" /></Button>
                        <Button v-if="!item.revoked_at" size="icon" variant="ghost" class="text-destructive" :aria-label="t('Revoke file request')" @click="revoking=item;error=''"><ShieldOff class="size-4" /></Button>
                    </div>
                </div>
                <progress class="h-1.5 w-full accent-primary" :value="Math.min(100,item.submission_count/item.max_files*100)" max="100" :aria-label="t('Submissions')" />
            </div>
            <p v-if="!requests.data.length" class="p-8 text-center text-sm text-muted-foreground">{{ t('No file requests yet.') }}</p>
        </div>
        <div v-if="requests.last_page>1" class="flex justify-between items-center"><Button variant="outline" :disabled="requests.current_page<=1" @click="changePage(requests.current_page-1)">{{ t('Previous') }}</Button><span>{{ requests.current_page }}/{{ requests.last_page }}</span><Button variant="outline" :disabled="requests.current_page>=requests.last_page" @click="changePage(requests.current_page+1)">{{ t('Next') }}</Button></div>
        <Dialog :open="open" @update:open="value=>!pending&&(open=value)">
            <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
                <DialogTitle>{{ editing?t('Edit file request'):t('New file request') }}</DialogTitle>
                <DialogDescription>{{ t('Recipients can submit files but cannot browse or download your storage.') }}</DialogDescription>
                <div v-if="result" class="space-y-3">
                    <p class="text-sm font-medium">{{ t('File request saved') }}</p>
                    <div class="flex gap-2"><Input :model-value="result.url??''" readonly dir="ltr" /><Button variant="outline" size="icon" :aria-label="t('Copy link')" @click="copy(result)"><Copy class="size-4" /></Button></div>
                    <a v-if="result.url" :href="'https://t.me/share/url?url='+encodeURIComponent(result.url)" target="_blank" rel="noopener noreferrer" class="text-sm text-primary">{{ t('Send via Telegram') }}</a>
                    <DialogFooter><Button @click="open=false">{{ t('Done') }}</Button></DialogFooter>
                </div>
                <form v-else class="space-y-3" @submit.prevent="save">
                    <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="name" maxlength="100" required /></label>
                    <label class="grid gap-1 text-sm">{{ t('Description') }}<textarea v-model="description" maxlength="500" class="min-h-16 rounded-md border bg-background p-2" /></label>
                    <label v-if="!editing" class="grid gap-1 text-sm">{{ t('Destination folder') }}<select v-model="directory" required class="h-9 rounded-md border bg-background px-2"><option :value="null" disabled>{{ t('Select folder') }}</option><option v-for="dir in directories" :key="dir.id" :value="dir.id">{{ dir.path }}</option></select></label>
                    <label v-if="!editing" class="grid gap-1 text-sm">{{ t('Upload storage source') }}<select v-model="connection" required class="h-9 rounded-md border bg-background px-2" @change="maxFile=Math.min(maxFile,maxSize)"><option :value="null" disabled>{{ t('Select a storage source') }}</option><option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
                    <p v-if="!connections.length" class="text-xs text-muted-foreground">{{ t('A connected, unencrypted storage source is required.') }}</p>
                    <label class="grid gap-1 text-sm">{{ t('Expires at') }}<Input v-model="expiry" required type="datetime-local" /></label>
                    <div class="grid gap-2 sm:grid-cols-3">
                        <label class="grid gap-1 text-sm">{{ t('Maximum files') }}<input v-model.number="maxFiles" required type="number" min="1" max="1000" class="h-9 w-full rounded-md border bg-background px-2" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Max file (MiB)') }}<input v-model.number="maxFile" required type="number" min="1" :max="maxSize" class="h-9 w-full rounded-md border bg-background px-2" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Total (MiB)') }}<input v-model.number="maxTotal" required type="number" :min="maxFile" max="102400" class="h-9 w-full rounded-md border bg-background px-2" /></label>
                    </div>
                    <label class="grid gap-1 text-sm">{{ t('Password') }}<Input v-model="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" :disabled="clearPassword" :placeholder="editing?.password_protected?t('Keep existing password'):t('Optional password')" /></label>
                    <label v-if="editing?.password_protected" class="flex gap-2 text-sm"><input v-model="clearPassword" type="checkbox" @change="password=''" />{{ t('Remove password') }}</label>
                    <p class="rounded-md border bg-muted/30 p-2 text-xs text-muted-foreground">{{ t('Each accepted submission uses the owner’s quota and consumes request limits, including failed uploads. Only unencrypted storage is supported.') }}</p>
                    <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                    <DialogFooter><Button type="button" variant="outline" :disabled="pending" @click="open=false">{{ t('Cancel') }}</Button><Button type="submit" :disabled="pending||!name.trim()||directory===null||!source">{{ t('Save') }}</Button></DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog :open="revoking!==null" @update:open="value=>!value&&!pending&&(revoking=null)">
            <DialogContent><DialogTitle>{{ t('Revoke file request') }}</DialogTitle><DialogDescription>{{ t('Future submissions stop. Already accepted files remain in the destination folder.') }}</DialogDescription><p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p><DialogFooter><Button variant="outline" :disabled="pending" @click="revoking=null">{{ t('Cancel') }}</Button><Button variant="destructive" :disabled="pending" @click="revoke">{{ t('Revoke file request') }}</Button></DialogFooter></DialogContent>
        </Dialog>
        <Dialog :open="activity!==null" @update:open="value=>{if(!value){activity=null;generation++;}}">
            <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-xl"><DialogTitle>{{ t('Submissions') }}</DialogTitle><DialogDescription>{{ activity?.name }}</DialogDescription>
                <p v-if="loading" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p><p v-if="activityError" class="text-sm text-destructive">{{ activityError }}</p>
                <div v-if="submissions" class="divide-y">
                    <div v-for="item in submissions.data" :key="item.id" class="space-y-1 py-3">
                        <div class="flex items-center gap-2"><strong class="min-w-0 flex-1 break-all text-sm">{{ item.filename }}</strong><Badge variant="outline">{{ item.status??'unavailable' }}</Badge></div>
                        <p class="text-xs text-muted-foreground">{{ item.sender_name||t('Guest') }} · {{ formatBytes(item.size) }} · {{ new Date(item.created_at).toLocaleString(locale) }}</p>
                        <progress v-if="item.progress!==null" class="h-1.5 w-full accent-primary" :value="item.progress" max="100" :aria-label="item.filename" />
                        <Button v-if="item.file_id&&!item.deleted_at" as-child size="sm" variant="ghost"><Link :href="filesIndex.url({query:{directory_id:item.directory_id??undefined,file:item.file_id}})"><Folder class="size-4" />{{ t('File Manager') }}</Link></Button>
                    </div>
                    <p v-if="!submissions.data.length" class="text-sm text-muted-foreground">{{ t('No submissions yet.') }}</p>
                    <div v-if="submissions.last_page>1" class="flex items-center justify-between pt-2"><Button size="sm" variant="outline" :disabled="submissions.current_page<=1" @click="activity&&showSubmissions(activity,submissions.current_page-1)">{{ t('Previous') }}</Button><span>{{ submissions.current_page }}/{{ submissions.last_page }}</span><Button size="sm" variant="outline" :disabled="submissions.current_page>=submissions.last_page" @click="activity&&showSubmissions(activity,submissions.current_page+1)">{{ t('Next') }}</Button></div>
                </div>
                <DialogFooter><Button v-if="activity" variant="outline" :disabled="loading" @click="showSubmissions(activity,submissions?.current_page??1)">{{ t('Refresh') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

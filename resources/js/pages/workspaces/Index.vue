<script setup lang="ts">
import { Head, Link, router, usePage, usePoll } from '@inertiajs/vue3';
import { Archive, Bell, FolderOpen, Mail, Plus, Users } from '@lucide/vue';
import { onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import WorkspaceSettingsDialog from '@/components/WorkspaceSettingsDialog.vue';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/workspaces';
import { respond as respondInvitation } from '@/routes/workspaces/invitations';
import { workspaceRequest, type Workspace, type WorkspaceConnection, type WorkspacePage, type ReceivedWorkspaceInvitation } from '@/lib/workspaces';

const props = defineProps<{ workspaces: WorkspacePage<Workspace>; connections: WorkspaceConnection[]; invitations: ReceivedWorkspaceInvitation[] }>();
const { t, locale } = useLocalization();
const page = usePage();
usePoll(20000, {only:['workspaces','invitations']});
const createOpen = ref(false);
const selectedDirectory = ref<number|null>(null);
const archiveTarget = ref<Workspace|null>(null);
const busy = ref(false);
const error = ref('');
onMounted(() => {
    const id = Number(new URLSearchParams(page.url.split('?')[1] ?? '').get('directory_id'));
    if (Number.isSafeInteger(id) && id > 0) { selectedDirectory.value = id; createOpen.value = true; }
});
function created(id: number): void { router.get(routes.show.url(id)); }
function changePage(next: number): void { router.get(routes.index.url(), {page: next}, {preserveScroll: true}); }
async function respond(id:number, decision:'accept'|'decline'): Promise<void> {
    if (busy.value) return;
    busy.value = true; error.value = '';
    try {
        await workspaceRequest(respondInvitation.url(id), 'POST', {decision});
        router.reload({only:['workspaces','invitations']});
    } catch (reason) {
        error.value = reason instanceof Error ? reason.message : t('Could not save your change.');
        router.reload({only:['workspaces','invitations']});
    } finally { busy.value = false; }
}
async function archive(): Promise<void> {
    if (!archiveTarget.value || busy.value) return;
    busy.value = true; error.value = '';
    try { await workspaceRequest(routes.archive.url(archiveTarget.value.id), 'DELETE'); archiveTarget.value = null; router.reload(); }
    catch (reason) { error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { busy.value = false; }
}
</script>
<template>
    <Head :title="t('Workspaces')" />
    <div class="space-y-4 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h1 class="flex items-center gap-2 text-xl font-semibold"><Users class="size-5 text-primary" />{{ t('Workspaces') }}</h1><p class="text-sm text-muted-foreground">{{ t('Shared folders, members and collaboration in one place.') }}</p></div>
            <Button @click="selectedDirectory = null; createOpen = true"><Plus class="size-4" />{{ t('New workspace') }}</Button>
        </header>
        <p v-if="error && !archiveTarget" role="alert" class="text-sm text-destructive">{{ error }}</p>
        <section v-if="invitations.length" class="space-y-2 rounded-xl border bg-card p-3" data-test="workspace-invitations">
            <h2 class="flex items-center gap-2 text-sm font-semibold"><Mail class="size-4" />{{ t('Workspace invitations') }} <Badge variant="secondary">{{ invitations.length }}</Badge></h2>
            <div v-for="invitation in invitations" :key="invitation.id" class="flex flex-wrap items-center gap-3 border-t pt-3">
                <div class="min-w-0 flex-1"><p class="break-words text-sm font-medium">{{ invitation.workspace_name }}</p><p class="text-xs text-muted-foreground">{{ invitation.owner_name }} · {{ t(invitation.role) }} · {{ t('Expires at') }} {{ new Date(invitation.expires_at).toLocaleDateString(locale) }}</p></div>
                <Button size="sm" :disabled="busy" @click="respond(invitation.id,'accept')">{{ t('Accept invitation') }}</Button>
                <Button size="sm" variant="outline" :disabled="busy" @click="respond(invitation.id,'decline')">{{ t('Decline invitation') }}</Button>
            </div>
            <p class="text-xs text-muted-foreground">{{ t('Accept to join the workspace with the displayed role.') }}</p>
        </section>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <div v-for="workspace in props.workspaces.data" :key="workspace.id" class="space-y-3 rounded-xl border bg-card p-4">
                <div class="flex items-start gap-3">
                    <div class="grid size-11 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><FolderOpen class="size-5" /></div>
                    <div class="min-w-0 flex-1"><h2 class="truncate font-semibold">{{ workspace.name }}</h2><p class="line-clamp-2 text-xs text-muted-foreground">{{ workspace.description }}</p></div>
                    <Badge variant="outline">{{ t(workspace.role) }}</Badge>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Badge v-if="workspace.unread" variant="secondary"><Bell class="size-3" />{{ workspace.unread }} {{ t('Unread activity') }}</Badge>
                    <span v-if="!workspace.available" class="text-xs text-destructive">{{ t('Workspace folder unavailable') }}</span>
                    <Button v-if="workspace.available" as-child size="sm" class="ms-auto"><Link :href="routes.show(workspace.id)">{{ t('Open workspace') }}</Link></Button>
                    <Button v-if="workspace.role === 'owner'" variant="ghost" size="icon" :title="t('Archive workspace')" :aria-label="t('Archive workspace')" @click="archiveTarget = workspace; error = ''"><Archive class="size-4" /></Button>
                </div>
            </div>
        </div>
        <div v-if="!props.workspaces.data.length" class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">{{ t('No workspaces yet. Create one or ask an owner to invite you.') }}</div>
        <div v-if="props.workspaces.last_page > 1" class="flex justify-between items-center">
            <Button variant="outline" :disabled="props.workspaces.current_page <= 1" @click="changePage(props.workspaces.current_page - 1)">{{ t('Previous') }}</Button><span>{{ props.workspaces.current_page }} / {{ props.workspaces.last_page }}</span><Button variant="outline" :disabled="props.workspaces.current_page >= props.workspaces.last_page" @click="changePage(props.workspaces.current_page + 1)">{{ t('Next') }}</Button>
        </div>
        <WorkspaceSettingsDialog v-model:open="createOpen" :connections="connections" :initial-directory="selectedDirectory" @saved="created" />
        <Dialog :open="archiveTarget !== null" @update:open="value => !value && !busy && (archiveTarget = null)">
            <DialogContent><DialogTitle>{{ t('Archive workspace') }}</DialogTitle><DialogDescription>{{ archiveTarget?.name }} — {{ t('Archiving revokes workspace access but does not delete the original files or folder.') }}</DialogDescription>
                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
                <DialogFooter><Button variant="outline" :disabled="busy" @click="archiveTarget = null">{{ t('Cancel') }}</Button><Button variant="destructive" :disabled="busy" @click="archive">{{ t('Archive workspace') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

<script setup lang="ts">
import { useEcho } from '@laravel/echo-vue';
import { Link } from '@inertiajs/vue3';
import { Bell, Check, RefreshCw } from '@lucide/vue';
import { onMounted, onBeforeUnmount, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { SidebarMenuButton } from '@/components/ui/sidebar';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/workspace-notifications';
import { index as workspacesIndex } from '@/routes/workspaces';
import { workspaceRequest } from '@/lib/workspaces';

const props = defineProps<{ userId: number }>();
const { t, locale } = useLocalization();
type Kind = 'invitation_created'|'invitation_accepted'|'invitation_declined'|'comment'|'file_comment_added'|'folder_created'|'folder_renamed'|'folder_moved'|'folder_trashed'|'file_updated'|'file_trashed'|'upload_requested';
type Notice = { id: string; kind: Kind; read: boolean; created_at: string };
type Snapshot = { notifications: Notice[]; unread: number; email_enabled: boolean };
const open = ref(false), busy = ref(false), failed = ref(false), saving = ref(false);
const notices = ref<Notice[]>([]), unread = ref(0), email = ref(false);
const mutationFailed = ref(false);
let timer: ReturnType<typeof setInterval> | undefined;
let controller: AbortController | undefined;
let alive = true;
let refreshPending = false;
async function refresh(): Promise<void> {
    if (!alive) return;
    if (busy.value || saving.value) { refreshPending = true; return; }
    busy.value = true;
    controller = new AbortController();
    try {
        const data = await workspaceRequest<Snapshot>(routes.index.url(), 'GET', undefined, controller.signal);
        if (!alive) return;
        notices.value = data.notifications; unread.value = data.unread; email.value = data.email_enabled; failed.value = false;
    } catch {
        if (alive) { failed.value = true; notices.value = []; unread.value = 0; }
    } finally {
        busy.value = false;
        if (refreshPending && alive) { refreshPending = false; void refresh(); }
    }
}
async function mutate(url:string, method:string, data?:object): Promise<void> {
    if (busy.value || saving.value) return;
    saving.value = true; mutationFailed.value = false;
    try { await workspaceRequest(url, method, data); }
    catch { mutationFailed.value = true; }
    finally { saving.value = false; }
    await refresh();
}
function changeEmail(event: Event): void {
    const input = event.target as HTMLInputElement;
    const requested = input.checked;
    input.checked = email.value;
    void mutate(routes.preferences.url(),'PUT',{email_enabled:requested});
}
function show(): void { open.value = true; void refresh(); }
useEcho('workspace-notifications.'+props.userId, '.workspace.notifications.changed', () => void refresh(), [], 'private');
onMounted(() => {
    void refresh();
    timer = setInterval(() => { if (!document.hidden) void refresh(); }, 60000);
});
onBeforeUnmount(() => { alive = false; controller?.abort(); clearInterval(timer); });
</script>

<template>
    <SidebarMenuButton :tooltip="t('Workspace notifications')" :aria-label="t('Workspace notifications')" @click="show">
        <Bell class="size-4" /><span>{{ t('Workspace notifications') }}</span>
        <span v-if="unread" class="ms-auto rounded-full bg-primary px-1.5 text-xs text-primary-foreground">{{ unread > 99 ? '99+' : unread }}</span>
    </SidebarMenuButton>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-md">
            <DialogTitle>{{ t('Workspace notifications') }}</DialogTitle>
            <DialogDescription>{{ t('Recent workspace activity. Open workspaces to view details you can access.') }}</DialogDescription>
            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" :disabled="busy || saving" @click="refresh"><RefreshCw class="size-3.5" />{{ t('Refresh') }}</Button>
                <Button size="sm" variant="outline" :disabled="busy || saving || !unread" @click="mutate(routes.readAll.url(),'POST')"><Check class="size-3.5" />{{ t('Mark all as read') }}</Button>
            </div>
            <p v-if="mutationFailed" role="alert" class="text-sm text-destructive">{{ t('Could not save your change.') }}</p>
            <p v-if="failed" role="alert" class="text-sm text-destructive">{{ t('Could not refresh notifications. Try again.') }}</p>
            <p v-if="busy" role="status" class="text-xs text-muted-foreground">{{ t('Loading…') }}</p>
            <p v-else-if="!notices.length && !failed" class="text-sm text-muted-foreground">{{ t('No workspace notifications yet.') }}</p>
            <div v-if="notices.length" class="divide-y rounded-lg border">
                <div v-for="notice in notices" :key="notice.id" class="flex items-center gap-2 p-2" :class="!notice.read && 'bg-primary/5'">
                    <div class="min-w-0 flex-1"><p class="text-sm">{{ t(notice.kind) }}</p><time class="text-xs text-muted-foreground">{{ new Date(notice.created_at).toLocaleString(locale) }}</time></div>
                    <Button v-if="!notice.read" size="icon" variant="ghost" :aria-label="t('Mark as read')" :disabled="busy || saving" @click="mutate(routes.read.url(notice.id),'POST')"><Check class="size-4" /></Button>
                </div>
            </div>
            <label class="flex gap-2 border-t pt-3 text-sm"><input type="checkbox" :checked="email" :disabled="busy || saving || failed" @change="changeEmail" />{{ t('Email me about workspace invitations') }}</label>
            <p class="text-xs text-muted-foreground">{{ t('Email notifications are optional and require configured mail delivery. File and comment contents are never included.') }}</p>
            <Button as-child variant="outline" @click="open=false"><Link :href="workspacesIndex()">{{ t('Open workspaces') }}</Link></Button>
        </DialogContent>
    </Dialog>
</template>

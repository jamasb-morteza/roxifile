<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Copy, ExternalLink, Folder, File, History, Lock, Pencil, Share2, ShieldOff } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import FileShareDialog from '@/components/FileShareDialog.vue';
import * as routes from '@/routes/shares';
import { index as filesIndex } from '@/routes/files';
import { shareStatus, type FileShare } from '@/lib/fileShares';

type Page = { data: FileShare[]; current_page: number; last_page: number; total: number };
const props = defineProps<{ owned: Page; received: Page }>();
const { t } = useLocalization();
const tab = ref<'owned' | 'received'>('owned');
const listing = computed(() => props[tab.value]);
const editing = ref<FileShare | null>(null);
const editOpen = ref(false);
const revoking = ref<FileShare | null>(null);
const revokeForm = useHttp({});
const activityShare = ref<FileShare | null>(null);
const activity = ref<{ id:number; event:'created'|'updated'|'revoked'|'preview'|'download'|'save_requested'; file_id:number|null; actor_id:number|null; created_at:string }[]>([]);
const loading = ref(false);
let generation = 0;
function refresh(): void { router.reload({ only: ['owned','received'] }); }
function edit(share: FileShare): void { editing.value = share; editOpen.value = true; }
async function copy(share: FileShare): Promise<void> {
    if (!share.url) return;
    try { await navigator.clipboard.writeText(share.url); toast.success(t('Link copied')); }
    catch { toast.error(t('Select and copy the link manually.')); }
}
function revoke(): void {
    if (!revoking.value) return;
    revokeForm.delete(routes.revoke.url(revoking.value.id), {
        onSuccess: () => { revoking.value = null; refresh(); toast.success(t('Share revoked')); },
        onNetworkError: () => { toast.error(t('Could not save your change.')); },
    });
}
async function showActivity(share: FileShare): Promise<void> {
    const current = ++generation;
    activityShare.value = share; activity.value = []; loading.value = true;
    try {
        const response = await fetch(routes.activity.url(share.id), { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!response.ok) throw new Error();
        const body = await response.json();
        if (current === generation) activity.value = body.events;
    } catch { if (current === generation) toast.error(t('Could not load activity.')); }
    finally { if (current === generation) loading.value = false; }
}
function changePage(page: number): void {
    router.get(routes.index.url(), { owned_page: tab.value === 'owned' ? page : props.owned.current_page, received_page: tab.value === 'received' ? page : props.received.current_page }, { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <div class="space-y-4">
        <Head :title="t('Sharing')" />
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div><h1 class="flex items-center gap-2 text-xl font-semibold"><Share2 class="size-5 text-primary" />{{ t('Sharing') }}</h1><p class="text-sm text-muted-foreground">{{ t('Manage access to your shared files and folders.') }}</p></div>
            <Button as-child variant="outline"><Link :href="filesIndex()">{{ t('File Manager') }}</Link></Button>
        </div>
        <div class="flex gap-2">
            <Button :variant="tab === 'owned' ? 'default' : 'outline'" @click="tab = 'owned'">{{ t('Shared by me') }} · {{ owned.total }}</Button>
            <Button :variant="tab === 'received' ? 'default' : 'outline'" @click="tab = 'received'">{{ t('Shared with me') }} · {{ received.total }}</Button>
        </div>
        <div class="divide-y rounded-xl border bg-card">
            <div v-for="share in listing.data" :key="share.id" class="flex flex-wrap items-center gap-3 p-4">
                <div class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><Folder v-if="share.kind === 'folder'" class="size-5" /><File v-else class="size-5" /></div>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2"><strong class="truncate text-sm">{{ share.name }}</strong><Badge variant="outline">{{ t(shareStatus(share)) }}</Badge><Lock v-if="share.password_protected" class="size-3.5 text-muted-foreground" /></div>
                    <p class="text-xs text-muted-foreground">{{ share.audience === 'recipient' ? share.recipient_email || t('Specific RoxiFile user') : t('Anyone with the link') }} · {{ share.permission === 'viewer' ? t('Preview access') : t('Preview and download access') }}</p>
                    <p class="text-xs text-muted-foreground">{{ share.download_count }} / {{ share.download_limit ?? '∞' }} {{ t('Transfers') }} · {{ t('Remaining transfers') }}: {{ share.download_limit === null ? t('Unlimited') : Math.max(0, share.download_limit - share.download_count) }} · {{ share.expires_at ? new Date(share.expires_at).toLocaleString() : t('No expiration') }}</p>
                </div>
                <div class="flex items-center gap-1">
                    <Button v-if="share.url" variant="ghost" size="icon" as-child><a :href="share.url" target="_blank" rel="noopener noreferrer" :aria-label="t('Open share')"><ExternalLink class="size-4" /></a></Button>
                    <Button v-if="share.url" variant="ghost" size="icon" :aria-label="t('Copy link')" @click="copy(share)"><Copy class="size-4" /></Button>
                    <template v-if="tab === 'owned'">
                        <Button variant="ghost" size="icon" :aria-label="t('Activity')" @click="showActivity(share)"><History class="size-4" /></Button>
                        <Button v-if="!share.revoked_at" variant="ghost" size="icon" :aria-label="t('Edit share')" @click="edit(share)"><Pencil class="size-4" /></Button>
                        <Button v-if="!share.revoked_at" variant="ghost" size="icon" class="text-destructive" :aria-label="t('Revoke share')" @click="revoking = share"><ShieldOff class="size-4" /></Button>
                    </template>
                </div>
            </div>
            <p v-if="!listing.data.length" class="p-8 text-center text-sm text-muted-foreground">{{ t('No shares yet.') }}</p>
        </div>
        <div v-if="listing.last_page > 1" class="flex justify-between items-center text-sm">
            <Button variant="outline" :disabled="listing.current_page <= 1" @click="changePage(listing.current_page - 1)">{{ t('Previous') }}</Button><span>{{ listing.current_page }} / {{ listing.last_page }}</span><Button variant="outline" :disabled="listing.current_page >= listing.last_page" @click="changePage(listing.current_page + 1)">{{ t('Next') }}</Button>
        </div>
        <FileShareDialog v-model:open="editOpen" :editing="editing" @saved="refresh" />
        <Dialog :open="revoking !== null" @update:open="value => { if (!value && !revokeForm.processing) revoking = null; }">
            <DialogContent><DialogTitle>{{ t('Revoke share') }}</DialogTitle><DialogDescription>{{ revoking?.name }} — {{ t('Future access will stop. Previously downloaded copies cannot be recalled.') }}</DialogDescription>
                <DialogFooter><Button variant="outline" @click="revoking = null">{{ t('Cancel') }}</Button><Button variant="destructive" :disabled="revokeForm.processing" @click="revoke">{{ t('Revoke share') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
        <Dialog :open="activityShare !== null" @update:open="value => { if (!value) activityShare = null; }">
            <DialogContent class="max-h-[80dvh] overflow-y-auto"><DialogTitle>{{ t('Activity') }}</DialogTitle><DialogDescription>{{ activityShare?.name }}</DialogDescription>
                <p v-if="loading" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
                <div v-else class="divide-y"><div v-for="event in activity" :key="event.id" class="py-2 text-sm"><strong>{{ t(event.event) }}</strong><p class="text-xs text-muted-foreground">{{ new Date(event.created_at).toLocaleString() }} · {{ event.actor_id ? '#' + event.actor_id : t('Guest') }}<span v-if="event.file_id"> · File #{{ event.file_id }}</span></p></div></div>
            </DialogContent>
        </Dialog>
    </div>
</template>

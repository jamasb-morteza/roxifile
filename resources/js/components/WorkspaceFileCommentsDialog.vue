<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { MessageSquare, RefreshCw, Reply } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/workspaces/files/comments';
import { workspaceRequest, type WorkspaceCommentPage, type WorkspaceFile, type WorkspaceFileComment } from '@/lib/workspaces';

const props = defineProps<{ open: boolean; workspace: number; file: WorkspaceFile | null }>();
const emit = defineEmits<{ 'update:open': [value: boolean]; posted: [] }>();
const { t, locale } = useLocalization();
const comments = ref<WorkspaceFileComment[]>([]);
const nextBefore = ref<number | null>(null);
const replyTo = ref<WorkspaceFileComment | null>(null);
const body = ref('');
const error = ref('');
const loading = ref(false);
const posting = ref(false);
const unavailable = ref(false);
let request: AbortController | undefined;
let generation = 0;
function reset(): void {
    ++generation;
    request?.abort();
    comments.value = [];
    nextBefore.value = null;
    replyTo.value = null;
    body.value = '';
    error.value = '';
    loading.value = false;
    posting.value = false;
    unavailable.value = false;
}
async function load(older = false): Promise<void> {
    if (!props.open || !props.file || loading.value || posting.value || (older && nextBefore.value === null)) return;
    const current = generation;
    request = new AbortController();
    loading.value = true; error.value = '';
    try {
        const data = await workspaceRequest<WorkspaceCommentPage>(
            routes.index.url([props.workspace, props.file.id], { query: older ? { before: nextBefore.value! } : {} }),
            'GET', undefined, request.signal,
        );
        if (current !== generation) return;
        // Keep only one bounded page in memory; older replies include their parent text.
        comments.value = data.comments;
        nextBefore.value = data.next_before;
        replyTo.value = null;
        unavailable.value = false;
    } catch {
        if (current !== generation) return;
        comments.value = []; nextBefore.value = null; replyTo.value = null; unavailable.value = true;
        error.value = t('Could not load file discussion. Access may have changed.');
    } finally { if (current === generation) loading.value = false; }
}
async function post(): Promise<void> {
    if (!props.open || !props.file || unavailable.value || loading.value || posting.value || !body.value.trim()) return;
    const current = generation;
    posting.value = true; error.value = '';
    try {
        await workspaceRequest(routes.store.url([props.workspace, props.file.id]), 'POST', { body: body.value.trim(), parent_id: replyTo.value?.id ?? null });
        if (current !== generation) return;
        body.value = ''; replyTo.value = null;
        emit('posted');
        posting.value = false;
        await load();
    } catch {
        if (current !== generation) return;
        // Do not automatically replay a mutation with an ambiguous outcome.
        comments.value = []; nextBefore.value = null; replyTo.value = null; unavailable.value = true;
        error.value = t('Comment submission was not confirmed. Refresh the discussion before trying again.');
    } finally { if (current === generation) posting.value = false; }
}
watch(() => [props.open, props.workspace, props.file?.id], () => { reset(); if (props.open && props.file) void load(); }, { immediate: true });
onBeforeUnmount(reset);
</script>

<template>
    <Dialog :open="open" @update:open="value => !posting && emit('update:open', value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
            <DialogTitle class="flex items-center gap-2"><MessageSquare class="size-4" />{{ t('File discussion') }}</DialogTitle>
            <DialogDescription class="break-words" dir="auto">{{ file?.name }}</DialogDescription>
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs text-muted-foreground">{{ t('Newest comments first') }}</span>
                <Button size="sm" variant="outline" :disabled="loading || posting" @click="load()"><RefreshCw class="size-3.5" />{{ t('Refresh') }}</Button>
            </div>
            <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
            <p v-if="loading" role="status" class="text-sm text-muted-foreground">{{ t('Loading…') }}</p>
            <p v-else-if="!comments.length && !unavailable" class="text-sm text-muted-foreground">{{ t('No comments yet.') }}</p>
            <div v-if="comments.length" class="divide-y rounded-lg border">
                <article v-for="item in comments" :key="item.id" class="space-y-1.5 p-3">
                    <div class="flex flex-wrap gap-2 text-xs"><strong>{{ item.actor ?? t('Deleted account') }}</strong><time class="ms-auto text-muted-foreground">{{ new Date(item.created_at).toLocaleString(locale) }}</time></div>
                    <div v-if="item.parent_id !== null" class="border-s-2 ps-2 text-xs text-muted-foreground"><span>{{ t('Reply to comment') }} #{{ item.parent_id }}</span><p class="line-clamp-2 whitespace-pre-wrap break-words">{{ item.parent_body }}</p></div>
                    <p class="whitespace-pre-wrap break-words text-sm" dir="auto">{{ item.body }}</p>
                    <Button v-if="item.parent_id === null" size="sm" variant="ghost" :disabled="loading || posting || unavailable" @click="replyTo = item"><Reply class="size-3.5" />{{ t('Reply') }}</Button>
                </article>
            </div>
            <Button v-if="nextBefore !== null" size="sm" variant="outline" :disabled="loading || posting" @click="load(true)">{{ t('Older comments') }}</Button>
            <form class="space-y-2 border-t pt-3" @submit.prevent="post">
                <div v-if="replyTo" class="flex items-center gap-2 text-xs text-muted-foreground"><span class="min-w-0 flex-1 truncate">{{ t('Reply to comment') }} #{{ replyTo.id }}: {{ replyTo.body }}</span><Button variant="ghost" size="sm" @click="replyTo = null">{{ t('Cancel') }}</Button></div>
                <label class="grid gap-1 text-sm">{{ t('Write a comment…') }}<textarea v-model="body" maxlength="2000" rows="3" class="w-full rounded-md border bg-background p-2 text-sm" :disabled="posting || unavailable" /></label>
                <Button type="submit" size="sm" :disabled="loading || posting || unavailable || !body.trim()">{{ t('Post comment') }}</Button>
            </form>
        </DialogContent>
    </Dialog>
</template>

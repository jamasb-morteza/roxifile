<script setup lang="ts">
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/workspaces';
import { index as directoriesIndex } from '@/routes/directories';
import { workspaceRequest, type WorkspaceConnection, type Workspace } from '@/lib/workspaces';

const props = defineProps<{ open: boolean; connections: WorkspaceConnection[]; editing?: Pick<Workspace, 'id'|'name'|'description'|'connection_id'> | null; initialDirectory?: number | null }>();
const emit = defineEmits<{ 'update:open': [boolean]; saved: [number] }>();
const { t } = useLocalization();
const name = ref('');
const description = ref('');
const connection = ref<number|null>(null);
const directory = ref<number|null>(null);
const directories = ref<{id:number;path:string}[]>([]);
const pending = ref(false);
const loading = ref(false);
const error = ref('');
let generation = 0;
watch(() => props.open, async open => {
    const current = ++generation;
    if (!open) return;
    name.value = props.editing?.name ?? '';
    description.value = props.editing?.description ?? '';
    connection.value = props.editing?.connection_id ?? props.connections[0]?.id ?? null;
    directory.value = props.initialDirectory ?? null;
    error.value = '';
    directories.value = [];
    if (!props.editing) {
        loading.value = true;
        try {
            const data = await workspaceRequest<{directories:{id:number;path:string}[]}>(directoriesIndex.url());
            if (current === generation) {
                directories.value = data.directories;
                if (props.initialDirectory && !name.value) {
                    name.value = data.directories.find(item => item.id === props.initialDirectory)?.path.split('/').pop()?.slice(0,100) ?? '';
                }
            }
        } catch { if (current === generation) error.value = t('Could not load folders.'); }
        finally { if (current === generation) loading.value = false; }
    }
}, { immediate: true });
async function save(): Promise<void> {
    if (pending.value || connection.value === null) return;
    pending.value = true; error.value = '';
    try {
        const payload = { name: name.value, description: description.value || null, connection_id: connection.value };
        const id = props.editing
            ? (await workspaceRequest(routes.update.url(props.editing.id), 'PUT', payload), props.editing.id)
            : (await workspaceRequest<{id:number}>(routes.store.url(), 'POST', { ...payload, directory_id: directory.value })).id;
        emit('update:open', false); emit('saved', id);
    } catch (reason) { error.value = reason instanceof Error ? reason.message : t('Could not save your change.'); }
    finally { pending.value = false; }
}
</script>
<template>
    <Dialog :open="open" @update:open="value => !pending && emit('update:open', value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
            <DialogTitle>{{ editing ? t('Workspace settings') : t('New workspace') }}</DialogTitle>
            <DialogDescription>{{ t('Members collaborate in the selected folder using the owner’s storage quota.') }}</DialogDescription>
            <form class="space-y-3" @submit.prevent="save">
                <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="name" required maxlength="100" /></label>
                <label class="grid gap-1 text-sm">{{ t('Description') }}<textarea v-model="description" maxlength="500" class="min-h-20 rounded-md border bg-background p-2" /></label>
                <label v-if="!editing" class="grid gap-1 text-sm">{{ t('Workspace folder') }}
                    <select v-model="directory" :disabled="loading" class="h-9 rounded-md border bg-background px-2">
                        <option :value="null">{{ t('Create a new folder') }}</option>
                        <option v-for="item in directories" :key="item.id" :value="item.id">{{ item.path }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">{{ t('Upload storage source') }}
                    <select v-model="connection" required class="h-9 rounded-md border bg-background px-2">
                        <option :value="null" disabled>{{ t('Select a storage source') }}</option>
                        <option v-if="connection !== null && !connections.some(item => item.id === connection)" :value="connection" disabled>{{ t('Unavailable reference') }}</option>
                        <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }}</option>
                    </select>
                </label>
                <p v-if="!connections.length" class="text-sm text-muted-foreground">{{ t('A connected, unencrypted storage source is required.') }}</p>
                <p class="rounded-md border bg-muted/40 p-2 text-xs text-muted-foreground">{{ t('All eligible files in this folder and its subfolders are visible to workspace members. Encrypted files are excluded.') }}</p>
                <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
                <DialogFooter><Button type="button" variant="outline" :disabled="pending" @click="emit('update:open', false)">{{ t('Cancel') }}</Button><Button type="submit" :disabled="pending || loading || !name.trim() || connection === null || !connections.some(item => item.id === connection)">{{ t('Save') }}</Button></DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

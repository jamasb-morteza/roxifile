<script setup lang="ts">
import { computed, ref } from 'vue';
import { router, useHttp } from '@inertiajs/vue3';
import { Bookmark, FolderSearch, Plus, Pencil, Trash2, X } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import * as routes from '@/routes/saved-file-searches';
import { index as filesIndex } from '@/routes/files';
import FileConditionBuilder from '@/components/FileConditionBuilder.vue';
import { cloneFileConditionNodes, savedFileFilters, type FileConditionNode, type SavedFileFilters, type SavedFileView } from '@/lib/savedFileViews';

const props = defineProps<{
    views: SavedFileView[];
    active: SavedFileView | null;
    current: SavedFileFilters;
    canSaveCurrent: boolean;
    tags: { id: number; name: string; color?: string | null; aliases?: string[] }[];
    connections: { id: number; name: string; chat_title: string | null }[];
    directory: { id: number; name: string } | null;
}>();
const { t } = useLocalization();
const open = ref(false);
const target = ref<SavedFileView | null>(null);
const deleting = ref<SavedFileView | null>(null);
const filter = ref('');
const { conditions: initialConditions, ...initialFilters } = savedFileFilters({}, null);
const conditions = ref<FileConditionNode[]>(initialConditions);
const form = useHttp({ name: '', kind: 'smart_folder' as SavedFileView['kind'], filters: initialFilters });
form.transform(data => ({ ...data, filters: { ...data.filters, conditions: cloneFileConditionNodes(conditions.value) } }));
const deleteForm = useHttp({});
const matchingTags = computed(() => {
    const q = filter.value.trim().toLocaleLowerCase();
    return props.tags.filter(tag => [tag.name, ...(tag.aliases ?? [])].some(name => name.toLocaleLowerCase().includes(q)));
});
const missingTags = computed(() => form.filters.tag_ids.filter(id => !props.tags.some(tag => tag.id === id)));
const types = ['image', 'video', 'audio', 'pdf', 'document', 'spreadsheet', 'presentation', 'archive', 'text', 'other'];
function begin(kind: SavedFileView['kind'], view: SavedFileView | null = null): void {
    if (form.processing || (!view && !props.canSaveCurrent)) return;
    target.value = view;
    form.name = view?.name ?? '';
    form.kind = view?.kind ?? kind;
    const { conditions: savedConditions, ...filters } = view?.filters ?? props.current;
    conditions.value = cloneFileConditionNodes(savedConditions ?? []);
    form.filters = { ...filters, tag_ids: [...filters.tag_ids], condition_mode: filters.condition_mode ?? 'all' };
    form.clearErrors();
    filter.value = '';
    open.value = true;
}
function navigate(id: number): void {
    router.get(filesIndex.url(), { saved_search_id: id }, { preserveState: false });
}
function save(): void {
    if (form.processing) return;
    const options = {
        onSuccess: () => {
            open.value = false;
            toast.success(t('Saved view updated'));
            if (target.value && target.value.id === props.active?.id) navigate(target.value.id);
            else router.reload({ only: ['saved_views'] });
        },
        onNetworkError: () => { toast.error(t('Could not save your change.')); },
    };
    if (target.value) form.put(routes.update.url(target.value.id), options);
    else form.post(routes.store.url(), options);
}
function remove(): void {
    if (!deleting.value || deleteForm.processing) return;
    const id = deleting.value.id;
    deleteForm.delete(routes.destroy.url(id), {
        onSuccess: () => {
            deleting.value = null;
            toast.success(t('Saved view removed'));
            if (props.active?.id === id) router.get(filesIndex.url());
            else router.reload({ only: ['saved_views'] });
        },
        onNetworkError: () => { toast.error(t('Could not save your change.')); },
    });
}
</script>

<template>
    <section class="space-y-2 rounded-lg border bg-card/50 p-3" data-test="saved-file-views">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <FolderSearch class="size-4 text-primary" />
                <h2 class="text-sm font-semibold">{{ t('Smart folders & saved searches') }}</h2>
                <span class="text-muted-foreground text-xs">{{ views.length }}</span>
            </div>
            <div class="flex flex-wrap gap-1">
                <Button size="sm" variant="outline" :disabled="!canSaveCurrent" @click="begin('smart_folder')"><Plus class="size-3.5" />{{ t('Smart folder') }}</Button>
                <Button size="sm" variant="outline" :disabled="!canSaveCurrent" @click="begin('saved_search')"><Bookmark class="size-3.5" />{{ t('Save search') }}</Button>
            </div>
        </div>
        <p v-if="!canSaveCurrent" class="text-muted-foreground text-xs">{{ t('Protected metadata and trash searches cannot be saved.') }}</p>
        <p v-else-if="!views.length" class="text-muted-foreground text-xs">{{ t('Save your current filters or create a virtual folder. No files are copied.') }}</p>
        <div v-for="kind in (['smart_folder', 'saved_search'] as const)" :key="kind" class="space-y-1">
            <template v-if="views.some(view => view.kind === kind)">
                <p class="text-muted-foreground text-xs font-medium">{{ kind === 'smart_folder' ? t('Smart folders') : t('Saved searches') }}</p>
                <div class="flex max-h-36 flex-wrap gap-2 overflow-y-auto">
                    <div v-for="view in views.filter(item => item.kind === kind)" :key="view.id" class="flex max-w-full items-center rounded-md border" :class="active?.id === view.id ? 'border-primary bg-primary/10' : 'bg-background'">
                        <Button size="sm" variant="ghost" class="min-w-0 max-w-56 justify-start" :aria-current="active?.id === view.id ? 'page' : undefined" @click="navigate(view.id)">
                            <FolderSearch v-if="kind === 'smart_folder'" class="size-4 shrink-0 text-primary" /><Bookmark v-else class="size-4 shrink-0 text-primary" /><span class="truncate">{{ view.name }}</span>
                        </Button>
                        <Button type="button" size="icon" variant="ghost" class="size-7 shrink-0" :title="t('Edit saved view')" :aria-label="t('Edit saved view') + ': ' + view.name" @click="begin(kind, view)"><Pencil class="size-3.5" /></Button>
                        <Button type="button" size="icon" variant="ghost" class="size-7 shrink-0 text-muted-foreground hover:text-destructive" :title="t('Remove saved view')" :aria-label="t('Remove saved view') + ': ' + view.name" @click="deleting = view; deleteForm.clearErrors()"><Trash2 class="size-3.5" /></Button>
                    </div>
                </div>
            </template>
        </div>
        <Dialog :open="open" @update:open="value => !form.processing && (open = value)">
            <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-3xl">
                <DialogTitle>{{ target ? t('Edit saved view') : form.kind === 'smart_folder' ? t('New smart folder') : t('Save search') }}</DialogTitle>
                <DialogDescription>{{ t('Matching files update automatically. Rules are combined with AND, except for the selected tag mode.') }}</DialogDescription>
                <form class="grid gap-3" @submit.prevent="save">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="form.name" maxlength="100" required /></label>
                        <label class="grid gap-1 text-sm">{{ t('View type') }}
                            <select v-model="form.kind" class="bg-background h-9 rounded-md border px-2">
                                <option value="smart_folder">{{ t('Smart folder') }}</option>
                                <option value="saved_search">{{ t('Saved search') }}</option>
                            </select>
                        </label>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">{{ t('Search query') }}<Input :model-value="form.filters.q ?? ''" @update:model-value="value => form.filters.q = String(value) || null" maxlength="255" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Description contains') }}<Input :model-value="form.filters.description ?? ''" @update:model-value="value => form.filters.description = String(value) || null" maxlength="255" /></label>
                        <label class="grid gap-1 text-sm">{{ t('File type') }}
                            <select v-model="form.filters.file_type" class="bg-background h-9 rounded-md border px-2">
                                <option :value="null">{{ t('Any type') }}</option>
                                <option v-for="type in types" :key="type" :value="type">{{ type }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">MIME type<Input :model-value="form.filters.mime_type ?? ''" @update:model-value="value => form.filters.mime_type = String(value) || null" maxlength="255" placeholder="application/pdf" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Storage source') }}
                            <select v-model="form.filters.telegram_connection_id" class="bg-background h-9 rounded-md border px-2">
                                <option :value="null">{{ t('All storage chats') }}</option>
                                <option v-if="form.filters.telegram_connection_id !== null && !connections.some(item => item.id === form.filters.telegram_connection_id)" :value="form.filters.telegram_connection_id">{{ t('Unavailable reference') }} #{{ form.filters.telegram_connection_id }}</option>
                                <option v-for="connection in connections" :key="connection.id" :value="connection.id">{{ connection.chat_title || connection.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">{{ t('Search location') }}
                            <select :value="form.filters.scope === 'all' ? 'all' : String(form.filters.directory_id ?? 'root')" class="bg-background h-9 rounded-md border px-2" @change="event => { const value = (event.target as HTMLSelectElement).value; form.filters.scope = value === 'all' ? 'all' : 'folder'; form.filters.directory_id = value === 'all' || value === 'root' ? null : Number(value); }">
                                <option value="all">{{ t('Search all folders') }}</option>
                                <option value="root">{{ t('Root folder only') }}</option>
                                <option v-if="directory" :value="String(directory.id)">{{ directory.name }}</option>
                                <option v-if="form.filters.directory_id !== null && form.filters.directory_id !== directory?.id" :value="String(form.filters.directory_id)">{{ t('Saved folder') }} #{{ form.filters.directory_id }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">{{ t('Created after') }}<Input :model-value="form.filters.created_after ?? ''" @update:model-value="value => form.filters.created_after = String(value) || null" type="date" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Created before') }}<Input :model-value="form.filters.created_before ?? ''" @update:model-value="value => form.filters.created_before = String(value) || null" type="date" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Minimum size (bytes)') }}<Input :model-value="form.filters.min_size ?? ''" type="number" min="0" step="1" @update:model-value="value => form.filters.min_size = value === '' ? null : Number(value)" /></label>
                        <label class="grid gap-1 text-sm">{{ t('Maximum size (bytes)') }}<Input :model-value="form.filters.max_size ?? ''" type="number" min="0" step="1" @update:model-value="value => form.filters.max_size = value === '' ? null : Number(value)" /></label>
                    </div>
                    <div class="space-y-2 rounded-md border p-3">
                        <div class="flex items-center justify-between gap-2 text-sm"><span>{{ t('Tags') }} ({{ form.filters.tag_ids.length }}/20)</span>
                            <select v-model="form.filters.tag_mode" class="bg-background rounded-md border p-1 text-xs" :aria-label="t('Tag matching mode')">
                                <option value="any">OR</option><option value="all">AND</option><option value="none">NOT</option>
                            </select>
                        </div>
                        <Input v-model="filter" :placeholder="t('Search tags')" />
                        <div class="max-h-32 space-y-1 overflow-y-auto">
                            <label v-for="tag in matchingTags" :key="tag.id" class="flex cursor-pointer items-center gap-2 rounded px-1 py-1 text-sm hover:bg-muted">
                                <input v-model="form.filters.tag_ids" type="checkbox" :value="tag.id" :disabled="form.filters.tag_ids.length >= 20 && !form.filters.tag_ids.includes(tag.id)" class="accent-primary" />
                                <span v-if="tag.color" class="size-2 rounded-full" :style="{ backgroundColor: tag.color }" />{{ tag.name }}
                            </label>
                            <button v-for="id in missingTags" :key="id" type="button" class="text-destructive flex items-center gap-1 text-sm" @click="form.filters.tag_ids = form.filters.tag_ids.filter(item => item !== id)"><X class="size-3.5" />{{ t('Unavailable reference') }} #{{ id }}</button>
                        </div>
                    </div>
                    <FileConditionBuilder v-model:conditions="conditions" v-model:mode="form.filters.condition_mode" :tags="tags" :connections="connections" />
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">{{ t('Sort field') }}<select v-model="form.filters.sort" class="bg-background h-9 rounded-md border px-2"><option v-for="field in ['name','size','created_at','updated_at','file_type']" :key="field" :value="field">{{ field.replace('_', ' ') }}</option></select></label>
                        <label class="grid gap-1 text-sm">{{ t('Sort direction') }}<select v-model="form.filters.direction" class="bg-background h-9 rounded-md border px-2"><option value="asc">{{ t('Ascending') }}</option><option value="desc">{{ t('Descending') }}</option></select></label>
                    </div>
                    <p v-if="form.hasErrors" role="alert" class="text-sm text-destructive">{{ Object.values(form.errors).join(' ') }}</p>
                    <DialogFooter><Button type="button" variant="outline" :disabled="form.processing" @click="open = false">{{ t('Cancel') }}</Button><Button type="submit" :disabled="form.processing || !form.name.trim()">{{ t('Save') }}</Button></DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog :open="deleting !== null" @update:open="value => { if (!value && !deleteForm.processing) deleting = null; }">
            <DialogContent><DialogTitle>{{ t('Remove saved view') }}</DialogTitle><DialogDescription>{{ deleting?.name }} — {{ t('Only the saved view is removed. Your files are unchanged.') }}</DialogDescription>
                <p v-if="deleteForm.hasErrors" role="alert" class="text-sm text-destructive">{{ Object.values(deleteForm.errors).join(' ') }}</p>
                <DialogFooter><Button variant="outline" :disabled="deleteForm.processing" @click="deleting = null">{{ t('Cancel') }}</Button><Button variant="destructive" :disabled="deleteForm.processing" @click="remove">{{ t('Remove') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </section>
</template>

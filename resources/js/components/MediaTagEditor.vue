<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useHttp } from '@inertiajs/vue3';
import { Tags } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { store as storeTag } from '@/routes/tags';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import type { MediaTag } from '@/lib/browserDownloads';

const props = defineProps<{ open: boolean; title: string; url: string; tags: MediaTag[]; options: MediaTag[] }>();
const emit = defineEmits<{ 'update:open': [open: boolean]; saved: [] }>();
const { t } = useLocalization();
const search = ref('');
const newName = ref('');
const creating = ref(false);
const createError = ref('');
const addedOptions = ref<MediaTag[]>([]);
const allOptions = computed(() => Array.from(new Map([...props.options, ...addedOptions.value].map(tag => [tag.id, tag])).values()));
const form = useHttp({ tag_ids: [] as number[] });
watch(() => props.open, open => {
    if (!open) return;
    form.reset();
    form.clearErrors();
    form.tag_ids = props.tags.map(tag => tag.id);
    search.value = '';
    newName.value = '';
    createError.value = '';
}, { immediate: true });
const options = computed(() => {
    const query = search.value.trim().toLocaleLowerCase();
    return allOptions.value.filter(tag => [tag.name, ...(tag.aliases ?? [])].some(name => name.toLocaleLowerCase().includes(query)));
});
async function createTag() {
    if (creating.value || !newName.value.trim()) return;
    creating.value = true;
    createError.value = '';
    try {
        const token = decodeURIComponent(document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
        const response = await fetch(storeTag.url(), {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
            body: JSON.stringify({ name: newName.value.trim() }),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || t('Could not save your change.'));
        const tag = data.tag as MediaTag;
        addedOptions.value = [...addedOptions.value.filter(item => item.id !== tag.id), tag];
        if (!form.tag_ids.includes(tag.id) && form.tag_ids.length < 100) form.tag_ids.push(tag.id);
        newName.value = '';
        search.value = '';
    } catch (error) { createError.value = (error as Error).message; }
    finally { creating.value = false; }
}
function save() {
    if (creating.value || form.processing || !props.url) return;
    form.put(props.url, {
        onSuccess: () => {
            emit('update:open', false);
            emit('saved');
            toast.success(t('Tags saved'));
        },
        onHttpException: () => { toast.error(t('Could not save your change.')); return false; },
        onNetworkError: () => { toast.error(t('Could not save your change.')); },
    });
}
</script>

<template>
    <Dialog :open="open" @update:open="value => !form.processing && !creating && emit('update:open', value)">
        <DialogContent class="sm:max-w-md">
            <form class="space-y-4" @submit.prevent="save">
                <DialogTitle class="flex items-center gap-2"><Tags class="size-4 text-primary" />{{ t('Manage tags') }}</DialogTitle>
                <DialogDescription>{{ title }}</DialogDescription>
                <Input v-model="search" :placeholder="t('Search tags')" :aria-label="t('Search tags')" />
                <div class="max-h-64 space-y-1 overflow-y-auto rounded-md border p-2">
                    <label v-for="tag in options" :key="tag.id" class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-muted">
                        <input v-model="form.tag_ids" type="checkbox" :value="tag.id" :disabled="form.processing || (form.tag_ids.length >= 100 && !form.tag_ids.includes(tag.id))" class="size-4 accent-primary" />
                        <span v-if="tag.color" class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: tag.color }" />
                        <span class="min-w-0 flex-1">{{ tag.name }}<span v-if="tag.aliases?.length" class="text-muted-foreground block truncate text-xs">{{ tag.aliases.join(' · ') }}</span></span>
                    </label>
                    <p v-if="!options.length" class="p-3 text-center text-sm text-muted-foreground">{{ t('No matching tags') }}</p>
                </div>
                <div class="flex gap-2">
                    <Input v-model="newName" maxlength="32" :placeholder="t('New tag')" :disabled="creating || form.processing" @keydown.enter.prevent="createTag" />
                    <Button type="button" variant="outline" :disabled="creating || form.processing || !newName.trim() || form.tag_ids.length >= 100" @click="createTag">{{ t('Create') }}</Button>
                </div>
                <p v-if="createError" role="alert" class="text-sm text-destructive">{{ createError }}</p>
                <p class="text-xs text-muted-foreground">{{ form.tag_ids.length }} / 100</p>
                <p v-if="form.hasErrors" role="alert" class="text-sm text-destructive">{{ Object.values(form.errors).join(' ') }}</p>
                <DialogFooter>
                    <Button type="button" variant="outline" :disabled="form.processing || creating" @click="emit('update:open', false)">{{ t('Cancel') }}</Button>
                    <Button type="submit" :disabled="form.processing || creating">{{ t('Save') }}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

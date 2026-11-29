<script setup lang="ts">
import { useLocalization } from '@/composables/useLocalization';
import { Head, router, useHttp } from '@inertiajs/vue3';
import {
    Archive,
    Book,
    Briefcase,
    Code,
    FileText,
    Flag,
    Folder,
    FolderOpen,
    Heart,
    Image,
    Music,
    Star,
    Tag as TagIcon,
    Pencil,
    Plus,
    Tags as TagsIcon,
    Trash2,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as filesIndex } from '@/routes/files';
import * as tagsRoutes from '@/routes/tags';

type Tag = {
    id: number;
    name: string;
    files_count: number;
    directories_count: number;
    chat_tracks_count: number;
    playlists_count: number;
    color: string | null;
    icon: string | null;
    description: string | null;
    category: string | null;
    parent_id: number | null;
    aliases: string[];
};

type Props = {
    tags: Tag[];
};

const props = defineProps<Props>();
const { t } = useLocalization();

const icons = {
    tag: TagIcon,
    folder: Folder,
    music: Music,
    image: Image,
    'file-text': FileText,
    briefcase: Briefcase,
    heart: Heart,
    star: Star,
    book: Book,
    code: Code,
    archive: Archive,
    flag: Flag,
};
const iconOptions = Object.keys(icons) as (keyof typeof icons)[];
function iconFor(name: string | null) {
    return icons[name as keyof typeof icons] ?? TagIcon;
}
const colors = [
    '#64748b',
    '#ef4444',
    '#f97316',
    '#eab308',
    '#22c55e',
    '#14b8a6',
    '#3b82f6',
    '#8b5cf6',
    '#ec4899',
];
const emptyTag = () => ({
    name: '',
    color: null as string | null,
    icon: null as string | null,
    description: '',
    category: '',
    parent_id: null as number | null,
    aliases: [] as string[],
});
const search = ref('');
const categoryFilter = ref('');
const categories = computed(() =>
    [
        ...new Set(
            props.tags
                .map((tag) => tag.category)
                .filter((value): value is string => !!value),
        ),
    ].sort(),
);
const tagsById = computed(() => new Map(props.tags.map(tag => [tag.id, tag])));
function ancestors(tag: Tag): Tag[] {
    const result: Tag[] = [];
    const seen = new Set([tag.id]);
    let parent = tag.parent_id === null ? undefined : tagsById.value.get(tag.parent_id);
    while (parent && !seen.has(parent.id)) {
        result.unshift(parent);
        seen.add(parent.id);
        parent = parent.parent_id === null ? undefined : tagsById.value.get(parent.parent_id);
    }
    return result;
}
function tagPath(tag: Tag): string {
    return [...ancestors(tag), tag].map(item => item.name).join(' / ');
}
const sortedTags = computed(() => [...props.tags].sort((a, b) => tagPath(a).localeCompare(tagPath(b))));
const visibleTags = computed(() => {
    const query = search.value.trim().toLocaleLowerCase();
    return sortedTags.value.filter(
        (tag) =>
            (!categoryFilter.value || tag.category === categoryFilter.value) &&
            (!query ||
                [tagPath(tag), tag.category, tag.description, ...tag.aliases].some((value) =>
                    value?.toLocaleLowerCase().includes(query),
                )),
    );
});
const mergeTarget = computed(() =>
    props.tags.find(
        (tag) =>
            tag.id !== renameTarget.value?.id &&
            tag.name === renameForm.name.trim(),
    ),
);

// ── Create ──────────────────────────────────────────────────────────

// JSON endpoints — standalone HTTP, not Inertia visits.
const http = useHttp();

const createOpen = ref(false);
const createForm = useHttp(emptyTag());

function openCreate(): void {
    createForm.reset();
    createOpen.value = true;
}

function submitCreate(): void {
    createForm.post(tagsRoutes.store.url(), {
        onSuccess: () => {
            createOpen.value = false;
            toast.success('Tag created');
            router.reload();
        },
    });
}

// ── Rename ──────────────────────────────────────────────────────────

const renameOpen = ref(false);
const renameTarget = ref<Tag | null>(null);
const renameForm = useHttp(emptyTag());

function openRename(tag: Tag): void {
    renameTarget.value = tag;
    renameForm.reset();
    renameForm.name = tag.name;
    renameForm.color = tag.color;
    renameForm.icon = tag.icon;
    renameForm.description = tag.description ?? '';
    renameForm.category = tag.category ?? '';
    renameForm.parent_id = tag.parent_id;
    renameForm.aliases = [...tag.aliases];
    renameOpen.value = true;
}

function submitRename(): void {
    if (!renameTarget.value) {
        return;
    }

    renameForm.patch(tagsRoutes.update({ tag: renameTarget.value.id }).url, {
        onSuccess: () => {
            renameOpen.value = false;
            toast.success(t('Tag saved'));
            router.reload();
        },
    });
}

// ── Delete ──────────────────────────────────────────────────────────

const deleteOpen = ref(false);
const deleteTarget = ref<Tag | null>(null);

function openDelete(tag: Tag): void {
    deleteTarget.value = tag;
    deleteOpen.value = true;
}

function submitDelete(): void {
    if (!deleteTarget.value) {
        return;
    }

    http.delete(tagsRoutes.destroy({ tag: deleteTarget.value.id }).url, {
        onSuccess: () => {
            deleteOpen.value = false;
            toast.success('Tag deleted');
            router.reload();
        },
    });
}

function filterFiles(tag: Tag): void {
    router.get(filesIndex.url(), { tag_ids: [tag.id], scope: 'all' });
}
</script>

<template>
    <Head title="Tags" />

    <div class="flex flex-col gap-6">
        <div class="flex items-center justify-between">
            <Heading
                variant="small"
                title="Tags"
                :description="t('Organize files with your own labels')"
            />

            <Button size="sm" data-test="create-tag-button" @click="openCreate">
                <Plus class="size-4" />
                {{ t('New tag') }}
            </Button>
        </div>

        <!-- Empty state -->
        <div
            v-if="tags.length === 0"
            class="border-border/60 bg-muted/30 flex flex-col items-center justify-center gap-3 rounded-2xl border border-dashed p-16 text-center"
        >
            <span
                class="bg-primary/10 text-primary flex size-14 items-center justify-center rounded-2xl"
            >
                <TagsIcon class="size-6" />
            </span>
            <div class="max-w-sm space-y-1">
                <h3 class="font-medium">No tags yet</h3>
                <p class="text-muted-foreground text-sm">
                    Tags let you group files across folders — attach them from a
                    file's details panel, then filter by tag on the Files page.
                </p>
            </div>
            <Button
                class="mt-2"
                data-test="empty-create-tag-button"
                @click="openCreate"
            >
                <Plus />
                Create your first tag
            </Button>
        </div>

        <!-- Listing -->
        <div v-else class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <Input
                    v-model="search"
                    class="max-w-xs"
                    :placeholder="t('Search tags')"
                />
                <select
                    v-model="categoryFilter"
                    class="border-input bg-background h-9 rounded-md border px-3 text-sm"
                >
                    <option value="">{{ t('All categories') }}</option>
                    <option
                        v-for="category in categories"
                        :key="category"
                        :value="category"
                    >
                        {{ category }}
                    </option>
                </select>
                <span class="text-muted-foreground text-sm"
                    >{{ visibleTags.length }} / {{ tags.length }}</span
                >
            </div>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{{ t('Name') }}</TableHead>
                        <TableHead class="hidden sm:table-cell">{{
                            t('Files')
                        }}</TableHead>
                        <TableHead class="hidden sm:table-cell">{{ t('Folders') }}</TableHead>
                        <TableHead class="hidden md:table-cell">{{ t('Chat tracks') }}</TableHead>
                        <TableHead class="hidden md:table-cell">{{ t('Playlists') }}</TableHead>
                        <TableHead class="w-24 text-right">Actions</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow
                        v-for="tag in visibleTags"
                        :key="tag.id"
                        data-test="tag-row"
                    >
                        <TableCell>
                            <button
                                class="flex items-center gap-2 font-medium hover:underline"
                                :style="{ marginInlineStart: Math.min(ancestors(tag).length, 8) * 16 + 'px' }"
                                :title="'Show files tagged “' + tag.name + '”'"
                                @click="filterFiles(tag)"
                            >
                                <component
                                    :is="iconFor(tag.icon)"
                                    class="text-muted-foreground size-4 shrink-0"
                                    :style="{ color: tag.color ?? undefined }"
                                />
                                <span v-if="tag.parent_id !== null" class="text-muted-foreground text-xs">↳</span>
                                {{ tag.name }}
                                <Badge v-if="tag.category" variant="outline">{{
                                    tag.category
                                }}</Badge>
                            </button>
                            <div v-if="tag.aliases.length" class="mt-1 flex flex-wrap gap-1">
                                <Badge v-for="alias in tag.aliases" :key="alias" variant="outline" class="text-muted-foreground text-xs">{{ alias }}</Badge>
                            </div>
                            <p
                                v-if="tag.description"
                                class="text-muted-foreground mt-1 max-w-sm text-xs whitespace-normal"
                            >
                                {{ tag.description }}
                            </p>
                        </TableCell>
                        <TableCell class="hidden sm:table-cell">
                            <Badge variant="secondary">
                                {{ tag.files_count }}
                                {{ tag.files_count === 1 ? 'file' : 'files' }}
                            </Badge>
                        </TableCell>
                        <TableCell class="hidden sm:table-cell">
                            <Badge variant="secondary">{{ tag.directories_count }}</Badge>
                        </TableCell>
                        <TableCell class="hidden md:table-cell">{{ tag.chat_tracks_count }}</TableCell>
                        <TableCell class="hidden md:table-cell">{{ tag.playlists_count }}</TableCell>
                        <TableCell class="text-right">
                            <div class="flex justify-end gap-1">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    class="size-8"
                                    :title="t('Browse files and folders with this tag')"
                                    @click="filterFiles(tag)"
                                >
                                    <FolderOpen class="size-4" />
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    class="size-8"
                                    data-test="rename-tag-button"
                                    @click="openRename(tag)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    class="text-destructive hover:text-destructive size-8"
                                    data-test="delete-tag-button"
                                    @click="openDelete(tag)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
            <p
                v-if="visibleTags.length === 0"
                class="text-muted-foreground p-6 text-center text-sm"
            >
                {{ t('No matching tags') }}
            </p>
        </div>

        <!-- Create dialog -->
        <Dialog :open="createOpen" @update:open="createOpen = $event">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-md">
                <form @submit.prevent="submitCreate">
                    <DialogHeader>
                        <DialogTitle>New tag</DialogTitle>
                        <DialogDescription>
                            Tag names are unique per account, up to 32
                            characters.
                        </DialogDescription>
                    </DialogHeader>
                    <div class="mt-4 space-y-2">
                        <Label for="tag-name">{{ t('Name') }}</Label>
                        <Input
                            id="tag-name"
                            v-model="createForm.name"
                            maxlength="32"
                            autofocus
                        />
                        <p
                            v-if="createForm.errors.name"
                            class="text-destructive text-sm"
                        >
                            {{ createForm.errors.name }}
                        </p>
                    </div>
                    <div class="mt-4 grid gap-3">
                        <div class="space-y-1">
                            <Label for="create-parent">{{ t('Parent tag') }}</Label>
                            <select id="create-parent" v-model="createForm.parent_id" class="border-input bg-background h-9 w-full rounded-md border px-3 text-sm">
                                <option :value="null">{{ t('No parent (root tag)') }}</option>
                                <option v-for="parent in sortedTags" :key="parent.id" :value="parent.id">{{ tagPath(parent) }}</option>
                            </select>
                            <p v-if="createForm.errors.parent_id" class="text-destructive text-xs">{{ createForm.errors.parent_id }}</p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Tag aliases') }}</Label>
                            <p class="text-muted-foreground text-xs">{{ t('Alternative names resolve to the same tag.') }}</p>
                            <div v-for="(alias, index) in createForm.aliases" :key="index" class="flex items-center gap-2">
                                <Input v-model="createForm.aliases[index]" maxlength="32" :aria-label="t('Tag aliases')" required />
                                <Button type="button" variant="ghost" size="icon" :aria-label="t('Remove alias')" @click="createForm.aliases.splice(index, 1)"><Trash2 class="size-4" /></Button>
                            </div>
                            <Button type="button" size="sm" variant="outline" :disabled="createForm.aliases.length >= 20" @click="createForm.aliases.push('')"><Plus class="size-4" />{{ t('Add alias') }}</Button>
                            <p v-for="(message, field) in createForm.errors" v-show="String(field).startsWith('aliases')" :key="field" class="text-destructive text-xs">{{ message }}</p>
                        </div>
                        <div class="space-y-1">
                            <Label for="create-category">{{
                                t('Category')
                            }}</Label>
                            <Input
                                id="create-category"
                                v-model="createForm.category"
                                maxlength="64"
                                :placeholder="t('Optional category')"
                            />
                            <p
                                v-if="createForm.errors.category"
                                class="text-destructive text-xs"
                            >
                                {{ createForm.errors.category }}
                            </p>
                        </div>
                        <div class="space-y-1">
                            <Label for="create-description">{{
                                t('Description')
                            }}</Label>
                            <textarea
                                id="create-description"
                                v-model="createForm.description"
                                maxlength="500"
                                rows="2"
                                class="border-input bg-background w-full rounded-md border px-3 py-2 text-sm"
                            />
                            <p
                                v-if="createForm.errors.description"
                                class="text-destructive text-xs"
                            >
                                {{ createForm.errors.description }}
                            </p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Color') }}</Label>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    v-for="color in colors"
                                    :key="color"
                                    type="button"
                                    :aria-label="color"
                                    :aria-pressed="createForm.color === color"
                                    :style="{ backgroundColor: color }"
                                    class="size-7 rounded-full border transition hover:scale-110"
                                    :class="{
                                        'ring-ring ring-offset-background ring-2 ring-offset-2':
                                            createForm.color === color,
                                    }"
                                    @click="createForm.color = color"
                                />
                                <input
                                    type="color"
                                    :aria-label="t('Custom color')"
                                    :value="createForm.color ?? '#64748b'"
                                    class="size-7 cursor-pointer rounded border"
                                    @input="
                                        createForm.color = (
                                            $event.target as HTMLInputElement
                                        ).value
                                    "
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    @click="createForm.color = null"
                                    >{{ t('Clear') }}</Button
                                >
                            </div>
                            <p
                                v-if="createForm.errors.color"
                                class="text-destructive text-xs"
                            >
                                {{ createForm.errors.color }}
                            </p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Icon') }}</Label>
                            <div class="flex flex-wrap gap-1">
                                <Button
                                    v-for="icon in iconOptions"
                                    :key="icon"
                                    type="button"
                                    size="icon"
                                    :variant="
                                        createForm.icon === icon
                                            ? 'secondary'
                                            : 'ghost'
                                    "
                                    :aria-label="icon"
                                    :aria-pressed="createForm.icon === icon"
                                    :title="icon"
                                    @click="
                                        createForm.icon =
                                            createForm.icon === icon
                                                ? null
                                                : icon
                                    "
                                >
                                    <component
                                        :is="iconFor(icon)"
                                        class="size-4"
                                    />
                                </Button>
                            </div>
                            <p
                                v-if="createForm.errors.icon"
                                class="text-destructive text-xs"
                            >
                                {{ createForm.errors.icon }}
                            </p>
                        </div>
                    </div>
                    <DialogFooter class="mt-4">
                        <DialogClose as-child>
                            <Button type="button" variant="ghost">{{
                                t('Cancel')
                            }}</Button>
                        </DialogClose>
                        <Button type="submit" :disabled="createForm.processing"
                            >Create</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Rename dialog -->
        <Dialog :open="renameOpen" @update:open="renameOpen = $event">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-md">
                <form @submit.prevent="submitRename">
                    <DialogHeader>
                        <DialogTitle>{{ t('Edit tag') }}</DialogTitle>
                    </DialogHeader>
                    <div class="mt-4 space-y-2">
                        <Label for="rename-tag-name">{{ t('Name') }}</Label>
                        <Input
                            id="rename-tag-name"
                            v-model="renameForm.name"
                            maxlength="32"
                            autofocus
                        />
                        <p
                            v-if="renameForm.errors.name"
                            class="text-destructive text-sm"
                        >
                            {{ renameForm.errors.name }}
                        </p>
                    </div>
                    <div class="mt-4 grid gap-3">
                        <div class="space-y-1">
                            <Label for="edit-parent">{{ t('Parent tag') }}</Label>
                            <select id="edit-parent" v-model="renameForm.parent_id" class="border-input bg-background h-9 w-full rounded-md border px-3 text-sm">
                                <option :value="null">{{ t('No parent (root tag)') }}</option>
                                <option v-for="parent in sortedTags.filter(item => item.id !== renameTarget?.id && !ancestors(item).some(parent => parent.id === renameTarget?.id))" :key="parent.id" :value="parent.id">{{ tagPath(parent) }}</option>
                            </select>
                            <p v-if="renameForm.errors.parent_id" class="text-destructive text-xs">{{ renameForm.errors.parent_id }}</p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Tag aliases') }}</Label>
                            <p class="text-muted-foreground text-xs">{{ t('Alternative names resolve to the same tag.') }}</p>
                            <div v-for="(alias, index) in renameForm.aliases" :key="index" class="flex items-center gap-2">
                                <Input v-model="renameForm.aliases[index]" maxlength="32" :aria-label="t('Tag aliases')" required />
                                <Button type="button" variant="ghost" size="icon" :aria-label="t('Remove alias')" @click="renameForm.aliases.splice(index, 1)"><Trash2 class="size-4" /></Button>
                            </div>
                            <Button type="button" size="sm" variant="outline" :disabled="renameForm.aliases.length >= 20" @click="renameForm.aliases.push('')"><Plus class="size-4" />{{ t('Add alias') }}</Button>
                            <p v-for="(message, field) in renameForm.errors" v-show="String(field).startsWith('aliases')" :key="field" class="text-destructive text-xs">{{ message }}</p>
                        </div>
                        <div class="space-y-1">
                            <Label for="edit-category">{{
                                t('Category')
                            }}</Label>
                            <Input
                                id="edit-category"
                                v-model="renameForm.category"
                                maxlength="64"
                                :placeholder="t('Optional category')"
                            />
                            <p
                                v-if="renameForm.errors.category"
                                class="text-destructive text-xs"
                            >
                                {{ renameForm.errors.category }}
                            </p>
                        </div>
                        <div class="space-y-1">
                            <Label for="edit-description">{{
                                t('Description')
                            }}</Label>
                            <textarea
                                id="edit-description"
                                v-model="renameForm.description"
                                maxlength="500"
                                rows="2"
                                class="border-input bg-background w-full rounded-md border px-3 py-2 text-sm"
                            />
                            <p
                                v-if="renameForm.errors.description"
                                class="text-destructive text-xs"
                            >
                                {{ renameForm.errors.description }}
                            </p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Color') }}</Label>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    v-for="color in colors"
                                    :key="color"
                                    type="button"
                                    :aria-label="color"
                                    :aria-pressed="renameForm.color === color"
                                    :style="{ backgroundColor: color }"
                                    class="size-7 rounded-full border transition hover:scale-110"
                                    :class="{
                                        'ring-ring ring-offset-background ring-2 ring-offset-2':
                                            renameForm.color === color,
                                    }"
                                    @click="renameForm.color = color"
                                />
                                <input
                                    type="color"
                                    :aria-label="t('Custom color')"
                                    :value="renameForm.color ?? '#64748b'"
                                    class="size-7 cursor-pointer rounded border"
                                    @input="
                                        renameForm.color = (
                                            $event.target as HTMLInputElement
                                        ).value
                                    "
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    @click="renameForm.color = null"
                                    >{{ t('Clear') }}</Button
                                >
                            </div>
                            <p
                                v-if="renameForm.errors.color"
                                class="text-destructive text-xs"
                            >
                                {{ renameForm.errors.color }}
                            </p>
                        </div>
                        <div class="space-y-2">
                            <Label>{{ t('Icon') }}</Label>
                            <div class="flex flex-wrap gap-1">
                                <Button
                                    v-for="icon in iconOptions"
                                    :key="icon"
                                    type="button"
                                    size="icon"
                                    :variant="
                                        renameForm.icon === icon
                                            ? 'secondary'
                                            : 'ghost'
                                    "
                                    :aria-label="icon"
                                    :aria-pressed="renameForm.icon === icon"
                                    :title="icon"
                                    @click="
                                        renameForm.icon =
                                            renameForm.icon === icon
                                                ? null
                                                : icon
                                    "
                                >
                                    <component
                                        :is="iconFor(icon)"
                                        class="size-4"
                                    />
                                </Button>
                            </div>
                            <p
                                v-if="renameForm.errors.icon"
                                class="text-destructive text-xs"
                            >
                                {{ renameForm.errors.icon }}
                            </p>
                        </div>
                    </div>
                    <p
                        v-if="mergeTarget"
                        class="mt-3 text-sm text-amber-600 dark:text-amber-400"
                    >
                        {{
                            t(
                                'Matching tags will be merged. The existing tag keeps its appearance and details.',
                            )
                        }}
                    </p>
                    <DialogFooter class="mt-4">
                        <DialogClose as-child>
                            <Button type="button" variant="ghost">{{
                                t('Cancel')
                            }}</Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            :disabled="renameForm.processing"
                            >{{ t('Save') }}</Button
                        >
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Delete dialog -->
        <Dialog :open="deleteOpen" @update:open="deleteOpen = $event">
            <DialogContent class="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>Delete tag</DialogTitle>
                    <DialogDescription>
                        Delete “{{ deleteTarget?.name }}”? It will be removed
                        from {{ deleteTarget?.files_count ?? 0 }} file(s) and {{ deleteTarget?.directories_count ?? 0 }} folder(s). It will also be removed from {{ deleteTarget?.chat_tracks_count ?? 0 }} chat track(s) and {{ deleteTarget?.playlists_count ?? 0 }} playlist(s). The items themselves are not affected. {{ t("Child tags move to the deleted tag’s parent.") }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="mt-4">
                    <DialogClose as-child>
                        <Button variant="ghost">{{ t('Cancel') }}</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        data-test="confirm-delete-tag-button"
                        @click="submitDelete"
                    >
                        Delete tag
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

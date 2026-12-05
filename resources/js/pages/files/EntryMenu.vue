<script setup lang="ts">
import {
    Copy,
    Share2,
    FileUp,
    Users,
    Download,
    Eye,
    FolderOpen,
    MoreHorizontal,
    Star,
    Pin,
    FolderPlus,
    Pencil,
    Move,
    RotateCcw,
    Trash2,
    Tags,
    X,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

const { t } = useLocalization();

const props = defineProps<{
    kind: 'file' | 'directory';
    inTrash: boolean;
    contextOpen?: boolean;
    organizable?: boolean;
    starred?: boolean;
    pinned?: boolean;
    organizationBusy?: boolean;
}>();

const emit = defineEmits<{
    open: [];
    share: [];
    workspace: [];
    fileRequest: [];
    download: [];
    browserDownload: [];
    preview: [];
    copy: [];
    rename: [];
    tags: [];
    move: [];
    delete: [];
    restore: [];
    purge: [];
    contextClosed: [];
    star: [];
    pin: [];
    collection: [];
}>();
const open = ref(false);
watch(() => props.contextOpen, (requested, previous) => {
    if (requested) open.value = true;
    else if (previous) open.value = false;
});
function updateOpen(value: boolean): void {
    open.value = value;
    if (!value && props.contextOpen) emit('contextClosed');
}
</script>

<template>
    <DropdownMenu :open="open" @update:open="updateOpen">
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="size-9 sm:size-8"
                :aria-label="t('File actions')"
                data-test="entry-menu-button"
            >
                <MoreHorizontal class="size-4" />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
            <template v-if="inTrash">
                <DropdownMenuItem @select="$emit('restore')">
                    <RotateCcw class="size-4" />
                    {{ t('Restore') }}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    class="text-destructive"
                    @select="$emit('purge')"
                >
                    <X class="size-4" />
                    {{ t('Delete permanently') }}
                </DropdownMenuItem>
            </template>
            <template v-else>
                <DropdownMenuItem
                    v-if="kind === 'directory'"
                    @select="$emit('open')"
                >
                    <FolderOpen class="size-4" />
                    {{ t('Open') }}
                </DropdownMenuItem>
                <template v-else>
                    <DropdownMenuItem @select="$emit('preview')">
                        <Eye class="size-4" />
                        {{ t('Details & preview') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('download')">
                        <Download class="size-4" />
                        {{ t('Download') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('browserDownload')">
                        <Download class="size-4" />
                        {{ t('Browser download') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('copy')">
                        <Copy class="size-4" />
                        {{ t('Copy') }}
                    </DropdownMenuItem>
                </template>
                <template v-if="organizable">
                    <DropdownMenuSeparator />
                    <DropdownMenuItem :disabled="organizationBusy" @select="$emit('star')">
                        <Star class="size-4" :class="starred?'fill-current':''" />{{ starred?t('Remove from favorites'):t('Add to favorites') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem v-if="kind==='directory'" :disabled="organizationBusy" @select="$emit('pin')">
                        <Pin class="size-4" />{{ pinned?t('Unpin folder'):t('Pin folder') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem v-else :disabled="organizationBusy" @select="$emit('collection')">
                        <FolderPlus class="size-4" />{{ t('Add to collection') }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                </template>
                <DropdownMenuItem @select="$emit('share')"><Share2 class="size-4" />{{ t('Share') }}</DropdownMenuItem>
                <DropdownMenuItem v-if="kind === 'directory'" @select="$emit('fileRequest')"><FileUp class="size-4" />{{ t('Request files') }}</DropdownMenuItem>
                <DropdownMenuItem v-if="kind === 'directory'" @select="$emit('workspace')"><Users class="size-4" />{{ t('Create workspace') }}</DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem v-if="kind === 'directory'" data-test="edit-folder-tags" @select="$emit('tags')">
                    <Tags class="size-4" />
                    {{ t('Manage folder tags') }}
                </DropdownMenuItem>
                <DropdownMenuItem @select="$emit('rename')">
                    <Pencil class="size-4" />
                    {{ t('Rename') }}
                </DropdownMenuItem>
                <DropdownMenuItem @select="$emit('move')">
                    <Move class="size-4" />
                    {{ t('Move') }}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    class="text-destructive"
                    @select="$emit('delete')"
                >
                    <Trash2 class="size-4" />
                    {{ t('Delete') }}
                </DropdownMenuItem>
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

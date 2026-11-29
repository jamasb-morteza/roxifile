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
    Pencil,
    Move,
    RotateCcw,
    Trash2,
    Tags,
    X,
} from '@lucide/vue';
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

defineProps<{
    kind: 'file' | 'directory';
    inTrash: boolean;
}>();

defineEmits<{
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
}>();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                class="size-8"
                data-test="entry-menu-button"
            >
                <MoreHorizontal class="size-4" />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
            <template v-if="inTrash">
                <DropdownMenuItem @select="$emit('restore')">
                    <RotateCcw class="size-4" />
                    Restore
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    class="text-destructive"
                    @select="$emit('purge')"
                >
                    <X class="size-4" />
                    Delete permanently
                </DropdownMenuItem>
            </template>
            <template v-else>
                <DropdownMenuItem
                    v-if="kind === 'directory'"
                    @select="$emit('open')"
                >
                    <FolderOpen class="size-4" />
                    Open
                </DropdownMenuItem>
                <template v-else>
                    <DropdownMenuItem @select="$emit('preview')">
                        <Eye class="size-4" />
                        Details &amp; preview
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('download')">
                        <Download class="size-4" />
                        Download
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('browserDownload')">
                        <Download class="size-4" />
                        Browser download
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="$emit('copy')">
                        <Copy class="size-4" />
                        Copy
                    </DropdownMenuItem>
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
                    Rename
                </DropdownMenuItem>
                <DropdownMenuItem @select="$emit('move')">
                    <Move class="size-4" />
                    Move
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    class="text-destructive"
                    @select="$emit('delete')"
                >
                    <Trash2 class="size-4" />
                    Delete
                </DropdownMenuItem>
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
</template>

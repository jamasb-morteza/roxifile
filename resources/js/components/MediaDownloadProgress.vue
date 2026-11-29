<script setup lang="ts">
import { LoaderCircle, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';

defineProps<{ percent?: number; cancelling?: boolean }>();
const emit = defineEmits<{ cancel: [] }>();
</script>

<template>
    <div class="flex w-full min-w-0 items-center gap-2 rounded-lg bg-primary/5 px-2 py-0.5 text-[11px] text-muted-foreground" data-track-download-progress>
        <LoaderCircle class="size-3 shrink-0 animate-spin text-primary" aria-hidden="true" />
        <span class="shrink-0" role="status">{{ cancelling ? 'Cancelling…' : 'Saving offline' }}</span>
        <progress aria-label="Offline download progress" :value="percent" max="100" class="h-1 min-w-0 flex-1 overflow-hidden rounded-full accent-primary" />
        <span v-if="percent !== undefined" class="shrink-0 font-medium tabular-nums text-primary">{{ percent }}%</span>
        <Button variant="ghost" size="icon" class="size-6 shrink-0 hover:text-destructive" aria-label="Cancel download" title="Cancel download" :disabled="cancelling" @click="emit('cancel')"><X class="size-3.5" /></Button>
    </div>
</template>

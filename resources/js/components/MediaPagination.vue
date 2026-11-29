<script setup lang="ts">
import { computed } from 'vue';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, ListFilter, LoaderCircle } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { lastMediaPage, mediaPageNumbers, mediaPageSizes } from '@/lib/mediaPagination';

const props = defineProps<{ page: number; size: number; total: number; loading?: boolean }>();
const emit = defineEmits<{ page: [value: number]; size: [value: number] }>();
const last = computed(() => lastMediaPage(props.total, props.size));
const numbers = computed(() => mediaPageNumbers(props.page, last.value));
const firstItem = computed(() => props.total ? (props.page - 1) * props.size + 1 : 0);
const lastItem = computed(() => Math.min(props.page * props.size, props.total));
const format = (value: number) => value.toLocaleString();
</script>

<template>
    <nav aria-label="Music pagination" class="flex shrink-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl border bg-linear-to-r from-primary/5 via-card to-card px-2.5 py-2 text-xs">
        <div class="flex min-w-0 items-center gap-2">
            <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><LoaderCircle v-if="loading" class="size-4 animate-spin" /><ListFilter v-else class="size-4" /></span>
            <div class="leading-tight">
                <span class="block font-semibold tabular-nums">{{ format(firstItem) }}–{{ format(lastItem) }} <span class="font-normal text-muted-foreground">/ {{ format(total) }}</span></span>
                <span class="text-[10px] text-muted-foreground">Tracks</span>
            </div>
        </div>
        <div class="flex items-center gap-0.5">
            <Button variant="ghost" size="icon" class="size-7" title="First page" aria-label="First page" :disabled="page <= 1" @click="emit('page', 1)"><ChevronsLeft class="size-4" /></Button>
            <Button variant="ghost" size="icon" class="size-7" title="Previous page" aria-label="Previous page" :disabled="page <= 1" @click="emit('page', page - 1)"><ChevronLeft class="size-4" /></Button>
            <template v-for="number in numbers" :key="number">
                <span v-if="typeof number === 'string'" class="px-1 text-muted-foreground">…</span>
                <Button v-else :variant="number === page ? 'default' : 'ghost'" size="sm" class="h-7 min-w-7 px-1.5 tabular-nums" :aria-label="'Page ' + number" :aria-current="number === page ? 'page' : undefined" @click="emit('page', number)">{{ number }}</Button>
            </template>
            <Button variant="ghost" size="icon" class="size-7" title="Next page" aria-label="Next page" :disabled="page >= last" @click="emit('page', page + 1)"><ChevronRight class="size-4" /></Button>
            <Button variant="ghost" size="icon" class="size-7" title="Last page" aria-label="Last page" :disabled="page >= last" @click="emit('page', last)"><ChevronsRight class="size-4" /></Button>
        </div>
        <label class="flex items-center gap-1.5 text-muted-foreground">
            <span>Per page</span>
            <select aria-label="Tracks per page" :value="size" class="h-8 rounded-lg border bg-background px-2 font-semibold tabular-nums text-foreground" @change="emit('size', Number(($event.target as HTMLSelectElement).value))">
                <option v-for="option in mediaPageSizes" :key="option" :value="option">{{ option }}</option>
            </select>
        </label>
    </nav>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, ListFilter, LoaderCircle } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import { lastMediaPage, mediaPageNumbers, mediaPageSizes, parseMediaPage } from '@/lib/mediaPagination';

const props = defineProps<{ page: number; size: number; total: number; loading?: boolean }>();
const emit = defineEmits<{ page: [value: number]; size: [value: number] }>();
const last = computed(() => lastMediaPage(props.total, props.size));
const numbers = computed(() => mediaPageNumbers(props.page, last.value));
const firstItem = computed(() => props.total ? (props.page - 1) * props.size + 1 : 0);
const lastItem = computed(() => Math.min(props.page * props.size, props.total));
const { locale } = useLocalization();
const labels = computed(() => locale?.value === 'fa'
    ? { pagination: 'صفحه‌بندی موسیقی', tracks: 'ترک‌ها', first: 'صفحه اول', previous: 'صفحه قبل', next: 'صفحه بعد', last: 'صفحه آخر', page: 'صفحه', perPage: 'تعداد در صفحه', tracksPerPage: 'تعداد ترک در صفحه', go: 'برو', jump: 'رفتن به شماره صفحه' }
    : { pagination: 'Music pagination', tracks: 'Tracks', first: 'First page', previous: 'Previous page', next: 'Next page', last: 'Last page', page: 'Page', perPage: 'Per page', tracksPerPage: 'Tracks per page', go: 'Go', jump: 'Go to page' });
const format = (value: number) => value.toLocaleString(locale?.value);
const pageInput = ref('');
const target = computed(() => parseMediaPage(pageInput.value, last.value));
const canJump = computed(() => !props.loading && props.total > 0 && target.value !== null && target.value !== props.page);
watch([() => props.page, () => props.size, last], () => { pageInput.value = ''; });
function jump(): void {
    if (!canJump.value || target.value === null) return;
    const value = target.value;
    pageInput.value = '';
    emit('page', value);
}
</script>

<template>
    <nav :aria-label="labels.pagination" class="flex shrink-0 flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl border bg-linear-to-r from-primary/5 via-card to-card px-2.5 py-2 text-xs">
        <div class="flex min-w-0 items-center gap-2">
            <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><LoaderCircle v-if="loading" class="size-4 animate-spin" /><ListFilter v-else class="size-4" /></span>
            <div class="leading-tight">
                <span class="block font-semibold tabular-nums">{{ format(firstItem) }}–{{ format(lastItem) }} <span class="font-normal text-muted-foreground">/ {{ format(total) }}</span></span>
                <span class="text-[10px] text-muted-foreground">{{ labels.tracks }}</span>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-0.5">
            <Button variant="ghost" size="icon" class="size-7" :title="labels.first" :aria-label="labels.first" :disabled="page <= 1" @click="emit('page', 1)"><ChevronsLeft class="size-4" /></Button>
            <Button variant="ghost" size="icon" class="size-7" :title="labels.previous" :aria-label="labels.previous" :disabled="page <= 1" @click="emit('page', page - 1)"><ChevronLeft class="size-4" /></Button>
            <template v-for="number in numbers" :key="number">
                <span v-if="typeof number === 'string'" class="px-1 text-muted-foreground">…</span>
                <Button v-else :variant="number === page ? 'default' : 'ghost'" size="sm" class="h-7 min-w-7 px-1.5 tabular-nums" :aria-label="labels.page + ' ' + number" :aria-current="number === page ? 'page' : undefined" @click="emit('page', number)">{{ format(number) }}</Button>
            </template>
            <Button variant="ghost" size="icon" class="size-7" :title="labels.next" :aria-label="labels.next" :disabled="page >= last" @click="emit('page', page + 1)"><ChevronRight class="size-4" /></Button>
            <Button variant="ghost" size="icon" class="size-7" :title="labels.last" :aria-label="labels.last" :disabled="page >= last" @click="emit('page', last)"><ChevronsRight class="size-4" /></Button>
            <div class="ms-1 flex shrink-0 items-center gap-1">
                <input v-model="pageInput" type="text" inputmode="numeric" autocomplete="off" dir="ltr" :aria-label="labels.jump" :placeholder="format(page)" :title="labels.jump" :aria-invalid="pageInput.trim() !== '' && target === null" :disabled="loading || total === 0" class="h-7 w-14 rounded-md border bg-background px-1 text-center tabular-nums aria-invalid:border-destructive disabled:opacity-50" @keydown.enter.prevent="jump" />
                <Button type="button" variant="outline" size="sm" class="h-7 px-2" :disabled="!canJump" @click="jump">{{ labels.go }}</Button>
            </div>
        </div>
        <label class="flex items-center gap-1.5 text-muted-foreground">
            <span>{{ labels.perPage }}</span>
            <select :aria-label="labels.tracksPerPage" :value="size" class="h-8 rounded-lg border bg-background px-2 font-semibold tabular-nums text-foreground" @change="emit('size', Number(($event.target as HTMLSelectElement).value))">
                <option v-for="option in mediaPageSizes" :key="option" :value="option">{{ option }}</option>
            </select>
        </label>
    </nav>
</template>

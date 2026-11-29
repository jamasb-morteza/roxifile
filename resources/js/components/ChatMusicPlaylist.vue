<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { AudioLines, CheckCircle2, CloudDownload, Crosshair, ListMusic, LoaderCircle, Music2, Pause, Play, RefreshCw, Search, Trash2, WifiOff, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { musicRequest, type ChatTrack } from '@/lib/chatMusic';

const props = defineProps<{ id: number; name: string; offline: boolean; connected: boolean; offlineReady: boolean; offlineUrl: string; initialSync: boolean; currentId: number | null; playing: boolean }>();
const emit = defineEmits<{ play: [id: number, tracks: ChatTrack[]]; remove: []; ready: []; toggleOffline: [] }>();
const tracks = ref<ChatTrack[]>([]);
const search = ref('');
const searchOpen = ref(false);
const searchBox = ref<HTMLElement | null>(null);
async function toggleSearch() {
    searchOpen.value = !searchOpen.value;
    if (!searchOpen.value) {
        search.value = '';
        return;
    }
    await nextTick();
    searchBox.value?.querySelector('input')?.focus();
}
const loading = ref(false);
const syncing = ref(false);
const error = ref('');
const complete = ref<boolean | null>(null);
const confirmDelete = ref(false);
const paused = ref(false);
const count = ref(0);
const pendingFocus = ref<number | null>(null);
const list = ref<HTMLElement | null>(null);
const dateFormatter = new Intl.DateTimeFormat(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
function date(value?: number | null): string {
    return value ? dateFormatter.format(new Date(value * 1000)) : '—';
}
async function focusTrack(id: number) {
    pendingFocus.value = id;
    search.value = '';
    await nextTick();
    const row = list.value?.querySelector<HTMLElement>('[data-chat-track-id="' + id + '"]');
    const viewport = list.value;
    if (!row || !viewport) return;
    viewport.scrollTo({ top: viewport.scrollTop + row.getBoundingClientRect().top - viewport.getBoundingClientRect().top - (viewport.clientHeight - row.offsetHeight) / 2, behavior: 'instant' });
    row.focus({ preventScroll: true });
    pendingFocus.value = null;
}
watch(tracks, () => { if (pendingFocus.value !== null) void focusTrack(pendingFocus.value); }, { flush: 'post' });
defineExpose({ focusTrack });

const controller = new AbortController();
const filtered = computed(() => tracks.value.filter(track => [track.name, track.details?.title, track.details?.artist].join(' ').toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
function duration(seconds?: number | null) {
    if (seconds == null) return '—';
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}
async function load() {
    loading.value = true;
    try {
        const result = await musicRequest<{ tracks: ChatTrack[]; complete: boolean }>('/media/chat-playlists/' + props.id + '/tracks', undefined, controller.signal);
        tracks.value = result.tracks;
        count.value = result.tracks.length;
        complete.value = result.complete;
    } catch (e) {
        if (!controller.signal.aborted) error.value = (e as Error).message;
    } finally { loading.value = false; }
}
async function sync() {
    if (syncing.value || props.offline) return;
    syncing.value = true;
    paused.value = false;
    error.value = '';
    try {
        let page = 0;
        while (!controller.signal.aborted && !paused.value && !props.offline) {
            const result = await musicRequest<{complete: boolean; count: number}>('/media/chat-playlists/' + props.id + '/sync', {}, controller.signal);
            complete.value = result.complete;
            count.value = result.count;
            page++;
            if (result.complete || page % 5 === 0) await load();
            if (result.complete || props.offline || paused.value) break;
            // Respect the server's 30 requests per minute limit.
            await new Promise(resolve => setTimeout(resolve, 2200));
        }
        if (!controller.signal.aborted) await load();
    } catch (e) {
        if (!controller.signal.aborted) error.value = (e as Error).message;
    } finally { syncing.value = false; emit('ready'); }
}
onMounted(async () => {
    if (props.offline) return;
    await load();
    if ((props.initialSync || complete.value === false) && !controller.signal.aborted) await sync();
});
onBeforeUnmount(() => controller.abort());
</script>
<template>
    <section class="flex min-h-0 min-w-0 flex-1 flex-col gap-2">
        <header class="flex shrink-0 flex-wrap items-center gap-2 rounded-xl border bg-linear-to-br from-primary/10 via-card to-card px-3 py-2">
            <div class="flex min-w-0 flex-1 items-center gap-2.5">
                <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><ListMusic class="size-5" /></span>
                <div class="min-w-0">
                    <h2 class="truncate text-lg font-semibold leading-tight" :title="name">{{ name }}</h2>
                    <div class="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                        <span class="whitespace-nowrap tabular-nums">{{ count.toLocaleString() }} tracks</span>
                        <span aria-hidden="true">·</span>
                        <span role="status" class="inline-flex min-w-0 items-center gap-1 whitespace-nowrap" :title="syncing ? 'Scanning Telegram history; older messages are still being checked' : complete === false ? 'History sync incomplete — continue to discover older tracks' : complete === true ? 'History sync complete' : 'Telegram music'">
                            <LoaderCircle v-if="syncing || loading" class="size-3 shrink-0 animate-spin text-primary" />
                            <CheckCircle2 v-else-if="complete === true" class="size-3 shrink-0 text-emerald-500" />
                            <RefreshCw v-else-if="complete === false" class="size-3 shrink-0 text-amber-500" />
                            <span class="truncate">{{ paused && syncing ? 'Pausing…' : syncing ? 'Syncing…' : loading ? 'Loading…' : complete === false ? 'Incomplete' : complete === true ? 'Synced' : 'Telegram' }}</span>
                        </span>
                    </div>
                </div>
            </div>
            <div class="flex min-w-0 flex-wrap items-center gap-1">
                <div class="flex min-w-0 items-center rounded-lg border border-transparent" :class="searchOpen && 'border-input bg-background/70'">
                    <Button variant="ghost" size="icon" class="size-8 shrink-0" aria-label="Search music" title="Search music" :aria-expanded="searchOpen" aria-controls="chat-music-search" @click="toggleSearch"><Search class="size-4" /></Button>
                    <div id="chat-music-search" ref="searchBox" class="min-w-0 overflow-hidden transition-[width] duration-200 motion-reduce:transition-none" :class="searchOpen ? 'w-[min(38vw,15rem)]' : 'w-0'" :inert="!searchOpen">
                        <Input v-model="search" aria-label="Search music in playlist" placeholder="Find music…" class="h-8 border-0 bg-transparent px-1 shadow-none focus-visible:ring-0" @keydown.esc.prevent="toggleSearch" />
                    </div>
                    <Button v-if="searchOpen" variant="ghost" size="icon" class="size-7 shrink-0" aria-label="Close search" title="Close search" @click="toggleSearch"><X class="size-3.5" /></Button>
                </div>
                <div class="mx-0.5 h-5 w-px bg-border" aria-hidden="true" />
                <Button size="icon" class="size-8" aria-label="Play all" title="Play all" :disabled="offline || !filtered.length" @click="emit('play', filtered[0].id, filtered)"><Play class="size-4" /></Button>
                <Button v-if="syncing" variant="ghost" size="icon" class="size-8" aria-label="Pause sync" title="Pause sync" :disabled="paused" @click="paused = true"><Pause class="size-4" /></Button>
                <Button v-else variant="ghost" size="icon" class="size-8" :aria-label="complete === false ? 'Continue sync' : 'Sync music'" :title="complete === false ? 'Continue sync' : 'Sync music'" :disabled="offline || loading" @click="sync"><RefreshCw class="size-4" /></Button>
                <Button variant="ghost" size="icon" class="size-8" aria-label="Focus current track" title="Focus current track" :disabled="currentId === null || !tracks.some(t => t.id === currentId)" @click="currentId !== null && focusTrack(currentId)"><Crosshair class="size-4" /></Button>
                <Button variant="ghost" size="icon" class="size-8" aria-label="Offline mode" title="Toggle offline mode" :aria-pressed="offline" :class="offline && 'bg-primary/15 text-primary'" :disabled="!connected" @click="emit('toggleOffline')"><WifiOff class="size-4" /></Button>
                <Button v-if="offlineReady" variant="ghost" size="icon" class="size-8" as-child><a :href="offlineUrl" aria-label="Open offline player" title="Open offline player"><CloudDownload class="size-4" /></a></Button>
                <Button variant="ghost" size="icon" class="size-8 hover:text-destructive" aria-label="Delete playlist" title="Delete playlist" :disabled="syncing || offline" @click="confirmDelete = !confirmDelete"><Trash2 class="size-4" /></Button>
            </div>
        </header>
        <div v-if="confirmDelete" class="flex shrink-0 flex-wrap items-center gap-2 rounded-lg border p-2 text-sm"><span class="flex-1">Remove this playlist? Telegram messages will remain untouched.</span><Button variant="outline" size="sm" @click="confirmDelete = false">Cancel</Button><Button variant="destructive" size="sm" @click="emit('remove'); confirmDelete = false">Delete playlist</Button></div>
        <p v-if="offline" class="shrink-0 rounded-lg border p-2 text-xs text-muted-foreground">Connect to the internet to stream or sync Telegram music.</p>
        <p v-if="error" role="alert" class="shrink-0 rounded-lg border border-destructive/30 p-2 text-xs text-destructive">{{ error }}</p>
        <div ref="list" role="region" aria-label="Telegram music tracks" tabindex="0" class="max-h-[60dvh] min-h-0 min-w-0 flex-1 divide-y lg:max-h-none overflow-x-hidden overflow-y-auto overscroll-y-contain rounded-xl border [scrollbar-gutter:stable] focus-visible:outline-primary">
            <button v-for="track in filtered" :key="track.id" :data-chat-track-id="track.id" :aria-current="currentId === track.id ? 'true' : undefined" type="button" :disabled="offline" class="group flex w-full scroll-m-24 items-center gap-3 p-3 text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary disabled:opacity-50" :class="currentId === track.id && 'bg-primary/10 text-primary'" @click="emit('play', track.id, filtered)">
                <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><AudioLines v-if="currentId === track.id && playing" class="size-5 motion-safe:animate-pulse" aria-label="Playing" /><template v-else><Music2 class="size-5 group-hover:hidden" /><Play class="hidden size-5 group-hover:block" /></template></span>
                <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium">{{ track.details?.title || track.name }}</span><span class="block truncate text-xs text-muted-foreground">{{ track.details?.artist || track.name }}</span></span>
                <span class="shrink-0 text-xs tabular-nums text-muted-foreground" title="Telegram message publication date">{{ date(track.published_at) }}</span>
                <span class="text-xs tabular-nums text-muted-foreground">{{ duration(track.details?.duration) }}</span><AudioLines v-if="currentId === track.id && playing" class="size-4 text-primary motion-safe:animate-pulse" /><Play v-else class="size-4 text-muted-foreground" />
            </button>
            <p v-if="!filtered.length && !loading && !syncing" class="p-10 text-center text-sm text-muted-foreground">{{ search ? 'No matching tracks.' : 'No music yet. Sync this chat to discover tracks.' }}</p>
        </div>
    </section>
</template>

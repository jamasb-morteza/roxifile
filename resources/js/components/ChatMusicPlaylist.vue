<script setup lang="ts">
import OfflinePinButton from '@/components/OfflinePinButton.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { AudioLines, CheckCircle2, CloudDownload, Crosshair, Ellipsis, Radio, ListPlus, ListMusic, LoaderCircle, Music2, Pause, Play, RefreshCw, Search, Share2, Trash2, Tag, WifiOff, X } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { DropdownMenu, DropdownMenuTrigger, DropdownMenuContent, DropdownMenuItem } from '@/components/ui/dropdown-menu';
import type { MediaPlaylist, MediaTag } from '@/lib/browserDownloads';
import MediaPagination from '@/components/MediaPagination.vue';
import MediaTrackPreferences from '@/components/MediaTrackPreferences.vue';
import MediaDownloadProgress from '@/components/MediaDownloadProgress.vue';
import { mediaPageSize } from '@/lib/mediaPagination';
import { chatPlaybackId, musicRequest, type ChatTrack, type ChatTrackPage, type ChatQueueTrack } from '@/lib/chatMusic';

const props = defineProps<{ account?: number; id: number; name: string; offline: boolean; connected: boolean; offlineReady: boolean; offlineUrl: string; initialSync: boolean; currentId: number | null; playing: boolean; savedIds: ReadonlySet<number>; downloading: boolean; downloadId?: number; downloadPercent?: number; cancellingDownload?: boolean; destinations: MediaPlaylist[]; mutating: boolean; tagOptions: MediaTag[]; playlistTags: MediaTag[]; preferencePending: boolean }>();
const emit = defineEmits<{ play: [id: number, tracks: ChatQueueTrack[]]; remove: []; ready: []; toggleOffline: []; catalog: [id: number, tracks: ChatTrack[], count: number]; download: [track: ChatTrack]; add: [track: ChatTrack, playlist: number]; removeOffline: [track: ChatTrack]; cancelDownload: []; editTags: [track: ChatTrack]; editPlaylistTags: []; share: []; preference: [id: number, changes: { favorite?: boolean; rating?: number | null }] }>();
const { t } = useLocalization();
const tracks = shallowRef<ChatTrack[]>([]);
const page = ref(1);
const perPage = ref(50);
const total = ref(0);
const appliedSearch = ref('');
const tagId = ref<number | null>(null);
const preparing = ref(false);
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let pendingLoad: AbortController | undefined;
let pendingQueue: AbortController | undefined;
let cachedQueue: { search: string; count: number; rows: ChatQueueTrack[] } | undefined;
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
const list = ref<HTMLElement | null>(null);
const dateFormatter = new Intl.DateTimeFormat(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
function date(value?: number | null): string {
    return value ? dateFormatter.format(new Date(value * 1000)) : '—';
}
async function focusTrack(id: number) {
    clearTimeout(searchTimer);
    search.value = '';
    appliedSearch.value = '';
    tagId.value = null;
    if (!await load(id)) return;
    await nextTick();
    const row = list.value?.querySelector<HTMLElement>('[data-chat-track-id="' + id + '"]');
    const viewport = list.value;
    if (!row || !viewport) return;
    viewport.scrollTo({ top: viewport.scrollTop + row.getBoundingClientRect().top - viewport.getBoundingClientRect().top - (viewport.clientHeight - row.offsetHeight) / 2, behavior: 'instant' });
    row.focus({ preventScroll: true });
}
async function refreshTags() { cachedQueue = undefined; await load(); }
defineExpose({ focusTrack, refreshTags, sync });

const controller = new AbortController();
const filtered = computed(() => tracks.value);
function changeTag(): void {
    pendingQueue?.abort();
    cachedQueue = undefined;
    page.value = 1;
    void load(undefined, true);
}
function changePage(value: number): void {
    page.value = value;
    void load(undefined, true);
}
function changeSize(value: number): void {
    perPage.value = mediaPageSize(value);
    page.value = 1;
    try { localStorage.setItem('roxifile.media-page-size', String(perPage.value)); } catch {}
    void load(undefined, true);
}
watch(search, (value) => {
    clearTimeout(searchTimer);
    if (value.trim() === appliedSearch.value) return;
    searchTimer = setTimeout(() => {
        appliedSearch.value = value.trim();
        page.value = 1;
        void load(undefined, true);
    }, 300);
});
async function playTrack(id: number): Promise<void> {
    if (preparing.value || loading.value) return;
    const params = new URLSearchParams({ search: appliedSearch.value });
    if (tagId.value !== null) params.set('tag_id', String(tagId.value));
    const query = params.toString();
    preparing.value = true;
    error.value = '';
    const request = new AbortController();
    pendingQueue = request;
    try {
        if (!cachedQueue || cachedQueue.search !== query || cachedQueue.count !== count.value) {
            const result = await musicRequest<{queue: ChatQueueTrack[]}>('/media/chat-playlists/' + props.id + '/queue?' + query, undefined, request.signal);
            cachedQueue = { search: query, count: count.value, rows: result.queue };
        }
        if (!request.signal.aborted) emit('play', id, cachedQueue.rows);
    } catch (e) {
        if (!request.signal.aborted) error.value = (e as Error).message;
    } finally {
        if (pendingQueue === request) { pendingQueue = undefined; preparing.value = false; }
    }
}
function duration(seconds?: number | null) {
    if (seconds == null) return '—';
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}
async function load(focusId?: number, resetScroll = false, silent = false): Promise<boolean> {
    if (controller.signal.aborted || props.offline) return false;
    if (silent && pendingLoad) return false;
    pendingLoad?.abort();
    const request = new AbortController();
    pendingLoad = request;
    if (!silent) { loading.value = true; error.value = ''; }
    const params = new URLSearchParams({ page: String(page.value), per_page: String(perPage.value), search: appliedSearch.value });
    if (tagId.value !== null) params.set('tag_id', String(tagId.value));
    if (focusId !== undefined) params.set('focus_id', String(focusId));
    try {
        const result = await musicRequest<ChatTrackPage>('/media/chat-playlists/' + props.id + '/tracks?' + params, undefined, request.signal);
        if (request.signal.aborted || pendingLoad !== request) return false;
        if (count.value !== result.count) cachedQueue = undefined;
        tracks.value = result.tracks;
        count.value = result.count;
        total.value = result.total;
        page.value = result.page;
        complete.value = result.complete;
        emit('catalog', props.id, tracks.value, count.value);
        if (resetScroll) list.value?.scrollTo({top: 0});
        return true;
    } catch (e) {
        if (!request.signal.aborted) error.value = (e as Error).message;
        return false;
    } finally {
        if (pendingLoad === request) { pendingLoad = undefined; loading.value = false; }
    }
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
            if (result.complete || page % 5 === 0) await load(undefined, false, true);
            if (result.complete || props.offline || paused.value) break;
            // Respect the server's 30 requests per minute limit.
            await new Promise(resolve => setTimeout(resolve, 2200));
        }
        if (!controller.signal.aborted) await load(undefined, false, true);
    } catch (e) {
        if (!controller.signal.aborted) error.value = (e as Error).message;
    } finally { syncing.value = false; emit('ready'); }
}
onMounted(async () => {
    if (props.offline) return;
    try { perPage.value = mediaPageSize(localStorage.getItem('roxifile.media-page-size')); } catch {}
    await load();
    if ((props.initialSync || complete.value === false) && !controller.signal.aborted) await sync();
});
onBeforeUnmount(() => { controller.abort(); pendingLoad?.abort(); pendingQueue?.abort(); clearTimeout(searchTimer); });
</script>
<template>
    <section class="flex min-h-0 min-w-0 flex-1 flex-col gap-2">
        <header class="flex shrink-0 flex-wrap items-center gap-2 rounded-xl border bg-linear-to-br from-primary/10 via-card to-card px-3 py-2">
            <div class="flex min-w-0 flex-1 items-center gap-2.5">
                <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><Radio class="size-5 text-sky-400" /></span>
                <div class="min-w-0">
                    <h2 class="truncate text-lg font-semibold leading-tight" :title="name">{{ name }}</h2>
                    <div class="flex items-center gap-1.5 text-[11px] text-muted-foreground">
                        <span class="rounded-full border border-primary/20 bg-primary/10 px-2 py-0.5 font-semibold text-primary whitespace-nowrap tabular-nums">{{ count.toLocaleString() }} tracks</span>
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
                <select v-if="tagOptions.length" v-model="tagId" class="bg-background h-8 max-w-36 rounded-md border px-2 text-xs" aria-label="Filter tracks by tag" :disabled="offline" @change="changeTag">
                    <option :value="null">All tags</option>
                    <option v-for="tag in tagOptions" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                </select>
                <Button variant="ghost" size="icon" class="size-8" aria-label="Playlist tags" title="Playlist tags" :disabled="offline" @click="emit('editPlaylistTags')"><Tag class="size-4" /></Button>
                <Button v-if="!offline" variant="ghost" size="icon" class="size-8" :aria-label="t('Share playlist')" :title="t('Share playlist')" @click="emit('share')"><Share2 class="size-4" /></Button>
                <div class="mx-0.5 h-5 w-px bg-border" aria-hidden="true" />
                <Button size="icon" class="size-8" aria-label="Play all" title="Play all" :disabled="offline || loading || preparing || !filtered.length" @click="playTrack(filtered[0].id)"><LoaderCircle v-if="preparing" class="size-4 animate-spin" /><Play v-else class="size-4" /></Button>
                <Button v-if="syncing" variant="ghost" size="icon" class="size-8" aria-label="Pause sync" title="Pause sync" :disabled="paused" @click="paused = true"><Pause class="size-4" /></Button>
                <Button v-else variant="ghost" size="icon" class="size-8" :aria-label="complete === false ? 'Continue sync' : 'Sync music'" :title="complete === false ? 'Continue sync' : 'Sync music'" :disabled="offline || loading" @click="sync"><RefreshCw class="size-4" /></Button>
                <Button variant="ghost" size="icon" class="size-8" aria-label="Focus current track" title="Focus current track" :disabled="currentId === null || loading" @click="currentId !== null && focusTrack(currentId)"><Crosshair class="size-4" /></Button>
                <Button variant="ghost" size="icon" class="size-8" aria-label="Offline mode" title="Toggle offline mode" :aria-pressed="offline" :class="offline && 'bg-primary/15 text-primary'" :disabled="!connected" @click="emit('toggleOffline')"><WifiOff class="size-4" /></Button>
                <Button v-if="offlineReady" variant="ghost" size="icon" class="size-8" as-child><a :href="offlineUrl" aria-label="Open offline player" title="Open offline player"><CloudDownload class="size-4" /></a></Button>
                <Button variant="ghost" size="icon" class="size-8 hover:text-destructive" aria-label="Delete playlist" title="Delete playlist" :disabled="syncing || offline" @click="confirmDelete = !confirmDelete"><Trash2 class="size-4" /></Button>
            </div>
        </header>
        <div v-if="playlistTags.length" class="flex flex-wrap gap-1">
            <span v-for="tag in playlistTags" :key="tag.id" class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs"><span v-if="tag.color" class="size-2 rounded-full" :style="{ backgroundColor: tag.color }" />{{ tag.name }}</span>
        </div>
        <div v-if="confirmDelete" class="flex shrink-0 flex-wrap items-center gap-2 rounded-lg border p-2 text-sm"><span class="flex-1">Remove this playlist? Telegram messages will remain untouched.</span><Button variant="outline" size="sm" @click="confirmDelete = false">Cancel</Button><Button variant="destructive" size="sm" @click="emit('remove'); confirmDelete = false">Delete playlist</Button></div>
        <p v-if="offline" class="shrink-0 rounded-lg border p-2 text-xs text-muted-foreground">Connect to the internet to stream or sync Telegram music.</p>
        <div v-if="downloading && !filtered.some(track => chatPlaybackId(track.id) === downloadId)" class="flex shrink-0 items-center justify-end gap-2 text-xs text-muted-foreground" role="status">
            <LoaderCircle class="size-3 animate-spin text-primary" /> Saving a track outside this view
            <Button variant="ghost" size="icon" class="size-6" aria-label="Cancel download" title="Cancel download" :disabled="cancellingDownload" @click="emit('cancelDownload')"><X class="size-3.5" /></Button>
        </div>
        <p v-if="error" role="alert" class="shrink-0 rounded-lg border border-destructive/30 p-2 text-xs text-destructive">{{ error }}</p>
        <div v-if="loading && !tracks.length" class="flex min-h-0 flex-1 items-center justify-center gap-2 rounded-xl border text-sm text-muted-foreground"><LoaderCircle class="size-5 animate-spin text-primary" /> Loading music…</div>
        <div v-else ref="list" role="region" aria-label="Telegram music tracks" tabindex="0" class="max-h-[60dvh] min-h-0 min-w-0 flex-1 divide-y lg:max-h-none overflow-x-hidden overflow-y-auto overscroll-y-contain rounded-xl border [scrollbar-gutter:stable] focus-visible:outline-primary">
            <div v-for="track in filtered" :key="track.id" :data-chat-track-id="track.id" :aria-current="currentId === track.id ? 'true' : undefined" tabindex="-1" class="group flex flex-col px-2 hover:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary" :class="currentId === track.id && 'bg-primary/10 text-primary'">
                <div class="flex min-w-0 flex-wrap items-center gap-1">
                <button type="button" class="flex min-w-0 flex-1 items-center gap-3 py-2 text-start" :disabled="offline || loading || preparing" @click="playTrack(track.id)">
                    <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><AudioLines v-if="currentId === track.id && playing" class="size-5 motion-safe:animate-pulse" aria-label="Playing" /><template v-else><Music2 class="size-5 group-hover:hidden" /><Play class="hidden size-5 group-hover:block" /></template></span>
                    <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium">{{ track.details?.title || track.name }}</span><span class="block truncate text-xs text-muted-foreground">{{ track.details?.artist || track.name }}</span></span>
                    <span class="shrink-0 text-xs tabular-nums text-muted-foreground" title="Telegram message publication date">{{ date(track.published_at) }}</span>
                    <span class="shrink-0 inline-flex items-center gap-1 text-xs tabular-nums text-muted-foreground" title="Play count"><Play class="size-3" />{{ (track.play_count ?? 0).toLocaleString() }}</span>
                    <span class="w-9 shrink-0 text-end text-xs tabular-nums text-muted-foreground">{{ duration(track.details?.duration) }}</span>
                </button>
                <MediaTrackPreferences :favorite="track.favorite ?? false" :rating="track.rating ?? null" :disabled="offline || preferencePending"
                    @favorite="value => emit('preference', track.id, { favorite: value })"
                    @rating="value => emit('preference', track.id, { rating: value })" />
                <OfflinePinButton v-if="!offline && account" :account="account" kind="chat" :id="track.id" compact />
                <Button variant="ghost" size="icon" class="size-8 shrink-0" :class="savedIds.has(chatPlaybackId(track.id)) && 'text-emerald-500'" :disabled="offline || downloading || savedIds.has(chatPlaybackId(track.id))" :aria-label="savedIds.has(chatPlaybackId(track.id)) ? 'Saved offline' : 'Save offline'" :title="savedIds.has(chatPlaybackId(track.id)) ? 'Saved offline' : 'Save offline'" @click="emit('download', track)">
                    <CheckCircle2 v-if="savedIds.has(chatPlaybackId(track.id))" class="size-4" /><LoaderCircle v-else-if="downloadId === chatPlaybackId(track.id)" class="size-4 animate-spin" /><CloudDownload v-else class="size-4" />
                </Button>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child><Button variant="ghost" size="icon" class="size-8 shrink-0" aria-label="Add to playlist" title="Track actions" :disabled="offline || mutating"><Ellipsis class="size-4" /></Button></DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="max-h-72 overflow-y-auto min-w-48">
                        <DropdownMenuItem @select="emit('editTags', track)"><Tag class="size-4" /> Manage tags</DropdownMenuItem>
                        <div class="px-2 py-1.5 text-xs font-medium text-muted-foreground">Add to playlist</div>
                        <DropdownMenuItem v-for="playlist in destinations" :key="playlist.id" :disabled="playlist.chat_track_ids?.includes(track.id)" @select="emit('add', track, playlist.id)"><ListPlus class="size-4" /><span class="flex-1 truncate">{{ playlist.name }}</span><CheckCircle2 v-if="playlist.chat_track_ids?.includes(track.id)" class="size-4 text-emerald-500" /></DropdownMenuItem>
                        <DropdownMenuItem v-if="!destinations.length" disabled>Create a manual playlist first</DropdownMenuItem>
                        <DropdownMenuItem v-if="savedIds.has(chatPlaybackId(track.id))" @select="emit('removeOffline', track)"><Trash2 class="size-4" /> Remove offline copy</DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
                </div>
                <div v-if="track.tags?.length" class="flex flex-wrap gap-1 pb-2 ps-12">
                    <span v-for="tag in track.tags" :key="tag.id" class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs"><span v-if="tag.color" class="size-2 rounded-full" :style="{ backgroundColor: tag.color }" />{{ tag.name }}</span>
                </div>
                <MediaDownloadProgress v-if="downloading && downloadId === chatPlaybackId(track.id)" :percent="downloadPercent" :cancelling="cancellingDownload" class="mb-2" @cancel="emit('cancelDownload')" />
            </div>
            <p v-if="!filtered.length && !loading && !syncing" class="p-10 text-center text-sm text-muted-foreground">{{ search || tagId !== null ? 'No matching tracks.' : 'No music yet. Sync this chat to discover tracks.' }}</p>
        </div>
        <MediaPagination :page="page" :size="perPage" :total="total" :loading="loading" @page="changePage" @size="changeSize" />
    </section>
</template>

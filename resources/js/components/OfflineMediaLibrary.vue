<script setup lang="ts">
import {
    AudioLines,
    Download,
    Film,
    ListMusic,
    Heart,
    Music2,
    Radio,
    Play,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { translate } from '@/lib/localization.js';
import { pinChanged, readPins } from '@/lib/offlinePinState';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import MediaThemePicker from './MediaThemePicker.vue';
import MediaPagination from './MediaPagination.vue';
import { lastMediaPage, mediaPageSize } from '@/lib/mediaPagination';
import type { MediaTheme } from '@/lib/mediaTheme';
import MediaPlayback from '@/components/MediaPlayback.vue';
import {
    browserAccount,
    browserLogoutEpoch,
    cachedMediaPlaylists,
    listBrowserCopies,
    onBrowserCopiesChanged,
    type BrowserCopy,
} from '@/lib/browserDownloads';

import { playlistPlaybackIds } from '@/lib/chatMusic';
import { playableMediaCopies } from '@/lib/mediaDownloads';
import {
    syncMediaPlayback,
    queueMediaPlayback,
} from '@/lib/mediaPlaybackHistory';
import { playback } from '@/routes/media/tracks';
import { playback as chatPlayback } from '@/routes/media/chat-tracks';

const props = defineProps<{ account: number }>();
// The standalone offline shell is a Vue app without an Inertia page.
const favoritesLabel = translate('Favorites', document.documentElement.lang === 'fa' ? 'fa' : 'en');
const mediaTheme = ref<MediaTheme>('default');
const player = ref<InstanceType<typeof MediaPlayback> | null>(null);
let logoutEpoch = browserLogoutEpoch(props.account);
const copies = ref<BrowserCopy[]>([]);
const playlists = ref(cachedMediaPlaylists(props.account));
const selected = ref<number | 'favorites' | null>(null);
const favoriteMembers = ref<number[] | null>(null);
function refreshFavorites(): void {
    try {
        const pin = readPins(props.account).pins.find(pin => pin.kind === 'favorites');
        favoriteMembers.value = pin?.members ?? null;
    } catch { favoriteMembers.value = null; }
    playlists.value = cachedMediaPlaylists(props.account);
    if (selected.value === 'favorites' && favoriteMembers.value === null) selected.value = null;
}
const savedIds = computed(() => new Set(playableMediaCopies(copies.value).map(copy => copy.id)));
const tracks = computed(() => {
    const media = playableMediaCopies(copies.value);
    if (selected.value === null) return media;
    const playlist = playlists.value.find((playlist) => playlist.id === selected.value);
    const ids = selected.value === 'favorites' ? favoriteMembers.value ?? [] : playlist ? playlistPlaybackIds(playlist) : [];
    const byId = new Map(media.map((copy) => [copy.id, copy]));
    return ids.flatMap((id) => byId.get(id) ?? []);
});
const page = ref(1);
const perPage = ref(50);
const pageTracks = computed(() => tracks.value.slice((page.value - 1) * perPage.value, page.value * perPage.value));
watch(selected, () => { page.value = 1; });
watch(() => tracks.value.length, total => { page.value = Math.min(page.value, lastMediaPage(total, perPage.value)); });
function changeSize(size: number): void {
    perPage.value = mediaPageSize(size);
    page.value = 1;
    try { localStorage.setItem('roxifile.media-page-size', String(perPage.value)); } catch {}
}
let unsubscribe: (() => void) | undefined;
async function syncHistory(): Promise<void> {
    try {
        await syncMediaPlayback(window.localStorage, props.account, (fileId) =>
            fileId < 0 ? chatPlayback.url(-fileId) : playback.url(fileId),
        );
    } catch {
        // Offline playback remains available if history cannot be synchronized.
    }
}
function recordPlayback(fileId: number, eventId: string = crypto.randomUUID(), listenedMs = 0): void {
    try {
        queueMediaPlayback(window.localStorage, props.account, {
            fileId,
            eventId,
            listenedMs,
        });
    } catch {
        return;
    }
    void syncHistory();
}
let refreshGeneration=0;
async function refresh(): Promise<void> {
    const generation=++refreshGeneration;
    const account=props.account;
    if (browserAccount() !== props.account) {
        player.value?.stop();
        copies.value = [];
        playlists.value = [];
        favoriteMembers.value = null;
        return;
    }
    const epoch = browserLogoutEpoch(props.account);
    if (epoch !== logoutEpoch) {
        logoutEpoch = epoch;
        player.value?.stop();
    }
    const rows=await listBrowserCopies(account).catch(()=>[]);
    if(generation!==refreshGeneration||props.account!==account||browserAccount()!==account||browserLogoutEpoch(account)!==epoch)return;
    copies.value=rows;
    playlists.value = cachedMediaPlaylists(props.account);
    refreshFavorites();
}
onMounted(() => {
    try { perPage.value = mediaPageSize(localStorage.getItem('roxifile.media-page-size')); } catch {}
    unsubscribe = onBrowserCopiesChanged(() => void refresh());
    window.addEventListener(pinChanged,refreshFavorites);
    void refresh();
    window.addEventListener('online', syncHistory);
    window.addEventListener('focus', refresh);
    void syncHistory();
});
onBeforeUnmount(() => {
    unsubscribe?.();
    window.removeEventListener(pinChanged,refreshFavorites);
    window.removeEventListener('online', syncHistory);
    window.removeEventListener('focus', refresh);
});
</script>

<template>
    <section
        :data-media-theme="mediaTheme"
        class="grid gap-3 text-zinc-100 md:grid-cols-[15rem_minmax(0,1fr)]"
        aria-label="Offline media player"
    >
        <aside
            class="space-y-4 rounded-2xl border border-white/10 bg-[var(--media-theme-hero,#151a18)] p-4"
        >
            <h2 class="flex items-center gap-2 font-semibold">
                <ListMusic
                    class="size-5 text-[var(--media-theme-highlight,var(--color-emerald-300))]"
                />
                Your library
            </h2>
            <MediaThemePicker v-model="mediaTheme" :account="account" />
            <nav
                class="flex gap-2 overflow-x-auto md:flex-col"
                aria-label="Playlists"
            >
                <button
                    type="button"
                    class="flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-white/10"
                    :class="{
                        'bg-white/10 text-[var(--media-theme-highlight,var(--color-emerald-300))]':
                            selected === null,
                    }"
                    :aria-pressed="selected === null"
                    @click="selected = null"
                >
                    <Download class="size-4" /> All saved media
                </button>
                <button v-if="favoriteMembers !== null" type="button" class="flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-white/10" :class="selected === 'favorites' && 'bg-white/10 text-[var(--media-theme-highlight,var(--color-emerald-300))]'" :aria-pressed="selected === 'favorites'" @click="selected = 'favorites'">
                    <Heart class="size-4" /> {{ favoritesLabel }}
                    <span class="rounded-full border border-white/10 bg-white/10 px-2 py-0.5 text-xs tabular-nums">{{ favoriteMembers.filter(id=>savedIds.has(id)).length }}</span>
                </button>
                <button
                    v-for="playlist in playlists"
                    :key="playlist.id"
                    type="button"
                    class="flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-white/10"
                    :class="{
                        'bg-white/10 text-[var(--media-theme-highlight,var(--color-emerald-300))]':
                            selected === playlist.id,
                    }"
                    :aria-pressed="selected === playlist.id"
                    @click="selected = playlist.id"
                >
                    <Radio v-if="playlist.media_source_id" class="size-4 shrink-0 text-sky-400" aria-label="Telegram synced" /><ListMusic v-else class="size-4 shrink-0" /><span class="min-w-0 flex-1 truncate">{{ playlist.name }}</span>
                    <span class="rounded-full border border-white/10 bg-white/10 px-2 py-0.5 text-xs tabular-nums" title="Saved offline tracks">{{ playlistPlaybackIds(playlist).filter(id => savedIds.has(id)).length }}</span>
                </button>
            </nav>
        </aside>
        <div
            class="min-w-0 space-y-4 overflow-hidden rounded-2xl border border-white/10 bg-[var(--media-theme-hero,#101412)] p-3 sm:p-5"
        >
            <header
                class="flex items-end gap-4 rounded-xl bg-linear-to-br from-[var(--media-theme-hero,var(--color-emerald-800))] to-[#182520] p-5 sm:p-8"
            >
                <div
                    class="grid size-14 shrink-0 place-items-center rounded-xl bg-[var(--media-theme-highlight,var(--color-emerald-300))] text-emerald-950 sm:size-20"
                >
                    <AudioLines class="size-7 sm:size-9" />
                </div>
                <div class="min-w-0">
                    <p class="text-sm text-emerald-100">Offline Media Player</p>
                    <h1 class="truncate text-2xl font-bold sm:text-4xl">
                        {{
                            selected === 'favorites' ? favoritesLabel : playlists.find(
                                (playlist) => playlist.id === selected,
                            )?.name ?? 'All saved media'
                        }}
                    </h1>
                </div>
            </header>
            <MediaPlayback
                ref="player"
                :account="account"
                :tracks="tracks"
                :playlist-id="typeof selected === 'number' ? selected : null"
                @resumed="id => { if (playlists.some(playlist => playlist.id === id)) selected = id; }"
                :copies="copies"
                offline
                @played="recordPlayback"
                @listened="recordPlayback"
                class="border-white/10 bg-[var(--media-theme-hero,#191f1c)]"
            />
            <ul v-if="tracks.length" class="divide-y divide-white/10">
                <li
                    v-for="track in pageTracks"
                    :key="track.id"
                    class="flex items-center"
                >
                    <button
                        type="button"
                        class="group flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left hover:bg-white/10"
                        @click="player?.play(track.id)"
                    >
                        <span
                            class="grid size-10 shrink-0 place-items-center rounded-lg bg-white/10 text-[var(--media-theme-highlight,var(--color-emerald-200))]"
                        >
                            <Play
                                class="hidden size-4 group-hover:block group-focus-visible:block"
                            />
                            <component
                                :is="
                                    track.mime_type.startsWith('video/')
                                        ? Film
                                        : Music2
                                "
                                class="size-4 group-hover:hidden group-focus-visible:hidden"
                            />
                        </span>
                        <span class="min-w-0 truncate text-sm font-medium">{{
                            track.metadata_protected
                                ? 'Protected file ' + track.id
                                : track.name
                        }}</span>
                    </button>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <button
                                type="button"
                                class="rounded p-2 hover:bg-white/10"
                                aria-label="Queue actions"
                            >
                                <ListMusic class="size-4" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent>
                            <DropdownMenuItem
                                @select="player?.enqueue(track.id, true)"
                                >Play next</DropdownMenuItem
                            >
                            <DropdownMenuItem
                                @select="player?.enqueue(track.id)"
                                >Add to queue</DropdownMenuItem
                            >
                        </DropdownMenuContent>
                    </DropdownMenu>
                </li>
            </ul>
            <p v-else class="px-2 py-4 text-sm text-zinc-400">
                No playable files are saved in this view.
            </p>
            <MediaPagination :page="page" :size="perPage" :total="tracks.length" @page="page = $event" @size="changeSize" />
        </div>
    </section>
</template>

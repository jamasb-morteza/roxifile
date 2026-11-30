<script setup lang="ts">
import OfflinePinButton from '@/components/OfflinePinButton.vue';
import { index as sharedPlaylistsIndex } from '@/routes/shared-playlists';
import { useLocalization } from '@/composables/useLocalization';
import type { TranslationKey } from '@/lib/localization.js';
import { Head, router, useHttp, usePage } from '@inertiajs/vue3';
import {
    AudioLines,
    CheckCircle2,
    Ellipsis,
    Radio,
    ArrowDown,
    ArrowUp,
    CloudDownload,
    Folder,
    FolderPlus,
    Info,
    Heart,
    ListMusic,
    Music2,
    Play,
    Plus,
    Search,
    Send,
    Share2,
    Pencil,
    Image,
    Settings2,
    RefreshCw,
    Tag,
    Trash2,
    X,
} from '@lucide/vue';
import { ContextMenuRoot, ContextMenuTrigger, ContextMenuPortal, ContextMenuContent, ContextMenuItem, ContextMenuSeparator, ContextMenuLabel } from 'reka-ui';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import MediaExportDialog from '@/components/MediaExportDialog.vue';
import MediaCover from '@/components/MediaCover.vue';
import MediaDiscovery from '@/components/MediaDiscovery.vue';
import ChatMusicDiscovery from '@/components/ChatMusicDiscovery.vue';
import ChatMusicPlaylist from '@/components/ChatMusicPlaylist.vue';
import MediaTagEditor from '@/components/MediaTagEditor.vue';
import MediaTrackPreferences from '@/components/MediaTrackPreferences.vue';
import { preference as updateChatPreference, playback as chatPlayback } from '@/routes/media/chat-tracks';
import type { MediaTag } from '@/lib/browserDownloads';
import { file as fileTags, track as chatTags, playlist as playlistTags } from '@/actions/App/Domains/Media/Http/Controllers/SetMediaTagsController';
import MediaPagination from '@/components/MediaPagination.vue';
import InlineDownloadProgress from '@/components/MediaDownloadProgress.vue';
import { lastMediaPage, mediaPageSize } from '@/lib/mediaPagination';
import { createTabIconController, mediaTabIcon, mediaTabTitle, nextTabFrame, tabFrameInterval } from '@/lib/mediaTabTitle';
import { chatPlaybackId, chatStreamUrl, musicRequest, changeChatPlaylistMembership, playlistPlaybackIds, saveChatMusicOffline, type ChatTrack, type ChatQueueTrack } from '@/lib/chatMusic';
import MediaTrackDetails from '@/components/MediaTrackDetails.vue';
import MediaSmartPlaylistForm from '@/components/MediaSmartPlaylistForm.vue';
import MediaThemePicker from '@/components/MediaThemePicker.vue';
import type { MediaTheme } from '@/lib/mediaTheme';
import MediaPlayback from '@/components/MediaPlayback.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    browserOriginal,
    downloadToBrowser,
    preparedDownloadUrl,
} from '@/lib/browserDownloadTransfer';
import {
    browserAccount,
    browserLogoutEpoch,
    cacheMediaPlaylists,
    removeBrowserCopy,
    selectedDownloadDriver,
    installOfflineShell,
    listBrowserCopies,
    localBrowserCopyIds,
    offlineShell,
    onBrowserCopiesChanged,
    type BrowserCopy,
    type MediaPlaylist,
    type MediaSmartRules,
} from '@/lib/browserDownloads';
import {
    downloadMediaBatch,
    playableMediaCopies,
    type MediaDownloadProgress,
} from '@/lib/mediaDownloads';
import { stageDownload } from '@/lib/contentsEncryption';
import {
    discoverMediaTracks,
    mediaDiscoverySource,
    type MediaDiscoveryGroup,
} from '@/lib/mediaDiscovery';
import type { MediaDetails } from '@/lib/mediaMetadata';
import {
    queueMediaPlayback,
    syncMediaPlayback,
} from '@/lib/mediaPlaybackHistory';
import {
    mediaTrackName,
    movePlaylistTrack,
    orderMediaTracks,
    selectedMediaIds,
    type MediaTrackSort,
} from '@/lib/mediaTrackList';
import {
    playlistNavigation,
    type PlaylistFolder,
} from '@/lib/playlistNavigation';
import { index as mediaIndex, library } from '@/routes/media';
import {
    destroy as destroyFolder,
    store as storeFolder,
    update as updateFolder,
} from '@/routes/media/folders';
import {
    destroy as destroyPlaylist,
    store as storePlaylist,
    update as updatePlaylist,
} from '@/routes/media/playlists';
import { playback, update as updateTrack } from '@/routes/media/tracks';
import { index as filesIndex, streamDownload } from '@/routes/files';

type Track = {
    id: number;
    name: string;
    filename?: string;
    published_at?: number | null;
    mime_type: string;
    encrypted: boolean;
    protected: boolean;
    streamable?: boolean;
    discovered: boolean;
    play_count?: number;
    favorite: boolean;
    rating: number | null;
    tags: MediaTag[];
    details?: MediaDetails | null;
};
const props = defineProps<{
    tagOptions: MediaTag[];
    directoryId: number | null;
    directories: { id: number; path: string }[];
    artwork: { id: number; name: string }[];
    tracks: Track[];
    chatTracks: ChatTrack[];
    playlists: MediaPlaylist[];
    folders: PlaylistFolder[];
    history: {
        recent: number[];
        most: number[];
        counts: Record<number, number>;
    };
}>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Media Player', href: mediaIndex() }] },
});
const account = Number(usePage().props.auth.user.id);
let logoutEpoch = browserLogoutEpoch(account);
const mediaTheme = ref<MediaTheme>('default');
const player = ref<InstanceType<typeof MediaPlayback> | null>(null);
const copies = ref<BrowserCopy[]>([]);
const offline = ref(false);
const connected = ref(true);
const offlineReady = ref(false);
const selected = ref<number | 'favorites' | 'offline' | 'discover' | null>(
    null,
);
const name = ref('');
const trackDetailsOpen = ref(false);
const trackForDetails = ref<Track>();
const folderDialogOpen = ref(false);
const folderBeingEdited = ref<number | null>(null);
const folderName = ref('');
const folderParent = ref<number | null>(null);
const confirmFolderDeletion = ref(false);
const deleteConfirmationOpen = ref(false);
const mediaTagOpen = ref(false);
const mediaTagTarget = ref<{ title: string; url: string; tags: MediaTag[] }>({ title: '', url: '', tags: [] });
function editMediaTags(kind: 'file' | 'chat' | 'playlist', id: number, title: string, tags: MediaTag[]): void {
    if (offlineMode.value) return;
    mediaTagTarget.value = { title, url: kind === 'file' ? fileTags.url(id) : kind === 'chat' ? chatTags.url(Math.abs(id)) : playlistTags.url(id), tags };
    mediaTagOpen.value = true;
}
function mediaTagsSaved(): void {
    router.reload({ only: ['tracks', 'chatTracks', 'playlists', 'tagOptions'] });
    void chatPlaylist.value?.refreshTags();
}
const playlistTagFilter = ref<number | null>(null);
const exportIds = ref<number[]>([]);
const exportOpen = ref(false);
const exportNames = computed(
    () =>
        new Map(props.tracks.map((track) => [track.id, mediaTrackName(track)])),
);
function openExport(ids: readonly number[]): void {
    exportIds.value = [...ids];
    exportOpen.value = true;
}

const downloadRequest = ref<AbortController>();
const cancellingDownload = ref(false);
const downloadProgress = ref<MediaDownloadProgress>();
const downloadResult = ref<Awaited<ReturnType<typeof downloadMediaBatch>>>();
const downloadNames = ref(new Map<number, string>());
const requests = new Set<AbortController>();
let unsubscribe: (() => void) | undefined;
const activePlaylist = computed(() =>
    props.playlists.find((playlist) => playlist.id === selected.value),
);
const chatDiscoveryOpen = ref(false);
const chatPlaylist = ref<InstanceType<typeof ChatMusicPlaylist> | null>(null);
const currentTrackId = ref<number | null>(null);
const isPlaying = ref(false);
const currentFilename = ref<string | null>(null);
const tabFrame = ref(0);
let tabFrameTimer: ReturnType<typeof setInterval> | undefined;
const browserTitle = computed(() => mediaTabTitle(currentFilename.value));
let tabIcon: ReturnType<typeof createTabIconController> | undefined;
function updateTabIcon(): void {
    tabIcon?.update(mediaTabIcon(currentFilename.value, isPlaying.value, tabFrame.value));
}
watch([currentFilename, isPlaying, tabFrame], updateTabIcon, { flush: 'post' });
function stopTabFrames(): void {
    clearInterval(tabFrameTimer);
    tabFrameTimer = undefined;
    tabFrame.value = 0;
}
watch(isPlaying, (playing) => {
    stopTabFrames();
    if (!playing || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    tabFrameTimer = setInterval(() => {
        tabFrame.value = nextTabFrame(tabFrame.value);
    }, tabFrameInterval);
});
const chatPlaybackPlaylist = ref<number | null>(null);
function playbackState(id: number | null, playing: boolean, filename: string | null): void {
    currentFilename.value = filename;
    currentTrackId.value = id;
    isPlaying.value = playing;
}
async function focusPlayingTrack(id: number): Promise<void> {
    if (id < 0 && chatPlaylist.value && activePlaylist.value && (chatPlaybackPlaylist.value === activePlaylist.value.id || (chatMemberships.value[activePlaylist.value.id] ?? activePlaylist.value.chat_track_ids ?? []).includes(-id))) {
        void chatPlaylist.value.focusTrack(-id);
        return;
    }
    if (id < 0 && !visibleTracks.value.some(track => track.id === id)) {
        const target = props.playlists.find(p => p.id === chatPlaybackPlaylist.value && (chatMemberships.value[p.id] ?? p.chat_track_ids ?? []).includes(-id))
            ?? props.playlists.find(p => (chatMemberships.value[p.id] ?? p.chat_track_ids ?? []).includes(-id));
        selected.value = target?.id ?? 'offline';
        await nextTick();
        if (chatPlaylist.value) { void chatPlaylist.value.focusTrack(Math.abs(id)); return; }
    }
    search.value = '';
    activeTag.value = null;
    discoveryQuery.value = '';
    discoveryGroup.value = null;
    if (!visibleTracks.value.some(track => track.id === id)) {
        selected.value = props.playlists.find(p => !p.media_source_id && p.file_ids.includes(id))?.id ?? (copyIds.value.has(id) && offlineMode.value ? 'offline' : props.tracks.find(t => t.id === id)?.favorite ? 'favorites' : null);
    }
    await nextTick();
    const position = visibleTracks.value.findIndex(track => track.id === id);
    if (position >= 0) mediaPage.value = Math.floor(position / mediaPerPage.value) + 1;
    await nextTick();
    const row = document.getElementById('media-track-' + id);
    if (row) {
        const viewport = row.closest<HTMLElement>('[data-media-track-list]');
        if (viewport) viewport.scrollTo({ top: viewport.scrollTop + row.getBoundingClientRect().top - viewport.getBoundingClientRect().top - (viewport.clientHeight - row.offsetHeight) / 2, behavior: 'instant' });
        row.focus({ preventScroll: true });
    } else toast.info('This track is not visible in the library.');
}

const initialChatSync = ref<number | null>(null);
const activeChatPlaylist = computed(() => activePlaylist.value?.media_source_id && !offlineMode.value ? activePlaylist.value : undefined);
const chatCatalog = new Map<number, ChatTrack>();
const liveChatCounts = ref<Record<number, number>>({});
const chatMemberships = ref<Record<number, number[]>>({});
function updateChatCatalog(id: number, tracks: ChatTrack[], count: number): void {
    for (const track of tracks) chatCatalog.set(chatPlaybackId(track.id), track);
    liveChatCounts.value = { ...liveChatCounts.value, [id]: count };
    // A page is only a slice. Preserve the existing complete membership for offline.
    const existing = chatMemberships.value[id] ?? playlistMap.value.get(id)?.chat_track_ids ?? [];
    const known = new Set(existing);
    const added = tracks.filter(track => !known.has(track.id));
    if (added.length) chatMemberships.value = { ...chatMemberships.value, [id]: [...existing, ...added.map(track => track.id)] };
}
const playlistMap = computed(() => new Map(props.playlists.map(p => [p.id, p])));
function playlistCount(id: number): number {
    const playlist = playlistMap.value.get(id);
    return liveChatCounts.value[id] ?? playlist?.track_count ?? (playlist ? playlistPlaybackIds(playlist).length : 0);
}
const chatMutating = ref(false);
async function addChatToPlaylist(track: ChatTrack, playlist: number, remove = false): Promise<void> {
    if (chatMutating.value || offlineMode.value) return;
    chatMutating.value = true;
    try {
        await changeChatPlaylistMembership(playlist, track.id, remove);
        router.reload({ only: ['playlists', 'chatTracks'], onSuccess: () => toast.success(remove ? 'Removed from playlist' : 'Added to playlist') });
    } catch (e) { toast.error((e as Error).message); }
    finally { chatMutating.value = false; }
}
const manualChatTracks = computed<Track[]>(() => (props.chatTracks ?? []).map(track => ({
    ...track, id: chatPlaybackId(track.id), filename: track.name, encrypted: false, protected: false,
    streamable: true, discovered: false, favorite: track.favorite ?? false, rating: track.rating ?? null, tags: track.tags ?? [],
})));
function chatMetadata(id: number): ChatTrack | undefined {
    return props.chatTracks?.find(track => chatPlaybackId(track.id) === id) ?? chatCatalog.get(id);
}
function changeMixedMembership(id: number, playlist: number, remove = false): void {
    const track = chatMetadata(id);
    if (track) void addChatToPlaylist(track, playlist, remove);
}
function chatCreated(id: number): void {
    initialChatSync.value = id;
    router.reload({ only: ['playlists'], onSuccess: () => { selected.value = id; } });
}
function playChat(id: number, tracks: ChatQueueTrack[]): void {
    if (offlineMode.value) return;
    chatPlaybackPlaylist.value = activeChatPlaylist.value?.id ?? null;
    player.value?.play(chatPlaybackId(id), tracks.map(([trackId, filename, mime, title]) => ({
        id: chatPlaybackId(trackId),
        name: title || filename,
        filename,
        mime_type: mime,
        streamable: true,
    })));
}
async function resolveResumeTracks(playlistId: number, signal: AbortSignal) {
    if (!props.playlists.some(playlist => playlist.id === playlistId && playlist.media_source_id)) return [];
    const result = await musicRequest<{ queue: ChatQueueTrack[] }>('/media/chat-playlists/' + playlistId + '/queue', undefined, signal);
    return result.queue.map(([id, filename, mime, title]) => ({
        id: chatPlaybackId(id), name: title || filename, filename, mime_type: mime, streamable: true,
    }));
}
function restorePlaybackPlaylist(playlistId: number | null): void {
    const playlist = props.playlists.find(item => item.id === playlistId);
    if (playlist) selected.value = playlist.id;
    chatPlaybackPlaylist.value = playlist?.media_source_id ? playlist.id : null;
}
function deleteChatPlaylist(): void {
    const playlist = activeChatPlaylist.value;
    if (!playlist) return;
    player.value?.stop();
    submit('delete', destroyPlaylist.url(playlist.id), {}, () => { selected.value = null; });
}
const manualPlaylists = computed(() =>
    props.playlists.filter((playlist) => !playlist.smart_rules && !playlist.media_source_id),
);
const smartPlaylistOpen = ref(false);
const smartPlaylistBeingEdited = ref<MediaPlaylist>();

function openSmartPlaylist(playlist?: MediaPlaylist): void {
    smartPlaylistBeingEdited.value = playlist;
    smartPlaylistOpen.value = true;
}

function saveSmartPlaylist(name: string, rules: MediaSmartRules): void {
    const playlist = smartPlaylistBeingEdited.value;
    submit(
        playlist ? 'patch' : 'post',
        playlist ? updatePlaylist.url(playlist.id) : storePlaylist.url(),
        {
            name,
            smart_rules: rules,
        },
        () => (smartPlaylistOpen.value = false),
    );
}

const navigation = computed(() =>
    playlistNavigation(props.folders, props.playlists),
);
const folderOptions = computed(() =>
    navigation.value.filter((entry) => entry.kind === 'folder'),
);
const offlineMode = computed(() => offline.value || !connected.value);
const copyIds = computed(() => localBrowserCopyIds(copies.value));
const tracksById = computed(
    () => new Map(props.tracks.map((track) => [track.id, track])),
);
const historySections = computed(() =>
    [
        {
            title: 'Recently played',
            ids: props.history.recent,
            showCount: false,
        },
        { title: 'Most played', ids: props.history.most, showCount: true },
    ].map(({ title, ids, showCount }) => ({
        title,
        showCount,
        tracks: ids.flatMap((id) => tracksById.value.get(id) ?? []),
    })),
);
const offlineTracks = computed(() => {
    const completed = new Map<number, Track>(
        playableMediaCopies(copies.value).map((copy) => [
            copy.id,
            tracksById.value.get(copy.id) ?? manualChatTracks.value.find(track => track.id === copy.id) ?? {
                id: copy.id,
                name: copy.name,
                mime_type: copy.mime_type,
                encrypted: copy.encryption_header !== null,
                protected: copy.metadata_protected,
                streamable: false,
                favorite: false,
                rating: null,
                discovered: false,
                tags: copy.tags,
            },
        ]),
    );
    for (const track of props.tracks) {
        if (copyIds.value.has(track.id)) completed.set(track.id, track);
    }
    return [...completed.values()].map((track) => ({
        ...track,
        localOnly: true,
    }));
});
const activeTag = ref<number | null>(null);
const availableTags = computed(() => offlineMode.value
    ? Array.from(new Map(offlineTracks.value.flatMap(track => track.tags).map(tag => [tag.id, tag])).values())
    : props.tagOptions);
function matchesMediaTagQuery(track: Track, query: string): boolean {
    return track.tags.some(tag => {
        const option = props.tagOptions.find(item => item.id === tag.id);
        return [tag.name, ...(option?.aliases ?? [])].some(name => name.toLocaleLowerCase().includes(query));
    });
}
const playlistTagOptions = computed(() => props.tagOptions.filter(tag => props.playlists.some(playlist => playlist.tags?.some(item => item.id === tag.id))));


const search = ref('');
const discoveryQuery = ref('');
const discoveryGroup = ref<MediaDiscoveryGroup | null>(null);
const discoveryFolderOnly = ref(false);
const discoverySource = computed(() =>
    mediaDiscoverySource(
        offlineMode.value ? offlineTracks.value : props.tracks,
        discoveryFolderOnly.value && props.directoryId !== null,
    ),
);
const sort = ref<MediaTrackSort>('default');
const selectedTracks = ref(new Set<number>());
const destination = ref<number | null>(null);
const matchingTracks = computed(() => {
    if (selected.value === 'discover') {
        return discoverMediaTracks(
            discoverySource.value,
            discoveryQuery.value,
            discoveryGroup.value,
        ).filter(
            (track) =>
                activeTag.value === null ||
                track.tags.some((tag) => tag.id === activeTag.value),
        );
    }
    const query = search.value.trim().toLocaleLowerCase();
    const source =
        selected.value === 'offline' || offlineMode.value ? offlineTracks.value : [...props.tracks, ...manualChatTracks.value];
    const eligible = source.filter(
        (track) =>
            (!offlineMode.value || copyIds.value.has(track.id)) &&
            (!query ||
                mediaTrackName(track).toLocaleLowerCase().includes(query) || matchesMediaTagQuery(track, query)) &&
            (activeTag.value === null ||
                track.tags.some((tag) => tag.id === activeTag.value)),
    );
    if (selected.value === 'offline') return eligible;
    if (activePlaylist.value) {
        const tracks = new Map(eligible.map((track) => [track.id, track]));
        return playlistPlaybackIds({ ...activePlaylist.value, chat_track_ids: chatMemberships.value[activePlaylist.value.id] ?? activePlaylist.value.chat_track_ids }).flatMap(
            (id) => tracks.get(id) ?? [],
        );
    }
    return eligible.filter((track) =>
        selected.value === 'favorites' ? track.favorite : track.discovered,
    );
});

const visibleTracks = computed(() =>
    orderMediaTracks(matchingTracks.value, sort.value),
);
const mediaPage = ref(1);
const mediaPerPage = ref(50);
const pageTracks = computed(() => visibleTracks.value.slice((mediaPage.value - 1) * mediaPerPage.value, mediaPage.value * mediaPerPage.value));
function changeMediaPage(value: number): void {
    mediaPage.value = Math.max(1, Math.min(value, lastMediaPage(visibleTracks.value.length, mediaPerPage.value)));
    document.querySelector('[data-media-track-list]')?.scrollTo({top: 0});
}
function changeMediaSize(value: number): void {
    mediaPerPage.value = mediaPageSize(value);
    changeMediaPage(1);
    try { localStorage.setItem('roxifile.media-page-size', String(mediaPerPage.value)); } catch {}
}
watch([selected, search, sort, activeTag, discoveryQuery, discoveryGroup], () => { mediaPage.value = 1; });
watch(() => visibleTracks.value.length, total => { mediaPage.value = Math.min(mediaPage.value, lastMediaPage(total, mediaPerPage.value)); });
const canReorder = computed(
    () =>
        activePlaylist.value &&
        !activePlaylist.value.smart_rules &&
        !activePlaylist.value.media_source_id &&
        !activePlaylist.value.chat_track_ids?.length &&
        !offlineMode.value &&
        sort.value === 'default',
);
const selectedIds = computed(() =>
    selectedMediaIds(visibleTracks.value, selectedTracks.value),
);
const selectedOriginalIds = computed(() =>
    selectedIds.value.filter((id) => id > 0 && tracksById.value.has(id)),
);
const allSelected = computed(
    () => selectedIds.value.length === visibleTracks.value.length,
);

function toggleAllTracks(): void {
    selectedTracks.value = allSelected.value
        ? new Set()
        : new Set(visibleTracks.value.map((track) => track.id));
}

function queueSelection(): void {
    player.value?.enqueueSelection(selectedIds.value);
}

function saveSelection(): void {
    if (destination.value === null || !selectedOriginalIds.value.length) return;
    submit(
        'patch',
        updatePlaylist.url(destination.value),
        {
            add_file_ids: selectedOriginalIds.value,
        },
        () => {
            toast.success('Tracks added to playlist');
        },
    );
}

type FormData = Record<
    string,
    string | number | boolean | null | string[] | number[] | MediaSmartRules
>;
const form = useHttp<FormData>({});
const reloading = ref(false);
const mutationPending = computed(() => form.processing || reloading.value);
function submit(
    method: 'post' | 'patch' | 'delete',
    url: string,
    data: FormData,
    done?: () => void,
): void {
    if (mutationPending.value) return;
    void form
        .transform(() => data)
        .submit(method, url, {
            onSuccess: () => {
                done?.();
                reloading.value = true;
                router.reload({
                    only: [
                        'directoryId',
                        'tracks',
                        'chatTracks',
                        'playlists',
                        'folders',
                        'artwork',
                    ],
                    onFinish: () => {
                        reloading.value = false;
                    },
                });
            },
            onError: (errors) =>
                toast.error(Object.values(errors).flat().join(' ')),
            onHttpException: () => {
                toast.error('Could not save your change.');
                return false;
            },
            onNetworkError: () => {
                toast.error('Could not connect to save your change.');
            },
        })
        .catch(() => {});
}

function saveTrackPreference(id: number, changes: { favorite?: boolean; rating?: number | null }): void {
    if (offlineMode.value || mutationPending.value) return;
    submit('patch', id < 0 ? updateChatPreference.url(-id) : updateTrack.url(id), changes, () => {
        if (id < 0) void chatPlaylist.value?.refreshTags();
    });
}

async function syncPlaybackHistory(refresh = true): Promise<void> {
    if (offlineMode.value || !connected.value) return;
    try {
        const synced = await syncMediaPlayback(
            window.localStorage,
            account,
            (fileId) => fileId < 0 ? chatPlayback.url(-fileId) : playback.url(fileId),
        );
        if (refresh && synced.length) {
            router.reload({ only: ['history', 'tracks', 'playlists', 'chatTracks'] });
            if (synced.some(id => id < 0)) void chatPlaylist.value?.refreshTags();
        }
    } catch {
        // Playback continues if browser storage is unavailable.
    }
}

function recordPlayback(trackId: number, eventId: string = crypto.randomUUID(), listenedMs = 0): void {
    try {
        queueMediaPlayback(window.localStorage, account, {
            fileId: trackId,
            eventId,
            listenedMs,
        });
    } catch {
        return;
    }
    void syncPlaybackHistory();
}
function recordListening(trackId: number, eventId: string, listenedMs: number): void {
    try {
        queueMediaPlayback(window.localStorage, account, { fileId: trackId, eventId, listenedMs });
    } catch { return; }
    void syncPlaybackHistory(false);
}

function changeDirectory(event: Event): void {
    const value = (event.target as HTMLSelectElement).value;
    if (selected.value === 'discover') {
        discoveryFolderOnly.value = Boolean(value);
        discoveryGroup.value = null;
    }
    submit('patch', library.url(), {
        directory_id: value ? Number(value) : null,
    });
}

function savePlaylist(): void {
    const title = name.value.trim();
    if (!title) return;
    const playlist = activePlaylist.value;
    if (playlist)
        submit('patch', updatePlaylist.url(playlist.id), { name: title });
    else
        submit('post', storePlaylist.url(), { name: title }, () => {
            name.value = '';
        });
}

function reorderPlaylistTrack(trackId: number, direction: -1 | 1): void {
    const playlist = activePlaylist.value;
    if (!playlist || !canReorder.value) return;

    const order = movePlaylistTrack(
        playlist.file_ids,
        visibleTracks.value.map((track) => track.id),
        trackId,
        direction,
    );
    if (order) {
        submit(
            'patch',
            updatePlaylist.url(playlist.id),
            {
                ordered_file_ids: order,
            },
            () => {
                toast.success('Playlist order saved');
            },
        );
    }
}

const playlistMenuItemClass = 'flex cursor-default select-none items-center gap-2 rounded-sm px-2 py-1.5 text-sm outline-hidden data-[highlighted]:bg-accent data-[highlighted]:text-accent-foreground data-[disabled]:pointer-events-none data-[disabled]:opacity-50 [&_svg]:shrink-0';

function sharePlaylist(id: number): void {
    if (offlineMode.value || !playlistMap.value.has(id)) return;
    router.get(sharedPlaylistsIndex.url(), { source_playlist_id: id });
}

const playlistActionTarget = ref<MediaPlaylist>();
const playlistAction = ref<'rename' | 'folder' | 'cover' | 'delete' | null>(null);
const playlistActionName = ref('');
const playlistActionFolder = ref<number | null>(null);
const playlistActionCover = ref<number | null>(null);

function openPlaylistAction(id: number, action: NonNullable<typeof playlistAction.value>): void {
    const playlist = playlistMap.value.get(id);
    if (!playlist || offlineMode.value || mutationPending.value) return;
    playlistActionTarget.value = playlist;
    playlistActionName.value = playlist.name;
    playlistActionFolder.value = playlist.folder_id ?? null;
    playlistActionCover.value = playlist.cover_file_id ?? null;
    playlistAction.value = action;
}

function savePlaylistAction(): void {
    const target = playlistActionTarget.value;
    if (!target || !playlistAction.value || offlineMode.value || mutationPending.value) return;
    const playlist = playlistMap.value.get(target.id);
    if (!playlist) return;
    const action = playlistAction.value;
    const done = () => { playlistAction.value = null; };
    if (action === 'delete') {
        submit('delete', destroyPlaylist.url(playlist.id), {}, () => {
            if (selected.value === playlist.id) selected.value = null;
            if (chatPlaybackPlaylist.value === playlist.id) {
                player.value?.stop();
                chatPlaybackPlaylist.value = null;
            }
            done();
            toast.success(t('Playlist deleted'));
        });
    } else if (action === 'rename' && playlistActionName.value.trim()) {
        const title = playlistActionName.value.trim();
        submit('patch', updatePlaylist.url(playlist.id), { name: title }, () => {
            if (selected.value === playlist.id) name.value = title;
            done();
        });
    } else if (action === 'folder') {
        submit('patch', updatePlaylist.url(playlist.id), { folder_id: playlistActionFolder.value }, done);
    } else if (action === 'cover') {
        submit('patch', updatePlaylist.url(playlist.id), { cover_file_id: playlistActionCover.value }, done);
    }
}

function playlistIds(id: number): number[] {
    const playlist = playlistMap.value.get(id);
    return playlist ? playlistPlaybackIds({ ...playlist, chat_track_ids: chatMemberships.value[id] ?? playlist.chat_track_ids }) : [];
}

function savePlaylistOffline(id: number): void {
    void saveOffline(playlistIds(id));
}

function exportPlaylist(id: number): void {
    const playlist = playlistMap.value.get(id);
    if (playlist && !offlineMode.value) openExport(playlist.file_ids);
}

function editPlaylistTags(id: number): void {
    const playlist = playlistMap.value.get(id);
    if (playlist) editMediaTags('playlist', id, playlist.name, playlist.tags ?? []);
}

function editPlaylistRules(id: number): void {
    const playlist = playlistMap.value.get(id);
    if (playlist?.smart_rules && !offlineMode.value) openSmartPlaylist(playlist);
}

async function syncPlaylist(id: number): Promise<void> {
    if (offlineMode.value || !playlistMap.value.get(id)?.media_source_id) return;
    selected.value = id;
    await nextTick();
    if (selected.value === id) await chatPlaylist.value?.sync();
}

let playlistPlayRequest: AbortController | undefined;
async function playPlaylist(id: number): Promise<void> {
    const playlist = playlistMap.value.get(id);
    if (!playlist || (playlist.media_source_id && offlineMode.value)) return;
    playlistPlayRequest?.abort();
    selected.value = id;
    await nextTick();
    if (selected.value !== id) return;
    if (playlist.media_source_id) {
        const request = new AbortController();
        playlistPlayRequest = request;
        requests.add(request);
        try {
            const queue = await resolveResumeTracks(id, request.signal);
            if (!request.signal.aborted && selected.value === id && !offlineMode.value && queue.length) {
                chatPlaybackPlaylist.value = id;
                player.value?.play(queue[0].id, queue);
            }
        } catch (error) {
            if (!request.signal.aborted) toast.error((error as Error).message);
        } finally {
            requests.delete(request);
            if (playlistPlayRequest === request) playlistPlayRequest = undefined;
        }
        return;
    }
    const source = new Map((offlineMode.value ? offlineTracks.value : [...props.tracks, ...manualChatTracks.value]).map(track => [track.id, track]));
    const queue = playlistIds(id).flatMap(trackId => source.get(trackId) ?? []);
    if (queue.length) {
        chatPlaybackPlaylist.value = null;
        player.value?.play(queue[0].id, queue);
    }
}

function deletePlaylist(): void {
    const playlist = activePlaylist.value;
    if (!playlist || offlineMode.value) return;

    submit('delete', destroyPlaylist.url(playlist.id), {}, () => {
        deleteConfirmationOpen.value = false;
        if (selected.value === playlist.id) selected.value = null;
        toast.success('Playlist deleted');
    });
}

function openFolder(folder?: PlaylistFolder): void {
    folderBeingEdited.value = folder?.id ?? null;
    folderName.value = folder?.name ?? '';
    folderParent.value = folder?.parent_id ?? null;
    confirmFolderDeletion.value = false;
    folderDialogOpen.value = true;
}

function editFolder(id: number): void {
    const folder = props.folders.find((candidate) => candidate.id === id);
    if (folder) openFolder(folder);
}

function saveFolder(): void {
    const name = folderName.value.trim();
    if (!name) return;

    const folderId = folderBeingEdited.value;
    const data = { name, parent_id: folderParent.value };
    const close = () => {
        folderDialogOpen.value = false;
    };
    if (folderId === null) {
        submit('post', storeFolder.url(), data, close);
    } else {
        submit('patch', updateFolder.url(folderId), data, close);
    }
}

function deleteFolder(): void {
    if (folderBeingEdited.value === null) return;

    submit('delete', destroyFolder.url(folderBeingEdited.value), {}, () => {
        folderDialogOpen.value = false;
        toast.success('Folder deleted');
    });
}

function openTrackDetails(track: Track): void {
    router.reload({ only: ['artwork'] });
    trackForDetails.value = track;
    trackDetailsOpen.value = true;
}

function onTrackDetailsSaved(): void {
    trackDetailsOpen.value = false;
    router.reload({ only: ['tracks', 'artwork', 'playlists', 'chatTracks'] });
}

function setPlaylistCover(playlist: MediaPlaylist, event: Event): void {
    const field = event.target as HTMLSelectElement;
    const id = field.value ? Number(field.value) : null;
    field.value = playlist.cover_file_id?.toString() ?? '';
    submit('patch', updatePlaylist.url(playlist.id), { cover_file_id: id });
}

function movePlaylist(playlist: MediaPlaylist, event: Event): void {
    const field = event.target as HTMLSelectElement;
    const folderId = field.value ? Number(field.value) : null;
    field.value = playlist.folder_id?.toString() ?? '';
    submit('patch', updatePlaylist.url(playlist.id), { folder_id: folderId });
}

function addTrackToPlaylist(track: Track, playlistId: number): void {
    if (track.id < 0) {
        changeMixedMembership(track.id, playlistId);
        return;
    }
    submit('patch', updatePlaylist.url(playlistId), { add_file_id: track.id }, () => toast.success('Added to playlist'));
}

let copyRefreshGeneration=0;
async function refreshCopies(): Promise<void> {
    const generation=++copyRefreshGeneration;
    if (
        browserAccount() !== account ||
        browserLogoutEpoch(account) !== logoutEpoch
    ) {
        exportOpen.value = false;
        trackDetailsOpen.value = false;
        trackForDetails.value = undefined;
        player.value?.stop();
        for (const request of requests) request.abort();
        copies.value = [];
        logoutEpoch=browserLogoutEpoch(account);
        if (browserAccount()!==account) return;
        cachePlaylists();
    }
    const epoch=browserLogoutEpoch(account);
    const rows=await listBrowserCopies(account).catch(()=>[]);
    if(generation===copyRefreshGeneration && browserAccount()===account && browserLogoutEpoch(account)===epoch) copies.value=rows;
}

async function remotePlaybackUrl(id: number, signal: AbortSignal): Promise<string> {
    if (id < 0) return chatStreamUrl(id);
    return tracksById.value.get(id)?.streamable
        ? streamDownload({ file: id }).url
        : preparedDownloadUrl(id, signal, true);
}

async function fallbackPlaybackUrl(id: number, signal: AbortSignal): Promise<string> {
    if (id < 0) throw new Error('Telegram music is unavailable. Try again online.');
    return preparedDownloadUrl(id, signal, true);
}

async function remoteEncrypted(id: number, signal: AbortSignal) {
    const snapshot = await browserOriginal(id, signal);
    if (!snapshot?.encryption_header)
        throw new Error('Encrypted file details are unavailable.');
    return {
        copy: {
            ...snapshot,
            account,
            path: '',
            saved_at: '',
            original_missing: false,
        },
        load: async () => {
            const url = await preparedDownloadUrl(id, signal);
            return stageDownload(
                await fetch(url, { signal }),
                snapshot.size,
                signal,
            );
        },
    };
}

async function saveOffline(ids: readonly number[]): Promise<void> {
    if (downloadRequest.value || offlineMode.value) return;
    const request = new AbortController();
    requests.add(request);
    downloadRequest.value = request;
    cancellingDownload.value = false;
    downloadProgress.value = undefined;
    downloadResult.value = undefined;
    downloadNames.value = new Map(
        [...props.tracks.map((track) => [track.id, mediaTrackName(track)] as const), ...ids.filter(id => id < 0).map(id => [id, chatMetadata(id)?.name ?? String(id)] as const)],
    );

    try {
        if (ids.every(id => copyIds.value.has(id))) return;
        const driver = await selectedDownloadDriver(account);
        const result = await downloadMediaBatch(
            ids,
            copyIds.value,
            request.signal,
            (id, signal, progress) => {
                if (id > 0) return downloadToBrowser(account, id, signal, progress, driver);
                const track = chatMetadata(id);
                if (!track) return Promise.reject(new Error('Telegram track details are unavailable.'));
                return saveChatMusicOffline(account, track, signal, progress, driver);
            },
            (update) => (downloadProgress.value = update),
        );
        downloadResult.value = result;
        if (result.saved.length) { offlineReady.value = true; cachePlaylists(); }
        if (result.saved.length) toast.success(result.saved.length + ' saved offline');
        if (result.failures.length) toast.error(t(result.failures[0].message as TranslationKey));
        await refreshCopies();
    } catch (cause) {
        if (!request.signal.aborted) toast.error(t((cause instanceof Error ? cause.message : 'Offline storage usage is unavailable.') as TranslationKey));
    } finally {
        requests.delete(request);
        downloadRequest.value = undefined;
        downloadProgress.value = undefined;
    }
}

async function removeOfflineCopy(id: number): Promise<void> {
    try {
        await removeBrowserCopy(account, id);
        await refreshCopies();
        toast.success('Offline copy removed');
    } catch (e) { toast.error((e as Error).message); }
}

function cancelDownloads(): void {
    cancellingDownload.value = true;
    downloadRequest.value?.abort();
}

function downloadName(id: number): string {
    return downloadNames.value.get(id) ?? `Track ${id}`;
}

function updateConnection(): void {
    connected.value = navigator.onLine;
    if (connected.value) void syncPlaybackHistory();
}
function cachePlaylists(): void {
    try {
        cacheMediaPlaylists(account, props.playlists.map(playlist => {
            if (!playlist.media_source_id) return playlist;
            return { ...playlist, chat_track_ids: chatMemberships.value[playlist.id] ?? playlist.chat_track_ids ?? [] };
        }));
    } catch {
        toast.error('Playlists could not be cached for offline use.');
    }
}
watch(() => props.playlists, cachePlaylists);
watch(offlineMode, (offline) => {
    if (!offline) void syncPlaybackHistory();
});
watch(selected, () => {
    try { mediaPerPage.value = mediaPageSize(localStorage.getItem('roxifile.media-page-size')); } catch {}
    deleteConfirmationOpen.value = false;
    name.value = activePlaylist.value?.name ?? '';
    sort.value = 'default';
    selectedTracks.value.clear();
});
watch(matchingTracks, (tracks) => {
    selectedTracks.value = new Set(
        selectedMediaIds(tracks, selectedTracks.value),
    );
});
watch(
    () => props.playlists,
    (playlists) => {
        if (!playlists.some((playlist) => playlist.id === destination.value)) {
            destination.value = null;
        }
    },
);
onMounted(() => {
    try { mediaPerPage.value = mediaPageSize(localStorage.getItem('roxifile.media-page-size')); } catch {}
    tabIcon = createTabIconController(document);
    updateTabIcon();
    updateConnection();
    window.addEventListener('online', updateConnection);
    window.addEventListener('offline', updateConnection);
    unsubscribe = onBrowserCopiesChanged(() => void refreshCopies());
    void refreshCopies();
    window.addEventListener('focus', refreshCopies);
    cachePlaylists();
    void installOfflineShell()
        .then(() => {
            offlineReady.value = true;
        })
        .catch(() => {});
});
onBeforeUnmount(() => {
    window.removeEventListener('focus', refreshCopies);
    stopTabFrames();
    tabIcon?.restore();
    unsubscribe?.();
    window.removeEventListener('online', updateConnection);
    window.removeEventListener('offline', updateConnection);
    for (const request of requests) request.abort();
});

const { t, direction } = useLocalization();
</script>

<template>
    <div
        :data-media-theme="mediaTheme"
        class="bg-background text-foreground grid min-h-[calc(100dvh-7rem)] w-full rounded-2xl border lg:h-full lg:min-h-0 lg:flex-1 lg:grid-cols-[14rem_minmax(0,1fr)] lg:grid-rows-[minmax(0,1fr)_auto] lg:overflow-hidden"
    >
        <Head :title="browserTitle" />
        <aside class="bg-muted/40 border-b p-4 rounded-tl-2xl lg:min-h-0 lg:overflow-y-auto lg:overscroll-contain lg:border-r lg:border-b-0">
            <h1 class="mb-5 flex items-center gap-3 text-lg font-semibold tracking-tight">
                <Music2
                    class="size-9 rounded-xl bg-primary/15 p-2 text-primary"
                />
                {{ t('Media Player') }}
            </h1>
            <MediaThemePicker
                v-model="mediaTheme"
                :account="account"
                class="mb-4"
            />
            <nav
                aria-label="Media library"
                class="flex flex-wrap gap-1 lg:flex-col"
            >
                <Button
                    variant="ghost"
                    class="justify-start gap-3 rounded-lg transition-colors"
                    :aria-current="selected === null ? 'page' : undefined"
                    :class="{
                        'bg-primary/15 text-primary font-semibold':
                            selected === null,
                    }"
                    @click="selected = null"
                    ><Music2 class="size-4" /> {{ t('All media') }}</Button
                >
                <Button
                    variant="ghost"
                    class="justify-start gap-3 rounded-lg transition-colors"
                    :aria-current="
                        selected === 'favorites' ? 'page' : undefined
                    "
                    :class="{
                        'bg-primary/15 text-primary font-semibold':
                            selected === 'favorites',
                    }"
                    @click="selected = 'favorites'"
                    ><Heart class="size-4" /> {{ t('Favorites') }}</Button
                >
                <Button
                    variant="ghost"
                    class="justify-start gap-3 rounded-lg transition-colors"
                    :aria-current="selected === 'offline' ? 'page' : undefined"
                    :class="{
                        'bg-primary/15 text-primary font-semibold':
                            selected === 'offline',
                    }"
                    @click="selected = 'offline'"
                >
                    <CloudDownload class="size-4" /> {{ t('Available Offline') }}
                </Button>
                <Button
                    variant="ghost"
                    class="justify-start gap-3 rounded-lg transition-colors"
                    :aria-current="selected === 'discover' ? 'page' : undefined"
                    :class="{
                        'bg-primary/15 text-primary font-semibold': selected === 'discover',
                    }"
                    @click="selected = 'discover'"
                >
                    <Search class="size-4" /> {{ t('Discover') }}
                </Button>
                <Button variant="ghost" class="justify-start gap-3 rounded-lg text-primary" :disabled="offlineMode" @click="chatDiscoveryOpen = true"><Send class="size-4" /> Chat Music Discovery</Button>
            </nav>
            <ChatMusicDiscovery v-model:open="chatDiscoveryOpen" @created="chatCreated" />
            <MediaTagEditor v-model:open="mediaTagOpen" :title="mediaTagTarget.title" :url="mediaTagTarget.url" :tags="mediaTagTarget.tags" :options="tagOptions" @saved="mediaTagsSaved" />
            <h2
                class="text-muted-foreground mt-5 mb-2 text-xs font-semibold tracking-wider uppercase"
            >
                Playlists
            </h2>
            <nav
                aria-label="Playlists"
                class="flex flex-wrap gap-1 lg:flex-col"
            >
                <label v-if="playlistTagOptions.length" class="flex items-center gap-2 text-xs text-muted-foreground">
                    <Tag class="size-3.5" />
                    <select v-model="playlistTagFilter" class="bg-background min-w-0 flex-1 rounded-md border p-1.5" :aria-label="t('Filter playlists by tag')">
                        <option :value="null">{{ t('All tags') }}</option>
                        <option v-for="tag in playlistTagOptions" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                    </select>
                </label>
                <template
                    v-for="entry in navigation.filter(item => item.kind === 'folder' || playlistTagFilter === null || playlistMap.get(item.id)?.tags?.some(tag => tag.id === playlistTagFilter))"
                    :key="entry.kind + entry.id"
                >
                    <Button
                        v-if="entry.kind === 'folder'"
                        variant="ghost"
                        class="justify-start overflow-hidden"
                        :style="{
                            paddingInlineStart: `calc(0.75rem + ${Math.min(entry.depth, 6)} * 0.75rem)`,
                        }"
                        :disabled="offlineMode || mutationPending"
                        :aria-label="'Edit folder ' + entry.name"
                        @click="editFolder(entry.id)"
                    >
                        <Folder class="size-4 shrink-0" /><span
                            class="truncate"
                            >{{ entry.name }}</span
                        >
                    </Button>
                    <ContextMenuRoot v-else :dir="direction">
                        <ContextMenuTrigger as-child>
                            <Button
                                variant="ghost"
                                class="justify-start overflow-hidden"
                                :style="{
                                    paddingInlineStart: `calc(0.75rem + ${Math.min(entry.depth, 6)} * 0.75rem)`,
                                }"
                                :aria-current="
                                    selected === entry.id ? 'page' : undefined
                                "
                                :class="{
                                    'bg-primary/15 text-primary font-semibold':
                                        selected === entry.id,
                                }"
                                :data-playlist-id="entry.id"
                                @click="selected = entry.id"
                            >
                                <span v-if="playlistMap.get(entry.id)?.media_source_id" class="grid size-7 shrink-0 place-items-center rounded-lg border border-sky-400/25 bg-sky-500/10 text-sky-400" title="Telegram chat sync"><Radio class="size-4" /></span><ListMusic v-else class="size-4 shrink-0" /><span class="min-w-0 flex-1 truncate text-start">{{ entry.name }}</span>
                                <span class="inline-flex shrink-0 items-center rounded-full border border-primary/20 bg-primary/10 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-primary" :title="playlistCount(entry.id) + ' tracks'">{{ playlistCount(entry.id).toLocaleString() }}</span>
                            </Button>
                        </ContextMenuTrigger>
                        <ContextMenuPortal>
                            <ContextMenuContent
                                data-playlist-context-menu
                                class="z-50 max-h-[var(--reka-context-menu-content-available-height)] min-w-52 overflow-y-auto rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg"
                            >
                                <ContextMenuLabel class="max-w-64 truncate px-2 py-1.5 text-xs font-medium text-muted-foreground">{{ entry.name }}</ContextMenuLabel>
                                <ContextMenuItem :class="playlistMenuItemClass" @select="selected = entry.id"><ListMusic class="size-4" />{{ t('Open playlist') }}</ContextMenuItem>
                                <ContextMenuItem :class="playlistMenuItemClass" :disabled="!playlistCount(entry.id) || (offlineMode && (!!playlistMap.get(entry.id)?.media_source_id || !playlistIds(entry.id).some(id => copyIds.has(id))))" @select="playPlaylist(entry.id)"><Play class="size-4" />{{ t('Play all') }}</ContextMenuItem>
                                <template v-if="!offlineMode">
                                    <ContextMenuSeparator class="my-1 h-px bg-border" />
                                    <ContextMenuItem :class="playlistMenuItemClass" @select="sharePlaylist(entry.id)"><Share2 class="size-4" />{{ t('Share playlist') }}</ContextMenuItem>
                                    <ContextMenuItem :class="playlistMenuItemClass" :disabled="mutationPending" @select="openPlaylistAction(entry.id, 'rename')"><Pencil class="size-4" />{{ t('Rename playlist') }}</ContextMenuItem>
                                    <ContextMenuItem :class="playlistMenuItemClass" :disabled="mutationPending" @select="openPlaylistAction(entry.id, 'folder')"><Folder class="size-4" />{{ t('Move to folder') }}</ContextMenuItem>
                                    <ContextMenuItem :class="playlistMenuItemClass" :disabled="mutationPending" @select="openPlaylistAction(entry.id, 'cover')"><Image class="size-4" />{{ t('Playlist cover') }}</ContextMenuItem>
                                    <ContextMenuItem :class="playlistMenuItemClass" :disabled="mutationPending" @select="editPlaylistTags(entry.id)"><Tag class="size-4" />{{ t('Playlist tags') }}</ContextMenuItem>
                                    <ContextMenuItem v-if="playlistMap.get(entry.id)?.smart_rules" :class="playlistMenuItemClass" :disabled="mutationPending" @select="editPlaylistRules(entry.id)"><Settings2 class="size-4" />{{ t('Edit smart playlist rules') }}</ContextMenuItem>
                                    <ContextMenuItem v-if="playlistMap.get(entry.id)?.media_source_id" :class="playlistMenuItemClass" @select="syncPlaylist(entry.id)"><RefreshCw class="size-4" />{{ t('Sync music') }}</ContextMenuItem>
                                    <ContextMenuItem v-else :class="playlistMenuItemClass" :disabled="!!downloadRequest || !playlistIds(entry.id).some(id => !copyIds.has(id))" @select="savePlaylistOffline(entry.id)"><CloudDownload class="size-4" />{{ t('Save playlist offline') }}</ContextMenuItem>
                                    <ContextMenuItem v-if="playlistMap.get(entry.id)?.file_ids.length" :class="playlistMenuItemClass" @select="exportPlaylist(entry.id)"><Send class="size-4" />{{ t('Export playlist') }}</ContextMenuItem>
                                    <ContextMenuSeparator class="my-1 h-px bg-border" />
                                    <ContextMenuItem :class="playlistMenuItemClass" class="text-destructive" :disabled="mutationPending" @select="openPlaylistAction(entry.id, 'delete')"><Trash2 class="size-4" />{{ t('Delete playlist') }}</ContextMenuItem>
                                </template>
                            </ContextMenuContent>
                        </ContextMenuPortal>
                    </ContextMenuRoot>
                </template>
            </nav>
            <Dialog v-if="!offlineMode" v-model:open="folderDialogOpen">
                <DialogTrigger as-child>
                    <Button
                        variant="ghost"
                        class="mt-2 justify-start"
                        :disabled="mutationPending"
                        @click="openFolder()"
                    >
                        <FolderPlus class="size-4" /> {{ t('New folder') }}
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <template v-if="confirmFolderDeletion">
                        <DialogTitle>Delete folder?</DialogTitle>
                        <DialogDescription>
                            Its playlists and subfolders will move to the top
                            level.
                        </DialogDescription>
                        <DialogFooter>
                            <Button
                                variant="secondary"
                                :disabled="mutationPending"
                                @click="confirmFolderDeletion = false"
                                >Back</Button
                            >
                            <Button
                                variant="destructive"
                                :disabled="mutationPending"
                                @click="deleteFolder"
                                >Delete folder</Button
                            >
                        </DialogFooter>
                    </template>
                    <template v-else>
                        <DialogTitle>{{
                            folderBeingEdited === null
                                ? 'New playlist folder'
                                : 'Edit playlist folder'
                        }}</DialogTitle>
                        <DialogDescription
                            >Folders organize the playlists in your media
                            library.</DialogDescription
                        >
                        <form class="space-y-4" @submit.prevent="saveFolder">
                            <label class="block space-y-1 text-sm">
                                <span>Folder name</span>
                                <Input
                                    v-model="folderName"
                                    maxlength="100"
                                    required
                                />
                            </label>
                            <label class="block space-y-1 text-sm">
                                <span>Parent folder</span>
                                <select
                                    v-model="folderParent"
                                    class="bg-background block w-full rounded-md border p-2"
                                >
                                    <option :value="null">Top level</option>
                                    <option
                                        v-for="folder in folderOptions"
                                        :key="folder.id"
                                        :value="folder.id"
                                        :disabled="
                                            folder.id === folderBeingEdited
                                        "
                                    >
                                        {{
                                            '　'.repeat(folder.depth) +
                                            folder.name
                                        }}
                                    </option>
                                </select>
                            </label>
                            <DialogFooter>
                                <Button
                                    v-if="folderBeingEdited !== null"
                                    type="button"
                                    variant="ghost"
                                    class="text-destructive"
                                    :disabled="mutationPending"
                                    @click="confirmFolderDeletion = true"
                                    >Delete folder</Button
                                >
                                <DialogClose as-child>
                                    <Button type="button" variant="secondary"
                                        >{{ t('Cancel') }}</Button
                                    >
                                </DialogClose>
                                <Button
                                    type="submit"
                                    :disabled="
                                        mutationPending || !folderName.trim()
                                    "
                                    >Save folder</Button
                                >
                            </DialogFooter>
                        </form>
                    </template>
                </DialogContent>
            </Dialog>
        </aside>
        <main class="min-w-0 min-h-0 p-3 sm:p-4" :class="activeChatPlaylist ? 'flex flex-col overflow-hidden' : 'space-y-5 lg:overflow-y-auto lg:overscroll-contain'">
            <header
                v-if="!activeChatPlaylist"
                class="flex flex-wrap items-center justify-between gap-4 rounded-xl border bg-linear-to-br from-primary/10 via-card to-card p-5"
            >
                <h2 class="text-3xl font-bold tracking-tight">
                    {{
                        activePlaylist?.name ??
                        (selected === 'offline'
                            ? 'Available Offline'
                            : selected === 'favorites'
                              ? 'Favorites'
                              : selected === 'discover'
                                ? 'Discover'
                                : 'All media')
                    }}
                </h2>
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="offline"
                            type="checkbox"
                            :disabled="!connected"
                        />
                        Offline mode</label
                    >
                    <a
                        v-if="offlineReady"
                        :href="offlineShell"
                        class="underline underline-offset-4"
                        >Open offline player</a
                    >
                </div>
            </header>
            <div v-if="!offlineMode && (activePlaylist || activeChatPlaylist || selected === 'favorites')" class="flex flex-wrap gap-2">
                <OfflinePinButton v-if="activePlaylist || activeChatPlaylist" :account="account" kind="playlist" :id="(activePlaylist || activeChatPlaylist)!.id" />
                <OfflinePinButton v-else :account="account" kind="favorites" :id="0" />
            </div>
            <ChatMusicPlaylist :account="account" :preference-pending="mutationPending" @preference="(id, changes) => saveTrackPreference(-id, changes)" :tag-options="tagOptions" :playlist-tags="activeChatPlaylist?.tags ?? []" @edit-tags="track => editMediaTags('chat', track.id, track.name, track.tags ?? [])" @share="activeChatPlaylist && sharePlaylist(activeChatPlaylist.id)" @edit-playlist-tags="activeChatPlaylist && editMediaTags('playlist', activeChatPlaylist.id, activeChatPlaylist.name, activeChatPlaylist.tags ?? [])" ref="chatPlaylist" v-if="activeChatPlaylist" :current-id="currentTrackId !== null && currentTrackId < 0 ? -currentTrackId : null" :playing="isPlaying" :key="activeChatPlaylist.id" :id="activeChatPlaylist.id" :name="activeChatPlaylist.name" :offline="offlineMode" :saved-ids="copyIds" :downloading="!!downloadRequest" :download-id="downloadProgress?.id" :cancelling-download="cancellingDownload" :download-percent="downloadProgress?.total ? Math.floor(downloadProgress.bytes / downloadProgress.total * 100) : undefined" @cancel-download="cancelDownloads" :destinations="manualPlaylists" :mutating="chatMutating" @catalog="updateChatCatalog" @download="track => saveOffline([chatPlaybackId(track.id)])" @remove-offline="track => removeOfflineCopy(chatPlaybackId(track.id))" @add="addChatToPlaylist" :connected="connected" :offline-ready="offlineReady" :offline-url="offlineShell" @toggle-offline="offline = !offline" :initial-sync="initialChatSync === activeChatPlaylist.id" @play="playChat" @remove="deleteChatPlaylist" @ready="initialChatSync = null" />
            <template v-else>
            <div
                v-if="selected === null && !offlineMode"
                class="grid gap-4 md:grid-cols-2"
            >
                <section
                    v-for="section in historySections"
                    :key="section.title"
                    class="rounded-xl border bg-card/70 p-4 shadow-sm transition-colors hover:border-primary/30"
                    :aria-label="section.title"
                >
                    <h3 class="mb-3 flex items-center gap-2 font-semibold"><span class="grid size-8 place-items-center rounded-lg bg-primary/10 text-primary"><Music2 class="size-4" /></span>{{ section.title }}</h3>
                    <ul v-if="section.tracks.length">
                        <li v-for="track in section.tracks" :key="track.id">
                            <button
                                type="button"
                                class="hover:bg-accent flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-sm"
                                @click="player?.play(track.id, section.tracks)"
                            >
                                <Play class="size-4 shrink-0" />
                                <span class="min-w-0 flex-1 truncate">
                                    {{ mediaTrackName(track) }}
                                </span>
                                <span
                                    v-if="section.showCount"
                                    class="text-muted-foreground shrink-0 text-xs"
                                >
                                    {{ history.counts[track.id] }}
                                    {{
                                        history.counts[track.id] === 1
                                            ? 'play'
                                            : 'plays'
                                    }}
                                </span>
                            </button>
                        </li>
                    </ul>
                    <p v-else class="text-muted-foreground text-sm">
                        No playback history yet.
                    </p>
                </section>
            </div>
            <div data-playlist-toolbar class="flex flex-wrap items-center gap-3 rounded-xl border bg-card/50 p-3">
            <MediaDiscovery
                v-if="selected === 'discover'"
                v-model:query="discoveryQuery"
                v-model:group="discoveryGroup"
                :tracks="discoverySource"
            />
            <div v-else class="relative min-w-40 flex-1 max-w-sm">
                <Search
                    class="text-muted-foreground pointer-events-none absolute top-2.5 left-3 size-4"
                />
                <Input
                    v-model="search"
                    type="search"
                    aria-label="Search media"
                    placeholder="Filter tracks"
                    class="pl-9"
                />
            </div>
            <label
                class="flex flex-wrap items-center gap-3 text-sm font-medium"
            >
                Discovery folder
                <select
                    :value="directoryId ?? ''"
                    :disabled="offlineMode || mutationPending"
                    class="bg-background max-w-full rounded-md border px-3 py-2"
                    @change="changeDirectory"
                >
                    <option value="">Select a folder</option>
                    <option
                        v-for="directory in directories"
                        :key="directory.id"
                        :value="directory.id"
                    >
                        {{ directory.path }}
                    </option>
                </select>
            </label>
            <label
                v-if="selected === 'discover' && directoryId !== null"
                class="flex items-center gap-2 text-sm"
            >
                <input
                    v-model="discoveryFolderOnly"
                    type="checkbox"
                    @change="discoveryGroup = null"
                />
                Only show media in this discovery folder
            </label>
            <label
                v-if="availableTags.length"
                class="flex items-center gap-2 text-sm"
            >
                Filter by tag
                <select
                    v-model="activeTag"
                    class="bg-background rounded-md border p-2"
                >
                    <option :value="null">All tags</option>
                    <option
                        v-for="tag in availableTags"
                        :key="tag.id"
                        :value="tag.id"
                    >
                        {{ tag.name }}
                    </option>
                </select>
            </label>
            <Button v-if="activePlaylist && !offlineMode" size="icon" variant="ghost" class="ms-auto size-8" :title="t('Share playlist')" :aria-label="t('Share playlist')" @click="sharePlaylist(activePlaylist.id)"><Share2 class="size-4" /></Button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
            <div v-if="!offlineMode" class="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" @click="openSmartPlaylist()"
                    >Create smart playlist</Button
                >
                <Button
                    v-if="activePlaylist?.smart_rules"
                    size="sm"
                    variant="outline"
                    @click="openSmartPlaylist(activePlaylist)"
                    >Edit smart playlist rules</Button
                >
            </div>
            <Button v-if="activePlaylist && !offlineMode" size="sm" variant="outline" @click="editMediaTags('playlist', activePlaylist.id, activePlaylist.name, activePlaylist.tags ?? [])"><Tag class="size-4" />{{ t('Playlist tags') }}</Button>
            <div v-if="activePlaylist?.tags?.length" class="flex flex-wrap gap-1">
                <span v-for="tag in activePlaylist.tags" :key="tag.id" class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs"><span v-if="tag.color" class="size-2 rounded-full" :style="{ backgroundColor: tag.color }" />{{ tag.name }}</span>
            </div>

            <form
                v-if="!offlineMode"
                class="flex max-w-sm items-center gap-2"
                @submit.prevent="savePlaylist"
            >
                <Input
                    v-model="name"
                    maxlength="100"
                    aria-label="Playlist name"
                    :placeholder="
                        activePlaylist ? 'Playlist name' : 'New playlist name'
                    "
                    required
                />
                <Button
                    variant="secondary"
                    :disabled="mutationPending || !name.trim()"
                    ><Plus v-if="!activePlaylist" class="size-4" />{{
                        activePlaylist ? 'Rename' : 'Create'
                    }}</Button
                >
            </form>
            </div>
            <label
                v-if="activePlaylist && !offlineMode && folderOptions.length"
                class="flex flex-wrap items-center gap-2 text-sm"
            >
                Playlist folder
                <select
                    class="bg-background rounded-md border p-2"
                    :value="activePlaylist.folder_id ?? ''"
                    :disabled="mutationPending"
                    @change="movePlaylist(activePlaylist, $event)"
                >
                    <option value="">Top level</option>
                    <option
                        v-for="folder in folderOptions"
                        :key="folder.id"
                        :value="folder.id"
                    >
                        {{ '　'.repeat(folder.depth) + folder.name }}
                    </option>
                </select>
            </label>
            <div
                v-if="activePlaylist && !offlineMode"
                class="flex flex-wrap items-center gap-3"
            >
                <MediaCover
                    :file-id="activePlaylist.cover_file_id"
                    :alt="activePlaylist.name + ' cover'"
                />
                <label class="flex items-center gap-2 text-sm">
                    Playlist cover
                    <select
                        class="bg-background rounded-md border p-2"
                        :value="activePlaylist.cover_file_id ?? ''"
                        :disabled="mutationPending"
                        @change="setPlaylistCover(activePlaylist, $event)"
                    >
                        <option value="">No cover</option>
                        <option
                            v-for="cover in artwork"
                            :key="cover.id"
                            :value="cover.id"
                        >
                            {{ cover.name }}
                        </option>
                    </select>
                </label>
                <a
                    :href="filesIndex.url()"
                    target="_blank"
                    rel="noopener"
                    class="text-sm underline"
                    >Upload artwork in Files</a
                >
                <Button
                    size="sm"
                    variant="ghost"
                    @click="router.reload({ only: ['artwork'] })"
                    >Refresh artwork</Button
                >
            </div>
            <Dialog
                v-if="activePlaylist && !offlineMode"
                v-model:open="deleteConfirmationOpen"
            >
                <DialogTrigger as-child>
                    <Button
                        variant="outline"
                        :disabled="mutationPending"
                        class="text-destructive"
                    >
                        <Trash2 class="size-4" />
                        Delete playlist
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Delete playlist?</DialogTitle>
                    <DialogDescription>
                        Delete “{{ activePlaylist.name }}”? Your original files
                        and saved browser copies will still be available.
                    </DialogDescription>
                    <DialogFooter class="gap-2">
                        <DialogClose as-child>
                            <Button variant="secondary">{{ t('Cancel') }}</Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            :disabled="mutationPending"
                            @click="deletePlaylist"
                        >
                            Delete playlist
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <Button
                v-if="activePlaylist && !offlineMode"
                variant="secondary"
                :disabled="
                    !!downloadRequest ||
                    !playlistPlaybackIds(activePlaylist).some((id) => !copyIds.has(id))
                "
                @click="saveOffline(playlistPlaybackIds(activePlaylist))"
            >
                <CloudDownload class="size-4" /> Save playlist offline
            </Button>
            <Button
                v-if="activePlaylist && !offlineMode"
                variant="secondary"
                :disabled="!activePlaylist.file_ids.length"
                @click="openExport(activePlaylist.file_ids)"
                >Export playlist</Button
            >
            <section
                v-if="(downloadRequest && !pageTracks.some(track => track.id === downloadProgress?.id)) || downloadResult"
                aria-label="Offline downloads"
                class="space-y-2 rounded-lg border p-2 text-xs"
            >
                <div v-if="downloadRequest && !pageTracks.some(track => track.id === downloadProgress?.id)" class="flex items-center justify-end gap-2 text-muted-foreground">
                    <span role="status">Saving a track outside this view</span>
                    <Button variant="ghost" size="icon" class="size-6" aria-label="Cancel download" title="Cancel download" :disabled="cancellingDownload" @click="cancelDownloads"><X class="size-3.5" /></Button>
                </div>
                <template v-if="downloadResult">
                    <p role="status">
                        {{
                            downloadResult.cancelled
                                ? 'Stopped saving on this browser. Completed copies are kept.'
                                : 'Downloads finished.'
                        }}
                        {{ downloadResult.saved.length }} saved,
                        {{ downloadResult.failures.length }} failed.
                    </p>
                    <ul
                        v-if="downloadResult.failures.length"
                        class="list-disc space-y-1 pl-5"
                    >
                        <li
                            v-for="failure in downloadResult.failures"
                            :key="failure.id"
                        >
                            {{ downloadName(failure.id) }} ·
                            {{ failure.message }}
                        </li>
                    </ul>
                </template>
            </section>
            <div
                v-if="visibleTracks.length"
                role="group"
                aria-label="Track selection and sorting"
                class="flex flex-wrap items-center gap-3 text-sm"
            >
                <label class="flex items-center gap-2">
                    Sort tracks
                    <select
                        v-model="sort"
                        class="bg-background rounded-md border p-2"
                    >
                        <option value="default">
                            {{
                                activePlaylist
                                    ? 'Playlist order'
                                    : 'Library order'
                            }}
                        </option>
                        <option value="name-asc">Name (A–Z)</option>
                        <option value="name-desc">Name (Z–A)</option>
                        <option value="rating">Highest rated</option>
                    </select>
                </label>
                <label class="flex items-center gap-2">
                    <input
                        type="checkbox"
                        :checked="allSelected"
                        :indeterminate="selectedIds.length > 0 && !allSelected"
                        @change="toggleAllTracks"
                    />
                    Select all tracks
                </label>
                <span aria-live="polite"
                    >{{ selectedIds.length }} selected</span
                >
                <Button
                    size="sm"
                    variant="secondary"
                    :disabled="!selectedIds.length"
                    @click="queueSelection"
                    >Add selected to queue</Button
                >
                <Button
                    v-if="!offlineMode"
                    size="sm"
                    variant="secondary"
                    :disabled="
                        !!downloadRequest ||
                        !selectedIds.some((id) => !copyIds.has(id))
                    "
                    @click="saveOffline(selectedIds)"
                >
                    <CloudDownload class="size-4" /> Save selected offline
                </Button>
                <Button
                    v-if="!offlineMode"
                    size="sm"
                    variant="secondary"
                    :disabled="!selectedIds.some(id => id > 0)"
                    @click="openExport(selectedIds.filter(id => id > 0))"
                    >Export selected</Button
                >
                <template v-if="!offlineMode && manualPlaylists.length">
                    <select
                        v-model="destination"
                        aria-label="Destination playlist"
                        class="bg-background rounded-md border p-2"
                        :disabled="
                            !selectedOriginalIds.length || mutationPending
                        "
                    >
                        <option :value="null" disabled>
                            Choose a playlist
                        </option>
                        <option
                            v-for="playlist in manualPlaylists"
                            :key="playlist.id"
                            :value="playlist.id"
                        >
                            {{ playlist.name }}
                        </option>
                    </select>
                    <Button
                        size="sm"
                        variant="secondary"
                        :disabled="
                            destination === null ||
                            !selectedOriginalIds.length ||
                            mutationPending
                        "
                        @click="saveSelection"
                        >Add selected to playlist</Button
                    >
                </template>
            </div>
            <p
                v-if="selected === 'discover'"
                class="text-muted-foreground text-sm"
                role="status"
            >
                {{ visibleTracks.length }}
                {{ visibleTracks.length === 1 ? 'track' : 'tracks' }}
            </p>
            <p
                v-if="!visibleTracks.length"
                class="text-muted-foreground flex min-h-44 flex-col items-center justify-center gap-3 rounded-xl border border-dashed bg-muted/20 p-6 text-center text-sm"
            >
                <Music2 class="size-10 rounded-xl bg-primary/10 p-2 text-primary" />
                {{
                    offlineMode || selected === 'offline'
                        ? 'No offline tracks in this view.'
                        : selected === 'discover' &&
                            (discoveryQuery || discoveryGroup)
                          ? 'No tracks match your search.'
                          : directoryId
                            ? 'No media in this view.'
                            : 'Select a discovery folder to find your media.'
                }}
            </p>
            <ul v-else data-media-track-list aria-label="Music tracks" tabindex="0" class="max-h-[clamp(14rem,calc(100dvh-25rem),48rem)] min-w-0 divide-y overflow-x-hidden overflow-y-auto overscroll-y-contain rounded-xl border bg-card/40 [scrollbar-gutter:stable] focus-visible:outline-primary">
                <li
                    v-for="(track, position) in pageTracks"
                    :key="track.id"
                    :id="'media-track-' + track.id"
                    tabindex="-1"
                    :aria-current="currentTrackId === track.id ? 'true' : undefined"
                    :class="currentTrackId === track.id && 'bg-primary/10 ring-1 ring-inset ring-primary/30'"
                    class="hover:bg-muted/60 flex flex-wrap items-center gap-2 px-3 py-2 transition-colors"
                >
                    <input
                        v-model="selectedTracks"
                        type="checkbox"
                        :value="track.id"
                        :aria-label="'Select ' + mediaTrackName(track)"
                    />
                    <Button
                        size="icon"
                        variant="secondary"
                        :aria-label="'Play ' + mediaTrackName(track)"
                        @click="player?.play(track.id)"
                        ><AudioLines v-if="currentTrackId === track.id && isPlaying" class="size-4 text-primary motion-safe:animate-pulse" aria-label="Playing" /><Play v-else class="size-4" /></Button>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button size="icon" variant="ghost" :aria-label="'Track actions for ' + mediaTrackName(track)" title="Track actions"><Ellipsis class="size-4" /></Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start" class="max-h-80 min-w-48 overflow-y-auto">
                            <DropdownMenuItem @select="player?.enqueue(track.id, true)">Play next</DropdownMenuItem>
                            <DropdownMenuItem @select="player?.enqueue(track.id)">Add to queue</DropdownMenuItem>
                            <template v-if="!offlineMode && (track.id < 0 ? chatMetadata(track.id) : tracksById.has(track.id))">
                                <div class="mt-1 border-t px-2 py-1.5 text-xs font-medium text-muted-foreground">Add to playlist</div>
                                <DropdownMenuItem v-for="playlist in manualPlaylists.filter(p => p.id !== activePlaylist?.id)" :key="playlist.id" :disabled="mutationPending || chatMutating || playlistPlaybackIds(playlist).includes(track.id)" @select="addTrackToPlaylist(track, playlist.id)">
                                    <ListMusic class="size-4" /><span class="flex-1 truncate">{{ playlist.name }}</span><CheckCircle2 v-if="playlistPlaybackIds(playlist).includes(track.id)" class="size-4 text-emerald-500" />
                                </DropdownMenuItem>
                                <DropdownMenuItem v-if="track.id < 0 && activePlaylist && !activePlaylist.media_source_id && !activePlaylist.smart_rules" @select="changeMixedMembership(track.id, activePlaylist.id, true)"><Trash2 class="size-4" /> Remove from playlist</DropdownMenuItem>
                            </template>
                            <DropdownMenuItem v-if="track.id < 0 && copyIds.has(track.id)" @select="removeOfflineCopy(track.id)"><CloudDownload class="size-4" /> Remove offline copy</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <div class="min-w-40 flex-1">
                        <div class="flex items-center gap-2">
                            <MediaCover
                                v-if="
                                    !track.protected &&
                                    track.details?.cover_file_id
                                "
                                :file-id="track.details.cover_file_id"
                                :alt="mediaTrackName(track) + ' cover'"
                                class="size-10"
                            />
                            <p class="text-sm font-medium break-all">
                                {{ mediaTrackName(track) }}
                            </p>
                        </div>
                        <p
                            v-if="
                                !track.protected &&
                                (track.details?.artist || track.details?.album)
                            "
                            class="text-muted-foreground text-xs"
                        >
                            {{
                                [track.details.artist, track.details.album]
                                    .filter(Boolean)
                                    .join(' · ')
                            }}
                        </p>
                        <div
                            class="text-muted-foreground mt-1 flex flex-wrap gap-1 text-xs"
                        >
                            <span class="inline-flex items-center gap-1 tabular-nums" :title="t('Play count')"><Play class="size-3" />{{ track.play_count === undefined ? '—' : track.play_count.toLocaleString() }}</span>
                            <span v-if="track.published_at">{{ new Date(track.published_at * 1000).toLocaleDateString() }}</span>
                            <span v-if="copyIds.has(track.id)"
                                >Saved offline</span
                            >
                            <span
                                v-for="tag in track.tags"
                                :key="tag.id"
                                class="inline-flex gap-1 rounded-full border px-2"
                            >
                                <span v-if="tag.color" class="size-2 self-center rounded-full" :style="{ backgroundColor: tag.color }" />{{ tag.name }}

                            </span>
                        </div>
                    </div>
                    <template v-if="canReorder && visibleTracks.length > 1">
                        <Button
                            size="icon"
                            variant="ghost"
                            :aria-label="'Move up: ' + mediaTrackName(track)"
                            :aria-disabled="mutationPending || (mediaPage - 1) * mediaPerPage + position === 0"
                            @click="reorderPlaylistTrack(track.id, -1)"
                            ><ArrowUp class="size-4"
                        /></Button>
                        <Button
                            size="icon"
                            variant="ghost"
                            :aria-label="'Move down: ' + mediaTrackName(track)"
                            :aria-disabled="
                                mutationPending ||
                                (mediaPage - 1) * mediaPerPage + position === visibleTracks.length - 1
                            "
                            @click="reorderPlaylistTrack(track.id, 1)"
                            ><ArrowDown class="size-4"
                        /></Button>
                    </template>
                    <Button
                        v-if="!offlineMode && tracksById.has(track.id)"
                        size="icon"
                        variant="ghost"
                        :aria-label="
                            'Edit details for ' + mediaTrackName(track)
                        "
                        @click="openTrackDetails(track)"
                        ><Info class="size-4"
                    /></Button>
                    <Button
                        v-if="!offlineMode"
                        size="icon"
                        variant="ghost"
                         :aria-label="copyIds.has(track.id) ? 'Saved offline' : 'Save offline'"
                        :title="copyIds.has(track.id) ? 'Saved offline' : 'Save offline'"
                        :class="copyIds.has(track.id) && 'text-emerald-500'"
                        :disabled="!!downloadRequest || copyIds.has(track.id)"
                        @click="saveOffline([track.id])"
                        ><CheckCircle2 v-if="copyIds.has(track.id)" class="size-4" /><CloudDownload v-else class="size-4" /></Button>
                    <OfflinePinButton v-if="!offlineMode" :account="account" :kind="track.id < 0 ? 'chat' : 'file'" :id="Math.abs(track.id)" compact />
                    <MediaTrackPreferences
                        :favorite="track.favorite" :rating="track.rating"
                        :disabled="offlineMode || mutationPending || (track.id > 0 ? !tracksById.has(track.id) : !chatMetadata(track.id))"
                        @favorite="value => saveTrackPreference(track.id, { favorite: value })"
                        @rating="value => saveTrackPreference(track.id, { rating: value })"
                    />
                    <Button
                        v-if="!offlineMode && !track.protected && (track.id < 0 ? chatMetadata(track.id) : tracksById.has(track.id))"
                        size="icon" variant="ghost" :aria-label="t('Manage tags')" :title="t('Manage tags')"
                        @click="editMediaTags(track.id < 0 ? 'chat' : 'file', track.id, mediaTrackName(track), track.tags)"
                    ><Tag class="size-4" /></Button>
                    <Button
                        v-if="
                            track.id > 0 && activePlaylist &&
                            !activePlaylist.smart_rules &&
                            !offlineMode
                        "
                        size="icon"
                        variant="ghost"
                        aria-label="Remove from playlist"
                        :disabled="mutationPending"
                        @click="
                            submit(
                                'patch',
                                updatePlaylist.url(activePlaylist.id),
                                {
                                    remove_file_id: track.id,
                                },
                            )
                        "
                        ><X class="size-4"
                    /></Button>

                    <InlineDownloadProgress v-if="downloadRequest && downloadProgress?.id === track.id" :percent="downloadProgress.total ? Math.floor(downloadProgress.bytes / downloadProgress.total * 100) : undefined" :cancelling="cancellingDownload" class="basis-full" @cancel="cancelDownloads" />
                </li>
            </ul>
            <MediaPagination :page="mediaPage" :size="mediaPerPage" :total="visibleTracks.length" @page="changeMediaPage" @size="changeMediaSize" />

            <Dialog v-model:open="trackDetailsOpen">
                <MediaTrackDetails
                    v-if="trackDetailsOpen && trackForDetails"
                    :track="trackForDetails"
                    :account="account"
                    :artwork="artwork"
                    :saved-copy="copyIds.has(trackForDetails.id)"
                    @saved="onTrackDetailsSaved"
                />
            </Dialog>
            </template>
        </main>
        <Dialog v-model:open="smartPlaylistOpen">
            <DialogContent class="max-h-[90dvh] overflow-y-auto">
                <DialogTitle>{{
                    smartPlaylistBeingEdited
                        ? 'Edit smart playlist'
                        : 'Create smart playlist'
                }}</DialogTitle>
                <DialogDescription
                    >Tracks must match every rule you set. Protected
                    metadata stays in the vault.</DialogDescription
                >
                <MediaSmartPlaylistForm
                    v-if="smartPlaylistOpen"
                    :playlist="smartPlaylistBeingEdited"
                    :tag-options="tagOptions"
                    @save="saveSmartPlaylist"
                />
            </DialogContent>
        </Dialog>
        <Dialog v-model:open="exportOpen">
            <MediaExportDialog
                v-if="exportOpen"
                :account="account"
                :ids="exportIds"
                :encrypted="
                    exportIds.some((id) => tracksById.get(id)?.encrypted)
                "
                :names="exportNames"
            />
        </Dialog>
        <Dialog :open="playlistAction !== null" @update:open="value => { if (!value && !mutationPending) playlistAction = null; }">
            <DialogContent v-if="playlistActionTarget">
                <DialogTitle>{{ t(playlistAction === 'delete' ? 'Delete playlist' : playlistAction === 'rename' ? 'Rename playlist' : playlistAction === 'folder' ? 'Move to folder' : 'Playlist cover') }}</DialogTitle>
                <DialogDescription>{{ playlistActionTarget.name }}</DialogDescription>
                <form class="space-y-4" @submit.prevent="savePlaylistAction">
                    <p v-if="playlistAction === 'delete'" class="text-sm text-muted-foreground">{{ t('Original files and saved browser copies will not be deleted.') }}</p>
                    <label v-else-if="playlistAction === 'rename'" class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="playlistActionName" maxlength="100" required /></label>
                    <label v-else-if="playlistAction === 'folder'" class="grid gap-1 text-sm">{{ t('Playlist folder') }}<select v-model="playlistActionFolder" class="w-full rounded-md border bg-background p-2"><option :value="null">{{ t('Top level') }}</option><option v-for="folder in folderOptions" :key="folder.id" :value="folder.id">{{ '　'.repeat(folder.depth) + folder.name }}</option></select></label>
                    <label v-else class="grid gap-1 text-sm">{{ t('Playlist cover') }}<MediaCover :file-id="playlistActionCover" :alt="playlistActionTarget.name" /><select v-model="playlistActionCover" class="w-full rounded-md border bg-background p-2"><option :value="null">{{ t('No cover') }}</option><option v-for="cover in artwork" :key="cover.id" :value="cover.id">{{ cover.name }}</option></select></label>
                    <DialogFooter>
                        <Button type="button" variant="outline" :disabled="mutationPending" @click="playlistAction = null">{{ t('Cancel') }}</Button>
                        <Button type="submit" :variant="playlistAction === 'delete' ? 'destructive' : 'default'" :disabled="mutationPending || offlineMode || (playlistAction === 'rename' && !playlistActionName.trim())">{{ t(playlistAction === 'delete' ? 'Delete playlist' : 'Save') }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
        <div
            class="bg-background relative z-10 min-w-0 self-end rounded-b-2xl border-t shadow-lg lg:col-span-2 lg:max-h-[48dvh] lg:overflow-y-auto lg:overscroll-contain"
        >
            <MediaPlayback
                ref="player"
                docked
                :account="account"
                :tracks="visibleTracks"
                :resume-tracks="[...tracks, ...manualChatTracks]"
                :playlist-id="activePlaylist?.id ?? null"
                :resolve-resume-tracks="resolveResumeTracks"
                @resumed="restorePlaybackPlaylist"
                :copies="copies"
                :offline="offlineMode"
                :remote-url="remotePlaybackUrl"
                :fallback-remote-url="
                    fallbackPlaybackUrl
                "
                :remote-encrypted="remoteEncrypted"
                @played="recordPlayback"
                @listened="recordListening"
                @state="playbackState"
                @focus="focusPlayingTrack"
            />
        </div>
    </div>
</template>

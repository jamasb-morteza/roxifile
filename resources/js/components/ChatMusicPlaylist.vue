<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ListMusic, LoaderCircle, Music2, Play, RefreshCw, Search, Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { musicRequest, type ChatTrack } from '@/lib/chatMusic';

const props = defineProps<{ id: number; offline: boolean; initialSync: boolean }>();
const emit = defineEmits<{ play: [id: number, tracks: ChatTrack[]]; remove: []; ready: [] }>();
const tracks = ref<ChatTrack[]>([]);
const search = ref('');
const loading = ref(false);
const syncing = ref(false);
const error = ref('');
const complete = ref<boolean | null>(null);
const confirmDelete = ref(false);
const controller = new AbortController();
const filtered = computed(() => tracks.value.filter(track => [track.name, track.details?.title, track.details?.artist].join(' ').toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
function duration(seconds?: number | null) {
    if (seconds == null) return '—';
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
}
async function load() {
    loading.value = true;
    try {
        tracks.value = (await musicRequest<{ tracks: ChatTrack[] }>('/media/chat-playlists/' + props.id + '/tracks', undefined, controller.signal)).tracks;
    } catch (e) {
        if (!controller.signal.aborted) error.value = (e as Error).message;
    } finally { loading.value = false; }
}
async function sync() {
    if (syncing.value || props.offline) return;
    syncing.value = true;
    error.value = '';
    try {
        // Limit each interactive run; users can resume at the saved cursor.
        for (let page = 0; page < 10 && !controller.signal.aborted; page++) {
            const result = await musicRequest<{complete: boolean; count: number}>('/media/chat-playlists/' + props.id + '/sync', {}, controller.signal);
            complete.value = result.complete;
            await load();
            if (result.complete || props.offline) break;
        }
    } catch (e) {
        if (!controller.signal.aborted) error.value = (e as Error).message;
    } finally { syncing.value = false; emit('ready'); }
}
onMounted(async () => {
    if (props.offline) return;
    await load();
    if (props.initialSync && !controller.signal.aborted) await sync();
});
onBeforeUnmount(() => controller.abort());
</script>
<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-4">
            <div class="flex items-center gap-3">
                <span class="grid size-12 place-items-center rounded-xl bg-primary/10 text-primary"><ListMusic class="size-6" /></span>
                <div><h3 class="font-semibold">Telegram music</h3><p class="text-xs text-muted-foreground">{{ tracks.length }} tracks · Stream directly from Telegram</p></div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button :disabled="offline || !filtered.length" @click="emit('play', filtered[0].id, filtered)"><Play class="size-4" /> Play all</Button>
                <Button variant="outline" :disabled="offline || syncing || loading" @click="sync"><RefreshCw class="size-4" :class="syncing && 'animate-spin'" /> {{ syncing ? 'Syncing…' : complete === false ? 'Continue sync' : 'Sync music' }}</Button>
                <Button variant="ghost" size="icon" aria-label="Delete playlist" :disabled="syncing || offline" @click="confirmDelete = !confirmDelete"><Trash2 class="size-4" /></Button>
            </div>
        </div>
        <div v-if="confirmDelete" class="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm"><span class="flex-1">Remove this playlist? Telegram messages will remain untouched.</span><Button variant="outline" size="sm" @click="confirmDelete = false">Cancel</Button><Button variant="destructive" size="sm" @click="emit('remove'); confirmDelete = false">Delete playlist</Button></div>
        <p v-if="offline" class="rounded-lg border p-3 text-sm text-muted-foreground">Connect to the internet to stream or sync Telegram music.</p>
        <p v-if="error" role="alert" class="rounded-lg border border-destructive/30 p-3 text-sm text-destructive">{{ error }}</p>
        <p v-if="syncing || loading" role="status" class="flex items-center gap-2 text-sm text-muted-foreground"><LoaderCircle class="size-4 animate-spin" /> {{ syncing ? 'Discovering music in this chat…' : 'Loading playlist…' }}</p>
        <div class="relative"><Search class="absolute start-3 top-3 size-4 text-muted-foreground" /><Input v-model="search" class="ps-9" placeholder="Search music in playlist" /></div>
        <div class="divide-y overflow-hidden rounded-xl border">
            <button v-for="track in filtered" :key="track.id" type="button" :disabled="offline" class="group flex w-full items-center gap-3 p-3 text-start hover:bg-muted disabled:opacity-50" @click="emit('play', track.id, filtered)">
                <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><Music2 class="size-5 group-hover:hidden" /><Play class="hidden size-5 group-hover:block" /></span>
                <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium">{{ track.details?.title || track.name }}</span><span class="block truncate text-xs text-muted-foreground">{{ track.details?.artist || track.name }}</span></span>
                <span class="text-xs tabular-nums text-muted-foreground">{{ duration(track.details?.duration) }}</span><Play class="size-4 text-muted-foreground" />
            </button>
            <p v-if="!filtered.length && !loading && !syncing" class="p-10 text-center text-sm text-muted-foreground">{{ search ? 'No matching tracks.' : 'No music yet. Sync this chat to discover tracks.' }}</p>
        </div>
    </section>
</template>

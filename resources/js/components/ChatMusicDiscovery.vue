<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Check, ChevronRight, LoaderCircle, MessageCircle, Music2, Plus, Search, Send, Users, Radio } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { musicRequest, type MusicChat, type MusicConnection } from '@/lib/chatMusic';

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ created: [id: number] }>();
const connections = ref<MusicConnection[]>([]);
const chats = ref<MusicChat[]>([]);
const connection = ref<number | null>(null);
const chosen = ref<string | null>(null);
const search = ref('');
const busy = ref(false);
const creating = ref(false);
const error = ref('');
let controller: AbortController | undefined;
const filtered = computed(() => chats.value.filter(chat => (chat.name + ' ' + chat.type).toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())));
const selectedChat = computed(() => chats.value.find(chat => chat.id === chosen.value));
const chatIcon = (type: MusicChat['type']) => type === 'channel' ? Radio : type === 'private' ? MessageCircle : Users;

async function loadConnections() {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    busy.value = true;
    error.value = '';
    connections.value = [];
    try {
        connections.value = (await musicRequest<{connections: MusicConnection[]}>('/media/chat-discovery/connections', undefined, request.signal)).connections;
    } catch (e) {
        if (!request.signal.aborted) error.value = (e as Error).message;
    } finally {
        if (controller === request) busy.value = false;
    }
}
async function loadChats(id: number) {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    connection.value = id;
    chosen.value = null;
    search.value = '';
    chats.value = [];
    busy.value = true;
    error.value = '';
    try {
        chats.value = (await musicRequest<{chats: MusicChat[]}>('/media/chat-discovery/connections/' + id + '/chats', undefined, request.signal)).chats;
    } catch (e) {
        if (!request.signal.aborted) error.value = (e as Error).message;
    } finally {
        if (controller === request) busy.value = false;
    }
}
async function create() {
    if (connection.value === null || !chosen.value || creating.value) return;
    creating.value = true;
    error.value = '';
    try {
        const result = await musicRequest<{id: number}>('/media/chat-playlists', {account_id: connection.value, chat_id: chosen.value});
        emit('created', result.id);
        open.value = false;
    } catch (e) { error.value = (e as Error).message; }
    finally { creating.value = false; }
}
watch(open, (value) => {
    if (value) {
        connection.value = null;
        chosen.value = null;
        chats.value = [];
        void loadConnections();
    } else controller?.abort();
});
onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90dvh] overflow-y-auto sm:max-w-xl" :show-close-button="!creating" @escape-key-down="creating && $event.preventDefault()" @interact-outside="creating && $event.preventDefault()">
            <div class="flex items-center gap-3">
                <div class="grid size-12 shrink-0 place-items-center rounded-2xl bg-primary/15 text-primary"><Send class="size-6" /></div>
                <div>
                    <DialogTitle>Chat Music Discovery</DialogTitle>
                    <DialogDescription>Turn a Telegram chat, group or channel into a music playlist.</DialogDescription>
                </div>
            </div>
            <div class="flex items-center gap-2 text-xs font-medium text-muted-foreground">
                <span :class="connection === null && 'text-primary'">1. Connection</span><ChevronRight class="size-3" />
                <span :class="connection !== null && 'text-primary'">2. Select chat</span>
            </div>
            <div v-if="error" role="alert" class="rounded-lg border border-destructive/30 p-3 text-sm text-destructive">
                {{ error }}
                <Button v-if="!creating" variant="ghost" size="sm" @click="connection === null ? loadConnections() : loadChats(connection)">Retry</Button>
            </div>
            <div v-if="connection === null" class="max-h-72 space-y-2 overflow-y-auto">
                <button v-for="item in connections" :key="item.id" type="button" class="flex w-full items-center gap-3 rounded-xl border p-3 text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-primary" @click="loadChats(item.id)">
                    <Send class="size-5 shrink-0 text-primary" />
                    <span class="min-w-0 flex-1 truncate font-medium">{{ item.name }}</span>
                    <span class="rounded-full bg-muted px-2 py-1 text-xs">{{ item.shared ? 'Shared' : 'Personal' }}</span>
                    <ChevronRight class="size-4 text-muted-foreground" />
                </button>
                <p v-if="!busy && !error && !connections.length" class="p-6 text-center text-sm text-muted-foreground">No eligible connected Telegram accounts.</p>
            </div>
            <template v-else>
                <div class="flex items-center justify-between text-sm">
                    <span class="truncate font-medium">{{ connections.find(c => c.id === connection)?.name }}</span>
                    <Button variant="ghost" size="sm" :disabled="creating" @click="controller?.abort(); connection = null; chosen = null; error = ''; busy = false">Change</Button>
                </div>
                <div class="relative"><Search class="absolute start-3 top-3 size-4 text-muted-foreground" /><Input v-model="search" placeholder="Search chats, groups and channels" class="ps-9" /></div>
                <div class="max-h-72 space-y-1 overflow-y-auto" role="group" aria-label="Choose Telegram chat">
                    <button v-for="chat in filtered" :key="chat.id" type="button" :aria-pressed="chosen === chat.id" :disabled="creating" class="flex w-full items-center gap-3 rounded-lg border border-transparent p-2.5 text-start hover:bg-muted" :class="chosen === chat.id && 'border-primary/40 bg-primary/10'" @click="chosen = chat.id">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-muted text-primary"><component :is="chatIcon(chat.type)" class="size-5" /></span>
                        <span class="min-w-0 flex-1"><span class="block truncate text-sm font-medium">{{ chat.name }}</span><span class="text-xs capitalize text-muted-foreground">{{ chat.type }}</span></span>
                        <Check v-if="chosen === chat.id" class="size-5 text-primary" />
                    </button>
                    <p v-if="!busy && !error && !filtered.length" class="p-6 text-center text-sm text-muted-foreground">No matching chats.</p>
                </div>
            </template>
            <div v-if="busy" role="status" class="flex items-center justify-center gap-2 p-6 text-sm text-muted-foreground"><LoaderCircle class="size-5 animate-spin" /> Loading Telegram…</div>
            <div class="flex items-center justify-between gap-3 border-t pt-4">
                <span class="min-w-0 truncate text-xs text-muted-foreground"><Music2 class="me-1 inline size-4" />{{ selectedChat?.name ?? 'Music stays on Telegram' }}</span>
                <Button :disabled="!chosen || busy || creating" @click="create"><LoaderCircle v-if="creating" class="size-4 animate-spin" /><Plus v-else class="size-4" /> Add playlist</Button>
            </div>
        </DialogContent>
    </Dialog>
</template>

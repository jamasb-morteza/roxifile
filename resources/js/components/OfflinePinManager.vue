<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardHeader,
    CardTitle,
    CardDescription,
    CardContent,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
} from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import {
    freeUnpinnedOfflineSpace,
    listBrowserCopies,
    onBrowserCopiesChanged,
    type BrowserCopy,
} from '@/lib/browserDownloads';
import {
    pinChanged,
    pinMembers,
    readPins,
    setOfflinePin,
    setPinBudget,
    setPinPaused,
    type PinKind,
    type PinState,
} from '@/lib/offlinePinState';
import {
    pinSyncAccount,
    pinSyncProgress,
    pinSyncResult,
    pinSyncRunning,
} from '@/lib/offlinePinTransfer';
import {
    formatFileSize,
    formatNumber,
    type TranslationKey,
} from '@/lib/localization.js';
const props = defineProps<{ account: number }>();
const { t, locale } = useLocalization();
const state = ref<PinState>({ pins: [], budget: null, paused: true });
const copies = ref<BrowserCopy[]>([]);
const budgetInput = ref('');
const busy = ref(false);
const error = ref('');
const notice = ref('');
const target = ref<BrowserCopy | null>(null);
let generation = 0;
let unsubscribe: (() => void) | undefined;
let disposed = false;
const labels: Record<PinKind, TranslationKey> = {
    file: 'File',
    folder: 'Folder',
    playlist: 'Playlist',
    favorites: 'Favorites',
    chat: 'Telegram music',
};
const running = computed(
    () => pinSyncAccount.value === props.account && pinSyncRunning.value,
);
const progress = computed(() =>
    pinSyncAccount.value === props.account ? pinSyncProgress.value : undefined,
);
const result = computed(() =>
    pinSyncAccount.value === props.account ? pinSyncResult.value : undefined,
);
const used = computed(() =>
    copies.value.reduce((sum, copy) => sum + copy.size, 0),
);
const protectedIds = computed(() => pinMembers(state.value));
const safeToFree = computed(() =>
    state.value.pins.every((pin) => pin.status === 'current'),
);
const candidates = computed(() =>
    copies.value.filter((copy) => !protectedIds.value.has(copy.id)),
);
const availableIds = computed(
    () =>
        new Set(
            copies.value
                .filter((copy) => copy.available)
                .map((copy) => copy.id),
        ),
);

function refreshState(): void {
    try {
        state.value = readPins(props.account);
    } catch {
        state.value = { pins: [], budget: null, paused: true };
        copies.value = [];
    }
}
async function refreshCopies(): Promise<void> {
    const current = ++generation;
    const account = props.account;
    try {
        const rows = await listBrowserCopies(account);
        if (!disposed && current === generation && account === props.account)
            copies.value = rows;
    } catch {
        if (!disposed && current === generation) copies.value = [];
    }
}
function refresh(): void {
    refreshState();
    void refreshCopies();
}
async function action(callback: () => Promise<unknown>): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    const account = props.account;
    try {
        await callback();
    } catch (cause) {
        if (props.account === account)
            error.value = t(
                (cause instanceof Error
                    ? cause.message
                    : 'Offline pin synchronization failed.') as TranslationKey,
            );
    } finally {
        busy.value = false;
        refresh();
    }
}
function saveBudget(): void {
    void action(async () => {
        const value = budgetInput.value.trim();
        const bytes =
            value === '' ? null : Math.floor(Number(value) * 1024 * 1024);
        await setPinBudget(props.account, bytes);
        notice.value = t('Offline storage budget updated.');
    });
}
function free(): void {
    const copy = target.value;
    if (!copy) return;
    target.value = null;
    void action(async () => {
        const bytes = await freeUnpinnedOfflineSpace(props.account, copy, true);
        notice.value = t('Offline copy removed: :size', {
            size: formatFileSize(bytes, locale.value),
        });
    });
}
watch(
    () => props.account,
    () => {
        generation++;
        target.value = null;
        error.value = '';
        notice.value = '';
        copies.value = [];
        refresh();
        budgetInput.value =
            state.value.budget === null
                ? ''
                : String(state.value.budget / 1024 / 1024);
    },
);
onMounted(() => {
    refresh();
    budgetInput.value =
        state.value.budget === null
            ? ''
            : String(state.value.budget / 1024 / 1024);
    unsubscribe = onBrowserCopiesChanged(refresh);
    window.addEventListener(pinChanged, refreshState);
});
onUnmounted(() => {
    disposed = true;
    generation++;
    unsubscribe?.();
    window.removeEventListener(pinChanged, refreshState);
});
</script>
<template>
    <Card>
        <CardHeader>
            <CardTitle class="text-base">{{
                t('Selective offline sync')
            }}</CardTitle>
            <CardDescription>{{
                t(
                    'Pin files, folders, playlists or favorites to keep their current members offline while this app is open, visible and online. Unpinning never deletes a saved copy.',
                )
            }}</CardDescription>
        </CardHeader>
        <CardContent class="space-y-4">
            <p v-if="error" class="text-destructive text-sm" role="alert">
                {{ error }}
            </p>
            <p v-if="notice" class="text-sm" role="status">{{ notice }}</p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    size="sm"
                    :disabled="busy || running || !state.pins.length"
                    @click="action(() => setPinPaused(account, false))"
                    >{{ t('Sync pins now') }}</Button
                >
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="busy || state.paused"
                    @click="action(() => setPinPaused(account, true))"
                    >{{ t('Pause offline sync') }}</Button
                >
                <span class="text-muted-foreground text-sm">{{
                    t(
                        state.paused
                            ? 'Offline sync paused'
                            : 'Foreground sync enabled',
                    )
                }}</span>
            </div>
            <div v-if="running && progress" class="space-y-2" role="status">
                <p class="text-sm">
                    {{
                        t(
                            progress.phase === 'membership'
                                ? 'Refreshing pin membership…'
                                : 'Downloading pinned files…',
                        )
                    }}
                    {{ formatNumber(progress.position, locale) }} /
                    {{ formatNumber(progress.count, locale) }}
                </p>
                <progress
                    v-if="progress.total"
                    class="w-full"
                    :value="progress.bytes"
                    :max="progress.total"
                />
                <p v-if="progress.total" class="text-muted-foreground text-xs">
                    {{ formatFileSize(progress.bytes, locale) }} /
                    {{ formatFileSize(progress.total, locale) }}
                </p>
            </div>
            <div v-if="result" class="space-y-1 text-sm" role="status">
                <p>
                    {{
                        t(':saved downloaded; :reused already available.', {
                            saved: formatNumber(result.saved, locale),
                            reused: formatNumber(result.reused, locale),
                        })
                    }}
                </p>
                <p v-if="result.cancelled">{{ t('Offline sync interrupted; completed copies are preserved.') }}</p>
                <ul
                    v-if="result.failures.length"
                    class="text-destructive max-h-32 list-inside list-disc overflow-y-auto"
                >
                    <li
                        v-for="(failure, index) in result.failures"
                        :key="index"
                    >
                        <bdi>{{ failure.key }}</bdi> ·
                        {{ t(failure.message as TranslationKey) }}
                    </li>
                </ul>
            </div>
            <p v-if="!state.pins.length" class="text-muted-foreground text-sm">
                {{
                    t(
                        'No offline selections pinned. Use the pin action in Files or Media.',
                    )
                }}
            </p>
            <ul v-else class="max-h-64 space-y-2 overflow-y-auto">
                <li
                    v-for="pin in state.pins"
                    :key="pin.token"
                    class="flex items-center justify-between gap-2 rounded-lg border p-2 text-sm"
                >
                    <div>
                        <p>
                            {{ t(labels[pin.kind]) }}
                            <bdi v-if="pin.id"
                                >#{{ formatNumber(pin.id, locale) }}</bdi
                            >
                        </p>
                        <p class="text-muted-foreground text-xs">
                            {{
                                t(
                                    pin.status === 'current'
                                        ? 'Membership current'
                                        : pin.status === 'pending'
                                          ? 'Membership pending'
                                          : 'Membership unavailable',
                                )
                            }}
                            ·
                            {{
                                pin.members.filter((id) => availableIds.has(id))
                                    .length
                            }}
                            / {{ pin.members.length }}
                        </p>
                    </div>
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="busy"
                        @click="
                            action(() =>
                                setOfflinePin(account, pin.kind, pin.id, false),
                            )
                        "
                        >{{ t('Unpin offline selection') }}</Button
                    >
                </li>
            </ul>
            <div class="space-y-2 border-t pt-4">
                <p class="font-medium text-sm">
                    {{ t('Offline storage budget') }}
                </p>
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Budget counts cataloged bytes across both drivers, including duplicate copies. Leave blank for no limit. Writes and migrations need room for the complete new copy; physical free space may differ.',
                        )
                    }}
                </p>
                <p class="text-sm">
                    {{ formatFileSize(used, locale) }} /
                    {{
                        state.budget === null
                            ? t('Unlimited')
                            : formatFileSize(state.budget, locale)
                    }}
                </p>
                <label for="pin-budget" class="text-sm">{{
                    t('Budget in MiB')
                }}</label>
                <div class="flex flex-wrap gap-2">
                    <input
                        id="pin-budget"
                        v-model="budgetInput"
                        type="number"
                        min="0"
                        step="any"
                        class="bg-background w-40 rounded-md border p-2 text-sm"
                        :disabled="busy"
                    />
                    <Button size="sm" :disabled="busy" @click="saveBudget">{{
                        t('Save budget')
                    }}</Button>
                </div>
            </div>
            <div class="space-y-2 border-t pt-4">
                <p class="font-medium text-sm">{{ t('Free up space') }}</p>
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Only unpinned saved copies can be removed here. Sync membership first if it is unavailable. The original Telegram files are never deleted.',
                        )
                    }}
                </p>
                <ul class="max-h-64 space-y-2 overflow-y-auto">
                    <li
                        v-for="copy in candidates"
                        :key="copy.path"
                        class="flex items-center justify-between gap-2 rounded-lg border p-2 text-sm"
                    >
                        <div class="min-w-0">
                            <p class="truncate">
                                {{
                                    copy.metadata_protected
                                        ? t('Protected file')
                                        : copy.name
                                }}
                            </p>
                            <p class="text-muted-foreground text-xs">
                                {{
                                    t(
                                        copy.storage_driver === 'local'
                                            ? 'Local File System'
                                            : 'Browser Storage',
                                    )
                                }}
                                · {{ formatFileSize(copy.size, locale) }}
                            </p>
                        </div>
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="busy || running || !safeToFree"
                            @click="target = copy"
                            >{{ t('Remove offline copy') }}</Button
                        >
                    </li>
                </ul>
                <Dialog
                    :open="!!target"
                    @update:open="
                        (value) => {
                            if (!value) target = null;
                        }
                    "
                >
                    <DialogContent>
                        <DialogHeader
                            ><DialogTitle>{{
                                t('Remove offline copy?')
                            }}</DialogTitle
                            ><DialogDescription>{{
                                t(
                                    'Remove only this saved offline snapshot. The Telegram original and other copies are preserved.',
                                )
                            }}</DialogDescription></DialogHeader
                        >
                        <div class="flex justify-end gap-2">
                            <Button variant="outline" @click="target = null">{{
                                t('Cancel')
                            }}</Button
                            ><Button
                                variant="destructive"
                                :disabled="busy || running || !safeToFree"
                                @click="free"
                                >{{ t('Confirm offline removal') }}</Button
                            >
                        </div>
                    </DialogContent>
                </Dialog>
            </div>
        </CardContent>
    </Card>
</template>

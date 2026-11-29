<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { FolderOpen, HardDrive, RefreshCw } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import {
    browserStorageAvailable,
    retainBrowserCopies,
    retainsBrowserCopies,
    listBrowserCopies,
    onBrowserCopiesChanged,
    migrateOfflineCopies,
    removeVerifiedMigrationSources,
    type OfflineMigrationProgress,
    type OfflineMigrationResult,
} from '@/lib/browserDownloads';
import {
    localFilesystemStorage,
    type LocalFilesystemStatus,
} from '@/lib/localFilesystemStorage';
import {
    formatFileSize,
    formatNumber,
    type TranslationKey,
} from '@/lib/localization.js';
import type { OfflineStorageDriverId } from '@/lib/offlineStorage';
import {
    offlineSettingsGuard,
    preferredOfflineDriver,
    setPreferredOfflineDriver,
    summarizeOfflineUsage,
} from '@/lib/offlineStorageSettings';
import { edit } from '@/routes/settings/offline-storage';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Offline Storage & Sync', href: edit() }],
    },
});

const page = usePage();
const account = computed(() => page.props.auth.user.id);
const { t, locale } = useLocalization();
const preferred = ref<OfflineStorageDriverId | null>(null);
const localStatus = ref<LocalFilesystemStatus | null>(null);
const directoryName = ref<string | null>(null);
const opfsAvailable = ref(false);
const retainCopies = ref(false);
const usage = ref<ReturnType<typeof summarizeOfflineUsage> | null>(null);
const reconnect = ref<(() => Promise<LocalFilesystemStatus>) | null>(null);
const busy = ref(false);
const loading = ref(true);
const error = ref<TranslationKey | null>(null);
const notice = ref<TranslationKey | null>(null);
let generation = 0;
let disposed = false;
let stopCopiesChanged: (() => void) | undefined;

const migrationSource = ref<OfflineStorageDriverId>('opfs');
const migrationRequest = shallowRef<AbortController>();
const migrationProgress = ref<OfflineMigrationProgress>();
const migrationResult = ref<OfflineMigrationResult>();
const migrationError = ref<TranslationKey | null>(null);
const confirmRemoval = ref(false);
const migrationReady = computed(
    () =>
        opfsAvailable.value &&
        localStatus.value === 'ready' &&
        !!usage.value?.[migrationSource.value].count,
);
const migrationSourceName = computed<TranslationKey>(() =>
    migrationSource.value === 'opfs' ? 'Browser Storage' : 'Local File System',
);
const migrationDestinationName = computed<TranslationKey>(() =>
    migrationSource.value === 'opfs' ? 'Local File System' : 'Browser Storage',
);

function selectMigrationSource(source: OfflineStorageDriverId): void {
    if (busy.value || loading.value) return;
    migrationSource.value = source;
    migrationResult.value = undefined;
    migrationProgress.value = undefined;
    migrationError.value = null;
}

function startMigration(removeSources = false): void {
    if (!migrationReady.value || busy.value || loading.value) return;
    // Only the confirm dialog's destructive action can enter removal mode.
    if (removeSources && !confirmRemoval.value) return;
    confirmRemoval.value = false;
    const source = migrationSource.value;
    void perform(async (id, valid) => {
        const request = new AbortController();
        migrationRequest.value = request;
        migrationProgress.value = undefined;
        migrationResult.value = undefined;
        migrationError.value = null;
        const update = (progress: OfflineMigrationProgress) => {
            if (!valid()) request.abort();
            else migrationProgress.value = progress;
        };
        try {
            const result = removeSources
                ? await removeVerifiedMigrationSources(
                      id,
                      source,
                      true,
                      request.signal,
                      update,
                  )
                : await migrateOfflineCopies(
                      id,
                      source,
                      request.signal,
                      update,
                  );
            if (valid()) migrationResult.value = result;
        } catch (cause) {
            if (valid())
                migrationError.value = request.signal.aborted
                    ? 'Migration paused. Run the same direction again to resume.'
                    : ((cause instanceof Error
                          ? cause.message
                          : 'Offline copy migration failed.') as TranslationKey);
        } finally {
            if (migrationRequest.value === request)
                migrationRequest.value = undefined;
        }
    });
}

const statusLabels: Record<LocalFilesystemStatus, TranslationKey> = {
    unsupported: 'Local filesystem is not supported',
    unconfigured: 'No directory selected',
    'permission-required': 'Permission required',
    'permission-denied': 'Permission denied',
    'missing-directory': 'Directory is missing',
    ready: 'Directory connected',
};

const drivers = [
    { id: 'opfs', title: 'Browser Storage', icon: HardDrive },
    { id: 'local', title: 'Local File System', icon: FolderOpen },
] as const;

async function refresh(): Promise<void> {
    if (disposed || busy.value) return;
    const id = account.value;
    const current = ++generation;
    const validAccount = offlineSettingsGuard(id);
    const valid = () => !disposed && current === generation && validAccount();
    loading.value = true;
    try {
        preferred.value = preferredOfflineDriver(id);
    } catch {
        preferred.value = null;
    }
    opfsAvailable.value = browserStorageAvailable();
    retainCopies.value = retainsBrowserCopies(id);
    localStatus.value = null;
    directoryName.value = null;
    reconnect.value = null;
    usage.value = null;

    try {
        const [catalog, connection] = await Promise.allSettled([
            listBrowserCopies(id),
            (async () => {
                const status = await localFilesystemStorage.status(id);
                const name = await localFilesystemStorage.directoryName(id);
                const retry =
                    status === 'permission-required' ||
                    status === 'permission-denied'
                        ? await localFilesystemStorage.prepareReconnect(id)
                        : null;
                return { status, name, retry };
            })(),
        ]);
        if (!valid()) return;
        if (catalog.status === 'fulfilled')
            usage.value = summarizeOfflineUsage(catalog.value);
        if (connection.status === 'fulfilled') {
            localStatus.value = connection.value.status;
            directoryName.value = connection.value.name;
            reconnect.value = connection.value.retry;
        }
    } finally {
        if (!disposed && current === generation) loading.value = false;
    }
}

function failureMessage(cause: unknown): TranslationKey {
    if (cause instanceof DOMException) {
        if (cause.name === 'AbortError')
            return 'Directory selection was cancelled';
        if (cause.name === 'NotAllowedError' || cause.name === 'SecurityError')
            return 'Permission denied';
    }
    if (
        cause instanceof Error &&
        cause.message.includes('Connect the local offline directory')
    )
        return 'Connect the local offline directory first.';
    if (cause instanceof Error && cause.message.includes('Migrate its copies'))
        return 'Move existing local copies before changing the directory.';
    return 'Offline storage settings could not be updated. Try again.';
}

async function perform(
    action: (id: number, valid: () => boolean) => Promise<void>,
): Promise<void> {
    if (busy.value || loading.value || disposed) return;
    const id = account.value;
    const validAccount = offlineSettingsGuard(id);
    const current = ++generation;
    const valid = () => !disposed && current === generation && validAccount();
    if (!valid()) return;
    busy.value = true;
    error.value = null;
    notice.value = null;
    try {
        // Call before the first await to retain transient picker activation.
        await action(id, valid);
    } catch (cause) {
        if (valid()) error.value = failureMessage(cause);
    } finally {
        if (!disposed && current === generation) {
            busy.value = false;
            await refresh();
        }
    }
}

function chooseDirectory(): void {
    void perform(async (id, valid) => {
        const status = await localFilesystemStorage.select(id);
        if (!valid()) return;
        if (status === 'ready') notice.value = 'Directory connected';
        else error.value = statusLabels[status];
    });
}

function reconnectDirectory(): void {
    const retry = reconnect.value;
    if (!retry) return;
    void perform(async (_id, valid) => {
        const status = await retry();
        if (!valid()) return;
        if (status === 'ready') notice.value = 'Directory connected';
        else error.value = statusLabels[status];
    });
}

function chooseDriver(driver: OfflineStorageDriverId): void {
    void perform(async (id, valid) => {
        const status =
            driver === 'local'
                ? await localFilesystemStorage.status(id)
                : 'unconfigured';
        if (!valid()) return;
        setPreferredOfflineDriver(id, driver, status);
        notice.value = 'Storage preference saved';
    });
}

function updateRetention(): void {
    const retain = retainCopies.value;
    void perform(async (id, valid) => {
        if (valid()) retainBrowserCopies(id, retain);
    });
}

function refreshOnFocus(): void {
    void refresh();
}

watch(account, () => {
    migrationRequest.value?.abort();
    migrationRequest.value = undefined;
    migrationResult.value = undefined;
    migrationProgress.value = undefined;
    migrationError.value = null;
    confirmRemoval.value = false;
    generation++;
    busy.value = false;
    error.value = null;
    notice.value = null;
    void refresh();
});

onMounted(() => {
    stopCopiesChanged = onBrowserCopiesChanged(refreshOnFocus);
    window.addEventListener('focus', refreshOnFocus);
    void refresh();
});
onUnmounted(() => {
    migrationRequest.value?.abort();
    disposed = true;
    generation++;
    stopCopiesChanged?.();
    window.removeEventListener('focus', refreshOnFocus);
});
</script>

<template>
    <div class="space-y-6">
        <Head :title="t('Offline Storage & Sync')" />
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <h2 class="text-lg font-semibold">
                    {{ t('Offline Storage & Sync') }}
                </h2>
                <p class="text-muted-foreground text-sm">
                    {{ t('Manage offline copies on this device.') }}
                </p>
            </div>
            <Button
                variant="outline"
                size="sm"
                :disabled="busy || loading"
                @click="refresh"
            >
                <RefreshCw
                    class="size-4"
                    :class="{ 'animate-spin': loading }"
                />
                {{ t('Refresh') }}
            </Button>
        </div>

        <div class="bg-muted/40 space-y-2 rounded-lg border p-4 text-sm">
            <p class="font-medium">{{ t('Offline storage setup') }}</p>
            <p class="text-muted-foreground">
                {{
                    t(
                        'Your preference is saved on this browser and account. New offline downloads use the selected storage.',
                    )
                }}
            </p>
            <p class="text-muted-foreground">
                {{
                    t(
                        'Changing the preference does not move or delete existing copies.',
                    )
                }}
            </p>
        </div>

        <p
            v-if="error"
            role="alert"
            class="text-destructive rounded-lg border p-3 text-sm"
        >
            {{ t(error) }}
        </p>
        <p v-if="notice" role="status" class="text-sm font-medium">
            {{ t(notice) }}
        </p>
        <p
            v-if="!loading && preferred === null"
            role="alert"
            class="text-muted-foreground text-sm"
        >
            {{ t('Storage preferences are unavailable in this browser.') }}
        </p>

        <Card>
            <CardHeader>
                <CardTitle class="text-base">{{
                    t('Preferred storage')
                }}</CardTitle>
                <CardDescription>{{
                    t('Choose where future offline downloads should be saved.')
                }}</CardDescription>
            </CardHeader>
            <CardContent class="grid gap-4 @min-[60rem]/settings:grid-cols-2">
                <div
                    v-for="driver in drivers"
                    :key="driver.id"
                    class="space-y-4 rounded-lg border p-4"
                    :class="{ 'border-primary': preferred === driver.id }"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-2"
                    >
                        <div class="flex items-center gap-2">
                            <component
                                :is="driver.icon"
                                class="size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <h3 class="font-medium">{{ t(driver.title) }}</h3>
                        </div>
                        <Badge
                            v-if="preferred === driver.id"
                            variant="secondary"
                            >{{ t('Preferred') }}</Badge
                        >
                    </div>
                    <p class="text-muted-foreground text-sm">
                        {{
                            t(
                                driver.id === 'opfs'
                                    ? 'Private browser-managed storage. Browser data cleanup may remove these copies.'
                                    : 'Files are stored in a managed folder on your device. Other apps or people with filesystem access may see unencrypted files.',
                            )
                        }}
                    </p>
                    <Badge v-if="driver.id === 'opfs'" variant="outline">{{
                        t(
                            opfsAvailable
                                ? 'Browser storage available'
                                : 'Browser storage unavailable',
                        )
                    }}</Badge>
                    <Badge v-else variant="outline">{{
                        t(
                            localStatus
                                ? statusLabels[localStatus]
                                : 'Storage status unavailable',
                        )
                    }}</Badge>
                    <div v-if="driver.id === 'local'" class="space-y-3">
                        <p
                            v-if="directoryName"
                            class="text-muted-foreground break-all text-sm"
                        >
                            {{ t('Selected directory') }}:
                            <bdi class="text-foreground font-medium">{{
                                directoryName
                            }}</bdi>
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="
                                    busy ||
                                    loading ||
                                    localStatus === 'unsupported' ||
                                    !localStatus
                                "
                                @click="chooseDirectory"
                            >
                                <FolderOpen class="size-4" />
                                {{
                                    t(
                                        directoryName
                                            ? 'Change directory'
                                            : 'Choose directory',
                                    )
                                }}
                            </Button>
                            <Button
                                v-if="reconnect"
                                variant="outline"
                                size="sm"
                                :disabled="busy || loading"
                                @click="reconnectDirectory"
                                >{{ t('Reconnect directory') }}</Button
                            >
                        </div>
                        <p class="text-muted-foreground text-xs">
                            {{
                                t(
                                    'A different directory can be selected only when no managed local copies remain.',
                                )
                            }}
                        </p>
                    </div>
                    <Button
                        :variant="
                            preferred === driver.id ? 'outline' : 'default'
                        "
                        :disabled="
                            busy ||
                            loading ||
                            preferred === null ||
                            preferred === driver.id ||
                            (driver.id === 'local'
                                ? localStatus !== 'ready'
                                : !opfsAvailable)
                        "
                        @click="chooseDriver(driver.id)"
                    >
                        {{
                            t(
                                driver.id === 'opfs'
                                    ? 'Use Browser Storage'
                                    : 'Use Local File System',
                            )
                        }}
                    </Button>
                </div>
                <div
                    v-if="
                        preferred === 'local' &&
                        localStatus !== 'ready' &&
                        !loading
                    "
                    class="bg-muted/40 space-y-2 rounded-lg border p-3 text-sm @min-[60rem]/settings:col-span-2"
                    role="status"
                >
                    <p class="font-medium">
                        {{ t('Your preferred local storage is unavailable.') }}
                    </p>
                    <p class="text-muted-foreground">
                        {{
                            t(
                                'Reconnect your directory or explicitly choose Browser Storage for future downloads. Your preference will not change automatically.',
                            )
                        }}
                    </p>
                </div>
            </CardContent>
        </Card>

        <label class="flex items-start gap-3 rounded-lg border p-4 text-sm">
            <input
                v-model="retainCopies"
                type="checkbox"
                :disabled="busy || loading"
                @change="updateRetention"
            />
            {{
                t(
                    'Keep offline copies after logout on this personal device. Anyone with access to this device may read unencrypted copies.',
                )
            }}
        </label>

        <Card>
            <CardHeader>
                <CardTitle class="text-base">{{
                    t('Offline storage usage')
                }}</CardTitle>
                <CardDescription>{{
                    t(
                        'These totals describe cataloged copies, not the total free space or other files on your device.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent>
                <p v-if="!usage" class="text-muted-foreground text-sm">
                    {{
                        t(
                            loading
                                ? 'Checking offline storage…'
                                : 'Offline storage usage is unavailable.',
                        )
                    }}
                </p>
                <div
                    v-else
                    class="grid gap-4 @min-[60rem]/settings:grid-cols-2"
                >
                    <div
                        v-for="driver in drivers"
                        :key="driver.id"
                        class="min-w-0 space-y-2 rounded-lg border p-4"
                    >
                        <h3 class="font-medium">{{ t(driver.title) }}</h3>
                        <p class="text-xl font-semibold tabular-nums">
                            {{ formatFileSize(usage[driver.id].bytes, locale) }}
                        </p>
                        <p class="text-muted-foreground text-sm">
                            {{
                                t(':count saved copies', {
                                    count: formatNumber(
                                        usage[driver.id].count,
                                        locale,
                                    ),
                                })
                            }}
                        </p>
                        <p class="text-sm">
                            {{
                                t(':count available offline', {
                                    count: formatNumber(
                                        usage[driver.id].available,
                                        locale,
                                    ),
                                })
                            }}
                            ·
                            {{
                                formatFileSize(
                                    usage[driver.id].availableBytes,
                                    locale,
                                )
                            }}
                        </p>
                        <Badge
                            v-if="
                                usage[driver.id].count >
                                usage[driver.id].available
                            "
                            variant="outline"
                        >
                            {{
                                t(':count unavailable', {
                                    count: formatNumber(
                                        usage[driver.id].count -
                                            usage[driver.id].available,
                                        locale,
                                    ),
                                })
                            }}
                        </Badge>
                    </div>
                </div>
                <p class="text-muted-foreground mt-4 text-xs">
                    {{
                        t(
                            'Encrypted copies remain encrypted and may require your vault credentials to open offline.',
                        )
                    }}
                </p>
            </CardContent>
        </Card>
        <Card>
            <CardHeader>
                <CardTitle class="text-base">{{
                    t('Migrate existing offline copies')
                }}</CardTitle>
                <CardDescription>{{
                    t(
                        'Copy saved files and music between storage drivers without downloading them again. Your download preference is not changed.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent class="space-y-4">
                <div
                    class="flex flex-wrap gap-2"
                    role="group"
                    :aria-label="t('Migration direction')"
                >
                    <Button
                        :variant="
                            migrationSource === 'opfs' ? 'default' : 'outline'
                        "
                        :aria-pressed="migrationSource === 'opfs'"
                        :disabled="busy || loading"
                        @click="selectMigrationSource('opfs')"
                    >
                        {{ t('Browser Storage to Local File System') }}
                    </Button>
                    <Button
                        :variant="
                            migrationSource === 'local' ? 'default' : 'outline'
                        "
                        :aria-pressed="migrationSource === 'local'"
                        :disabled="busy || loading"
                        @click="selectMigrationSource('local')"
                    >
                        {{ t('Local File System to Browser Storage') }}
                    </Button>
                </div>
                <p v-if="usage" class="text-muted-foreground text-sm">
                    {{
                        t(':count source copies', {
                            count: formatNumber(
                                usage[migrationSource].count,
                                locale,
                            ),
                        })
                    }}
                    ·
                    {{ formatFileSize(usage[migrationSource].bytes, locale) }}
                </p>
                <p
                    v-if="!migrationReady && !loading"
                    class="text-muted-foreground text-sm"
                >
                    {{
                        t(
                            'Connect both storage drivers and save at least one source copy to migrate.',
                        )
                    }}
                </p>
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Completed files are verified and reused when you resume. An interrupted file restarts from the beginning. Different destination snapshots are never overwritten.',
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        :disabled="busy || loading || !migrationReady"
                        @click="startMigration()"
                        >{{ t('Copy or resume migration') }}</Button
                    >
                    <Button
                        v-if="migrationRequest"
                        variant="outline"
                        @click="migrationRequest?.abort()"
                        >{{ t('Cancel') }}</Button
                    >
                </div>
                <div
                    v-if="migrationRequest && migrationProgress"
                    class="space-y-2"
                    role="status"
                >
                    <p class="text-sm">
                        {{
                            t(
                                migrationProgress.phase === 'copying'
                                    ? 'Copying offline bytes…'
                                    : 'Verifying offline bytes…',
                            )
                        }}
                        ·
                        {{ formatNumber(migrationProgress.position, locale) }} /
                        {{ formatNumber(migrationProgress.count, locale) }}
                    </p>
                    <progress
                        class="w-full"
                        :value="migrationProgress.bytes"
                        :max="migrationProgress.total || 1"
                    />
                    <p class="text-muted-foreground text-xs">
                        {{ formatFileSize(migrationProgress.bytes, locale) }} /
                        {{ formatFileSize(migrationProgress.total, locale) }}
                    </p>
                </div>
                <p
                    v-if="migrationError"
                    role="alert"
                    class="text-destructive text-sm"
                >
                    {{ t(migrationError) }}
                </p>
                <div
                    v-if="migrationResult"
                    class="space-y-2 rounded-lg border p-3 text-sm"
                    role="status"
                >
                    <p>
                        {{
                            t(':count copies transferred', {
                                count: formatNumber(
                                    migrationResult.copied,
                                    locale,
                                ),
                            })
                        }}
                    </p>
                    <p>
                        {{
                            t(':count existing copies verified', {
                                count: formatNumber(
                                    migrationResult.verified,
                                    locale,
                                ),
                            })
                        }}
                    </p>
                    <p>
                        {{
                            t(':count source copies removed', {
                                count: formatNumber(
                                    migrationResult.removed,
                                    locale,
                                ),
                            })
                        }}
                    </p>
                    <p v-if="migrationResult.skipped">
                        {{
                            t(':count copies skipped without a destination', {
                                count: formatNumber(
                                    migrationResult.skipped,
                                    locale,
                                ),
                            })
                        }}
                    </p>
                    <p v-if="migrationResult.cancelled">
                        {{
                            t(
                                'Migration paused. Run the same direction again to resume.',
                            )
                        }}
                    </p>
                    <div
                        v-if="migrationResult.failures.length"
                        class="text-destructive space-y-1"
                    >
                        <p>
                            {{
                                t(':count copies could not be processed', {
                                    count: formatNumber(
                                        migrationResult.failures.length,
                                        locale,
                                    ),
                                })
                            }}
                        </p>
                        <ul
                            class="max-h-40 list-inside list-disc overflow-y-auto"
                        >
                            <li
                                v-for="failure in migrationResult.failures"
                                :key="failure.id"
                            >
                                <bdi
                                    >#{{
                                        formatNumber(failure.id, locale)
                                    }}</bdi
                                >
                                — {{ t(failure.message as TranslationKey) }}
                            </li>
                        </ul>
                    </div>
                </div>
                <div class="space-y-2 border-t pt-4">
                    <p class="text-muted-foreground text-sm">
                        {{
                            t(
                                'Source copies are kept unless you explicitly remove verified matching copies. The destination is checked again before each removal.',
                            )
                        }}
                    </p>
                    <Button
                        variant="outline"
                        :disabled="busy || loading || !migrationReady"
                        @click="confirmRemoval = true"
                        >{{ t('Remove verified source copies') }}</Button
                    >
                </div>
                <Dialog v-model:open="confirmRemoval">
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>{{
                                t('Remove verified source copies?')
                            }}</DialogTitle>
                            <DialogDescription>{{
                                t(
                                    'Delete matching offline copies from :source only after verifying their bytes and metadata in :destination. Different, missing or inaccessible destinations will not be removed from the source. Telegram originals are not affected.',
                                    {
                                        source: t(migrationSourceName),
                                        destination: t(
                                            migrationDestinationName,
                                        ),
                                    },
                                )
                            }}</DialogDescription>
                        </DialogHeader>
                        <div class="flex flex-wrap justify-end gap-2">
                            <Button
                                variant="outline"
                                @click="confirmRemoval = false"
                                >{{ t('Cancel') }}</Button
                            >
                            <Button
                                variant="destructive"
                                :disabled="busy || loading || !migrationReady"
                                @click="startMigration(true)"
                                >{{ t('Confirm source removal') }}</Button
                            >
                        </div>
                    </DialogContent>
                </Dialog>
            </CardContent>
        </Card>
    </div>
</template>

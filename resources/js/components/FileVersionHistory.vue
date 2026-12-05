<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { History, Download } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/files/versions';
import { preparedDownloadUrl } from '@/lib/browserDownloadTransfer';

type Candidate = {id: number; name: string; size: number; mime_type: string; checksum: string | null};
type Version = Candidate & {version: number; created_at: string | null; available: boolean; trashed: boolean};
type HistoryData = {revision: number; current_file_id: number | null; versions: Version[]; candidates: Candidate[]};

const props = defineProps<{fileId: number}>();
const emit = defineEmits<{changed: []}>();
const page = usePage();
const account = computed(() => Number(page.props.auth.user?.id));
const { t } = useLocalization();
const open = ref(false);
const busy = ref(false);
const history = shallowRef<HistoryData>();
const selected = ref('');
const restoreTarget = ref<number | null>(null);
const error = ref('');
let request: AbortController | undefined;
const current = computed(() => history.value?.versions.find(version => version.id === history.value?.current_file_id));

function reset(): void {
    request?.abort();
    request = undefined;
    busy.value = false;
    history.value = undefined;
    selected.value = '';
    restoreTarget.value = null;
    error.value = '';
}
watch([() => props.fileId, account], () => { open.value = false; reset(); });
onBeforeUnmount(reset);

function start(): {signal: AbortSignal; valid: () => boolean} {
    request?.abort();
    const controller = new AbortController();
    request = controller;
    const owner = account.value;
    const id = props.fileId;
    busy.value = true;
    error.value = '';
    return {signal: controller.signal, valid: () => request === controller && !controller.signal.aborted && open.value && account.value === owner && props.fileId === id};
}

async function load(): Promise<void> {
    const {signal, valid} = start();
    try {
        const response = await fetch(routes.index.url(props.fileId), {headers:{Accept:'application/json'}, cache:'no-store', signal});
        if (!response.ok) throw new Error('Unavailable');
        const result = await response.json() as HistoryData;
        if (valid()) { history.value = result; selected.value = ''; restoreTarget.value = null; }
    } catch {
        if (valid()) error.value = t('Could not load file versions.');
    } finally {
        if (valid()) busy.value = false;
    }
}

function toggle(value: boolean): void {
    open.value = value;
    if (value) void load();
    else reset();
}

async function change(operation: 'append' | 'restore', id: number): Promise<void> {
    const snapshot = history.value;
    if (!snapshot || busy.value || !id) return;
    const {signal, valid} = start();
    try {
        const csrf = decodeURIComponent(document.cookie.split('; ').find(row => row.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) ?? '');
        const response = await fetch(routes.update.url(props.fileId), {
            method:'POST', headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':csrf},
            body:JSON.stringify({operation, file_id:id, expected_revision:snapshot.revision, expected_current_file_id:snapshot.current_file_id}), signal,
        });
        if (response.status === 409) {
            if (valid()) {
                await load();
                if (open.value) error.value = t('Version history changed. Refresh and try again.');
            }
            return;
        }
        if (!response.ok) throw new Error('Unavailable');
        const result = await response.json() as HistoryData;
        if (valid()) {
            history.value = result;
            selected.value = '';
            restoreTarget.value = null;
            emit('changed');
        }
    } catch {
        if (valid()) error.value = t('Could not change file version.');
    } finally {
        if (valid()) busy.value = false;
    }
}

async function downloadVersion(version: Version): Promise<void> {
    if (!version.available || busy.value) return;
    const {signal, valid} = start();
    try {
        const url = await preparedDownloadUrl(version.id, AbortSignal.any([signal, AbortSignal.timeout(300_000)]), false, null);
        if (valid()) {
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = version.name;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
        }
    } catch {
        if (valid()) error.value = t('Could not download file version.');
    } finally {
        if (valid()) busy.value = false;
    }
}

function compare(version: Version): string {
    if (!current.value || current.value.id === version.id) return '';
    if (!version.checksum || !current.value.checksum) return t('Checksum comparison unavailable');
    return version.checksum === current.value.checksum && version.size === current.value.size ? t('Same stored checksum and size') : t('Different stored checksum or size');
}
</script>

<template>
    <div>
        <Button size="sm" variant="outline" class="gap-2" data-test="file-versions" @click="toggle(true)">
            <History class="size-4" />{{ t('Version history') }}
        </Button>
        <Dialog :open="open" @update:open="toggle">
            <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-lg">
                <DialogTitle>{{ t('Version history') }}</DialogTitle>
                <DialogDescription>{{ t('Versions remain separate files. Existing share links still point to their original file. Changing the current version does not overwrite or delete any file.') }}</DialogDescription>
                <p v-if="busy" class="text-muted-foreground text-sm" role="status">{{ t('Loading…') }}</p>
                <p v-if="error" class="text-destructive text-sm" role="alert">{{ error }}</p>
                <template v-if="history">
                    <p v-if="!current?.available" class="text-muted-foreground text-sm">{{ t('The current version is unavailable. Choose an available previous version to restore.') }}</p>
                    <div class="space-y-2">
                        <div v-for="version in [...history.versions].reverse()" :key="version.id" class="rounded-md border p-3">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="break-all text-sm font-medium">v{{ version.version }} · {{ version.name }}</p>
                                    <p class="text-muted-foreground text-xs">{{ version.size.toLocaleString() }} B · {{ version.mime_type }}</p>
                                    <p class="text-muted-foreground text-xs">{{ version.created_at ? new Date(version.created_at).toLocaleString() : '' }}</p>
                                    <p v-if="compare(version)" class="text-muted-foreground text-xs">{{ compare(version) }}</p>
                                    <p v-if="version.id === history.current_file_id" class="text-primary text-xs">{{ t('Current version') }}</p>
                                    <p v-if="!version.available" class="text-muted-foreground text-xs">{{ t('Version unavailable') }}</p>
                                </div>
                                <div class="flex shrink-0 items-center gap-1">
                                    <Button size="icon" variant="ghost" :aria-label="t('Download')" :disabled="busy || !version.available" @click="downloadVersion(version)"><Download class="size-4" /></Button>
                                    <Button v-if="version.id !== history.current_file_id && version.available" size="sm" variant="outline" :disabled="busy" @click="restoreTarget = version.id">{{ t('Restore version') }}</Button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div v-if="restoreTarget !== null" class="space-y-2 rounded-md border p-3">
                        <p class="text-sm">{{ t('Make this version current? Other versions and existing links will be retained.') }}</p>
                        <div class="flex justify-end gap-2">
                            <Button size="sm" variant="ghost" :disabled="busy" @click="restoreTarget = null">{{ t('Cancel') }}</Button>
                            <Button size="sm" :disabled="busy" @click="change('restore', restoreTarget)">{{ t('Restore version') }}</Button>
                        </div>
                    </div>
                    <div v-if="current?.available" class="space-y-2 border-t pt-3">
                        <label class="block text-sm font-medium" for="version-candidate">{{ t('Link a new version') }}</label>
                        <p class="text-muted-foreground text-xs">{{ t('Upload a replacement into the same folder and storage chat first, then select the completed file here.') }}</p>
                        <select id="version-candidate" v-model="selected" class="bg-background w-full rounded-md border p-2 text-sm" :disabled="busy || !history.candidates.length">
                            <option value="">{{ t('Select a stored file') }}</option>
                            <option v-for="candidate in history.candidates" :key="candidate.id" :value="String(candidate.id)">{{ candidate.name }} · #{{ candidate.id }} · {{ candidate.size.toLocaleString() }} B</option>
                        </select>
                        <Button size="sm" :disabled="busy || !selected" @click="change('append', Number(selected))">{{ t('Make new version current') }}</Button>
                    </div>
                </template>
                <DialogFooter><Button variant="outline" :disabled="busy" @click="load">{{ t('Refresh') }}</Button><Button variant="ghost" @click="toggle(false)">{{ t('Close') }}</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { ArrowDownUp, ChevronDown, ChevronUp, RefreshCw, Lock, Bell, BellOff } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { createTusTransferMetrics, totalTusAck, type TransferMetrics } from '@/lib/tusTransferMetrics';
import { requestTusAction, tusActions, tusActionError, TusActionError, type TusAction } from '@/lib/tusTransferActions';
import type { TranslationKey } from '@/lib/localization.js';
import { groupTusTransfers, tusGroup, tusGroups, type TusFilter, type TusGroup } from '@/lib/tusTransferGroups';
import type { TusBrowserPhase, TusBrowserRow } from '@/lib/tusUploadQueue';
import { withTusReceiptLock, TusIngressError } from '@/lib/tusIngress';
import { readCancelled, writeCancelled, type CancelledReceipt } from '@/lib/tusCancelledHistory';
import { createTusNotifications, claimTusNotice, tusNoticeLabels, type TusNoticeEvent } from '@/lib/tusNotifications';
import { toast } from 'vue-sonner';

type Transfer = {
    id: string;
    name: string | null;
    encrypted: boolean;
    length: number;
    received: number;
    acknowledged: number;
    total_acknowledged?: number;
    publication_confirmed?: boolean;
    parallel?: {total_parts:number; acknowledged_parts:number; leased_parts:number; configured_concurrency:number} | null;
    retry_at?: string | null;
    actions?: Partial<Record<TusAction,boolean>>;
    local_history?: boolean;
    state: string;
    telegram_state: string;
    generation: number;
    media_dc?: number | null;
    redirect_dc?: number | null;
    expires_at: string;
};

const props = defineProps<{
    scope?: string;
    scopeActive?: () => boolean;
    browserRows?: Record<string, TusBrowserRow>;
    revision?: number;
    beforeCancel?: (id: string) => Promise<void>;
    afterAction?: (id: string, action: TusAction) => Promise<void> | undefined;
}>();
const emit = defineEmits<{
    'resume-browser': [id: string, source?: File];
    'pause-browser': [id: string];
    snapshot: [rows: Transfer[], truncated: boolean];
}>();
const { t } = useLocalization();
const expanded = ref(false);
const transfers = ref<Transfer[]>([]);
const truncated = ref(false);
const sampler = createTusTransferMetrics();
const metrics = ref(new Map<string, TransferMetrics>());
const loading = ref(false);
const unavailable = ref(false);
const pending = ref(new Map<string, TusAction>());
const actionErrors = ref(new Map<string, TranslationKey>());
const confirmation = ref<string | null>(null);
const actionControllers = new Map<string, AbortController>();
const browserLabels: Record<TusBrowserPhase, TranslationKey> = {
    queued:'Browser upload queued', uploading:'Browser upload running',
    paused:'Browser upload paused', failed:'Browser upload interrupted. Resume using the original source.',
    source_required:'Select original source', checking:'Checking original upload source', backpressure:'Waiting for transfer capacity',
};
function selectSource(id: string, event: Event) {
    const input = event.target as HTMLInputElement;
    const source = input.files?.[0];
    input.value = '';
    if (source) emit('resume-browser',id,source);
}
function browserRow(item: Transfer) {
    return item.state === 'receiving' && tusGroup(item) !== 'cancelled' && item.received < item.length ? props.browserRows?.[item.id] : undefined;
}
const actionLabels: Record<TusAction, TranslationKey> = {
    retry: 'Retry Telegram transfer', cancel: 'Cancel transfer', clear: 'Clear completed transfer',
};
let controller: AbortController | null = null;
let timer: ReturnType<typeof setTimeout> | undefined;
let disposed = false;
function scopeActive() {
    return !disposed && (props.scopeActive?.() ?? true);
}
function requireScope() {
    if (!scopeActive()) throw new Error('Transfer scope changed');
}
function invalidateSnapshot() {
    sampler.reset();
    metrics.value.clear();
    transfers.value = [];
    cancelled.value = [];
    unavailable.value = true;
    confirmation.value = null;
    browserNotices.value = false;
}
const filter = ref<TusFilter>('all');
const cancelled = ref<CancelledReceipt[]>([]);
const notifications = createTusNotifications();
const browserNotices = ref(false);
const supportsNotifications = typeof window !== "undefined" && "Notification" in window;
const notificationError = ref(false);
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
const visible = computed<Transfer[]>(() => {
    const ids = new Set(transfers.value.map(item => item.id));
    return [...transfers.value, ...cancelled.value.filter(row => !ids.has(row.id)).map(row => ({
        id:row.id,name:null,encrypted:false,length:0,received:0,acknowledged:0,state:'cancelled',
        telegram_state:'cancelled',generation:0,expires_at:'',local_history:true,actions:{},
    }))];
});
const groups = computed(() => groupTusTransfers(visible.value));
function secondsUntil(value: string | number | undefined | null) {
    if (value == null) return null;
    const target = typeof value === 'string' ? Date.parse(value) : value;
    return Number.isFinite(target) && target > now.value ? Math.ceil((target - now.value) / 1000) : null;
}
async function updateCancelled(id: string, remove = false) {
    const scope = props.scope;
    if (!scope || unavailable.value || !scopeActive() || !navigator.locks) return;
    await navigator.locks.request('roxifile.tus.cancelled.' + scope,async () => {
        if (!scopeActive() || props.scope !== scope || unavailable.value) return;
        cancelled.value = writeCancelled(scope,localStorage,id,remove);
    });
}
function clearCancelled(id: string) { void updateCancelled(id,true).catch(() => {}); }
function preferenceKey(scope: string) { return 'roxifile.tus.notify.' + scope; }
async function toggleNotices() {
    if (!props.scope || unavailable.value || !scopeActive() || !('Notification' in window)) return;
    const scope = props.scope;
    notificationError.value = false;
    if (browserNotices.value) {
        browserNotices.value = false;
        try { localStorage.removeItem(preferenceKey(scope)); } catch {}
        return;
    }
    try {
        const permission = await Notification.requestPermission();
        if (!scopeActive() || props.scope !== scope || unavailable.value) return;
        browserNotices.value = permission === 'granted';
        if (!browserNotices.value) { notificationError.value = true; return; }
        localStorage.setItem(preferenceKey(scope),'yes');
    } catch { notificationError.value = true; }
}
async function notify(event: TusNoticeEvent) {
    const scope = props.scope;
    if (!scope || !scopeActive() || unavailable.value) return;
    if (document.hidden && !browserNotices.value) return;
    const valid = () => scopeActive() && !unavailable.value && props.scope === scope;
    if (!await claimTusNotice(scope,event,valid) || !valid()) return;
    const message = t(tusNoticeLabels[event.type]);
    if (document.hidden && browserNotices.value && 'Notification' in window && Notification.permission === 'granted') {
        try { new Notification(message,{tag:'roxifile-tus-' + event.id + '-' + event.generation + '-' + event.type}); } catch {}
    } else if (!document.hidden) {
        if (event.type === 'completed') toast.success(message);
        else if (event.type === 'failed' || event.type === 'review') toast.error(message);
        else toast.info(message);
    }
}
const active = computed(() => groups.value.active.length);
const groupLabels: Record<TusGroup, TranslationKey> = {
    active: 'Active transfers', completed: 'Completed transfers',
    failed: 'Failed or needs review', cancelled: 'Cancelled transfers',
};
const filters = ['all', ...tusGroups] as const;
const shownGroups = computed(() => tusGroups.filter(group =>
    (filter.value === 'all' || filter.value === group) && groups.value[group].length > 0,
));
function selectFilter(value: TusFilter) {
    confirmation.value = null;
    filter.value = value;
}
const labels: Record<string, TranslationKey> = {
    waiting: 'Waiting', forwarding: 'Transferring', retrying: 'Retrying',
    parts_ready: 'Awaiting finalization', finalizing: 'Finalizing',
    reconciling: 'Confirming publication', published: 'Published',
    failed: 'Failed', needs_review: 'Needs review', cancelled: 'Cancelled',
};
function percent(value: number, total: number) {
    return total > 0 ? Math.max(0, Math.min(100, Math.floor(value / total * 100))) : 0;
}
function bytes(value: number) {
    return value >= 1048576 ? `${(value / 1048576).toFixed(1)} MiB` : `${(value / 1024).toFixed(1)} KiB`;
}
function rate(value: number | null | undefined) {
    return value == null ? '—' : bytes(value) + '/s';
}
function eta(value: number | null | undefined) {
    if (value == null) return '—';
    const hours = Math.floor(value / 3600);
    const minutes = Math.floor(value % 3600 / 60);
    const seconds = value % 60;
    return [hours, minutes, seconds].map(n => String(n).padStart(2, '0')).join(':');
}
async function refresh(force = false) {
    if (!scopeActive()) { if (!disposed) invalidateSnapshot(); return; }
    if ((!force && (loading.value || (document.hidden && !browserNotices.value) || pending.value.size > 0))) return;
    if (force) controller?.abort();
    loading.value = true;
    const request = new AbortController();
    controller = request;
    try {
        const response = await fetch('/files/tus', {
            credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: { Accept: 'application/json', 'Tus-Resumable': '1.0.0', ...(props.scope ? {'X-Roxifile-Offline-Scope':props.scope} : {}) },
            signal: request.signal,
        });
        if (!response.ok) throw new Error('Unavailable');
        const result = await response.json() as { transfers: Transfer[]; truncated: boolean };
        if (disposed || request.signal.aborted) return;
        requireScope();
        metrics.value = sampler.update(result.transfers, performance.now());
        transfers.value = result.transfers;
        truncated.value = result.truncated;
        unavailable.value = false;
        if (props.scope) {
            cancelled.value = readCancelled(props.scope,localStorage);
            try {
                browserNotices.value = 'Notification' in window && Notification.permission === 'granted' &&
                    localStorage.getItem(preferenceKey(props.scope)) === 'yes';
            } catch { browserNotices.value = false; }
        }
        for (const event of notifications.update(result.transfers)) void notify(event).catch(() => {});
        emit('snapshot',result.transfers,result.truncated);
    } catch {
        if (!disposed && !request.signal.aborted) {
            invalidateSnapshot();
        }
    } finally {
        if (controller === request) {
            controller = null;
            if (!disposed) loading.value = false;
        }
    }
}
async function perform(item: Transfer, action: TusAction) {
    if (!scopeActive() || unavailable.value || pending.value.size > 0 || !tusActions(item).includes(action)) return;
    if (action === 'cancel' && confirmation.value !== item.id) {
        confirmation.value = item.id;
        return;
    }
    confirmation.value = null;
    pending.value.set(item.id, action);
    actionErrors.value.delete(item.id);
    // A snapshot started before the mutation must not overwrite its result.
    controller?.abort();
    const request = new AbortController();
    actionControllers.set(item.id, request);
    try {
        if (action === 'cancel') await props.beforeCancel?.(item.id);
        request.signal.throwIfAborted();
        const mutation = async () => {
            requireScope();
            const outcome = await requestTusAction(item.id, action, document.cookie, request.signal, props.scope);
            if (disposed || request.signal.aborted) return;
            requireScope();
            if (outcome === 'cancelled' && props.scope) await updateCancelled(item.id);
            requireScope();
            await props.afterAction?.(item.id,action);
        };
        if (props.scope && action !== 'retry')
            await withTusReceiptLock(props.scope,item.id,request.signal,mutation);
        else await mutation();
    } catch (error) {
        if (!disposed && !request.signal.aborted) {
            actionErrors.value.set(item.id, tusActionError(error instanceof TusActionError || error instanceof TusIngressError ? error.status : 0));
        }
    } finally {
        if (!disposed) {
            await refresh(true);
            pending.value.delete(item.id);
        }
        actionControllers.delete(item.id);
    }
}
async function poll() {
    await refresh();
    if (!disposed) timer = setTimeout(poll, 5000);
}
onMounted(() => { void poll(); clock = setInterval(() => { if (expanded.value) now.value = Date.now(); },1000); });
watch(() => props.revision, () => {
    expanded.value = true;
    if (!pending.value.size) void refresh(true);
});
onBeforeUnmount(() => {
    disposed = true;
    clearTimeout(timer);
    clearInterval(clock);
    controller?.abort();
    for (const request of actionControllers.values()) request.abort();
    actionControllers.clear();
    pending.value.clear();
    actionErrors.value.clear();
    sampler.reset();
    metrics.value.clear();
    transfers.value = [];
});
</script>

<template>
    <section class="bg-card rounded-lg border" data-test="tus-transfer-manager" :aria-label="t('Resumable transfers')">
        <div class="flex items-center gap-2 px-3 py-2">
            <button type="button" class="flex min-w-0 flex-1 items-center gap-2 text-start text-sm font-medium" :aria-expanded="expanded" @click="expanded = !expanded">
                <ArrowDownUp class="size-4 shrink-0" />
                <span>{{ t('Resumable transfers') }}</span>
                <span class="text-muted-foreground text-xs tabular-nums">{{ unavailable ? "—" : active }} / {{ unavailable ? "—" : visible.length }}</span>
                <ChevronUp v-if="expanded" class="ms-auto size-4" />
                <ChevronDown v-else class="ms-auto size-4" />
            </button>
            <button v-if="scope && !unavailable && supportsNotifications" type="button" class="text-muted-foreground hover:text-foreground rounded p-1"
                :aria-label="t(browserNotices ? 'Disable browser transfer notifications' : 'Enable browser transfer notifications')" :aria-pressed="browserNotices" @click="toggleNotices">
                <Bell v-if="browserNotices" class="size-4" /><BellOff v-else class="size-4" />
            </button>
            <button type="button" class="text-muted-foreground hover:text-foreground rounded p-1" :disabled="loading || pending.size > 0" data-test="tus-refresh" :aria-label="t('Refresh')" @click="refresh()">
                <RefreshCw class="size-4" :class="{ 'animate-spin': loading }" />
            </button>
        </div>
        <div v-if="expanded" class="border-t">
            <div class="flex flex-wrap gap-1 border-b px-3 py-2" role="group" :aria-label="t('Filter transfers')">
                <button v-for="option in filters" :key="option" type="button"
                    class="hover:bg-muted inline-flex min-w-0 items-center gap-1 rounded-md border px-2 py-1 text-start text-xs"
                    :class="filter === option ? 'bg-muted text-foreground font-medium' : 'border-transparent text-muted-foreground'"
                    :aria-pressed="filter === option" :data-test="'tus-filter-' + option"
                    @click="selectFilter(option)">
                    <span>{{ t(option === 'all' ? 'All transfers' : groupLabels[option]) }}</span>
                    <span class="tabular-nums" dir="ltr">{{ unavailable ? '—' : option === 'all' ? visible.length : groups[option].length }}</span>
                </button>
            </div>
            <p v-if="notificationError" role="status" class="text-muted-foreground px-3 py-1 text-xs">{{ t('Browser notifications unavailable or denied') }}</p>
            <div class="max-h-80 overflow-y-auto px-3" data-test="tus-transfer-scroll">
            <p v-if="unavailable" class="text-destructive py-3 text-xs" role="status">{{ t('Transfer status unavailable') }}</p>
            <p v-else-if="!visible.length && filter === 'all'" class="text-muted-foreground py-3 text-xs">{{ t('No resumable transfers') }}</p>
            <p v-else-if="!shownGroups.length" class="text-muted-foreground py-3 text-xs" role="status">{{ t(filter === 'cancelled' ? 'No confirmed cancelled transfers available' : 'No transfers in this group') }}</p>
            <section v-for="group in shownGroups" :key="group" :data-test="'tus-group-' + group" :aria-label="t(groupLabels[group])">
                <h3 class="bg-card text-muted-foreground sticky top-0 z-10 border-b py-2 text-xs font-medium">{{ t(groupLabels[group]) }} · <span dir="ltr">{{ groups[group].length }}</span></h3>
            <article v-for="item in groups[group]" :key="item.id" :data-test="'tus-transfer-' + item.id" class="space-y-2 border-b py-3 last:border-0">
                <div class="flex items-center gap-2 text-xs">
                    <Lock v-if="item.encrypted" class="size-3 shrink-0" />
                    <span class="min-w-0 flex-1 truncate font-medium">{{ item.local_history ? t('Cancelled on this browser') : item.name ?? t('Protected file') }}</span>
                    <span v-if="!item.local_history" class="text-muted-foreground shrink-0">{{ bytes(item.length) }}</span>
                    <span class="max-w-[40%] shrink-0 rounded border px-1.5 py-0.5 text-end break-words">{{ t(group === 'cancelled' ? 'Cancelled' : item.state === 'retiring' ? 'Retiring transfer' : labels[item.telegram_state] ?? 'Unknown status') }}</span>
                </div>
                <div v-if="item.local_history" class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span class="text-muted-foreground">{{ t('Cancellation accepted; cleanup may still be pending') }}</span>
                    <button type="button" class="rounded border px-2 py-1" @click="clearCancelled(item.id)">{{ t('Clear cancellation history') }}</button>
                </div>
                <template v-else>
                <div v-for="leg in [{ label: 'Received by RoxiFile' as const, value: item.received, rate: metrics.get(item.id)?.ingressRate }, { label: 'Acknowledged by Telegram' as const, value: totalTusAck(item), rate: metrics.get(item.id)?.telegramRate }]" :key="leg.label">
                    <div class="text-muted-foreground flex flex-wrap justify-between gap-x-2 text-xs">
                        <span>{{ t(leg.label) }}</span><span class="tabular-nums" dir="ltr">{{ rate(leg.rate) }} · {{ percent(leg.value, item.length) }}%</span>
                    </div>
                    <div class="bg-muted mt-1 h-1.5 overflow-hidden rounded-full" role="progressbar" :aria-label="t(leg.label)" :aria-valuenow="percent(leg.value, item.length)" :aria-valuemin="0" :aria-valuemax="100">
                        <div class="bg-primary h-full" :style="{ width: percent(leg.value, item.length) + '%' }" />
                    </div>
                </div>
                <div class="text-muted-foreground flex flex-wrap justify-between gap-2 text-xs">
                    <span>{{ t('Pending Telegram bytes') }}: <span dir="ltr">{{ bytes(metrics.get(item.id)?.backlog ?? 0) }}</span></span>
                    <span :title="t('Estimated time for remaining Telegram bytes only')">{{ t('Telegram ETA') }}: <span dir="ltr">{{ eta(metrics.get(item.id)?.etaSeconds) }}</span></span>
                </div>
                <div v-if="item.media_dc != null || item.redirect_dc != null" class="text-muted-foreground flex flex-wrap gap-x-3 gap-y-1 text-xs" data-test="tus-media-route">
                    <span v-if="item.media_dc != null">{{ t('Telegram generation DC') }}: <span dir="ltr">DC{{ item.media_dc }}</span></span>
                    <span v-if="item.redirect_dc != null">{{ t('Pending DC redirect') }}: <span dir="ltr">DC{{ item.redirect_dc }}</span></span>
                </div>
                <div v-if="item.parallel" class="text-muted-foreground flex flex-wrap gap-x-3 gap-y-1 text-xs" data-test="tus-parallel-metrics">
                    <span>{{ t('Contiguous ACK') }}: <span dir="ltr">{{ percent(item.acknowledged,item.length) }}%</span></span>
                    <span>{{ t('Acknowledged parts') }}: <span dir="ltr">{{ item.parallel.acknowledged_parts }}/{{ item.parallel.total_parts }}</span></span>
                    <span>{{ t('Leased parts') }}: <span dir="ltr">{{ item.parallel.leased_parts }}</span></span>
                    <span>{{ t('Configured concurrency') }}: <span dir="ltr">{{ item.parallel.configured_concurrency }}</span></span>
                </div>
                <p v-if="secondsUntil(item.retry_at) !== null" class="text-muted-foreground text-xs" data-test="tus-retry-countdown">{{ t('Retry in') }}: <span dir="ltr">{{ secondsUntil(item.retry_at) }}s</span></p>
                <div v-if="browserRow(item)" class="flex flex-wrap items-center gap-2 text-xs" data-test="tus-browser-controls">
                    <span class="text-muted-foreground basis-full">{{ t(browserLabels[browserRow(item)!.phase]) }} <span v-if="secondsUntil(browserRow(item)?.retryAt) !== null" dir="ltr">{{ secondsUntil(browserRow(item)?.retryAt) }}s</span></span>
                    <p v-if="browserRow(item)?.error" class="text-destructive basis-full" role="alert">{{ t(browserRow(item)!.error!) }}</p>
                    <button v-if="['queued','uploading','checking','backpressure'].includes(browserRow(item)!.phase)" type="button" class="rounded border px-2 py-1" :disabled="pending.size > 0" @click="emit('pause-browser', item.id)">{{ t('Pause browser upload') }}</button>
                    <template v-else>
                        <button v-if="browserRow(item)!.phase !== 'source_required'" type="button" class="rounded border px-2 py-1" :disabled="pending.size > 0" @click="emit('resume-browser', item.id)">{{ t('Resume browser upload') }}</button>
                        <label class="cursor-pointer rounded border px-2 py-1 focus-within:ring-2">
                            {{ t(item.encrypted ? 'Select original ciphertext' : 'Select original source') }}
                            <input type="file" class="sr-only" :disabled="pending.size > 0" :aria-label="t(item.encrypted ? 'Select original ciphertext' : 'Select original source')" @change="selectSource(item.id,$event)" />
                        </label>
                    </template>
                </div>
                <div v-if="tusActions(item).length || actionErrors.has(item.id)"  class="flex flex-wrap items-center gap-2 text-xs">
                    <template v-if="confirmation === item.id">
                        <span class="basis-full">{{ t('Cancel this transfer? Unpublished uploaded bytes may be lost.') }}</span>
                        <button type="button" class="text-destructive rounded border px-2 py-1" :disabled="pending.size > 0" @click="perform(item, 'cancel')">{{ t('Confirm cancellation') }}</button>
                        <button type="button" class="rounded border px-2 py-1" @click="confirmation = null">{{ t('Keep transfer') }}</button>
                    </template>
                    <template v-else>
                        <button v-for="action in tusActions(item)" :key="action" type="button" class="rounded border px-2 py-1 disabled:opacity-50" :class="{ 'text-destructive': action === 'cancel' }" :disabled="pending.size > 0" @click="perform(item, action)">
                            {{ t(pending.get(item.id) === action ? 'Transfer action pending' : actionLabels[action]) }}
                        </button>
                    </template>
                    <p v-if="actionErrors.has(item.id)" role="alert" class="text-destructive basis-full">{{ t(actionErrors.get(item.id)!) }}</p>
                </div>
                </template>
            </article>
            </section>
            <p v-if="truncated && !unavailable" class="text-muted-foreground py-2 text-xs">{{ t('Showing latest 100 transfers') }}</p>
            </div>
        </div>
    </section>
</template>

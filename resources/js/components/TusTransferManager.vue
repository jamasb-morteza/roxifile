<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref } from 'vue';
import { ArrowDownUp, ChevronDown, ChevronUp, RefreshCw, Lock } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { createTusTransferMetrics, type TransferMetrics } from '@/lib/tusTransferMetrics';
import { requestTusAction, tusActions, tusActionError, TusActionError, type TusAction } from '@/lib/tusTransferActions';
import type { TranslationKey } from '@/lib/localization.js';

type Transfer = {
    id: string;
    name: string | null;
    encrypted: boolean;
    length: number;
    received: number;
    acknowledged: number;
    state: string;
    telegram_state: string;
    generation: number;
    expires_at: string;
};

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
const actionLabels: Record<TusAction, TranslationKey> = {
    retry: 'Retry Telegram transfer', cancel: 'Cancel transfer', clear: 'Clear completed transfer',
};
let controller: AbortController | null = null;
let timer: ReturnType<typeof setTimeout> | undefined;
let disposed = false;
const active = computed(() => transfers.value.filter(item => !['published', 'failed', 'needs_review'].includes(item.telegram_state) && item.state !== 'retiring').length);
const labels: Record<string, TranslationKey> = {
    waiting: 'Waiting', forwarding: 'Transferring', retrying: 'Retrying',
    parts_ready: 'Awaiting finalization', finalizing: 'Finalizing',
    reconciling: 'Confirming publication', published: 'Published',
    failed: 'Failed', needs_review: 'Needs review',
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
    if (disposed || (!force && (loading.value || document.hidden || pending.value.size > 0))) return;
    if (force) controller?.abort();
    loading.value = true;
    const request = new AbortController();
    controller = request;
    try {
        const response = await fetch('/files/tus', {
            credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: { Accept: 'application/json', 'Tus-Resumable': '1.0.0' },
            signal: request.signal,
        });
        if (!response.ok) throw new Error('Unavailable');
        const result = await response.json() as { transfers: Transfer[]; truncated: boolean };
        if (disposed || request.signal.aborted) return;
        metrics.value = sampler.update(result.transfers, performance.now());
        transfers.value = result.transfers;
        truncated.value = result.truncated;
        unavailable.value = false;
    } catch {
        if (!disposed && !request.signal.aborted) {
            sampler.reset();
            metrics.value.clear();
            transfers.value = [];
            unavailable.value = true;
        }
    } finally {
        if (controller === request) {
            controller = null;
            if (!disposed) loading.value = false;
        }
    }
}
async function perform(item: Transfer, action: TusAction) {
    if (disposed || unavailable.value || pending.value.size > 0 || !tusActions(item).includes(action)) return;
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
        await requestTusAction(item.id, action, document.cookie, request.signal);
    } catch (error) {
        if (!disposed && !request.signal.aborted) {
            actionErrors.value.set(item.id, tusActionError(error instanceof TusActionError ? error.status : 0));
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
onMounted(() => { void poll(); });
onBeforeUnmount(() => {
    disposed = true;
    clearTimeout(timer);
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
                <span class="text-muted-foreground text-xs tabular-nums">{{ active }} / {{ transfers.length }}</span>
                <ChevronUp v-if="expanded" class="ms-auto size-4" />
                <ChevronDown v-else class="ms-auto size-4" />
            </button>
            <button type="button" class="text-muted-foreground hover:text-foreground rounded p-1" :disabled="loading || pending.size > 0" :aria-label="t('Refresh')" @click="refresh()">
                <RefreshCw class="size-4" :class="{ 'animate-spin': loading }" />
            </button>
        </div>
        <div v-if="expanded" class="max-h-80 overflow-y-auto border-t px-3">
            <p v-if="unavailable" class="text-destructive py-3 text-xs" role="status">{{ t('Transfer status unavailable') }}</p>
            <p v-else-if="!transfers.length" class="text-muted-foreground py-3 text-xs">{{ t('No resumable transfers') }}</p>
            <article v-for="item in transfers" :key="item.id" class="space-y-2 border-b py-3 last:border-0">
                <div class="flex items-center gap-2 text-xs">
                    <Lock v-if="item.encrypted" class="size-3 shrink-0" />
                    <span class="min-w-0 flex-1 truncate font-medium">{{ item.name ?? t('Protected file') }}</span>
                    <span class="text-muted-foreground shrink-0">{{ bytes(item.length) }}</span>
                    <span class="shrink-0 rounded border px-1.5 py-0.5">{{ t(item.state === 'retiring' ? 'Cancelling' : labels[item.telegram_state] ?? 'Unknown status') }}</span>
                </div>
                <div v-for="leg in [{ label: 'Received by RoxiFile' as const, value: item.received, rate: metrics.get(item.id)?.ingressRate }, { label: 'Acknowledged by Telegram' as const, value: item.acknowledged, rate: metrics.get(item.id)?.telegramRate }]" :key="leg.label">
                    <div class="text-muted-foreground flex justify-between text-xs">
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
                <div v-if="tusActions(item).length || actionErrors.has(item.id)" class="flex flex-wrap items-center gap-2 text-xs">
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
            </article>
            <p v-if="truncated" class="text-muted-foreground py-2 text-xs">{{ t('Showing latest 100 transfers') }}</p>
        </div>
    </section>
</template>

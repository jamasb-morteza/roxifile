<script setup lang="ts">
import { computed } from 'vue';
import { Activity } from '@lucide/vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import type { TranslationKey } from '@/lib/localization.js';

export type TransferMonitorSnapshot = {
    version: number;
    observed_at: string;
    budget: number;
    adaptive?: { mode: 'manual' | 'adaptive'; state: 'manual' | 'closed' | 'open' | 'recovering'; maximum: number; effective_budget: number; memory_pressure: boolean; cooldown_seconds: number; coordinator_limit?: number; tus_width_limit?: number };
    used: number;
    free: number;
    classes: Record<string, number>;
    class_limits: Record<string, number>;
    class_budget_headroom: Record<string, number>;
    queue_active_owners: number;
    queue_max_active_per_owner: number;
    queue_owner_limit: number;
    reservation_attempts_granted: Record<string, number>;
    backpressure: Record<string, number>;
    queue_depth: { ready: number; delayed: number; reserved: number } | null;
    route_health?: {
        routes: { route: string; transport: string; state: 'closed' | 'open' | 'recovering'; cooldown_seconds: number; last_fault: string | null; last_success_at: number | null; recent_failures: number }[];
        tracked_routes: number;
        persistence_available?: boolean;
        fallback_selections?: number;
        personal_observations?: { route: string; applied: string; matches_config: boolean; at: number }[];

        account_cooldowns: number;
        authorization_faults: number;
        dc_redirects: number;
        dc_conflicts: number;
    };
    fairness: {
        selected: number;
        owner_blocked_polls: number;
        owner_blocked_candidate_observations: number;
        last_selected_age_seconds: number | null;
        max_selected_age_seconds: number | null;
        sample_size: number | null;
        visible_owners: number | null;
        visible_owner_blocked: number | null;
        visible_oldest_age_seconds: number | null;
        sample_fresh: boolean;
        starvation_risk: boolean;
        sampled_at: string | null;
        owners?: { owner_id: number; ready: number; blocked: number; oldest_age_seconds: number }[];
    };
};

const props = defineProps<{ snapshot: TransferMonitorSnapshot | null; running: boolean; unavailable: boolean }>();
const { t, locale } = useLocalization();
const kinds: { key: string; label: TranslationKey }[] = [
    { key: 'download', label: 'Direct downloads' },
    { key: 'upload', label: 'Upload streams' },
    { key: 'music', label: 'Music streams' },
    { key: 'queue', label: 'Redis reservations' },
    { key: 'tus', label: 'TUS part reservations' },
];
const pressureReasons: Partial<Record<string, TranslationKey>> = {
    owner_limit: 'Owner limit',
    capacity: 'Capacity limit',
    reserved_headroom: 'Reserved headroom',
    circuit_open: 'Bulk circuit open',
    adaptive_limit: 'Adaptive capacity limit',
    route_circuit_open: 'Route circuit open',
};
const states: Record<string, TranslationKey> = { manual: 'Manual capacity', closed: 'Adaptive capacity', open: 'Bulk circuit open', recovering: 'Gradual recovery' };
const snapshot = computed(() => props.running && !props.unavailable && props.snapshot?.version === 1 ? props.snapshot : null);
const usage = computed(() => snapshot.value ? Math.min(100, Math.round(100 * snapshot.value.used / Math.max(1, snapshot.value.budget))) : 0);
const pressures = computed(() => Object.entries(snapshot.value?.backpressure ?? {}).map(([key, count]) => {
    const [kind, reason] = key.split('.');
    return { key, kind: kinds.find(entry => entry.key === kind)?.label, reason: pressureReasons[reason], count };
}));
const number = (value: number | null | undefined): string => value == null ? '—' : value.toLocaleString(locale.value === 'fa' ? 'fa-IR' : 'en');
const depthEntries = computed<{ label: TranslationKey; value: number | undefined }[]>(() => [
    { label: 'Ready jobs', value: snapshot.value?.queue_depth?.ready },
    { label: 'Delayed jobs', value: snapshot.value?.queue_depth?.delayed },
    { label: 'Reserved jobs', value: snapshot.value?.queue_depth?.reserved },
]);
const age = (value: number | null | undefined): string => value == null ? '—' : value < 60 ? number(value) + ' s' : number(Math.floor(value / 60)) + ' min ' + number(value % 60) + ' s';
</script>

<template>
    <Card class="gap-3 py-3" data-test="transfer-monitor">
        <CardHeader class="px-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <CardTitle class="flex items-center gap-2 text-sm"><Activity class="size-4" /> {{ t('Transfer monitoring') }}</CardTitle>
                <span v-if="snapshot" class="text-muted-foreground text-xs" data-test="monitor-timestamp">{{ t('Observed at') }} {{ new Date(snapshot.observed_at).toLocaleTimeString(locale === 'fa' ? 'fa-IR' : 'en') }}</span>
            </div>
        </CardHeader>
        <CardContent class="space-y-4 px-4 text-xs">
            <p v-if="!snapshot" class="text-muted-foreground" role="status" data-test="monitor-unavailable">{{ t(unavailable ? 'Worker status unavailable.' : running ? 'Waiting for a scheduler snapshot.' : 'Worker offline. No current transfer metrics.') }}</p>
            <template v-else>
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-medium">{{ t('Worker budget') }}</span>
                        <span class="tabular-nums" data-test="monitor-budget">{{ number(snapshot.used) }} / {{ number(snapshot.budget) }} · {{ number(snapshot.free) }} {{ t('Free units') }}</span>
                    </div>
                    <div class="bg-muted h-2 overflow-hidden rounded-full" role="progressbar" :aria-label="t('Worker budget')" :aria-valuenow="Math.min(snapshot.used, snapshot.budget)" :aria-valuemin="0" :aria-valuemax="snapshot.budget">
                        <div class="bg-primary h-full rounded-full" :style="{ width: usage + '%' }" />
                    </div>
                    <p class="text-muted-foreground">{{ t('Coordinator units, not physical connections. Free units may be reserved for another class.') }}</p>
                    <div v-if="snapshot.adaptive" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border p-2" data-test="monitor-adaptive">
                        <span class="font-medium">{{ t(states[snapshot.adaptive.state]) }}</span>
                        <span>{{ t('Configured ceiling') }}: {{ number(snapshot.adaptive.maximum) }}</span>
                        <span>{{ t('Coordinator limit') }}: {{ number(snapshot.adaptive.coordinator_limit) }}</span>
                        <span>{{ t('TUS width limit') }}: {{ number(snapshot.adaptive.tus_width_limit) }}</span>

                        <span v-if="snapshot.adaptive.cooldown_seconds">{{ t('Cooldown') }}: {{ number(snapshot.adaptive.cooldown_seconds) }} s</span>
                        <span v-if="snapshot.adaptive.memory_pressure" class="text-amber-700 dark:text-amber-300">{{ t('PHP memory pressure') }}</span>
                        <span v-if="snapshot.used > snapshot.budget" class="text-muted-foreground">{{ t('Existing transfers and protected lanes may exceed the adaptive target.') }}</span>
                    </div>

                </div>
                <div class="grid gap-3 @min-[60rem]/settings:grid-cols-2">
                    <div class="min-w-0 space-y-2">
                        <h3 class="font-medium">{{ t('Transfer reservations') }}</h3>
                        <div v-for="kind in kinds" :key="kind.key" class="flex items-center justify-between gap-2 rounded-md border px-2.5 py-1.5" :data-test="'monitor-class-' + kind.key">
                            <span>{{ t(kind.label) }}</span>
                            <span class="shrink-0 tabular-nums">{{ number(snapshot.classes[kind.key]) }} / {{ number(snapshot.class_limits[kind.key]) }}</span>
                        </div>
                    </div>
                    <div class="min-w-0 space-y-2">
                        <h3 class="font-medium">{{ t('Queue depth') }}</h3>
                        <dl class="grid grid-cols-3 gap-2">
                            <div v-for="entry in depthEntries" :key="entry.label" class="rounded-md border p-2">
                                <dt class="text-muted-foreground">{{ t(entry.label) }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ number(entry.value) }}</dd>
                            </div>
                        </dl>
                        <dl class="space-y-1.5 rounded-md border p-2.5">
                            <div class="flex justify-between gap-2"><dt>{{ t('Active queue owners') }}</dt><dd class="tabular-nums">{{ number(snapshot.queue_active_owners) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Peak concurrent jobs per active owner') }}</dt><dd class="tabular-nums">{{ number(snapshot.queue_max_active_per_owner) }} / {{ number(snapshot.queue_owner_limit) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Selected jobs since start') }}</dt><dd class="tabular-nums">{{ number(snapshot.fairness.selected) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Last selected job age') }}</dt><dd class="tabular-nums">{{ age(snapshot.fairness.last_selected_age_seconds) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Maximum selected job age') }}</dt><dd class="tabular-nums">{{ age(snapshot.fairness.max_selected_age_seconds) }}</dd></div>
                        </dl>
                    </div>
                </div>
                <div class="grid gap-3 @min-[60rem]/settings:grid-cols-2">
                    <div class="space-y-2">
                        <h3 class="font-medium">{{ t('Fairness sample') }}</h3>
                        <p v-if="snapshot.fairness.starvation_risk" role="status" class="rounded-md border border-amber-500/50 px-2.5 py-2 text-amber-700 dark:text-amber-300" data-test="monitor-starvation-risk">{{ t('Possible starvation: a sampled job is at least two minutes old.') }}</p>
                        <p v-if="!snapshot.fairness.sample_fresh" class="text-muted-foreground">{{ t('No recent ready-queue sample.') }}</p>
                        <dl class="space-y-1.5 rounded-md border p-2.5">
                            <div class="flex justify-between gap-2"><dt>{{ t('Sampled jobs') }}</dt><dd class="tabular-nums">{{ number(snapshot.fairness.sample_size) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Visible owners') }}</dt><dd class="tabular-nums">{{ number(snapshot.fairness.visible_owners) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Owner-blocked jobs in sample') }}</dt><dd class="tabular-nums">{{ number(snapshot.fairness.visible_owner_blocked) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Oldest sampled job age') }}</dt><dd class="tabular-nums">{{ age(snapshot.fairness.visible_oldest_age_seconds) }}</dd></div>
                            <div class="flex justify-between gap-2"><dt>{{ t('Owner-blocked polls since start') }}</dt><dd class="tabular-nums">{{ number(snapshot.fairness.owner_blocked_polls) }}</dd></div>
                        </dl>
                        <div v-if="snapshot.fairness.sample_fresh && snapshot.fairness.owners?.length" class="space-y-1.5" data-test="monitor-owner-sample">
                            <h4 class="font-medium">{{ t('Oldest visible owners') }}</h4>
                            <div v-for="owner in snapshot.fairness.owners" :key="owner.owner_id" class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-2.5 py-1.5">
                                <span>{{ t('Owner ID') }} #{{ number(owner.owner_id) }}</span>
                                <span class="text-muted-foreground tabular-nums">{{ number(owner.ready) }} {{ t('Ready jobs') }} · {{ number(owner.blocked) }} {{ t('Blocked') }} · {{ age(owner.oldest_age_seconds) }}</span>
                            </div>
                        </div>
                        <p class="text-muted-foreground">{{ t('Bounded ready-queue sample, not the entire queue. Job age includes retries and is not exact waiting time.') }}</p>
                    </div>
                    <div class="space-y-2">
                        <h3 class="font-medium">{{ t('Backpressure since worker start') }}</h3>
                        <p v-if="!pressures.length" class="text-muted-foreground">{{ t('No recorded admission pressure.') }}</p>
                        <div v-for="entry in pressures" :key="entry.key" class="flex justify-between gap-2 rounded-md border px-2.5 py-1.5">
                            <span>{{ entry.kind ? t(entry.kind) : '—' }} · {{ entry.reason ? t(entry.reason) : '—' }}</span><span class="tabular-nums">{{ number(entry.count) }}</span>
                        </div>
                        <p class="text-muted-foreground">{{ t('Counts admission decisions, including background capacity checks; not unique failed transfers.') }}</p>
                    </div>
                </div>
                <div v-if="snapshot.route_health && snapshot.adaptive?.mode === 'adaptive'" class="space-y-2" data-test="monitor-routes">
                    <h3 class="font-medium">{{ t('Transfer route health') }}</h3>
                    <p class="text-muted-foreground">{{ t('Observed route faults do not prove a proxy failure. Personal sessions are tracked separately.') }}</p>
                    <p v-if="snapshot.route_health.persistence_available === false" role="status" class="text-amber-700 dark:text-amber-300">{{ t('Route health persistence unavailable.') }}</p>
                    <p>{{ t('Fallback transfer selections') }}: {{ number(snapshot.route_health.fallback_selections) }}</p>

                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div class="rounded-md border p-2"><dt>{{ t('Tracked routes') }}</dt><dd class="font-semibold tabular-nums">{{ number(snapshot.route_health.tracked_routes) }}</dd></div>
                        <div class="rounded-md border p-2"><dt>{{ t('Account cooldowns') }}</dt><dd class="font-semibold tabular-nums">{{ number(snapshot.route_health.account_cooldowns) }}</dd></div>
                        <div class="rounded-md border p-2"><dt>{{ t('Authorization faults') }}</dt><dd class="font-semibold tabular-nums">{{ number(snapshot.route_health.authorization_faults) }}</dd></div>
                        <div class="rounded-md border p-2"><dt>{{ t('DC redirects / conflicts') }}</dt><dd class="font-semibold tabular-nums">{{ number(snapshot.route_health.dc_redirects) }} / {{ number(snapshot.route_health.dc_conflicts) }}</dd></div>
                    </dl>
                    <div v-for="observation in snapshot.route_health.personal_observations ?? []" :key="observation.route" class="flex flex-wrap justify-between gap-2 rounded-md border p-2">
                        <span dir="ltr" class="font-mono">IPC · {{ observation.applied }}</span>
                        <span>{{ t(observation.matches_config ? 'IPC settings match configuration' : 'IPC settings differ from configuration') }}</span>
                    </div>
                    <div v-for="route in snapshot.route_health.routes" :key="route.route" class="flex flex-wrap items-center justify-between gap-2 rounded-md border p-2">
                        <span class="font-mono" dir="ltr">{{ route.transport }} · {{ route.route }}</span>
                        <span>{{ t(route.state === 'closed' ? 'Route available' : route.state === 'open' ? 'Route circuit open' : 'Gradual recovery') }} · {{ number(route.recent_failures) }} {{ t('Recent route faults') }}<template v-if="route.cooldown_seconds"> · {{ number(route.cooldown_seconds) }} s</template></span>
                    </div>
                </div>
            </template>
        </CardContent>
    </Card>
</template>


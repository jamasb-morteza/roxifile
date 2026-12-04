<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import type { TranslationKey } from '@/lib/localization.js';
import * as routes from '@/routes/settings/connections';

type Point = {
    at: number;
    online: boolean;
    utilization: number | null;
    queue: { ready: number; delayed: number; reserved: number } | null;
    rates: { upload: number | null; download: number | null };
    retry_per_minute: number | null;
    route_health?: { routes: { state: string }[]; tracked_routes: number; fallback_selections?: number } | null;
    selected_age_seconds: { p50: number | null; p95: number | null; p99: number | null } | null;
    selected_age_count: number | null;
    alerts: string[];
};
type History = { minutes: number; window_end: number; points: Point[]; alerts: string[] | null; unknown: string[] | null; sampled_at: number | null };
const { t, locale } = useLocalization();
const minutes = ref(60);
const data = ref<History | null>(null);
const loading = ref(false);
const failed = ref(false);
let request: AbortController | undefined;
let timer: ReturnType<typeof setInterval> | undefined;
let generation = 0;

async function refresh(): Promise<void> {
    const current = ++generation;
    request?.abort();
    const controller = new AbortController();
    request = controller;
    loading.value = true;
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
        const response = await fetch(routes.index.url() + '/transfer-metrics?minutes=' + minutes.value, {
            headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal,
        });
        if (!response.ok) throw new Error('History unavailable');
        const result = await response.json() as History;
        if (!Array.isArray(result.points) || result.minutes !== minutes.value) throw new Error('Invalid history');
        if (current === generation) { data.value = result; failed.value = false; }
    } catch {
        if (current === generation) { data.value = null; failed.value = true; }
    } finally {
        clearTimeout(timeout);
        if (current === generation) loading.value = false;
    }
}
function select(value: number): void {
    if (value === minutes.value) return;
    minutes.value = value;
    data.value = null;
    void refresh();
}
onMounted(() => { void refresh(); timer = setInterval(() => { if (!loading.value) void refresh(); }, 60000); });
onUnmounted(() => { generation++; request?.abort(); clearInterval(timer); });

const latest = computed(() => data.value?.points.at(-1));
const alertLabels: Record<string, TranslationKey> = {
    offline: 'Worker offline for consecutive samples',
    pressure: 'Sustained worker capacity pressure',
    starvation: 'Sustained possible queue starvation',
    retry_spike: 'Sustained Redis retry delivery spike',
};
const num = (n: number | null | undefined): string => n == null ? '—' : n.toLocaleString(locale.value === 'fa' ? 'fa-IR' : 'en', { maximumFractionDigits: 1 });
const charts = [
    { key: 'utilization', label: 'Worker utilization' as const, suffix: '%', max: 100, series: [{ label: 'Worker utilization' as const, read: (p: Point) => p.utilization, color: 'var(--primary)' }] },
    { key: 'queue', label: 'Queue depth history' as const, suffix: '', max: 0, series: [
        { label: 'Ready jobs' as const, read: (p: Point) => p.queue?.ready, color: 'var(--primary)' },
        { label: 'Delayed jobs' as const, read: (p: Point) => p.queue?.delayed, color: '#d97706' },
        { label: 'Reserved jobs' as const, read: (p: Point) => p.queue?.reserved, color: '#0d9488' },
    ] },
    { key: 'routes', label: 'Route health history' as const, suffix: '', max: 0, series: [
        { label: 'Tracked routes' as const, read: (p: Point) => p.route_health?.tracked_routes, color: 'var(--primary)' },
        { label: 'Open circuits in sample' as const, read: (p: Point) => p.route_health?.routes.filter(r => r.state === 'open').length, color: '#d97706' },
    ] },
    { key: 'rates', label: 'Observed transfer rate' as const, suffix: ' KiB/s', max: 0, series: [
        { label: 'Upload' as const, read: (p: Point) => p.rates.upload == null ? null : p.rates.upload / 1024, color: '#d97706' },
        { label: 'Download' as const, read: (p: Point) => p.rates.download == null ? null : p.rates.download / 1024, color: '#0d9488' },
    ] },
];
const rendered = computed(() => charts.map(chart => {
    const points = data.value?.points ?? [];
    const upper = Math.max(1, chart.max, ...chart.series.flatMap(s => points.map(p => s.read(p) ?? 0)));
    const end = data.value?.window_end ?? 0;
    const start = end - (minutes.value - 1) * 60;
    const series = chart.series.map(s => {
        let path = '', prior: number | null = null;
        const dots: { x: number; y: number }[] = [];
        for (const point of points) {
            const value = s.read(point);
            if (value == null || !Number.isFinite(value)) { prior = null; continue; }
            const x = Math.max(0, Math.min(300, (point.at - start) / Math.max(60, end - start) * 300));
            const y = 76 - Math.max(0, Math.min(1, value / upper)) * 72;
            path += (prior !== null && point.at - prior === 60 ? ' L' : ' M') + x.toFixed(2) + ' ' + y.toFixed(2);
            dots.push({x,y});
            prior = point.at;
        }
        return { ...s, path, dots, latest: latest.value ? s.read(latest.value) : null };
    });
    return { ...chart, upper, series };
}));
</script>

<template>
    <Card class="gap-3 py-3" data-test="transfer-history">
        <CardHeader class="px-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <CardTitle class="text-sm">{{ t('Transfer metrics history') }}</CardTitle>
                <div class="flex gap-1">
                    <Button v-for="value in [60, 360]" :key="value" size="sm" :variant="minutes === value ? 'default' : 'outline'" :aria-pressed="minutes === value" @click="select(value)">{{ t(value === 60 ? '1 hour' : '6 hours') }}</Button>
                    <Button size="sm" variant="ghost" :disabled="loading" @click="refresh">{{ t('Refresh') }}</Button>
                </div>
            </div>
        </CardHeader>
        <CardContent class="space-y-3 px-4 text-xs">
            <p v-if="failed" class="text-muted-foreground" role="status">{{ t('Transfer history unavailable.') }}</p>
            <p v-else-if="!data?.points.length" class="text-muted-foreground" role="status">{{ t(loading ? 'Loading transfer history.' : 'No transfer history recorded yet.') }}</p>
            <template v-else>
                <div data-test="history-alerts" role="status" class="space-y-1">
                    <p v-if="data.alerts === null" class="text-muted-foreground">{{ t('Alert evaluation is stale or unavailable.') }}</p>
                    <p v-else-if="!data.alerts.length" class="text-muted-foreground">{{ t('No active sampled alerts.') }}</p>
                    <p v-if="data.unknown?.length" class="text-muted-foreground">{{ t('Some alert signals are unavailable; missing data is not recovery.') }}</p>
                    <p v-if="data.sampled_at" class="text-muted-foreground">{{ t('Observed at') }} {{ new Date(data.sampled_at * 1000).toLocaleString(locale === 'fa' ? 'fa-IR' : 'en') }}</p>
                    <p v-for="alert in data.alerts ?? []" :key="alert" class="rounded-md border border-amber-500/50 px-2 py-1.5 text-amber-700 dark:text-amber-300">{{ alertLabels[alert] ? t(alertLabels[alert]) : '—' }}</p>
                </div>
                <div class="grid gap-3 @min-[60rem]/settings:grid-cols-2">
                    <div v-for="chart in rendered" :key="chart.key" class="min-w-0 space-y-2 rounded-md border p-3" :data-test="'history-chart-' + chart.key">
                        <div class="flex justify-between gap-2"><h3 class="font-medium">{{ t(chart.label) }}</h3><span class="text-muted-foreground">{{ num(chart.upper) }}{{ chart.suffix }}</span></div>
                        <svg viewBox="0 0 300 80" preserveAspectRatio="none" class="h-24 w-full overflow-visible" dir="ltr" role="img" :aria-label="t(chart.label)">
                            <path d="M0 4 H300 M0 40 H300 M0 76 H300" fill="none" stroke="currentColor" opacity=".14" />
                            <g v-for="series in chart.series" :key="series.label">
                                <path :d="series.path" :stroke="series.color" stroke-width="1.5" vector-effect="non-scaling-stroke" fill="none" />
                                <circle v-for="(dot, i) in series.dots" :key="i" :cx="dot.x" :cy="dot.y" r="0.8" :fill="series.color" />
                            </g>
                        </svg>
                        <div class="flex flex-wrap gap-3">
                            <span v-for="series in chart.series" :key="series.label" class="flex items-center gap-1"><span class="size-2 rounded-full" :style="{ background: series.color }" />{{ t(series.label) }}: {{ num(series.latest) }}{{ chart.suffix }}</span>
                        </div>
                    </div>
                    <div class="space-y-2 rounded-md border p-3">
                        <h3 class="font-medium">{{ t('Selected job age percentiles') }}</h3>
                        <dl class="grid grid-cols-3 gap-2" data-test="history-percentiles">
                            <div v-for="key in (['p50','p95','p99'] as const)" :key="key"><dt class="text-muted-foreground">{{ key.toUpperCase() }}</dt><dd class="text-lg font-semibold tabular-nums">{{ num(latest?.selected_age_seconds?.[key]) }} s</dd></div>
                        </dl>
                        <p>{{ t('Measured selections') }}: {{ num(latest?.selected_age_count) }} · {{ t('Retry deliveries per minute') }}: {{ num(latest?.retry_per_minute) }}</p>
                        <p class="text-muted-foreground">{{ t('Histogram upper bounds since worker start; age includes delayed retries.') }}</p>
                    </div>
                </div>
                <p class="text-muted-foreground">{{ t('One sample per minute. Gaps are missing data, not zero. Rates are observed payload averages, not physical network speed.') }}</p>
            </template>
        </CardContent>
    </Card>
</template>


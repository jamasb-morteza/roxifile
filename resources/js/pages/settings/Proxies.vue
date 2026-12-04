<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useLocalization } from '@/composables/useLocalization';
import { Activity, CheckCircle2, ChevronDown, Globe, History, KeyRound, Link2, LoaderCircle, Pencil, Plus, RefreshCw, Server, Star, Trash2, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import CardInfoPopover from '@/components/CardInfoPopover.vue';
import InputError from '@/components/InputError.vue';
import * as routes from '@/routes/settings/proxies';

type ProxyProfile = { id: number; name: string; type: 'socks5' | 'http'; host: string; port: number; credentials_configured: boolean; connections_count: number; fallback_proxy_id?: number | null; fallback_for_count?: number };
const props = defineProps<{ proxies: ProxyProfile[]; default_proxy_id: number | null; legacy_default_configured: boolean }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Proxies', href: routes.index() }] } });

const { t, direction } = useLocalization();
const open = ref(false);
const selected = ref<ProxyProfile | null>(null);
const removal = ref<ProxyProfile | null>(null);
const form = useForm({ name: '', type: 'socks5' as ProxyProfile['type'], host: '', port: 1080, username: '', password: '', clear_credentials: false, fallback_proxy_id: null as number | null });
const defaultForm = useForm({ telegram_proxy_id: props.default_proxy_id });
const deleteForm = useForm({ proxy: '' });

type ProbeError = 'Connection timed out.' | 'Connection failed or proxy rejected the tunnel.' | 'Proxy authentication required or rejected.';
type ProbeCheck = { ok: boolean; latency_ms: number; http_status: number | null; error: ProbeError | null };
type ProbeSample = { ok: boolean; stage: string; error: string | null; tunnel_ms: number | null; rtt_ms: number | null; sent_bytes: number; received_bytes: number };
type PacketProbe = { ok: boolean; target: string; attempts: number; successful: number; failed: number; min_rtt_ms: number | null; avg_rtt_ms: number | null; max_rtt_ms: number | null; sent_bytes: number; received_bytes: number; samples: ProbeSample[] };
type DestinationProbe = ProbeCheck & { id: string; label: 'Telegram Bot API' | 'Telegram Web' | 'Google' | 'Cloudflare' | 'Cloudflare (IP)'; host: string };
type DnsProbe = { ok: boolean; latency_ms: number; http_status: number | null; answer_count: number; error: 'dns_timeout' | 'dns_failed' | 'dns_no_answer' | null };
type HostNetworkProbe = { gateway: { status: 'reachable' | 'no_reply' | 'unavailable'; interface: string | null; sent: number | null; received: number | null; avg_rtt_ms: number | null }; tcp_delta: { out_segments: number; retransmitted_segments: number } | null };
type ProbeResult = { mtproto: ProbeCheck; https: ProbeCheck; proxy_tcp?: ProbeCheck; packets?: PacketProbe; destinations?: DestinationProbe[]; dns?: DnsProbe; host_network?: HostNetworkProbe; history_id?: number | null };
type HistoryEntry = { id: number; route_type: string; source: string; observed_at: string; duration_ms: number; result: ProbeResult };
type HistoryPage = { items: HistoryEntry[]; next_before: number | null };
const probeResults = ref<Record<string, ProbeResult | undefined>>({});
const probeErrors = ref<Record<string, string | undefined>>({});
const probing = ref<string | null>(null);
const historyPages = ref<Record<string, HistoryPage | undefined>>({});
const historyLoading = ref<Record<string, boolean>>({});
const historyErrors = ref<Record<string, string | undefined>>({});
const historyOpen = ref<Record<string, boolean>>({});
const historySelected = ref<Record<string, number | undefined>>({});

function reachableDestinations(result?: ProbeResult): number {
    return result?.destinations?.filter(destination => destination.ok).length ?? 0;
}

function formatProbeTime(value: string): string {
    return new Date(value).toLocaleString();
}

async function loadHistory(id: number | null, more = false): Promise<void> {
    const key = probeKey(id);
    if (historyLoading.value[key]) return;
    historyLoading.value[key] = true;
    delete historyErrors.value[key];
    try {
        const query = new URLSearchParams();
        if (id !== null) query.set('telegram_proxy_id', String(id));
        if (more && historyPages.value[key]?.next_before) query.set('before', String(historyPages.value[key]?.next_before));
        const response = await fetch(routes.probe.url() + '/history?' + query.toString(), {
            headers: { Accept: 'application/json' },
            signal: AbortSignal.timeout(10_000),
            cache: 'no-store',
        });
        if (!response.ok) throw new Error('history unavailable');
        const page = await response.json() as HistoryPage;
        const previous = more ? historyPages.value[key]?.items ?? [] : [];
        historyPages.value[key] = { items: [...previous, ...page.items], next_before: page.next_before };
        if (!more) historySelected.value[key] = undefined;
    } catch {
        historyErrors.value[key] = t('Unable to load probe history.');
    } finally {
        historyLoading.value[key] = false;
    }
}

function toggleHistory(id: number | null): void {
    const key = probeKey(id);
    historyOpen.value[key] = !historyOpen.value[key];
    if (historyOpen.value[key]) void loadHistory(id);
}


function isDefault(id: number | null): boolean {
    return props.default_proxy_id === id && !props.legacy_default_configured;
}

function probeKey(id: number | null): string {
    return id === null ? 'direct' : String(id);
}

async function probe(id: number | null): Promise<void> {
    if (probing.value !== null) return;
    const key = probeKey(id);
    probing.value = key;
    delete probeResults.value[key];
    delete probeErrors.value[key];
    const csrf = decodeURIComponent(document.cookie.split('; ').find(row => row.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
    try {
        const response = await fetch(routes.probe.url(), {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf },
            body: JSON.stringify({ telegram_proxy_id: id, include_packets: true }),
            signal: AbortSignal.timeout(50_000),
        });
        if (!response.ok) {
            probeErrors.value[key] = response.status === 429 ? 'Too many probes. Try again shortly.' : response.status === 423 ? 'Confirm your password again and retry.' : 'Unable to run the probe.';
            return;
        }
        const result = await response.json() as ProbeResult;
        probeResults.value[key] = result;
        if (historyOpen.value[key]) void loadHistory(id);
    } catch {
        probeErrors.value[key] = 'Probe request failed or timed out.';
    } finally {
        probing.value = null;
    }
}


function edit(proxy: ProxyProfile | null = null): void {
    form.reset();
    form.clearErrors();
    selected.value = proxy;
    if (proxy) {
        form.name = proxy.name;
        form.type = proxy.type;
        form.host = proxy.host;
        form.port = proxy.port;
        form.fallback_proxy_id = proxy.fallback_proxy_id ?? null;
    }
    open.value = true;
}
function save(): void {
    const options = { preserveScroll: true, onSuccess: () => { if (selected.value) { delete probeResults.value[probeKey(selected.value.id)]; delete probeErrors.value[probeKey(selected.value.id)]; } form.reset(); open.value = false; toast.success('Proxy saved. Restart the worker for MTProto changes.'); } };
    if (selected.value) form.patch(routes.update(selected.value.id).url, options);
    else form.post(routes.store.url(), options);
}
function setDefault(proxyId: number | null): void {
    if (defaultForm.processing || (proxyId === props.default_proxy_id && !props.legacy_default_configured)) return;
    defaultForm.clearErrors();
    defaultForm.telegram_proxy_id = proxyId;
    defaultForm.put(routes.defaultMethod.url(), {
        preserveScroll: true,
        onSuccess: () => toast.success('Default updated. Restart the worker for MTProto changes.'),
    });
}
function remove(): void {
    if (!removal.value) return;
    deleteForm.delete(routes.destroy(removal.value.id).url, { preserveScroll: true, onSuccess: () => { removal.value = null; toast.success('Proxy deleted.'); } });
}
</script>

<template>
    <div class="space-y-4">
        <Head title="Worker proxies" />
        <Card class="gap-3 py-3">
            <CardHeader class="px-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <CardTitle class="flex items-center gap-2 text-sm"><Server class="size-4" /> Proxy profiles</CardTitle>
                        <Badge variant="secondary">{{ proxies.length + 1 }}</Badge>
                    </div>
                    <div class="flex items-center gap-1">
                        <Button size="sm" @click="edit()"><Plus class="size-4" /> Add proxy</Button>
                        <CardInfoPopover title="Proxy management">
                            <p class="text-muted-foreground text-xs">Choose a worker default from the profiles. Connections with an explicit proxy keep their own setting. Restart the worker after changing the default for MTProto sessions.</p>
                        </CardInfoPopover>
                    </div>
                </div>
            </CardHeader>
            <CardContent class="space-y-3 px-4">
                <p v-if="legacy_default_configured" class="text-muted-foreground text-xs">Legacy default configured. Select a profile to replace it.</p>
                <InputError :message="defaultForm.errors.telegram_proxy_id" />
                <div class="grid min-w-0 items-start gap-2 @min-[60rem]/settings:grid-cols-2 @min-[90rem]/settings:grid-cols-3">
                    <div v-for="proxy in [null, ...proxies]" :key="probeKey(proxy?.id ?? null)" class="min-w-0 space-y-1.5 rounded-lg border p-3" :data-testid="proxy ? undefined : 'no-proxy-profile'">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2">
                                <component :is="proxy ? Server : Globe" class="text-muted-foreground size-4 shrink-0" />
                                <span class="truncate text-sm font-medium" :title="proxy?.name ?? 'No Proxy'">{{ proxy?.name ?? 'No Proxy' }}</span>
                            </div>
                            <div class="flex shrink-0 items-center gap-1">
                                <Button size="icon-sm" variant="ghost" :disabled="probing !== null" @click="probe(proxy?.id ?? null)" data-test="proxy-probe-button" :aria-label="t('Ping and packet test') + ': ' + (proxy?.name ?? 'No Proxy')" :title="t('Ping and packet test')">
                                    <LoaderCircle v-if="probing === probeKey(proxy?.id ?? null)" class="size-4 animate-spin" />
                                    <Activity v-else class="size-4" />
                                </Button>
                                <CardInfoPopover :title="proxy?.name ?? 'No Proxy'" :dir="direction" v-slot="{ close }">
                                    <div class="space-y-3">
                                        <dl v-if="proxy" class="space-y-2 text-sm">
                                            <div class="flex items-start gap-2">
                                                <Globe class="text-muted-foreground mt-0.5 size-4 shrink-0" />
                                                <div class="min-w-0"><dt class="text-muted-foreground text-xs">Endpoint</dt><dd class="break-all">{{ proxy.host }}:{{ proxy.port }}</dd></div>
                                            </div>
                                            <div class="flex items-center gap-2"><KeyRound class="text-muted-foreground size-4 shrink-0" /> {{ proxy.credentials_configured ? 'Authentication configured' : 'No authentication' }}</div>
                                            <div class="flex items-center gap-2"><Link2 class="text-muted-foreground size-4 shrink-0" /> {{ proxy.connections_count }} assigned connections</div>
                                        </dl>
                                        <p v-else class="text-muted-foreground text-xs">Connect directly to Telegram without a proxy.</p>
                                        <div v-if="probeResults[probeKey(proxy?.id ?? null)]" class="bg-muted/40 space-y-2 rounded-lg border p-3 text-xs" data-test="proxy-probe-results">
                                            <div v-for="check in (['mtproto', 'https'] as const)" :key="check" class="space-y-1">
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="font-medium">{{ check === 'mtproto' ? 'MTProto TCP (DC 2)' : 'Bot API HTTPS' }}</span>
                                                    <Badge :variant="probeResults[probeKey(proxy?.id ?? null)]?.[check].ok ? 'default' : 'destructive'">{{ probeResults[probeKey(proxy?.id ?? null)]?.[check].ok ? 'Reachable' : 'Failed' }}</Badge>
                                                    <span class="text-muted-foreground">{{ probeResults[probeKey(proxy?.id ?? null)]?.[check].latency_ms }} ms</span>
                                                    <span v-if="probeResults[probeKey(proxy?.id ?? null)]?.[check].http_status" class="text-muted-foreground">HTTP {{ probeResults[probeKey(proxy?.id ?? null)]?.[check].http_status }}</span>
                                                </div>
                                                <p v-if="probeResults[probeKey(proxy?.id ?? null)]?.[check].error" class="text-destructive break-words">{{ probeResults[probeKey(proxy?.id ?? null)]?.[check].error }}</p>
                                            </div>
                                            <div v-if="probeResults[probeKey(proxy?.id ?? null)]?.proxy_tcp" class="flex flex-wrap items-center gap-1.5">
                                                <span class="font-medium">{{ t('Proxy TCP listener') }}</span>
                                                <Badge :variant="probeResults[probeKey(proxy?.id ?? null)]?.proxy_tcp?.ok ? 'default' : 'destructive'">{{ probeResults[probeKey(proxy?.id ?? null)]?.proxy_tcp?.ok ? 'Reachable' : 'Failed' }}</Badge>
                                                <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.proxy_tcp?.latency_ms }} ms</span>
                                            </div>
                                            <div v-if="probeResults[probeKey(proxy?.id ?? null)]?.destinations?.length" class="space-y-2 border-t pt-2" data-test="proxy-destination-results">
                                                <div class="flex flex-wrap items-center justify-between gap-1">
                                                    <span class="font-medium">{{ t('HTTPS destinations') }}</span>
                                                    <Badge variant="outline" dir="ltr">{{ reachableDestinations(probeResults[probeKey(proxy?.id ?? null)]) }}/{{ probeResults[probeKey(proxy?.id ?? null)]?.destinations?.length }}</Badge>
                                                </div>
                                                <div v-for="destination in probeResults[probeKey(proxy?.id ?? null)]?.destinations" :key="destination.id" class="space-y-0.5 border-b pb-1.5 last:border-0 last:pb-0">
                                                    <div class="flex flex-wrap items-center justify-between gap-1">
                                                        <span class="font-medium">{{ t(destination.label) }}</span>
                                                        <span class="flex items-center gap-1" :class="destination.ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'">
                                                            <component :is="destination.ok ? CheckCircle2 : XCircle" class="size-3.5" />
                                                            {{ destination.ok ? t('Reachable') : t('Probe failed') }}
                                                            <span dir="ltr">{{ destination.latency_ms }} ms</span>
                                                        </span>
                                                    </div>
                                                    <div class="text-muted-foreground flex flex-wrap items-center gap-2">
                                                        <span dir="ltr" class="break-all">{{ destination.host }}</span>
                                                        <span v-if="destination.http_status !== null" dir="ltr">HTTP {{ destination.http_status }}</span>
                                                    </div>
                                                    <p v-if="destination.error" class="text-destructive break-words">{{ t(destination.error) }}</p>
                                                </div>
                                                <p class="text-muted-foreground">{{ t('HTTPS checks include the proxy tunnel and TLS; the IP target avoids destination DNS.') }}</p>
                                            </div>
                                            <div v-if="probeResults[probeKey(proxy?.id ?? null)]?.dns" class="space-y-1 border-t pt-2" data-test="proxy-dns-results">
                                                <div class="flex flex-wrap items-center justify-between gap-1">
                                                    <span class="font-medium">{{ t('DNS over HTTPS') }}</span>
                                                    <Badge :variant="probeResults[probeKey(proxy?.id ?? null)]?.dns?.ok ? 'default' : 'destructive'" dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.dns?.latency_ms }} ms</Badge>
                                                </div>
                                                <p class="text-muted-foreground" dir="ltr">api.telegram.org · {{ probeResults[probeKey(proxy?.id ?? null)]?.dns?.answer_count }} A</p>
                                                <p v-if="probeResults[probeKey(proxy?.id ?? null)]?.dns?.error" class="text-destructive">{{ t(probeResults[probeKey(proxy?.id ?? null)]!.dns!.error!) }}</p>
                                                <p class="text-muted-foreground">{{ t('External DNS query through the selected route; not a test of the proxy resolver itself.') }}</p>
                                            </div>
                                            <div v-if="probeResults[probeKey(proxy?.id ?? null)]?.host_network" class="space-y-1.5 border-t pt-2" data-test="proxy-host-network">
                                                <p class="font-medium">{{ t('Application host network') }}</p>
                                                <div class="flex flex-wrap items-center justify-between gap-1">
                                                    <span>{{ t('Local gateway') }}</span>
                                                    <Badge variant="outline">{{ t(probeResults[probeKey(proxy?.id ?? null)]!.host_network!.gateway.status) }}</Badge>
                                                </div>
                                                <p class="text-muted-foreground" dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.gateway.interface ?? '—' }} · {{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.gateway.received ?? '—' }}/{{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.gateway.sent ?? '—' }} · {{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.gateway.avg_rtt_ms ?? '—' }} ms</p>
                                                <div class="flex flex-wrap justify-between gap-1">
                                                    <span>{{ t('TCP retransmissions') }}</span>
                                                    <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.tcp_delta?.retransmitted_segments ?? '—' }} / {{ probeResults[probeKey(proxy?.id ?? null)]?.host_network?.tcp_delta?.out_segments ?? '—' }}</span>
                                                </div>
                                                <p class="text-muted-foreground">{{ t('Host-wide counter delta during this probe, not proxy-specific loss. Gateway ICMP may be blocked.') }}</p>
                                            </div>
                                            <div v-if="probeResults[probeKey(proxy?.id ?? null)]?.packets" class="space-y-2 border-t pt-2" data-test="proxy-packet-results">
                                                <div class="flex flex-wrap items-center justify-between gap-1">
                                                    <span class="font-medium">{{ t('MTProto packet probe') }} (DC 2)</span>
                                                    <Badge :variant="probeResults[probeKey(proxy?.id ?? null)]?.packets?.ok ? 'default' : 'destructive'" dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.successful }}/{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.attempts }}</Badge>
                                                </div>
                                                <div class="flex flex-wrap gap-x-3 gap-y-1">
                                                    <span>{{ t('Average RTT') }}: <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.avg_rtt_ms ?? '—' }} ms</span></span>
                                                    <span>{{ t('Bytes sent') }}: <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.sent_bytes }} B</span></span>
                                                    <span>{{ t('Bytes received') }}: <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.received_bytes }} B</span></span>
                                                </div>
                                                <div v-for="(sample, index) in probeResults[probeKey(proxy?.id ?? null)]?.packets?.samples" :key="index" class="flex flex-wrap items-center justify-between gap-1">
                                                    <span dir="ltr">#{{ index + 1 }} · {{ sample.tunnel_ms ?? '—' }} ms TCP</span>
                                                    <span :class="sample.ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'" dir="ltr">{{ sample.ok ? sample.rtt_ms + ' ms RTT' : sample.error }}</span>
                                                </div>
                                                <p class="text-muted-foreground">{{ t('Packet probe measures application round trips, not ICMP loss or upload bandwidth.') }}</p>
                                            </div>
                                            <p class="text-muted-foreground">Network reachability only; this does not authenticate a Telegram session.</p>
                                            <p v-if="probeResults[probeKey(proxy?.id ?? null)]?.history_id === null" class="text-destructive">{{ t('Probe result could not be saved to history.') }}</p>
                                        </div>
                                        <p v-if="probeErrors[probeKey(proxy?.id ?? null)]" class="text-destructive text-xs" role="alert">{{ probeErrors[probeKey(proxy?.id ?? null)] }}</p>
                                        <div class="space-y-2 border-t pt-2" data-test="proxy-history">
                                            <Button size="sm" variant="ghost" class="w-full justify-between" :aria-expanded="!!historyOpen[probeKey(proxy?.id ?? null)]" @click="toggleHistory(proxy?.id ?? null)">
                                                <span class="flex items-center gap-2"><History class="size-4" /> {{ t('Probe history') }}</span>
                                                <ChevronDown class="size-4 transition-transform" :class="{ 'rotate-180': historyOpen[probeKey(proxy?.id ?? null)] }" />
                                            </Button>
                                            <div v-if="historyOpen[probeKey(proxy?.id ?? null)]" class="space-y-2 text-xs">
                                                <div class="flex items-center justify-between gap-2">
                                                    <span class="text-muted-foreground">{{ t('Latest 100 probe snapshots per route') }}</span>
                                                    <Button size="icon-sm" variant="ghost" :disabled="historyLoading[probeKey(proxy?.id ?? null)]" :aria-label="t('Refresh probe history')" :title="t('Refresh probe history')" @click="loadHistory(proxy?.id ?? null)"><RefreshCw class="size-3.5" :class="{ 'animate-spin': historyLoading[probeKey(proxy?.id ?? null)] }" /></Button>
                                                </div>
                                                <p v-if="historyErrors[probeKey(proxy?.id ?? null)]" class="text-destructive">{{ historyErrors[probeKey(proxy?.id ?? null)] }}</p>
                                                <p v-else-if="!historyLoading[probeKey(proxy?.id ?? null)] && !historyPages[probeKey(proxy?.id ?? null)]?.items.length" class="text-muted-foreground">{{ t('No probe history yet.') }}</p>
                                                <div v-for="entry in historyPages[probeKey(proxy?.id ?? null)]?.items" :key="entry.id" class="rounded-md border">
                                                    <button type="button" class="flex w-full flex-wrap items-center justify-between gap-1 p-2 text-start hover:bg-accent" :aria-expanded="historySelected[probeKey(proxy?.id ?? null)] === entry.id" @click="historySelected[probeKey(proxy?.id ?? null)] = historySelected[probeKey(proxy?.id ?? null)] === entry.id ? undefined : entry.id">
                                                        <span><span class="font-medium" dir="ltr">{{ formatProbeTime(entry.observed_at) }}</span><span class="text-muted-foreground block" dir="ltr">{{ entry.source }} · {{ entry.route_type }} · {{ (entry.duration_ms / 1000).toFixed(1) }} s</span></span>
                                                        <span class="flex flex-wrap gap-1" dir="ltr">
                                                            <Badge variant="outline">HTTPS {{ reachableDestinations(entry.result) }}/{{ entry.result.destinations?.length ?? 0 }}</Badge>
                                                            <Badge variant="outline">MT {{ entry.result.packets?.successful ?? 0 }}/{{ entry.result.packets?.attempts ?? 0 }}</Badge>
                                                        </span>
                                                    </button>
                                                    <div v-if="historySelected[probeKey(proxy?.id ?? null)] === entry.id" class="space-y-1.5 border-t p-2">
                                                        <div v-if="entry.result.proxy_tcp" class="flex justify-between gap-1"><span>{{ t('Proxy TCP listener') }}</span><span dir="ltr">{{ entry.result.proxy_tcp.ok ? entry.result.proxy_tcp.latency_ms + ' ms' : t('Probe failed') }}</span></div>
                                                        <div class="flex justify-between gap-1"><span>MTProto TCP (DC 2)</span><span dir="ltr">{{ entry.result.mtproto.ok ? entry.result.mtproto.latency_ms + ' ms' : t('Probe failed') }}</span></div>
                                                        <div v-for="destination in entry.result.destinations" :key="destination.id" class="space-y-0.5">
                                                            <div class="flex justify-between gap-1"><span>{{ t(destination.label) }}</span><span :class="destination.ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'" dir="ltr">{{ destination.ok ? destination.latency_ms + ' ms · HTTP ' + destination.http_status : t('Probe failed') }}</span></div>
                                                            <p v-if="destination.error" class="text-destructive">{{ t(destination.error) }}</p>
                                                        </div>
                                                        <div v-if="entry.result.dns" class="space-y-0.5">
                                                            <div class="flex justify-between gap-1"><span>{{ t('DNS over HTTPS') }}</span><span dir="ltr">{{ entry.result.dns.latency_ms }} ms · {{ entry.result.dns.answer_count }} A</span></div>
                                                            <p v-if="entry.result.dns.error" class="text-destructive">{{ t(entry.result.dns.error) }}</p>
                                                        </div>
                                                        <div v-if="entry.result.host_network" class="space-y-0.5">
                                                            <div class="flex justify-between gap-1"><span>{{ t('Local gateway') }}</span><span>{{ t(entry.result.host_network.gateway.status) }} · <span dir="ltr">{{ entry.result.host_network.gateway.avg_rtt_ms ?? '—' }} ms</span></span></div>
                                                            <div class="flex justify-between gap-1"><span>{{ t('TCP retransmissions') }}</span><span dir="ltr">{{ entry.result.host_network.tcp_delta?.retransmitted_segments ?? '—' }} / {{ entry.result.host_network.tcp_delta?.out_segments ?? '—' }}</span></div>
                                                        </div>
                                                        <div v-if="entry.result.packets" class="border-t pt-1.5">
                                                            <p>{{ t('Average RTT') }}: <span dir="ltr">{{ entry.result.packets.avg_rtt_ms ?? '—' }} ms</span></p>
                                                            <div v-for="(sample, index) in entry.result.packets.samples" :key="index" class="flex justify-between gap-1" dir="ltr"><span>#{{ index + 1 }} · {{ sample.tunnel_ms ?? '—' }} ms TCP</span><span>{{ sample.ok ? sample.rtt_ms + ' ms RTT' : sample.error }}</span></div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <Button v-if="historyPages[probeKey(proxy?.id ?? null)]?.next_before" size="sm" variant="outline" class="w-full" :disabled="historyLoading[probeKey(proxy?.id ?? null)]" @click="loadHistory(proxy?.id ?? null, true)">{{ t('Load older probes') }}</Button>
                                            </div>
                                        </div>
                                        <div class="grid gap-1 border-t pt-2">
                                            <Button size="sm" variant="ghost" class="justify-start" :disabled="defaultForm.processing || isDefault(proxy?.id ?? null)" @click="setDefault(proxy?.id ?? null)">
                                                <Star class="size-4" /> {{ isDefault(proxy?.id ?? null) ? 'Current default' : 'Set as default' }}
                                            </Button>
                                            <Button size="sm" variant="ghost" class="justify-start" :disabled="probing !== null" @click="probe(proxy?.id ?? null)"><Activity class="size-4" /> {{ t('Ping and packet test') }}</Button>
                                            <template v-if="proxy">
                                                <Button size="sm" variant="ghost" class="justify-start" :disabled="probing === probeKey(proxy.id)" @click="close(); edit(proxy)"><Pencil class="size-4" /> Edit proxy</Button>
                                                <Button size="sm" variant="ghost" class="text-destructive justify-start" :disabled="probing === probeKey(proxy.id) || proxy.connections_count > 0 || default_proxy_id === proxy.id || (proxy.fallback_for_count ?? 0) > 0" @click="close(); deleteForm.clearErrors(); removal = proxy"><Trash2 class="size-4" /> Delete proxy</Button>
                                                <p v-if="proxy.connections_count > 0 || default_proxy_id === proxy.id || (proxy.fallback_for_count ?? 0) > 0" class="text-muted-foreground text-xs">Only unused, non-default profiles can be deleted.</p>
                                            </template>
                                        </div>
                                    </div>
                                </CardInfoPopover>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <Badge variant="outline">{{ proxy?.type === 'socks5' ? 'SOCKS5' : proxy?.type === 'http' ? 'HTTP CONNECT' : 'Direct' }}</Badge>
                            <Badge v-if="isDefault(proxy?.id ?? null)"><Star class="size-3" /> Default</Badge>
                            <span v-if="proxy?.fallback_proxy_id" class="text-muted-foreground text-xs">{{ t('Fallback proxy') }}: {{ proxies.find(item => item.id === proxy?.fallback_proxy_id)?.name ?? '—' }}</span>

                            <span v-if="proxy" class="text-muted-foreground flex items-center gap-1 text-xs" title="Assigned connections" :aria-label="proxy.connections_count + ' assigned connections'"><Link2 class="size-3" /> {{ proxy.connections_count }}</span>
                            <KeyRound v-if="proxy?.credentials_configured" class="text-muted-foreground size-3" aria-label="Authentication configured" />
                        </div>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs empty:hidden" aria-live="polite" data-test="proxy-probe-summary">
                            <span v-if="probing === probeKey(proxy?.id ?? null)" class="text-muted-foreground">Testing…</span>
                            <template v-else-if="probeResults[probeKey(proxy?.id ?? null)]">
                                <span v-for="check in (['mtproto', 'https'] as const)" :key="check" class="flex items-center gap-1" :class="probeResults[probeKey(proxy?.id ?? null)]?.[check].ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'" :title="check === 'mtproto' ? 'MTProto TCP (DC 2)' : 'Bot API HTTPS'">
                                    <component :is="probeResults[probeKey(proxy?.id ?? null)]?.[check].ok ? CheckCircle2 : XCircle" class="size-3.5" />
                                    {{ check === 'mtproto' ? 'MTProto' : 'HTTPS' }}
                                    {{ probeResults[probeKey(proxy?.id ?? null)]?.[check].ok ? probeResults[probeKey(proxy?.id ?? null)]?.[check].latency_ms + ' ms' : 'Failed' }}
                                </span>
                                <span v-if="probeResults[probeKey(proxy?.id ?? null)]?.destinations?.length" class="flex items-center gap-1" :class="reachableDestinations(probeResults[probeKey(proxy?.id ?? null)]) === probeResults[probeKey(proxy?.id ?? null)]?.destinations?.length ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'" data-test="proxy-destination-summary">
                                    <Globe class="size-3.5" />
                                    {{ t('HTTPS destinations') }} <span dir="ltr">{{ reachableDestinations(probeResults[probeKey(proxy?.id ?? null)]) }}/{{ probeResults[probeKey(proxy?.id ?? null)]?.destinations?.length }}</span>
                                </span>
                                <span v-if="probeResults[probeKey(proxy?.id ?? null)]?.packets" class="flex items-center gap-1" :class="probeResults[probeKey(proxy?.id ?? null)]?.packets?.ok ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive'" data-test="proxy-packet-summary">
                                    <Activity class="size-3.5" />
                                    {{ t('MTProto packet probe') }} <span dir="ltr">{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.successful }}/{{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.attempts }} · {{ probeResults[probeKey(proxy?.id ?? null)]?.packets?.avg_rtt_ms ?? '—' }} ms</span>
                                </span>
                            </template>
                            <span v-else-if="probeErrors[probeKey(proxy?.id ?? null)]" class="text-destructive flex items-center gap-1"><XCircle class="size-3.5" /> Probe failed</span>
                        </div>
                    </div>
                </div>
            </CardContent>
        </Card>
        <Dialog v-model:open="open">
            <DialogContent>
                <DialogHeader><DialogTitle>{{ selected ? 'Edit proxy' : 'Add proxy' }}</DialogTitle><DialogDescription>Credentials are encrypted and never displayed after saving.</DialogDescription></DialogHeader>
                <form class="space-y-3" @submit.prevent="save">
                    <div class="grid gap-2"><Label for="proxy-name">Name</Label><Input id="proxy-name" v-model="form.name" required maxlength="100" /><InputError :message="form.errors.name" /></div>
                    <div class="grid gap-2"><Label for="proxy-type">Type</Label><select id="proxy-type" v-model="form.type" class="border-input bg-background h-10 rounded-md border px-3 text-sm"><option value="socks5">SOCKS5</option><option value="http">HTTP CONNECT</option></select><InputError :message="form.errors.type" /></div>
                    <div class="grid gap-2 sm:grid-cols-[1fr_7rem]">
                        <div class="grid gap-2"><Label for="proxy-host">Host</Label><Input id="proxy-host" v-model="form.host" required /><InputError :message="form.errors.host" /></div>
                        <div class="grid gap-2"><Label for="proxy-port">Port</Label><Input id="proxy-port" v-model.number="form.port" type="number" min="1" max="65535" required /><InputError :message="form.errors.port" /></div>
                    </div>
                    <div class="grid gap-2">
                        <Label for="proxy-fallback">{{ t('Bot transfer fallback proxy') }}</Label>
                        <select id="proxy-fallback" v-model="form.fallback_proxy_id" class="border-input bg-background h-10 rounded-md border px-3 text-sm">
                            <option :value="null">{{ t('No automatic fallback') }}</option>
                            <option v-for="candidate in proxies.filter(item => item.id !== selected?.id)" :key="candidate.id" :value="candidate.id">{{ candidate.name }}</option>
                        </select>
                        <InputError :message="form.errors.fallback_proxy_id" />
                        <p class="text-muted-foreground text-xs">{{ t('Adaptive Bot file transfers only. MTProto requires a controlled session handoff. No direct fallback.') }}</p>
                    </div>
                    <label v-if="selected?.credentials_configured" class="flex items-center gap-2 text-sm"><input v-model="form.clear_credentials" type="checkbox" /> Remove saved credentials</label>
                    <template v-if="!form.clear_credentials">
                        <div class="grid gap-2"><Label for="proxy-username">Username</Label><Input id="proxy-username" v-model="form.username" autocomplete="off" :placeholder="selected?.credentials_configured ? 'Leave both blank to keep saved credentials' : 'Optional'" /><InputError :message="form.errors.username" /></div>
                        <div class="grid gap-2"><Label for="proxy-password">Password</Label><Input id="proxy-password" v-model="form.password" type="password" autocomplete="new-password" /><InputError :message="form.errors.password" /></div>
                    </template>
                    <div class="flex justify-end gap-2"><Button type="button" variant="outline" @click="open = false">Cancel</Button><Button type="submit" :disabled="form.processing">Save</Button></div>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog :open="removal !== null" @update:open="value => { if (!value) removal = null; }">
            <DialogContent>
                <DialogHeader><DialogTitle>Delete {{ removal?.name }}?</DialogTitle><DialogDescription>Only unused proxy profiles can be deleted.</DialogDescription></DialogHeader>
                <InputError :message="deleteForm.errors.proxy" />
                <div class="flex justify-end gap-2"><Button variant="outline" @click="removal = null">Cancel</Button><Button variant="destructive" :disabled="deleteForm.processing" @click="remove">Delete</Button></div>
            </DialogContent>
        </Dialog>
    </div>
</template>

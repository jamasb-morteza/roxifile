<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Activity, Bot, Copy, FileText, Globe, Link2, Pencil, Play, Plus, Power, RefreshCw, Share2, ShieldCheck, Terminal, Trash2, UserRound } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import CardInfoPopover from '@/components/CardInfoPopover.vue';
import TransferMonitor, { type TransferMonitorSnapshot } from '@/components/TransferMonitor.vue';
import TransferMetricsHistory from '@/components/TransferMetricsHistory.vue';
import WorkerResourcePolicy from '@/components/WorkerResourcePolicy.vue';
import RoxiSystemConnection from '@/components/RoxiSystemConnection.vue';
import InputError from '@/components/InputError.vue';
import * as routes from '@/routes/settings/connections';
import { connections as telegramConnections, workerStatus } from '@/routes/telegram';
import { start as startWorkerRoute } from '@/routes/telegram/worker';

type Connection = { id: number; name: string; method: string; status: string; owner: { id: number; name: string; email: string }; owner_deleting: boolean; files_count: number; personal_login_step: string | null; can_verify: boolean; telegram_proxy_id: number | null; proxy_bypass: boolean; proxy_name: string | null; can_select_proxy: boolean };
const props = defineProps<{ roxi_username: string; roxi_login_step: 'awaiting_phone' | 'awaiting_code' | 'awaiting_password' | 'connected'; roxi_login_open: boolean; roxi_signed_in: boolean; roxi_sharing_enabled: boolean; proxies: { id: number; name: string; type: string }[]; default_proxy_id: number | null; default_proxy_is_direct: boolean; connections: { data: Connection[]; prev_page_url: string | null; next_page_url: string | null; current_page: number; last_page: number; total: number }; user_filter: number | null }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Connections', href: routes.index() }] } });
const selected = ref<Connection | null>(null);
const removal = ref<Connection | null>(null);
const proxyChoice = ref<number | 'none' | null>(null);
const renameForm = useHttp({ name: '', telegram_proxy_id: null as number | null, proxy_bypass: false });
const statusForm = useHttp({ enabled: true });
const actionForm = useHttp<Record<string, never>>({});
const error = ref('');

const sharingForm = useHttp({ enabled: props.roxi_sharing_enabled });
const startForm = useHttp<Record<string, never>, { outcome: string }>();

function setRoxiSharing(enabled: boolean): void {
    sharingForm.enabled = enabled;
    sharingForm.put(routes.roxiSharing.url(), {
        onSuccess: () => {
            router.reload({ only: ['roxi_sharing_enabled'] });
            toast.success(enabled ? 'Shared Roxi connections enabled.' : 'New shared Roxi connections disabled.');
        },
        onHttpException: fail,
    });
}

function startWorker(): void {
    startForm.post(startWorkerRoute.url(), {
        onSuccess: () => { toast.success('Worker start requested. Check the heartbeat for readiness.'); void refreshWorkerHealth(); },
        onHttpException: fail,
    });
}


type WorkerHealth = {
    running: boolean;
    transfer_monitor?: TransferMonitorSnapshot | null;
    login_in_progress?: boolean;
    runtime_locked?: boolean;
    roxi_connected?: boolean;
    session_loaded?: boolean;
    pid?: number | null;
    last_heartbeat_at?: string | null;
    last_error?: string | null;
};

const workerCommand = 'php artisan telegram:worker';

async function copyWorkerCommand(): Promise<void> {
    try {
        await navigator.clipboard.writeText(workerCommand);
        toast.success('Worker command copied.');
    } catch {
        toast.error('Could not copy the command. Select and copy it manually.');
    }
}

const health = ref<WorkerHealth | null>(null);
const healthLoading = ref(false);
const healthError = ref(false);
let healthTimer: ReturnType<typeof setInterval> | undefined;
let healthRequest: AbortController | undefined;

const workerState = computed(() => {
    if (healthError.value) return 'Status unavailable';
    if (health.value === null) return 'Checking…';
    if (health.value.login_in_progress) return 'Roxi sign-in in progress';
    if (!health.value.running && health.value.runtime_locked) return 'Runtime locked — no heartbeat';
    if (!health.value.running) return 'Offline';
    if (!health.value.session_loaded) return 'Running — MTProto not ready';
    if (!health.value.roxi_connected) return 'Running — Telegram disconnected';
    return 'Online';
});

async function refreshWorkerHealth(): Promise<void> {
    if (healthLoading.value) return;
    healthLoading.value = true;
    const controller = new AbortController();
    healthRequest = controller;
    const timeout = setTimeout(() => controller.abort(), 10_000);
    try {
        const response = await fetch(workerStatus.url(), {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            signal: controller.signal,
        });
        if (!response.ok) throw new Error('Worker status unavailable');
        const status = await response.json() as WorkerHealth;
        if (typeof status.running !== 'boolean') throw new Error('Invalid worker status');
        health.value = status;
        healthError.value = false;
    } catch {
        health.value = null;
        healthError.value = true;
    } finally {
        clearTimeout(timeout);
        healthLoading.value = false;
        healthRequest = undefined;
    }
}

onMounted(() => {
    void refreshWorkerHealth();
    healthTimer = setInterval(() => void refreshWorkerHealth(), 10_000);
});
onUnmounted(() => {
    clearInterval(healthTimer);
    healthRequest?.abort();
});

function proxyLabel(connection: Connection): string {
    if (connection.proxy_bypass) return 'No Proxy (direct)';
    return connection.proxy_name ?? (props.proxies.find(p => p.id === props.default_proxy_id)?.name ?? (props.default_proxy_is_direct ? 'Worker default (No Proxy)' : 'Worker default'));
}

function formatHeartbeat(value: string): string {
    return new Date(value).toLocaleString();
}
function reload(): void { router.reload({ only: ['connections', 'proxies', 'default_proxy_id', 'default_proxy_is_direct'] }); }
function fail(response: { data: unknown }): false {
    error.value = (response.data as { message?: string } | null)?.message ?? 'Connection request failed.';
    toast.error(error.value);
    return false;
}
function edit(connection: Connection): void { selected.value = connection; renameForm.name = connection.name; proxyChoice.value = connection.proxy_bypass ? 'none' : connection.telegram_proxy_id; renameForm.clearErrors(); error.value = ''; }
function rename(): void {
    if (!selected.value) return;
    renameForm.telegram_proxy_id = typeof proxyChoice.value === 'number' ? proxyChoice.value : null;
    renameForm.proxy_bypass = proxyChoice.value === 'none';
    renameForm.transform(data => selected.value?.can_select_proxy ? data : { name: data.name });
    renameForm.patch(routes.update(selected.value.id).url, { onSuccess: () => { selected.value = null; reload(); }, onHttpException: fail });
}
function toggle(connection: Connection): void {
    statusForm.enabled = connection.status === 'disabled';
    statusForm.patch(routes.update(connection.id).url, { onSuccess: reload, onHttpException: fail });
}
function verify(connection: Connection): void {
    actionForm.post(routes.verify(connection.id).url, { onSuccess: () => { toast.success('Verification requested.'); reload(); }, onHttpException: fail });
}
function remove(): void {
    if (!removal.value) return;
    actionForm.delete(routes.destroy(removal.value.id).url, { onSuccess: () => { removal.value = null; reload(); }, onHttpException: fail });
}
</script>

<template>
    <div class="space-y-4">
        <Head title="Connection management" />
        <div class="grid min-w-0 items-start gap-3 @min-[60rem]/settings:grid-cols-2" data-test="worker-settings-grid">
            <Card class="gap-2 py-3" data-test="madeline-worker-status">
                <CardHeader class="px-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <CardTitle class="flex min-w-0 items-center gap-2 text-sm">
                            <Activity class="size-4 shrink-0" />
                            MadelineProto Worker
                        </CardTitle>
                        <div class="flex shrink-0 items-center gap-1">
                            <Button size="icon-sm" :disabled="!props.roxi_signed_in || health === null || health.running || health.runtime_locked || health.login_in_progress || startForm.processing" @click="startWorker" data-test="admin-worker-start" aria-label="Start worker" title="Start worker">
                                <Play class="size-4" />
                            </Button>
                            <Button size="icon-sm" variant="ghost" :disabled="healthLoading" @click="refreshWorkerHealth" aria-label="Refresh worker status" title="Refresh worker status">
                                <RefreshCw class="size-4" :class="{ 'animate-spin': healthLoading }" />
                            </Button>
                            <CardInfoPopover title="Worker details">
                                <div class="space-y-3">
                                    <p class="text-muted-foreground text-xs">Live health, checked every 10 seconds.</p>
                                    <dl v-if="health" class="grid grid-cols-2 gap-3 text-sm">
                                        <div>
                                            <dt class="text-muted-foreground text-xs">Worker heartbeat</dt>
                                            <dd>{{ health.running ? 'Active' : 'Missing or expired' }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-muted-foreground text-xs">MTProto session</dt>
                                            <dd>{{ health.running && health.session_loaded ? 'Loaded' : 'Not loaded' }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-muted-foreground text-xs">Roxi connection</dt>
                                            <dd>{{ health.running && health.roxi_connected ? 'Connected' : 'Disconnected' }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-muted-foreground text-xs">Last heartbeat</dt>
                                            <dd>{{ health.last_heartbeat_at ? formatHeartbeat(health.last_heartbeat_at) : '—' }}</dd>
                                        </div>
                                        <div v-if="health.running && health.pid">
                                            <dt class="text-muted-foreground text-xs">Process ID</dt>
                                            <dd>{{ health.pid }}</dd>
                                        </div>
                                    </dl>
                                    <p v-if="health?.login_in_progress" class="text-muted-foreground text-xs">Complete or cancel the Roxi sign-in. The session is locked until then (up to 15 minutes).</p>
                                    <p v-else-if="health?.runtime_locked && !health.running" class="text-muted-foreground text-xs">Runtime lock held without a fresh heartbeat. Check the worker; do not force-release the lock.</p>
                                    <p v-else-if="health && !health.running" class="text-muted-foreground text-xs">No fresh heartbeat. The worker may be stopped or unresponsive.</p>
                                    <p v-if="healthError" class="text-muted-foreground text-xs">Unable to check the worker. Retrying automatically.</p>
                                    <p v-if="!props.roxi_signed_in" class="text-muted-foreground text-xs">Sign in to Roxi before starting the worker.</p>
                                    <p v-if="health?.last_error" class="text-destructive break-all text-xs">{{ health.last_error }}</p>
                                    <div class="bg-muted/40 space-y-2 rounded-lg border p-3" data-test="worker-cli-hint">
                                        <div class="flex items-center gap-2 text-xs font-medium"><Terminal class="size-4" /> Run from CLI</div>
                                        <div class="bg-background flex items-center gap-1 rounded-md border p-2">
                                            <code class="min-w-0 flex-1 select-all break-all text-xs" dir="ltr">{{ workerCommand }}</code>
                                            <Button size="icon-sm" variant="ghost" @click="copyWorkerCommand" data-test="copy-worker-command" aria-label="Copy worker command" title="Copy worker command"><Copy class="size-4" /></Button>
                                        </div>
                                        <p class="text-muted-foreground text-xs">Run from the project root. Run only one worker instance; use systemd or Supervisor instead if managed by a service.</p>
                                    </div>
                                </div>
                            </CardInfoPopover>
                        </div>
                    </div>
                </CardHeader>
                <CardContent class="px-4">
                    <div class="flex flex-wrap items-center gap-2 text-sm" role="status">
                        <span class="size-2 rounded-full" :class="healthError || health === null ? 'bg-muted-foreground' : health.login_in_progress || (!health.running && health.runtime_locked) ? 'bg-amber-500' : !health.running ? 'bg-red-500' : health.session_loaded && health.roxi_connected ? 'bg-emerald-500' : 'bg-amber-500'" />
                        <span class="font-medium">{{ workerState }}</span>
                        <Badge v-if="health?.last_error" variant="destructive">Error</Badge>
                    </div>
                </CardContent>
            </Card>
            <RoxiSystemConnection
                :roxi_username="props.roxi_username"
                :roxi_login_step="props.roxi_login_step"
                :roxi_login_open="props.roxi_login_open"
                :roxi_signed_in="props.roxi_signed_in"
                :worker-running="health?.running"
                from-connections
                compact
                @connected="router.reload({ only: ['roxi_signed_in', 'roxi_login_step'] })"
            >
                <template #summary>
                    <Badge variant="outline" data-test="roxi-sharing"><Share2 class="size-3" /> {{ roxi_sharing_enabled ? 'Shared' : 'Sharing off' }}</Badge>
                </template>
                <template #details>
                    <div class="space-y-2 border-t pt-3">
                        <p class="text-muted-foreground text-xs">Sharing lets other users create new Roxi connections. Existing connections retain access to files.</p>
                        <Button size="sm" variant="outline" class="w-full" :disabled="sharingForm.processing" @click="setRoxiSharing(!roxi_sharing_enabled)"><Share2 class="size-4" /> {{ roxi_sharing_enabled ? 'Disable sharing' : 'Enable sharing' }}</Button>
                    </div>
                </template>
            </RoxiSystemConnection>
        </div>
        <WorkerResourcePolicy />
        <TransferMonitor :snapshot="health?.transfer_monitor ?? null" :running="health?.running ?? false" :unavailable="healthError" />
        <TransferMetricsHistory />
        <Card class="gap-3 py-3">
            <CardHeader class="px-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <CardTitle class="flex items-center gap-2 text-sm"><Link2 class="size-4" /> Connections</CardTitle>
                        <Badge variant="secondary">{{ connections.total }}</Badge>
                    </div>
                    <div class="flex items-center gap-1">
                        <Button size="sm" as-child>
                            <Link :href="telegramConnections({ query: { add: 1 } })" data-test="admin-add-connection-button"><Plus class="size-4" /> Add Connection</Link>
                        </Button>
                        <Button variant="ghost" size="icon-sm" @click="reload" aria-label="Refresh connections" title="Refresh connections"><RefreshCw class="size-4" /></Button>
                        <CardInfoPopover title="Connection management">
                            <p class="text-muted-foreground text-xs">Manage storage connections across users without accessing their files or credentials. New connections are created for your own account.</p>
                        </CardInfoPopover>
                    </div>
                </div>
                <Link v-if="user_filter" :href="routes.index().url" class="text-xs underline">Show all users' connections</Link>
            </CardHeader>
            <CardContent class="space-y-3 px-4">
                <p v-if="connections.data.length === 0" class="text-muted-foreground text-sm">No connections found.</p>
                <div v-if="connections.data.length" class="grid min-w-0 items-start gap-2 @min-[60rem]/settings:grid-cols-2 @min-[90rem]/settings:grid-cols-3">
                    <div v-for="connection in connections.data" :key="connection.id" class="min-w-0 space-y-1.5 rounded-lg border p-3">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2">
                                <component :is="connection.method === 'bot' ? Bot : connection.method === 'personal' ? UserRound : Link2" class="text-muted-foreground size-4 shrink-0" />
                                <span class="truncate text-sm font-medium" :title="connection.name">{{ connection.name }}</span>
                            </div>
                            <CardInfoPopover :title="connection.name" v-slot="{ close }">
                                <div class="space-y-3">
                                    <dl class="space-y-2 text-sm">
                                        <div class="flex items-start gap-2"><UserRound class="text-muted-foreground mt-0.5 size-4 shrink-0" /><div class="min-w-0"><p>{{ connection.owner.name }}</p><p class="text-muted-foreground break-all text-xs">{{ connection.owner.email }}</p></div></div>
                                        <div class="flex items-center gap-2"><FileText class="text-muted-foreground size-4 shrink-0" /> {{ connection.files_count }} files</div>
                                        <div class="flex items-start gap-2"><Globe class="text-muted-foreground mt-0.5 size-4 shrink-0" /><span class="break-all">{{ proxyLabel(connection) }}{{ connection.can_select_proxy ? '' : ' (shared Roxi session)' }}</span></div>
                                    </dl>
                                    <div v-if="!connection.owner_deleting" class="grid gap-1 border-t pt-2">
                                        <Button size="sm" variant="ghost" class="justify-start" @click="close(); edit(connection)"><Pencil class="size-4" /> Edit connection</Button>
                                        <Button v-if="connection.method !== 'personal' || connection.personal_login_step === 'connected'" size="sm" variant="ghost" class="justify-start" :disabled="statusForm.processing" @click="toggle(connection)"><Power class="size-4" /> {{ connection.status === 'disabled' ? 'Enable' : 'Disable' }}</Button>
                                        <Button v-if="connection.can_verify" size="sm" variant="ghost" class="justify-start" :disabled="actionForm.processing" @click="verify(connection)"><ShieldCheck class="size-4" /> Verify connection</Button>
                                        <Button v-if="connection.files_count === 0" size="sm" variant="ghost" class="text-destructive justify-start" @click="close(); error = ''; removal = connection"><Trash2 class="size-4" /> Delete connection</Button>
                                    </div>
                                    <p v-if="connection.files_count > 0" class="text-muted-foreground text-xs">Connections with file records cannot be deleted here.</p>
                                    <p v-if="connection.owner_deleting" class="text-muted-foreground text-xs">Account deletion in progress.</p>
                                </div>
                            </CardInfoPopover>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <Badge variant="outline">{{ connection.method }}</Badge>
                            <Badge :variant="connection.status === 'connected' ? 'default' : 'secondary'">{{ connection.status }}</Badge>
                            <span class="text-muted-foreground flex items-center gap-1 text-xs" :title="connection.owner.name"><UserRound class="size-3" /> <span class="max-w-32 truncate">{{ connection.owner.name }}</span></span>
                            <span class="text-muted-foreground flex items-center gap-1 text-xs" title="Files"><FileText class="size-3" /> {{ connection.files_count }}</span>
                        </div>
                    </div>
                </div>
                <div v-if="connections.last_page > 1" class="flex items-center justify-between gap-2 text-xs">
                    <Button v-if="connections.prev_page_url" variant="outline" size="sm" as-child><Link :href="connections.prev_page_url">Previous</Link></Button>
                    <span class="text-muted-foreground">{{ connections.current_page }} / {{ connections.last_page }} · {{ connections.total }} connections</span>
                    <Button v-if="connections.next_page_url" variant="outline" size="sm" as-child><Link :href="connections.next_page_url">Next</Link></Button>
                </div>
            </CardContent>
        </Card>
        <Dialog :open="selected !== null" @update:open="(value) => { if (!value) selected = null; }">
            <DialogContent>
                <DialogHeader><DialogTitle>Edit connection</DialogTitle><DialogDescription>Change the display name or assigned proxy.</DialogDescription></DialogHeader>
                <form class="space-y-4" @submit.prevent="rename">
                    <div class="grid gap-2"><Label for="connection-name">Name</Label><Input id="connection-name" v-model="renameForm.name" maxlength="64" required /><InputError :message="renameForm.errors.name" /></div>
                    <div v-if="selected?.can_select_proxy" class="grid gap-2">
                        <Label for="connection-proxy">Proxy</Label>
                        <select id="connection-proxy" v-model="proxyChoice" class="border-input bg-background h-10 rounded-md border px-3 text-sm">
                            <option :value="null">Worker default</option>
                            <option value="none">No Proxy (direct)</option>
                            <option v-for="proxy in proxies" :key="proxy.id" :value="proxy.id">{{ proxy.name }} ({{ proxy.type }})</option>
                        </select>
                        <InputError :message="renameForm.errors.telegram_proxy_id ?? renameForm.errors.proxy_bypass" />
                        <p v-if="selected.method === 'personal'" class="text-muted-foreground text-xs">Restart the worker after changing a running personal session's proxy.</p>
                    </div>
                    <p v-else class="text-muted-foreground text-xs">Shared Roxi connections use the worker default proxy.</p>
                    <p v-if="error" class="text-destructive text-sm">{{ error }}</p>
                    <div class="flex justify-end gap-2"><Button type="button" variant="outline" @click="selected = null">Cancel</Button><Button type="submit" :disabled="renameForm.processing">Save</Button></div>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog :open="removal !== null" @update:open="(value) => { if (!value) removal = null; }">
            <DialogContent>
                <DialogHeader><DialogTitle>Delete {{ removal?.name }}?</DialogTitle><DialogDescription>Remove the connection. Connections with files or active transfers cannot be removed.</DialogDescription></DialogHeader>
                <p v-if="error" class="text-destructive text-sm">{{ error }}</p>
                <div class="flex justify-end gap-2"><Button variant="outline" @click="removal = null">Cancel</Button><Button variant="destructive" :disabled="actionForm.processing" @click="remove">Delete</Button></div>
            </DialogContent>
        </Dialog>
    </div>
</template>

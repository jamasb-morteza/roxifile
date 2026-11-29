<script setup lang="ts">
import { Head, Link, router, useHttp } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Plus } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import InputError from '@/components/InputError.vue';
import * as routes from '@/routes/settings/connections';
import { connections as telegramConnections } from '@/routes/telegram';

type Connection = { id: number; name: string; method: string; status: string; owner: { id: number; name: string; email: string }; owner_deleting: boolean; files_count: number; personal_login_step: string | null; can_verify: boolean; telegram_proxy_id: number | null; proxy_bypass: boolean; proxy_name: string | null; can_select_proxy: boolean };
defineProps<{ proxies: { id: number; name: string; type: string }[]; default_proxy_id: number | null; default_proxy_is_direct: boolean; connections: { data: Connection[]; prev_page_url: string | null; next_page_url: string | null; current_page: number; last_page: number; total: number }; user_filter: number | null }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Connections', href: routes.index() }] } });
const selected = ref<Connection | null>(null);
const removal = ref<Connection | null>(null);
const proxyChoice = ref<number | 'none' | null>(null);
const renameForm = useHttp({ name: '', telegram_proxy_id: null as number | null, proxy_bypass: false });
const statusForm = useHttp({ enabled: true });
const actionForm = useHttp<Record<string, never>>({});
const error = ref('');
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
    <div class="space-y-6">
        <Head title="Connection management" />
        <Card>
            <CardHeader>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-1">
                        <CardTitle>Connections</CardTitle>
                        <CardDescription>Manage storage connections across users without accessing their files or credentials.</CardDescription>
                    </div>
                    <Button size="sm" as-child>
                        <Link :href="telegramConnections({ query: { add: 1 } })" data-test="admin-add-connection-button">
                            <Plus class="size-4" />
                            Add Connection
                        </Link>
                    </Button>
                </div>
                <p class="text-muted-foreground text-xs">New connections are created for your own account.</p>
                <Link v-if="user_filter" :href="routes.index().url" class="text-sm underline">Show all users' connections</Link>
            </CardHeader>
            <CardContent class="space-y-3">
                <p v-if="connections.data.length === 0" class="text-muted-foreground text-sm">No connections found.</p>
                <div v-for="connection in connections.data" :key="connection.id" class="space-y-3 rounded-lg border p-3">
                    <div class="flex flex-wrap items-center gap-2"><span class="font-medium">{{ connection.name }}</span><Badge variant="outline">{{ connection.method }}</Badge><Badge variant="secondary">{{ connection.status }}</Badge></div>
                    <p class="text-muted-foreground text-sm break-all">{{ connection.owner.name }} · {{ connection.owner.email }} · {{ connection.files_count }} files</p>
                    <p class="text-muted-foreground text-xs">Proxy: {{ connection.proxy_bypass ? 'No Proxy (direct)' : (connection.proxy_name ?? (proxies.find(p => p.id === default_proxy_id)?.name ?? (default_proxy_is_direct ? 'Worker default (No Proxy)' : 'Worker default'))) }}{{ connection.can_select_proxy ? '' : ' (shared Roxi session)' }}</p>
                    <div v-if="!connection.owner_deleting" class="flex flex-wrap gap-2">
                        <Button size="sm" variant="outline" @click="edit(connection)">Edit</Button>
                        <Button v-if="connection.method !== 'personal' || connection.personal_login_step === 'connected'" size="sm" variant="outline" :disabled="statusForm.processing" @click="toggle(connection)">{{ connection.status === 'disabled' ? 'Enable' : 'Disable' }}</Button>
                        <Button v-if="connection.can_verify" size="sm" variant="outline" :disabled="actionForm.processing" @click="verify(connection)">Verify</Button>
                        <Button v-if="connection.files_count === 0" size="sm" variant="destructive" @click="error = ''; removal = connection">Delete</Button>
                    </div>
                    <p v-if="connection.files_count > 0" class="text-muted-foreground text-xs">Connections with file records cannot be deleted here.</p>
                </div>
                <div class="flex items-center justify-between gap-2 pt-2 text-sm">
                    <Button v-if="connections.prev_page_url" variant="outline" size="sm" as-child><Link :href="connections.prev_page_url">Previous</Link></Button>
                    <span class="text-muted-foreground">{{ connections.current_page }} / {{ connections.last_page }} · {{ connections.total }} connections</span>
                    <Button v-if="connections.next_page_url" variant="outline" size="sm" as-child><Link :href="connections.next_page_url">Next</Link></Button>
                </div>
                <Button variant="outline" size="sm" @click="reload">Refresh</Button>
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

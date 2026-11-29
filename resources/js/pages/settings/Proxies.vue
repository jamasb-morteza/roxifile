<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import InputError from '@/components/InputError.vue';
import * as routes from '@/routes/settings/proxies';

type ProxyProfile = { id: number; name: string; type: 'socks5' | 'http'; host: string; port: number; credentials_configured: boolean; connections_count: number };
const props = defineProps<{ proxies: ProxyProfile[]; default_proxy_id: number | null; legacy_default_configured: boolean }>();
defineOptions({ layout: { breadcrumbs: [{ title: 'Proxies', href: routes.index() }] } });

const open = ref(false);
const selected = ref<ProxyProfile | null>(null);
const removal = ref<ProxyProfile | null>(null);
const form = useForm({ name: '', type: 'socks5' as ProxyProfile['type'], host: '', port: 1080, username: '', password: '', clear_credentials: false });
const defaultForm = useForm({ telegram_proxy_id: props.default_proxy_id });
const deleteForm = useForm({ proxy: '' });

function edit(proxy: ProxyProfile | null = null): void {
    form.reset();
    form.clearErrors();
    selected.value = proxy;
    if (proxy) {
        form.name = proxy.name;
        form.type = proxy.type;
        form.host = proxy.host;
        form.port = proxy.port;
    }
    open.value = true;
}
function save(): void {
    const options = { preserveScroll: true, onSuccess: () => { form.reset(); open.value = false; toast.success('Proxy saved. Restart the worker for MTProto changes.'); } };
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
    <div class="space-y-6">
        <Head title="Worker proxies" />
        <Card>
            <CardHeader>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div><CardTitle>Proxy profiles</CardTitle><CardDescription>Choose the worker default directly from the list. Connections with an explicit proxy keep their own setting. Restart the worker after changing the default for MTProto sessions.</CardDescription></div>
                    <Button @click="edit()">Add proxy</Button>
                </div>
            </CardHeader>
            <CardContent class="space-y-3">
                <p v-if="legacy_default_configured" class="text-muted-foreground text-sm">A legacy worker proxy is currently the default. Choose an option below to replace it.</p>
                <InputError :message="defaultForm.errors.telegram_proxy_id" />
                <div class="space-y-2 rounded-lg border p-3" data-testid="no-proxy-profile">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">No Proxy</span>
                        <Badge variant="outline">Direct</Badge>
                        <Badge v-if="default_proxy_id === null && !legacy_default_configured">Default</Badge>
                    </div>
                    <p class="text-muted-foreground text-sm">Connect directly to Telegram without a proxy.</p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="defaultForm.processing || (default_proxy_id === null && !legacy_default_configured)"
                            @click="setDefault(null)"
                        >{{ default_proxy_id === null && !legacy_default_configured ? 'Current default' : 'Set as default' }}</Button>
                    </div>
                </div>
                <div v-for="proxy in proxies" :key="proxy.id" class="space-y-2 rounded-lg border p-3">
                    <div class="flex flex-wrap items-center gap-2"><span class="font-medium">{{ proxy.name }}</span><Badge variant="outline">{{ proxy.type }}</Badge><Badge v-if="default_proxy_id === proxy.id">Default</Badge></div>
                    <p class="text-muted-foreground break-all text-sm">{{ proxy.host }}:{{ proxy.port }} · {{ proxy.connections_count }} assigned connections</p>
                    <p class="text-muted-foreground text-xs">{{ proxy.credentials_configured ? 'Authentication configured' : 'No authentication' }}</p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="defaultForm.processing || default_proxy_id === proxy.id"
                            @click="setDefault(proxy.id)"
                        >{{ default_proxy_id === proxy.id ? 'Current default' : 'Set as default' }}</Button>
                        <Button size="sm" variant="outline" @click="edit(proxy)">Edit</Button>
                        <Button size="sm" variant="destructive" :disabled="proxy.connections_count > 0 || default_proxy_id === proxy.id" @click="deleteForm.clearErrors(); removal = proxy">Delete</Button>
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

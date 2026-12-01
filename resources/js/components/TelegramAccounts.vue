<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { Pencil } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { computed, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    start,
    loginStatus,
    loginCode,
    loginPassword,
    reconnect,
} from '@/routes/telegram/personal';
import { connections } from '@/routes/telegram';
import { update as updateConnection } from '@/routes/telegram/connections';

type Account = {
    id: number;
    name: string;
    description: string | null;
    status: string;
    step: string | null;
};
type LoginState = {
    step: string | null;
    status: string;
    error: string | null;
    qr: string | null;
};

const props = defineProps<{
    accounts: Account[];
    canSelectProxy: boolean;
    personalAccountLimit: number | null;
    personalAccountCount: number;
    connectionLimit: number | null;
    connectionCount: number;
    proxyOptions: { id: number; name: string; type: string }[];
}>();
const quotaReached = computed(
    () =>
        props.connectionLimit !== null &&
        props.connectionCount >= props.connectionLimit,
);
const personalQuotaReached = computed(
    () =>
        props.personalAccountLimit !== null &&
        props.personalAccountCount >= props.personalAccountLimit,
);

const { t } = useLocalization();
const editOpen = ref(false);
const editingId = ref<number | null>(null);
const editForm = useHttp({ name: '', description: '' });
const editError = ref('');

function editAccount(account: Account): void {
    editingId.value = account.id;
    editForm.clearErrors();
    editError.value = '';
    editForm.name = account.name;
    editForm.description = account.description ?? '';
    editOpen.value = true;
}

function saveAccount(): void {
    if (editingId.value === null || editForm.processing) return;
    editError.value = '';
    editForm.patch(updateConnection({ connection: editingId.value }).url, {
        onSuccess: () => {
            editOpen.value = false;
            router.reload({
                only: ['personal_accounts', 'connections', 'storageChats'],
            });
        },
        onHttpException: (response) => {
            editError.value =
                (response.data as { message?: string } | null)?.message ??
                'Could not update connection.';
            return false;
        },
    });
}

const open = ref(false);
const name = ref('');
const description = ref('');
const method = ref<'qr' | 'code'>('qr');
const proxyId = ref<number | 'none' | null>(null);
const phone = ref('');
const code = ref('');
const password = ref('');
const connectionId = ref<number | null>(null);
const step = ref<string | null>(null);
const qr = ref<string | null>(null);
const error = ref('');
const busy = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let flow = 0;

function stopPolling(): void {
    clearTimeout(timer);
    timer = undefined;
}

function reset(): void {
    flow++;
    stopPolling();
    name.value = '';
    description.value = '';
    method.value = 'qr';
    proxyId.value = null;
    phone.value = '';
    code.value = '';
    password.value = '';
    connectionId.value = null;
    step.value = null;
    qr.value = null;
    error.value = '';
    busy.value = false;
}

function addAccount(): void {
    if (quotaReached.value || personalQuotaReached.value) return;
    reset();
    open.value = true;
}

function resume(account: Account): void {
    reset();
    connectionId.value = account.id;
    step.value = account.step;
    open.value = true;
    void poll();
}

async function post<T>(
    url: string,
    data: Record<string, string> = {},
): Promise<T> {
    const csrf = decodeURIComponent(
        document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': csrf,
        },
        body: JSON.stringify(data),
        cache: 'no-store',
    });
    const body = await response.json();
    if (!response.ok) {
        throw new Error(body.message ?? 'Telegram sign-in request failed.');
    }
    return body as T;
}

async function poll(): Promise<void> {
    const id = connectionId.value;
    const currentFlow = flow;
    if (id === null || !open.value) return;
    try {
        const result = await post<LoginState>(loginStatus(id).url);
        if (currentFlow !== flow || !open.value) return;
        step.value = result.step;
        qr.value = result.qr;
        error.value = result.error ?? '';
        if (
            [
                'connected',
                'error',
                'awaiting_phone',
                'revoking',
                'revoke_failed',
            ].includes(result.step ?? '')
        ) {
            router.reload({
                only: [
                    'personal_accounts',
                    'connections',
                    'storageChats',
                    'connection_limit',
                    'personal_account_limit',
                    'personal_account_count',
                ],
            });
            return;
        }
        if (['awaiting_code', 'awaiting_password'].includes(result.step ?? ''))
            return;
    } catch (exception) {
        if (currentFlow !== flow || !open.value) return;
        error.value =
            exception instanceof Error
                ? exception.message
                : 'Could not check sign-in.';
    }
    timer = setTimeout(() => void poll(), 5000);
}

async function submit(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    stopPolling();
    const currentFlow = flow;
    try {
        if (connectionId.value === null) {
            const result = await post<{
                connection: { id: number; personal_login_step: string };
            }>(start.url(), {
                name: name.value.trim(),
                description: description.value.trim(),
                login_method: method.value,
                ...(proxyId.value === 'none'
                    ? { proxy_bypass: '1' }
                    : typeof proxyId.value === 'number'
                      ? { telegram_proxy_id: String(proxyId.value) }
                      : {}),
                ...(method.value === 'code'
                    ? { phone: phone.value.trim() }
                    : {}),
            });
            if (currentFlow !== flow) return;
            connectionId.value = result.connection.id;
            step.value = result.connection.personal_login_step;
            router.reload({
                only: [
                    'personal_accounts',
                    'connections',
                    'storageChats',
                    'connection_limit',
                    'personal_account_limit',
                    'personal_account_count',
                ],
            });
        } else if (step.value === 'awaiting_code') {
            await post(loginCode(connectionId.value).url, {
                code: code.value.trim(),
            });
            if (currentFlow !== flow) return;
            step.value = 'checking_code';
        } else if (step.value === 'awaiting_password') {
            await post(loginPassword(connectionId.value).url, {
                password: password.value,
            });
            if (currentFlow !== flow) return;
            step.value = 'checking_password';
        } else if (step.value === 'awaiting_phone' || step.value === 'error') {
            await post(reconnect(connectionId.value).url, {
                phone: phone.value.trim(),
            });
            if (currentFlow !== flow) return;
            step.value = 'requesting_code';
        }
        code.value = '';
        password.value = '';
        phone.value = '';
        await poll();
    } catch (exception) {
        if (currentFlow === flow)
            error.value =
                exception instanceof Error
                    ? exception.message
                    : 'Could not sign in.';
    } finally {
        if (currentFlow === flow) busy.value = false;
    }
}

watch(open, (value) => {
    if (!value) {
        reset();
        router.reload({
            only: [
                'personal_accounts',
                'connections',
                'storageChats',
                'connection_limit',
                'personal_account_limit',
                'personal_account_count',
            ],
        });
    }
});
onUnmounted(() => {
    flow++;
    stopPolling();
});
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle class="text-base">Telegram accounts</CardTitle>
            <CardDescription
                >Connect your personal Telegram account to MadelineProto using a
                QR code or a login code.</CardDescription
            >
        </CardHeader>
        <CardContent class="space-y-4">
            <div
                v-if="accounts.length === 0"
                class="text-muted-foreground text-sm"
            >
                No personal Telegram account added.
            </div>
            <div
                v-for="account in accounts"
                :key="account.id"
                class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
            >
                <div class="min-w-0">
                    <p class="font-medium break-words">{{ account.name }}</p>
                    <p
                        v-if="account.description"
                        class="text-muted-foreground text-sm break-words whitespace-pre-wrap"
                    >
                        {{ account.description }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <Badge variant="outline">{{ account.status }}</Badge>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8"
                        :title="t('Edit connection')"
                        :aria-label="t('Edit connection')"
                        @click="editAccount(account)"
                        ><Pencil class="size-4"
                    /></Button>
                    <Button
                        v-if="
                            account.status !== 'connected' &&
                            !['revoking', 'revoke_failed'].includes(
                                account.step ?? '',
                            )
                        "
                        variant="outline"
                        size="sm"
                        @click="resume(account)"
                        >Continue sign-in</Button
                    >
                </div>
            </div>
            <Button
                :disabled="quotaReached || personalQuotaReached"
                @click="addAccount"
                >Add account</Button
            >
            <div class="text-muted-foreground space-y-1 text-xs">
                <p>
                    {{ connectionCount }} /
                    {{ connectionLimit ?? t('Unlimited') }}
                    {{ t('Storage connections') }}
                </p>
                <p>
                    {{ personalAccountCount }} /
                    {{ personalAccountLimit ?? t('Unlimited') }}
                    {{ t('Personal Telegram accounts') }}
                </p>
                <p v-if="quotaReached">
                    {{ t('Storage connection limit reached.') }}
                </p>
                <p v-if="personalQuotaReached">
                    {{ t('Personal Telegram account limit reached.') }}
                </p>
            </div>
            <p v-if="accounts.length > 0" class="text-muted-foreground text-xs">
                Manage or remove your personal connections in
                <a class="underline" :href="connections.url()">Storage Chats</a
                >.
            </p>
        </CardContent>
        <Dialog v-model:open="editOpen">
            <DialogContent class="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>{{ t('Edit connection') }}</DialogTitle>
                    <DialogDescription>{{
                        t('Change the local connection name and description.')
                    }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="saveAccount">
                    <div class="grid gap-2">
                        <Label for="account-edit-name">{{ t('Name') }}</Label>
                        <Input
                            id="account-edit-name"
                            v-model="editForm.name"
                            required
                            maxlength="64"
                            :disabled="editForm.processing"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="account-edit-description">{{
                            t('Description')
                        }}</Label>
                        <textarea
                            id="account-edit-description"
                            v-model="editForm.description"
                            maxlength="2000"
                            rows="3"
                            :disabled="editForm.processing"
                            class="border-input bg-background w-full rounded-md border p-3 text-sm"
                        />
                    </div>
                    <p
                        v-if="editError || editForm.hasErrors"
                        role="alert"
                        class="text-destructive text-sm"
                    >
                        {{
                            editError ||
                            Object.values(editForm.errors).join(' ')
                        }}
                    </p>
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="editForm.processing"
                            @click="editOpen = false"
                            >{{ t('Cancel') }}</Button
                        >
                        <Button
                            type="submit"
                            :disabled="
                                editForm.processing || !editForm.name.trim()
                            "
                            >{{ t('Save') }}</Button
                        >
                    </div>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog v-model:open="open">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{{
                        connectionId === null
                            ? 'Add Telegram account'
                            : 'Telegram sign-in'
                    }}</DialogTitle>
                    <DialogDescription
                        >Sign in only to your own Telegram
                        account.</DialogDescription
                    >
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="submit">
                    <template v-if="connectionId === null">
                        <div class="grid gap-2">
                            <Label for="telegram-account-name"
                                >Name (required)</Label
                            >
                            <Input
                                id="telegram-account-name"
                                v-model="name"
                                required
                                maxlength="64"
                                :disabled="busy"
                            />
                        </div>
                        <div class="grid gap-2">
                            <Label for="telegram-account-description"
                                >Description (optional)</Label
                            >
                            <textarea
                                id="telegram-account-description"
                                v-model="description"
                                maxlength="2000"
                                rows="3"
                                :disabled="busy"
                                class="border-input bg-background rounded-md border p-3 text-sm"
                            />
                        </div>
                        <div v-if="canSelectProxy" class="grid gap-2">
                            <Label for="personal-proxy">Proxy</Label>
                            <select
                                id="personal-proxy"
                                v-model="proxyId"
                                :disabled="busy"
                                class="border-input bg-background h-10 rounded-md border px-3 text-sm"
                            >
                                <option :value="null">Worker default</option>
                                <option value="none">No Proxy (direct)</option>
                                <option
                                    v-for="proxy in proxyOptions"
                                    :key="proxy.id"
                                    :value="proxy.id"
                                >
                                    {{ proxy.name }} ({{ proxy.type }})
                                </option>
                            </select>
                        </div>
                        <fieldset class="space-y-2" :disabled="busy">
                            <legend class="text-sm font-medium">
                                Login method
                            </legend>
                            <div class="grid grid-cols-2 gap-2">
                                <label
                                    class="flex cursor-pointer items-center gap-2 rounded-md border p-3 text-sm"
                                    ><input
                                        v-model="method"
                                        type="radio"
                                        value="qr"
                                    />
                                    QR</label
                                >
                                <label
                                    class="flex cursor-pointer items-center gap-2 rounded-md border p-3 text-sm"
                                    ><input
                                        v-model="method"
                                        type="radio"
                                        value="code"
                                    />
                                    Code</label
                                >
                            </div>
                        </fieldset>
                    </template>
                    <div
                        v-if="
                            (connectionId === null && method === 'code') ||
                            step === 'awaiting_phone' ||
                            step === 'error'
                        "
                        class="grid gap-2"
                    >
                        <Label for="telegram-account-phone">Phone number</Label>
                        <Input
                            id="telegram-account-phone"
                            v-model="phone"
                            type="tel"
                            autocomplete="tel"
                            placeholder="+15551234567"
                            required
                            :disabled="busy"
                        />
                    </div>
                    <div
                        v-if="
                            [
                                'requesting_qr',
                                'awaiting_qr',
                                'checking_qr',
                            ].includes(step ?? '')
                        "
                        class="space-y-3 text-center"
                    >
                        <img
                            v-if="qr"
                            :src="qr"
                            alt="Telegram sign-in QR code"
                            class="mx-auto size-64 rounded-md bg-white"
                        />
                        <p v-else class="text-muted-foreground text-sm">
                            Generating QR code…
                        </p>
                        <p class="text-muted-foreground text-sm">
                            On Telegram, open Settings → Devices → Link Desktop
                            Device and scan the QR code. It refreshes
                            automatically.
                        </p>
                    </div>
                    <div v-if="step === 'awaiting_code'" class="grid gap-2">
                        <Label for="telegram-account-code"
                            >Telegram login code</Label
                        >
                        <Input
                            id="telegram-account-code"
                            v-model="code"
                            autocomplete="one-time-code"
                            required
                            :disabled="busy"
                        />
                    </div>
                    <div v-if="step === 'awaiting_password'" class="grid gap-2">
                        <Label for="telegram-account-password"
                            >Two-step verification password</Label
                        >
                        <Input
                            id="telegram-account-password"
                            v-model="password"
                            type="password"
                            autocomplete="current-password"
                            required
                            :disabled="busy"
                        />
                    </div>
                    <p
                        v-if="
                            [
                                'requesting_code',
                                'checking_code',
                                'checking_password',
                            ].includes(step ?? '')
                        "
                        class="text-muted-foreground text-sm"
                    >
                        Waiting for Telegram worker…
                    </p>
                    <p v-if="step === 'connected'" class="text-sm font-medium">
                        Telegram account connected successfully.
                    </p>
                    <p
                        v-if="error"
                        role="alert"
                        class="text-destructive text-sm"
                    >
                        {{ error }}
                    </p>
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            @click="open = false"
                            >{{
                                step === 'connected' ? 'Done' : 'Close'
                            }}</Button
                        >
                        <Button
                            v-if="
                                connectionId === null ||
                                [
                                    'awaiting_code',
                                    'awaiting_password',
                                    'awaiting_phone',
                                    'error',
                                ].includes(step ?? '')
                            "
                            type="submit"
                            :disabled="busy"
                            >{{ busy ? 'Please wait…' : 'Continue' }}</Button
                        >
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </Card>
</template>

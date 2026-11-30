<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import {
    computed,
    onMounted,
    onBeforeUnmount,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { KeyRound, RefreshCw, ShieldCheck } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import {
    index,
    listing,
    begin,
    finish,
    destroy,
} from '@/routes/settings/sharing-devices';
import {
    createLocalSharingDevice,
    forgetLocalSharingDevice,
    localSharingDevices,
    proveSharingDevice,
    sharingDevicePublicKey,
    type LocalSharingDevice,
    type DeviceChallenge,
} from '@/lib/sharingDeviceIdentity';

type Device = {
    fingerprint: string;
    name: string;
    created_at: string;
    revoked_at: string | null;
    stale: boolean;
};
const props = defineProps<{ scope: string; available: boolean }>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Sharing devices', href: index() }] },
});
const { t, locale } = useLocalization();
const page = usePage<{ offlineScope?: { account: string } | null }>();
const devices = ref<Device[]>([]);
const local = shallowRef<LocalSharingDevice[]>([]);
const name = ref('');
const busy = ref(false);
const loaded = ref(false);
const localAvailable = ref(false);
const error = ref('');
const confirmAgain = ref(false);
const revokeTarget = ref<string | null>(null);
const forgetTarget = ref<string | null>(null);
const live = ref(true);
let generation = 0;
const active = computed(
    () => live.value && page.props.offlineScope?.account === props.scope,
);
const localIds = computed(
    () => new Set(local.value.map((device) => device.fingerprint)),
);
const pending = computed(() =>
    local.value.filter(
        (device) =>
            !devices.value.some(
                (row) => row.fingerprint === device.fingerprint,
            ),
    ),
);
const activeCount = computed(
    () => devices.value.filter((row) => !row.revoked_at).length,
);

function guard(scope: string, current: number): void {
    if (!active.value || props.scope !== scope || generation !== current)
        throw new Error('Sharing device account changed.');
}
function csrf(): string {
    return decodeURIComponent(
        document.cookie
            .split('; ')
            .find((item) => item.startsWith('XSRF-TOKEN='))
            ?.slice(11) ?? '',
    );
}
async function request<T>(
    url: string,
    scope: string,
    current: number,
    method = 'GET',
    data?: object,
): Promise<T> {
    guard(scope, current);
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        headers: {
            Accept: 'application/json',
            'X-Roxifile-Sharing-Scope': scope,
            ...(method !== 'GET'
                ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf() }
                : {}),
        },
        ...(data ? { body: JSON.stringify(data) } : {}),
    });
    guard(scope, current);
    if (response.status === 423) {
        confirmAgain.value = true;
        throw new Error(
            'Confirm your password again to manage sharing devices.',
        );
    }
    if (!response.ok)
        throw new Error(
            'Sharing device operation failed. Refresh and try again.',
        );
    return (await response.json()) as T;
}
async function refresh(scope: string, current: number): Promise<void> {
    loaded.value = false;
    const result = await request<{ devices: Device[] }>(
        listing.url(),
        scope,
        current,
    );
    guard(scope, current);
    devices.value = result.devices;
    try {
        const rows = await localSharingDevices(scope);
        guard(scope, current);
        local.value = rows;
        localAvailable.value = true;
    } catch {
        guard(scope, current);
        local.value = [];
        localAvailable.value = false;
    }
    loaded.value = true;
}
function run(
    operation: (scope: string, current: number) => Promise<void>,
): void {
    if (busy.value || !active.value) return;
    const scope = props.scope;
    const current = ++generation;
    busy.value = true;
    error.value = '';
    confirmAgain.value = false;
    void operation(scope, current)
        .catch(() => {
            if (active.value && current === generation)
                error.value = t(
                    'Sharing device operation failed. Refresh and try again.',
                );
        })
        .finally(() => {
            if (current === generation) busy.value = false;
        });
}
async function enroll(
    device: LocalSharingDevice,
    scope: string,
    current: number,
): Promise<void> {
    const publicKey = await sharingDevicePublicKey(device, scope);
    const challenge = await request<DeviceChallenge>(
        begin.url(),
        scope,
        current,
        'POST',
        {
            name: device.name,
            public_key: publicKey,
            fingerprint: device.fingerprint,
        },
    );
    const proof = await proveSharingDevice(device, scope, challenge);
    await request(finish.url(), scope, current, 'POST', {
        challenge_id: challenge.challenge_id,
        proof,
    });
    await refresh(scope, current);
}
function register(): void {
    const label = name.value.trim();
    if (
        !label ||
        label.length > 80 ||
        !localAvailable.value ||
        !props.available ||
        activeCount.value >= 10 ||
        pending.value.length >= 10
    )
        return;
    run(async (scope, current) => {
        const device = await createLocalSharingDevice(scope, label);
        guard(scope, current);
        local.value = [...local.value, device];
        name.value = '';
        await enroll(device, scope, current);
    });
}
function retry(device: LocalSharingDevice): void {
    run(async (scope, current) => {
        await refresh(scope, current);
        if (
            !devices.value.some((row) => row.fingerprint === device.fingerprint)
        )
            await enroll(device, scope, current);
    });
}
function revoke(fingerprint: string): void {
    run(async (scope, current) => {
        await request(destroy.url({ fingerprint }), scope, current, 'DELETE');
        revokeTarget.value = null;
        await refresh(scope, current);
    });
}
function forget(fingerprint: string): void {
    run(async (scope, current) => {
        // Recheck the server before deleting any registered, unrevoked local key.
        await refresh(scope, current);
        if (
            devices.value.some(
                (row) => row.fingerprint === fingerprint && !row.revoked_at,
            )
        )
            throw new Error('Revoke the device first.');
        await forgetLocalSharingDevice(scope, fingerprint);
        guard(scope, current);
        forgetTarget.value = null;
        await refresh(scope, current);
    });
}
function formattedDate(value: string): string {
    return new Date(value).toLocaleString(locale.value);
}
watch(active, (value) => {
    if (!value) {
        generation++;
        devices.value = [];
        local.value = [];
        loaded.value = false;
        localAvailable.value = false;
        busy.value = false;
    }
});
onMounted(() => run(refresh));
onBeforeUnmount(() => {
    live.value = false;
    generation++;
    local.value = [];
});
</script>

<template>
    <Head :title="t('Sharing devices')" />
    <div class="space-y-4">
        <Card>
            <CardHeader>
                <CardTitle class="flex items-center gap-2 text-base"
                    ><KeyRound class="size-5" />{{
                        t('Sharing devices')
                    }}</CardTitle
                >
                <CardDescription>{{
                    t(
                        'Register this browser for future encrypted sharing. Private keys stay in this browser; sharing is not enabled yet.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent class="space-y-4">
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Device keys are not backed up. If this browser loses its data, register a replacement and revoke the old device. Revocation cannot erase previously received keys or files.',
                        )
                    }}
                </p>
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Use a personal browser profile only. Keys persist after logout; code running in the same origin can use them. To rotate a key, register a replacement and then revoke the old device.',
                        )
                    }}
                </p>
                <p
                    v-if="activeCount >= 10 || pending.length >= 10"
                    class="text-destructive text-sm"
                >
                    {{
                        t(
                            'Sharing device limit reached. Revoke an old device or remove an unused pending key.',
                        )
                    }}
                </p>
                <p
                    v-if="!available || (loaded && !localAvailable)"
                    class="text-destructive text-sm"
                    role="alert"
                >
                    {{
                        t(
                            'Sharing device storage or enrollment is unavailable.',
                        )
                    }}
                </p>
                <div v-if="confirmAgain" class="text-sm" role="alert">
                    {{
                        t(
                            'Confirm your password again to manage sharing devices.',
                        )
                    }}
                    <a :href="index.url()" class="text-primary underline">{{
                        t('Reload')
                    }}</a>
                </div>
                <p v-if="error" class="text-destructive text-sm" role="alert">
                    {{ error }}
                </p>
                <form
                    class="flex flex-wrap items-end gap-2"
                    @submit.prevent="register"
                >
                    <div class="min-w-48 flex-1 space-y-1">
                        <Label for="sharing-device-name">{{
                            t('Device name')
                        }}</Label>
                        <Input
                            id="sharing-device-name"
                            v-model="name"
                            maxlength="80"
                            autocomplete="off"
                            required
                        />
                    </div>
                    <Button
                        type="submit"
                        :disabled="
                            busy ||
                            !active ||
                            !loaded ||
                            !localAvailable ||
                            !available ||
                            activeCount >= 10 ||
                            pending.length >= 10 ||
                            !name.trim()
                        "
                        >{{ t('Register this browser') }}</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="busy || !active"
                        @click="run(refresh)"
                        ><RefreshCw class="size-4" />{{ t('Refresh') }}</Button
                    >
                </form>
            </CardContent>
        </Card>
        <Card v-if="active && loaded">
            <CardHeader>
                <CardTitle class="flex items-center gap-2 text-base"
                    ><ShieldCheck class="size-5" />{{
                        t('Registered sharing devices')
                    }}</CardTitle
                >
                <CardDescription>{{
                    t(
                        'Compare the complete fingerprint through a trusted independent channel. An account or a displayed name alone does not verify a recipient key.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent class="space-y-3">
                <p
                    v-if="devices.length === 0 && pending.length === 0"
                    class="text-muted-foreground text-sm"
                >
                    {{ t('No sharing devices registered.') }}
                </p>
                <div
                    v-for="device in devices"
                    :key="device.fingerprint"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div>
                            <p class="font-medium break-all">
                                {{ device.name }}
                            </p>
                            <p class="text-muted-foreground text-xs">
                                {{ formattedDate(device.created_at) }} ·
                                {{
                                    device.revoked_at
                                        ? t('Revoked device')
                                        : device.stale
                                          ? t('Stale device scope')
                                          : localIds.has(device.fingerprint)
                                            ? t('Key in this browser')
                                            : t('Key not in this browser')
                                }}
                            </p>
                        </div>
                        <Button
                            v-if="!device.revoked_at"
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="busy"
                            @click="revokeTarget = device.fingerprint"
                            >{{ t('Revoke device') }}</Button
                        >
                        <Button
                            v-else-if="localIds.has(device.fingerprint)"
                            type="button"
                            size="sm"
                            variant="outline"
                            :disabled="busy"
                            @click="forgetTarget = device.fingerprint"
                            >{{ t('Forget local key') }}</Button
                        >
                    </div>
                    <code
                        dir="ltr"
                        class="bg-muted block rounded px-2 py-1 text-xs break-all select-all"
                        >{{ device.fingerprint }}</code
                    >
                    <div
                        v-if="revokeTarget === device.fingerprint"
                        class="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span>{{ t('Revoke this sharing device?') }}</span>
                        <Button
                            size="sm"
                            variant="destructive"
                            :disabled="busy"
                            @click="revoke(device.fingerprint)"
                            >{{ t('Revoke device') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :disabled="busy"
                            @click="revokeTarget = null"
                            >{{ t('Cancel') }}</Button
                        >
                    </div>
                    <div
                        v-if="forgetTarget === device.fingerprint"
                        class="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span>{{
                            t('Permanently forget this local private key?')
                        }}</span>
                        <Button
                            size="sm"
                            variant="destructive"
                            :disabled="busy"
                            @click="forget(device.fingerprint)"
                            >{{ t('Forget local key') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :disabled="busy"
                            @click="forgetTarget = null"
                            >{{ t('Cancel') }}</Button
                        >
                    </div>
                </div>
                <div
                    v-for="device in pending"
                    :key="device.fingerprint"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <p class="font-medium break-all">
                        {{ device.name }} · {{ t('Pending device enrollment') }}
                    </p>
                    <code
                        dir="ltr"
                        class="bg-muted block rounded px-2 py-1 text-xs break-all select-all"
                        >{{ device.fingerprint }}</code
                    >
                    <div class="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="busy || !available"
                            @click="retry(device)"
                            >{{ t('Retry enrollment') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="busy"
                            @click="forgetTarget = device.fingerprint"
                            >{{ t('Forget local key') }}</Button
                        >
                    </div>
                    <div
                        v-if="forgetTarget === device.fingerprint"
                        class="flex flex-wrap items-center gap-2 text-sm"
                    >
                        <span>{{
                            t('Permanently forget this local private key?')
                        }}</span>
                        <Button
                            size="sm"
                            variant="destructive"
                            :disabled="busy"
                            @click="forget(device.fingerprint)"
                            >{{ t('Forget local key') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :disabled="busy"
                            @click="forgetTarget = null"
                            >{{ t('Cancel') }}</Button
                        >
                    </div>
                </div>
            </CardContent>
        </Card>
    </div>
</template>

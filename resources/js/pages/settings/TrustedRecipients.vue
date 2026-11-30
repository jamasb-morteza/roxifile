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
import { ShieldCheck, KeyRound, RefreshCw } from '@lucide/vue';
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
    inventory,
    change,
    status,
} from '@/routes/settings/trusted-recipients';
import {
    localSharingDevices,
    type LocalSharingDevice,
} from '@/lib/sharingDeviceIdentity';
import {
    verifyContactCard,
    type ContactCard,
} from '@/lib/sharingContactCrypto';
import {
    ownContactCards,
    newOwnContactCard,
    forgetOwnContactCard,
    trustedContacts,
    pinContact,
    revokeContactTrust,
    type OwnContactCard,
    type TrustedContact,
} from '@/lib/sharingContactStore';

type Device = {
    fingerprint: string;
    name: string;
    revoked_at: string | null;
    stale: boolean;
    contact_digest: string | null;
    retired_digests: string[];
};
const props = defineProps<{
    scope: string;
    instance: string;
    userId: number;
}>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Trusted recipients', href: index() }] },
});
const { t } = useLocalization();
const page = usePage<{
    offlineScope?: { account: string; instance: string } | null;
}>();
const devices = ref<Device[]>([]);
const keys = shallowRef<LocalSharingDevice[]>([]);
const cards = shallowRef<OwnContactCard[]>([]);
const contacts = shallowRef<TrustedContact[]>([]);
const statuses = ref<Record<string, 'active' | 'inactive' | 'unknown'>>({});
const busy = ref(false);
const loaded = ref(false);
const storageReady = ref(false);
const error = ref('');
const confirmAgain = ref(false);
const shown = ref<string | null>(null);
const label = ref('');
const incoming = ref('');
const expected = ref('');
const alive = ref(true);
let epoch = 0;
const active = computed(
    () =>
        alive.value &&
        page.props.offlineScope?.account === props.scope &&
        page.props.offlineScope?.instance === props.instance,
);
const localIds = computed(
    () => new Set(keys.value.map((key) => key.fingerprint)),
);
const activeDevices = computed(() =>
    devices.value.filter((device) => !device.revoked_at && !device.stale),
);
const localCards = (fingerprint: string) =>
    cards.value.filter((card) => card.fingerprint === fingerprint);
const activeCard = (device: Device) =>
    cards.value.find(
        (card) =>
            card.fingerprint === device.fingerprint &&
            card.digest === device.contact_digest,
    );
const pendingCards = (device: Device) =>
    localCards(device.fingerprint).filter(
        (card) => card.digest !== device.contact_digest,
    );
const currentCard = computed(() =>
    cards.value.find((card) => card.digest === shown.value),
);
const canDisplayCard = computed(
    () =>
        currentCard.value &&
        activeDevices.value.some(
            (device) =>
                device.fingerprint === currentCard.value?.fingerprint &&
                device.contact_digest === currentCard.value?.digest &&
                localIds.value.has(device.fingerprint),
        ),
);

function guard(current: number): void {
    if (!active.value || epoch !== current)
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
    current: number,
    method = 'GET',
    data?: object,
): Promise<T> {
    guard(current);
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        headers: {
            Accept: 'application/json',
            'X-Roxifile-Sharing-Scope': props.scope,
            ...(method !== 'GET'
                ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf() }
                : {}),
        },
        ...(data ? { body: JSON.stringify(data) } : {}),
    });
    guard(current);
    if (response.status === 423) {
        confirmAgain.value = true;
        throw new Error('Password confirmation required.');
    }
    if (!response.ok) throw new Error('Sharing contact operation failed.');
    const result = (await response.json()) as T;
    guard(current);
    return result;
}
async function refresh(current: number): Promise<void> {
    loaded.value = false;
    storageReady.value = false;
    statuses.value = {};
    const result = await request<{ devices: Device[] }>(
        inventory.url(),
        current,
    );
    guard(current);
    devices.value = result.devices;
    try {
        const [local, own, trusted] = await Promise.all([
            localSharingDevices(props.scope),
            ownContactCards(props.scope, props.instance, props.userId),
            trustedContacts(props.scope, props.instance),
        ]);
        guard(current);
        keys.value = local;
        cards.value = own;
        contacts.value = trusted;
        storageReady.value = true;
    } catch {
        guard(current);
        keys.value = [];
        cards.value = [];
        contacts.value = [];
    }
    loaded.value = true;
    if (!canDisplayCard.value) shown.value = null;
}
async function refreshAndCheck(current: number): Promise<void> {
    await refresh(current);
    guard(current);
    // Bound automatic checks. Other entries stay unknown until manually checked.
    const pinned = contacts.value
        .filter((contact) => !contact.revoked)
        .slice(0, 10);
    for (const contact of pinned) {
        try {
            const isActive = await online(contact, current);
            guard(current);
            statuses.value[contact.digest] = isActive ? 'active' : 'inactive';
        } catch {
            guard(current);
            statuses.value[contact.digest] = 'unknown';
            break;
        }
    }
}
function run(operation: (current: number) => Promise<void>): void {
    if (busy.value || !active.value) return;
    const current = ++epoch;
    busy.value = true;
    error.value = '';
    confirmAgain.value = false;
    void operation(current)
        .catch(() => {
            if (active.value && epoch === current)
                error.value = t(
                    'Sharing contact operation failed. Refresh and check the verification code.',
                );
        })
        .finally(() => {
            if (epoch === current) busy.value = false;
        });
}
async function publish(
    device: Device,
    card: OwnContactCard,
    current: number,
): Promise<void> {
    if (
        card.fingerprint !== device.fingerprint ||
        !localIds.value.has(device.fingerprint) ||
        device.revoked_at ||
        device.stale
    )
        throw new Error('Inactive device.');
    await request(change.url(), current, 'PUT', {
        fingerprint: device.fingerprint,
        expected: device.contact_digest,
        digest: card.digest,
    });
    await refresh(current);
    if (
        activeDevices.value.some(
            (row) =>
                row.fingerprint === device.fingerprint &&
                row.contact_digest === card.digest,
        )
    )
        shown.value = card.digest;
}
function create(device: Device): void {
    if (
        device.contact_digest &&
        !window.confirm(
            t(
                'Replace the current contact card? Recipients must verify the new code.',
            ),
        )
    )
        return;
    run(async (current) => {
        await refresh(current);
        const latest = activeDevices.value.find(
            (row) => row.fingerprint === device.fingerprint,
        );
        const key = keys.value.find(
            (row) => row.fingerprint === device.fingerprint,
        );
        if (
            !latest ||
            latest.contact_digest !== device.contact_digest ||
            !key ||
            !storageReady.value
        )
            throw new Error('Device changed.');
        const card = await newOwnContactCard(
            props.scope,
            props.instance,
            props.userId,
            key,
        );
        guard(current);
        cards.value = [...cards.value, card];
        await publish(latest, card, current);
    });
}
function retry(device: Device, card: OwnContactCard): void {
    if (device.retired_digests.includes(card.digest)) return;
    if (
        !window.confirm(
            t('Activate this contact card? Recipients must verify its code.'),
        )
    )
        return;
    run(async (current) => {
        await refresh(current);
        const latest = activeDevices.value.find(
            (row) => row.fingerprint === device.fingerprint,
        );
        if (!latest || latest.contact_digest !== device.contact_digest)
            throw new Error('Device changed.');
        await publish(latest, card, current);
    });
}
function disable(device: Device): void {
    if (
        !window.confirm(
            t(
                'Disable this contact card? Existing trusted recipients will see it as inactive.',
            ),
        )
    )
        return;
    run(async (current) => {
        await request(change.url(), current, 'PUT', {
            fingerprint: device.fingerprint,
            expected: device.contact_digest,
            digest: null,
        });
        shown.value = null;
        await refresh(current);
    });
}
function forget(card: OwnContactCard): void {
    if (
        !window.confirm(
            t('Permanently delete the local signing key for this card?'),
        )
    )
        return;
    run(async (current) => {
        await refresh(current);
        if (
            devices.value.some(
                (row) =>
                    row.contact_digest === card.digest &&
                    !row.revoked_at &&
                    !row.stale,
            )
        )
            throw new Error('Disable the card first.');
        await forgetOwnContactCard(props.scope, card.digest);
        guard(current);
        await refresh(current);
    });
}
async function online(
    card: Pick<ContactCard, 'userId' | 'fingerprint' | 'digest'>,
    current: number,
): Promise<boolean> {
    const result = await request<{ active: boolean }>(
        status.url(),
        current,
        'POST',
        {
            recipient_id: card.userId,
            fingerprint: card.fingerprint,
            digest: card.digest,
        },
    );
    if (typeof result.active !== 'boolean')
        throw new Error('Invalid contact status.');
    return result.active;
}
function add(): void {
    const code = expected.value.trim().toLowerCase();
    const jws = incoming.value.trim();
    const name = label.value.trim();
    run(async (current) => {
        const card = await verifyContactCard(jws, props.instance, code);
        if (card.userId === props.userId || !(await online(card, current)))
            throw new Error('Inactive contact card.');
        guard(current);
        await pinContact(
            props.scope,
            props.instance,
            props.userId,
            jws,
            code,
            name,
        );
        guard(current);
        expected.value = '';
        incoming.value = '';
        label.value = '';
        await refresh(current);
        statuses.value[card.digest] = 'active';
    });
}
function check(contact: TrustedContact): void {
    run(async (current) => {
        statuses.value[contact.digest] = 'unknown';
        const card = await verifyContactCard(
            contact.jws,
            props.instance,
            contact.digest,
        );
        const isActive = await online(card, current);
        guard(current);
        statuses.value[contact.digest] = isActive ? 'active' : 'inactive';
    });
}
function revoke(contact: TrustedContact): void {
    if (
        !window.confirm(
            t(
                'Revoke trust in this contact card? Request a fresh card before trusting this device again.',
            ),
        )
    )
        return;
    run(async (current) => {
        await revokeContactTrust(props.scope, contact.digest);
        guard(current);
        await refresh(current);
    });
}
function copy(value: string): void {
    run(async (current) => {
        await navigator.clipboard.writeText(value);
        guard(current);
    });
}
function resetIdentity(): void {
    epoch++;
    busy.value = false;
    loaded.value = false;
    storageReady.value = false;
    devices.value = [];
    cards.value = [];
    keys.value = [];
    contacts.value = [];
    statuses.value = {};
    shown.value = null;
    incoming.value = '';
    expected.value = '';
    label.value = '';
    error.value = '';
    confirmAgain.value = false;
}
// Inertia may reuse the same component for an account change; invalidate every in-flight operation.
watch(
    () => [props.scope, props.instance, props.userId, active.value],
    () => {
        resetIdentity();
        if (active.value) run(refreshAndCheck);
    },
    { flush: 'sync' },
);
onMounted(() => run(refreshAndCheck));
onBeforeUnmount(() => {
    alive.value = false;
    epoch++;
    keys.value = [];
    cards.value = [];
    contacts.value = [];
});
</script>

<template>
    <Head :title="t('Trusted recipients')" />
    <div class="space-y-4">
        <Card>
            <CardHeader>
                <CardTitle class="flex items-center gap-2 text-base"
                    ><KeyRound class="size-5" />{{
                        t('Contact cards')
                    }}</CardTitle
                >
                <CardDescription>{{
                    t(
                        'Exchange contact cards privately. A separate verification code binds both encryption and signing keys to this account and instance. Encrypted file sharing remains disabled.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent class="space-y-3">
                <p class="text-muted-foreground text-sm">
                    {{
                        t(
                            'Only share a card with the intended contact. Compare the full verification code through a separate trusted channel. Creating a replacement invalidates the previous card.',
                        )
                    }}
                </p>
                <p v-if="error" class="text-destructive text-sm" role="alert">
                    {{ error }}
                </p>
                <p v-if="confirmAgain" role="alert" class="text-sm">
                    {{
                        t(
                            'Confirm your password again to manage sharing devices.',
                        )
                    }}
                    <a :href="index.url()" class="text-primary underline">{{
                        t('Reload')
                    }}</a>
                </p>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="busy || !active"
                    @click="run(refreshAndCheck)"
                    ><RefreshCw class="size-4" />{{ t('Refresh') }}</Button
                >
                <p
                    v-if="loaded && !storageReady"
                    class="text-destructive text-sm"
                >
                    {{
                        t(
                            'Sharing device storage or enrollment is unavailable.',
                        )
                    }}
                </p>
                <p
                    v-if="loaded && !activeDevices.length"
                    class="text-muted-foreground text-sm"
                >
                    {{
                        t(
                            'Register a sharing device before creating a contact card.',
                        )
                    }}
                </p>
                <div
                    v-for="device in activeDevices"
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
                                {{
                                    localIds.has(device.fingerprint)
                                        ? t('Key in this browser')
                                        : t('Key not in this browser')
                                }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-if="
                                    activeCard(device) &&
                                    localIds.has(device.fingerprint)
                                "
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="shown = device.contact_digest"
                                >{{ t('Show contact card') }}</Button
                            >
                            <Button
                                v-if="localIds.has(device.fingerprint)"
                                size="sm"
                                :disabled="busy || !storageReady"
                                @click="create(device)"
                                >{{
                                    device.contact_digest
                                        ? t('Replace contact card')
                                        : t('Create contact card')
                                }}</Button
                            >
                            <Button
                                v-if="device.contact_digest"
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="disable(device)"
                                >{{ t('Disable contact card') }}</Button
                            >
                        </div>
                    </div>
                    <code
                        v-if="device.contact_digest"
                        dir="ltr"
                        class="bg-muted block rounded p-2 text-xs break-all select-all"
                        >{{ device.contact_digest }}</code
                    >
                    <div
                        v-for="card in pendingCards(device)"
                        :key="card.digest"
                        class="flex flex-wrap items-center gap-2 border-t pt-2"
                    >
                        <code
                            dir="ltr"
                            class="min-w-0 flex-1 text-xs break-all"
                            >{{ card.digest }}</code
                        >
                        <Button
                            v-if="
                                localIds.has(device.fingerprint) &&
                                !device.retired_digests.includes(card.digest)
                            "
                            variant="outline"
                            size="sm"
                            :disabled="busy"
                            @click="retry(device, card)"
                            >{{ t('Activate saved card') }}</Button
                        >
                        <Button
                            variant="ghost"
                            size="sm"
                            :disabled="busy"
                            @click="forget(card)"
                            >{{ t('Forget local key') }}</Button
                        >
                    </div>
                </div>
                <div
                    v-for="card in cards.filter(
                        (row) =>
                            !activeDevices.some(
                                (device) =>
                                    device.fingerprint === row.fingerprint,
                            ),
                    )"
                    :key="card.digest"
                    class="flex flex-wrap items-center gap-2 rounded-lg border p-3"
                >
                    <span class="text-muted-foreground text-sm">{{
                        t('Inactive device card')
                    }}</span
                    ><code dir="ltr" class="min-w-0 flex-1 text-xs break-all">{{
                        card.digest
                    }}</code>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="forget(card)"
                        >{{ t('Forget local key') }}</Button
                    >
                </div>
                <div
                    v-if="canDisplayCard && currentCard"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <Label>{{ t('Verification code') }}</Label>
                    <code
                        dir="ltr"
                        class="bg-muted block rounded p-2 text-xs break-all select-all"
                        >{{ currentCard.digest }}</code
                    >
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="copy(currentCard.digest)"
                        >{{ t('Copy verification code') }}</Button
                    >
                    <Label for="exported-contact-card">{{
                        t('Contact card')
                    }}</Label>
                    <textarea
                        id="exported-contact-card"
                        dir="ltr"
                        readonly
                        :value="currentCard.jws"
                        rows="4"
                        class="border-input w-full rounded-md border bg-transparent p-2 font-mono text-xs"
                    />
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="copy(currentCard.jws)"
                        >{{ t('Copy contact card') }}</Button
                    >
                </div>
            </CardContent>
        </Card>
        <Card>
            <CardHeader
                ><CardTitle class="flex items-center gap-2 text-base"
                    ><ShieldCheck class="size-5" />{{
                        t('Trusted recipients')
                    }}</CardTitle
                >
                <CardDescription>{{
                    t(
                        'Trust is stored in this browser only. New or changed cards are never trusted automatically. Revoke the old card before trusting a replacement for the same device.',
                    )
                }}</CardDescription></CardHeader
            >
            <CardContent class="space-y-3">
                <form class="space-y-2" @submit.prevent="add">
                    <Label for="contact-label">{{ t('Recipient label') }}</Label
                    ><Input
                        id="contact-label"
                        v-model="label"
                        maxlength="80"
                        required
                        autocomplete="off"
                    />
                    <Label for="incoming-contact-card">{{
                        t('Contact card')
                    }}</Label>
                    <textarea
                        id="incoming-contact-card"
                        dir="ltr"
                        v-model="incoming"
                        maxlength="8192"
                        rows="3"
                        required
                        class="border-input w-full rounded-md border bg-transparent p-2 font-mono text-xs"
                    />
                    <Label for="contact-verification-code">{{
                        t('Independently verified code')
                    }}</Label>
                    <Input
                        id="contact-verification-code"
                        dir="ltr"
                        v-model="expected"
                        maxlength="64"
                        autocomplete="off"
                        required
                    />
                    <Button
                        :disabled="
                            busy ||
                            !active ||
                            !loaded ||
                            !storageReady ||
                            !label.trim() ||
                            !incoming.trim() ||
                            !/^[a-fA-F0-9]{64}$/.test(expected.trim())
                        "
                        >{{ t('Verify and trust contact') }}</Button
                    >
                </form>
                <div
                    v-for="contact in contacts"
                    :key="contact.digest"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <div>
                            <p class="font-medium break-all">
                                {{ contact.label }}
                            </p>
                            <p
                                class="text-xs"
                                :class="
                                    statuses[contact.digest] === 'inactive' &&
                                    !contact.revoked
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ t('Recipient account ID') }}:
                                {{ contact.userId }} ·
                                {{
                                    contact.revoked
                                        ? t('Trust revoked')
                                        : statuses[contact.digest] === 'active'
                                          ? t('Active at last check')
                                          : statuses[contact.digest] ===
                                              'inactive'
                                            ? t('Inactive or replaced card')
                                            : t('Status not checked')
                                }}
                            </p>
                        </div>
                        <div
                            v-if="!contact.revoked"
                            class="flex flex-wrap gap-2"
                        >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="check(contact)"
                                >{{ t('Check card status') }}</Button
                            >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="busy"
                                @click="revoke(contact)"
                                >{{ t('Revoke trust') }}</Button
                            >
                        </div>
                    </div>
                    <code
                        dir="ltr"
                        class="bg-muted block rounded p-2 text-xs break-all select-all"
                        >{{ contact.digest }}</code
                    >
                </div>
            </CardContent>
        </Card>
    </div>
</template>

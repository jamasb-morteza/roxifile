<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowRef,
    watch,
} from 'vue';
import {
    LockKeyhole,
    ShieldCheck,
    FileText,
    Download,
    Copy,
    Ban,
} from '@lucide/vue';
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
    createSharingDemo,
    type SharingDemo,
    type DemoGrant,
} from '@/lib/encryptedSharingDemo';
import {
    inertTextPreview,
    type DisclosedDetails,
} from '@/lib/encryptedSharePresentation';
import { index } from '@/routes/settings/encrypted-sharing-demo';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Encrypted sharing demo', href: index() }],
    },
});
const { t } = useLocalization();
const page = usePage<{ offlineScope?: { account: string } | null }>();
const demo = shallowRef<SharingDemo | null>(null);
const grants = shallowRef<DemoGrant[]>([]);
const device = ref(0);
const openingDevice = ref(0);
const shareName = ref(false),
    shareMime = ref(false),
    shareDescription = ref(false);
const minutes = ref(10),
    limit = ref(2);
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;
const busy = ref(false),
    error = ref(false),
    copied = ref(false);
const opened = shallowRef<{
    file: Blob;
    details: DisclosedDetails;
    preview: string | null;
} | null>(null);
const url = ref<string | null>(null);
let controller: AbortController | null = null;
let generation = 0;
let mounted = true;
const valid = computed(
    () =>
        Number.isInteger(minutes.value) &&
        minutes.value >= 1 &&
        minutes.value <= 30 &&
        Number.isInteger(limit.value) &&
        limit.value >= 1 &&
        limit.value <= 5,
);

function clearOpened(): void {
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = null;
    opened.value = null;
    copied.value = false;
}
function reset(): void {
    generation++;
    controller?.abort();
    controller = null;
    const old = demo.value;
    demo.value = null;
    grants.value = [];
    device.value = 0;
    openingDevice.value = 0;
    shareName.value = false;
    shareMime.value = false;
    shareDescription.value = false;
    clearOpened();
    busy.value = false;
    error.value = false;
    void old?.dispose();
}
function run(
    operation: (signal: AbortSignal, check: () => void) => Promise<void>,
): void {
    if (busy.value || !mounted) return;
    const current = ++generation;
    const account = page.props.offlineScope?.account;
    const abort = new AbortController();
    controller = abort;
    busy.value = true;
    error.value = false;
    const check = () => {
        abort.signal.throwIfAborted();
        if (
            !mounted ||
            current !== generation ||
            account !== page.props.offlineScope?.account
        )
            throw new Error('Demo changed.');
    };
    void operation(abort.signal, check)
        .catch(() => {
            if (mounted && current === generation && !abort.signal.aborted)
                error.value = true;
        })
        .finally(() => {
            if (current === generation) {
                busy.value = false;
                controller = null;
            }
        });
}
function start(): void {
    reset();
    run(async (signal, check) => {
        const next = await createSharingDemo(signal);
        try {
            check();
            demo.value = next;
        } catch (e) {
            await next.dispose();
            throw e;
        }
    });
}
function create(): void {
    const current = demo.value;
    if (!current || !valid.value) return;
    run(async (signal, check) => {
        const grant = await current.create(
            device.value,
            {
                name: shareName.value,
                mime: shareMime.value,
                description: shareDescription.value,
            },
            minutes.value,
            limit.value,
            signal,
        );
        check();
        grants.value = [grant, ...grants.value];
    });
}
function open(grant: DemoGrant): void {
    const current = demo.value;
    if (!current) return;
    clearOpened();
    run(async (signal, check) => {
        const result = await current.open(grant, openingDevice.value, signal);
        const preview = await inertTextPreview(
            result.file,
            result.details,
        ).catch(() => null);
        check();
        opened.value = { ...result, preview };
        url.value = URL.createObjectURL(result.file);
        grants.value = [...grants.value];
    });
}
function revoke(grant: DemoGrant): void {
    demo.value?.revoke(grant);
    grants.value = [...grants.value];
    clearOpened();
}
function copy(): void {
    const current = demo.value,
        file = opened.value?.file;
    if (!current || !file) return;
    run(async (signal, check) => {
        const verified = await current.copy(file, signal);
        check();
        copied.value = verified;
        if (!verified) throw new Error('Copy failed.');
    });
}
function cancel(): void {
    controller?.abort();
    clearOpened();
}
watch(() => page.props.offlineScope?.account, reset, { flush: 'sync' });
onMounted(() => {
    timer = setInterval(() => {
        now.value = Date.now();
    }, 1000);
});
onBeforeUnmount(() => {
    if (timer !== undefined) clearInterval(timer);
    mounted = false;
    reset();
});
</script>

<template>
    <Head :title="t('Encrypted sharing demo')" />
    <div class="space-y-4">
        <Card>
            <CardHeader>
                <CardTitle class="flex items-center gap-2"
                    ><LockKeyhole class="size-5" />{{
                        t('Encrypted sharing demo')
                    }}</CardTitle
                >
                <CardDescription>{{
                    t(
                        'Experimental local simulation. Uses generated test keys and a synthetic document only; no real file is shared or uploaded.',
                    )
                }}</CardDescription>
            </CardHeader>
            <CardContent class="space-y-3">
                <div class="flex flex-wrap gap-2">
                    <Button :disabled="busy" @click="start">{{
                        t('Start new demo')
                    }}</Button>
                    <Button v-if="busy" variant="outline" @click="cancel">{{
                        t('Cancel')
                    }}</Button>
                    <Button v-if="demo" variant="ghost" @click="reset">{{
                        t('Clear demo')
                    }}</Button>
                </div>
                <p v-if="error" role="alert" class="text-destructive text-sm">
                    {{
                        t(
                            'Demo operation denied or failed. Check the device, expiry and transfer limit.',
                        )
                    }}
                </p>
                <p
                    v-if="busy"
                    role="status"
                    class="text-muted-foreground text-sm"
                >
                    {{ t('Loading…') }}
                </p>
            </CardContent>
        </Card>
        <template v-if="demo">
            <Card>
                <CardHeader
                    ><CardTitle class="text-base">{{
                        t('Create encrypted grant')
                    }}</CardTitle
                    ><CardDescription>{{
                        t(
                            'Choose a simulated trusted device and explicitly disclose only the selected details.',
                        )
                    }}</CardDescription></CardHeader
                >
                <CardContent>
                    <form class="space-y-4" @submit.prevent="create">
                        <div class="space-y-2">
                            <Label for="demo-device">{{
                                t('Trusted recipients')
                            }}</Label>
                            <select
                                id="demo-device"
                                v-model.number="device"
                                class="border-input bg-background w-full rounded-md border p-2 text-sm"
                                :disabled="busy"
                            >
                                <option
                                    v-for="(row, i) in demo.devices"
                                    :key="row.digest"
                                    :value="i"
                                >
                                    {{
                                        t(
                                            i === 0
                                                ? 'Demo laptop'
                                                : 'Demo phone',
                                        )
                                    }}
                                </option>
                            </select>
                            <code
                                dir="ltr"
                                class="bg-muted block rounded p-2 text-xs break-all"
                                >{{ demo.devices[device]?.digest }}</code
                            >
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="space-y-1">
                                <Label for="demo-minutes">{{
                                    t('Expiry in minutes')
                                }}</Label
                                ><Input
                                    id="demo-minutes"
                                    v-model.number="minutes"
                                    type="number"
                                    min="1"
                                    max="30"
                                    required
                                    :disabled="busy"
                                />
                            </div>
                            <div class="space-y-1">
                                <Label for="demo-limit">{{
                                    t('Download limit')
                                }}</Label
                                ><Input
                                    id="demo-limit"
                                    v-model.number="limit"
                                    type="number"
                                    min="1"
                                    max="5"
                                    required
                                    :disabled="busy"
                                />
                            </div>
                        </div>
                        <fieldset
                            class="space-y-2 rounded-lg border p-3"
                            :disabled="busy"
                        >
                            <legend class="px-1 text-sm font-medium">
                                {{ t('Protected metadata disclosure') }}
                            </legend>
                            <label class="flex items-center gap-2 text-sm"
                                ><input v-model="shareName" type="checkbox" />{{
                                    t('Share filename')
                                }}</label
                            >
                            <label class="flex items-center gap-2 text-sm"
                                ><input v-model="shareMime" type="checkbox" />{{
                                    t('Share file type')
                                }}</label
                            >
                            <label class="flex items-center gap-2 text-sm"
                                ><input
                                    v-model="shareDescription"
                                    type="checkbox"
                                />{{ t('Share description') }}</label
                            >
                            <p class="text-muted-foreground text-xs">
                                {{
                                    t(
                                        'Private tags, media details and vault keys are never disclosed by this demo.',
                                    )
                                }}
                            </p>
                        </fieldset>
                        <Button
                            type="submit"
                            :disabled="busy || !valid || grants.length >= 10"
                            ><ShieldCheck class="size-4" />{{
                                t('Create demo grant')
                            }}</Button
                        >
                    </form>
                </CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base">{{
                        t('Demo grants')
                    }}</CardTitle
                    ><CardDescription>{{
                        t(
                            'Switch the receiving device to test authorization. A revoked, expired or exhausted grant cannot be opened again.',
                        )
                    }}</CardDescription></CardHeader
                >
                <CardContent class="space-y-3">
                    <Label for="demo-recipient">{{
                        t('Receiving device')
                    }}</Label>
                    <select
                        id="demo-recipient"
                        v-model.number="openingDevice"
                        :disabled="busy"
                        class="border-input bg-background w-full rounded-md border p-2 text-sm"
                    >
                        <option
                            v-for="(row, i) in demo.devices"
                            :key="row.digest"
                            :value="i"
                        >
                            {{ t(i === 0 ? 'Demo laptop' : 'Demo phone') }}
                        </option>
                    </select>
                    <p
                        v-if="!grants.length"
                        class="text-muted-foreground text-sm"
                    >
                        {{ t('No shares yet.') }}
                    </p>
                    <div
                        v-for="grant in grants"
                        :key="grant.presentation.scope.grantId"
                        class="space-y-2 rounded-lg border p-3"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <div>
                                <p class="font-medium">
                                    {{
                                        t(
                                            grant.device === 0
                                                ? 'Demo laptop'
                                                : 'Demo phone',
                                        )
                                    }}
                                </p>
                                <p class="text-muted-foreground text-xs">
                                    {{ grant.used }} / {{ grant.limit }} ·
                                    {{
                                        new Date(
                                            grant.expiresAt,
                                        ).toLocaleString()
                                    }}
                                    ·
                                    {{
                                        t(
                                            grant.revoked
                                                ? 'Trust revoked'
                                                : grant.expiresAt <= now
                                                  ? 'Demo grant expired'
                                                  : grant.used >= grant.limit
                                                    ? 'Demo limit reached'
                                                    : 'Demo grant',
                                        )
                                    }}
                                </p>
                            </div>
                            <div class="flex gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    :disabled="
                                        busy ||
                                        grant.revoked ||
                                        grant.expiresAt <= now ||
                                        grant.used >= grant.limit
                                    "
                                    @click="open(grant)"
                                    >{{ t('Open demo file') }}</Button
                                >
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    :disabled="busy || grant.revoked"
                                    @click="revoke(grant)"
                                    ><Ban class="size-4" />{{
                                        t('Revoke share')
                                    }}</Button
                                >
                            </div>
                        </div>
                        <code dir="ltr" class="block text-xs break-all">{{
                            grant.presentation.scope.grantId
                        }}</code>
                    </div>
                </CardContent>
            </Card>
            <Card v-if="opened">
                <CardHeader
                    ><CardTitle class="flex items-center gap-2 text-base"
                        ><FileText class="size-5" />{{
                            t('Authenticated file')
                        }}</CardTitle
                    ><CardDescription>{{
                        t(
                            'All ciphertext chunks were authenticated before displaying or saving any content.',
                        )
                    }}</CardDescription></CardHeader
                >
                <CardContent class="space-y-3">
                    <p class="font-medium break-all">
                        {{ opened.details.name ?? t('Undisclosed filename') }}
                    </p>
                    <p
                        v-if="opened.details.description"
                        class="text-sm break-all whitespace-pre-wrap"
                    >
                        {{ opened.details.description }}
                    </p>
                    <p
                        v-if="opened.details.mime"
                        class="text-muted-foreground text-xs"
                    >
                        {{ opened.details.mime }}
                    </p>
                    <pre
                        v-if="opened.preview !== null"
                        class="bg-muted rounded-md p-3 text-sm break-all whitespace-pre-wrap"
                        >{{ opened.preview }}</pre>
                    <p v-else class="text-muted-foreground text-sm">
                        {{
                            t(
                                'Safe preview unavailable. Download is still possible.',
                            )
                        }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="url" as-child variant="outline"
                            ><a :href="url" download="demo-download.txt"
                                ><Download class="size-4" />{{
                                    t('Download')
                                }}</a
                            ></Button
                        >
                        <Button variant="outline" :disabled="busy" @click="copy"
                            ><Copy class="size-4" />{{
                                t('Test independent encrypted copy')
                            }}</Button
                        >
                        <Button variant="ghost" @click="clearOpened">{{
                            t('Close')
                        }}</Button>
                    </div>
                    <p v-if="copied" role="status" class="text-sm">
                        {{
                            t(
                                'Independent copy encrypted and verified with a new demo vault. Nothing was uploaded.',
                            )
                        }}
                    </p>
                </CardContent>
            </Card>
        </template>
    </div>
</template>

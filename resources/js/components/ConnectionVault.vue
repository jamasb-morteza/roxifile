<script setup lang="ts">
import { LockKeyhole, LockKeyholeOpen } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { useLocalization } from '@/composables/useLocalization';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    changeVaultPassword,
    createRecoveryKit,
    createVault,
    readRecoveryKit,
    unlockVault,
} from '@/lib/contentsEncryption';
import type { VaultContext, VaultEnvelope } from '@/lib/contentsEncryption';
import {
    browserLogoutEpoch,
    onBrowserCopiesChanged,
} from '@/lib/browserDownloads';
import { encryption } from '@/routes/telegram/connections';
import { store as confirmPassword } from '@/routes/password/confirm';
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import PasskeyVerify from '@/components/PasskeyVerify.vue';

const props = defineProps<{
    context: VaultContext;
    mode: string;
    envelope?: VaultEnvelope | null;
    canConfigure?: boolean;
    compact?: boolean;
}>();
const emit = defineEmits<{
    configured: [];
    unlocked: [key: CryptoKey];
    locked: [connectionId: number];
}>();
const { t } = useLocalization();
const popoverOpen = ref(false);
const password = ref('');
const scope = ref<'contents' | 'contents_and_metadata'>('contents');
const newPassword = ref('');
const useRecovery = ref(false);
const activeEnvelope = ref(props.envelope ?? null);
const previousEnvelope = ref<VaultEnvelope | null>(null);
const notice = ref('');
const error = ref('');
const busy = ref(false);
const unlocked = ref(false);
const recoverySecret = ref('');
const recoverySaved = ref(false);
const pendingEnvelope = ref<VaultEnvelope | null>(null);
const saving = ref(false);
const confirmationRequired = ref(false);
const accountPassword = ref('');
type PendingWrite = {
    envelope: VaultEnvelope;
    previous_envelope?: VaultEnvelope;
    scope?: 'contents' | 'contents_and_metadata';
    message: string;
};
const pendingWrite = ref<PendingWrite | null>(null);
let requestAbort: AbortController | null = null;
let generation = 0;
let logoutEpoch = browserLogoutEpoch(props.context.userId);
let unsubscribeBrowserCopies: (() => void) | undefined;

function setPopoverOpen(value: boolean): void {
    if (!value && busy.value) return;
    popoverOpen.value = value;
    if (!value) {
        generation++;
        password.value = '';
        useRecovery.value = false;
        error.value = '';
    }
}

function toggleCompactRecovery(): void {
    if (busy.value) return;
    generation++;
    useRecovery.value = !useRecovery.value;
    password.value = '';
    error.value = '';
}

function reset(): void {
    generation++;
    popoverOpen.value = false;
    if (props.compact) useRecovery.value = false;
    busy.value = false;
    password.value = '';
    newPassword.value = '';
    notice.value = '';
    error.value = '';
    previousEnvelope.value = null;
    recoverySecret.value = '';
    pendingEnvelope.value = null;
    recoverySaved.value = false;
    requestAbort?.abort();
    requestAbort = null;
    saving.value = false;
    confirmationRequired.value = false;
    accountPassword.value = '';
    pendingWrite.value = null;
    unlocked.value = false;
    emit('locked', props.context.connectionId);
}
watch(
    [() => props.context.userId, () => props.context.connectionId],
    (_current, previous) => {
        emit('locked', previous[1]);
        reset();
        activeEnvelope.value = props.envelope ?? null;
        logoutEpoch = browserLogoutEpoch(_current[0]);
    },
);
watch(
    () => props.envelope,
    (envelope) => {
        if (JSON.stringify(envelope) !== JSON.stringify(activeEnvelope.value)) {
            reset();
            activeEnvelope.value = envelope ?? null;
        }
    },
);
onBeforeUnmount(reset);
onMounted(() => {
    window.addEventListener('pagehide', reset);
    unsubscribeBrowserCopies = onBrowserCopiesChanged(() => {
        const currentLogoutEpoch = browserLogoutEpoch(props.context.userId);
        if (currentLogoutEpoch !== logoutEpoch) {
            logoutEpoch = currentLogoutEpoch;
            reset();
        }
    });
});
onBeforeUnmount(() => window.removeEventListener('pagehide', reset));
onBeforeUnmount(() => unsubscribeBrowserCopies?.());

async function prepare(): Promise<void> {
    const current = generation;
    error.value = '';
    busy.value = true;
    try {
        const vault = await createVault(password.value, props.context);
        if (current !== generation) return;
        pendingEnvelope.value = vault.envelope;
        recoverySecret.value = vault.recoverySecret;
    } catch (reason) {
        if (current !== generation) return;
        error.value =
            reason instanceof Error
                ? reason.message
                : 'Encryption setup failed.';
    } finally {
        if (current === generation) {
            password.value = '';
            busy.value = false;
        }
    }
}

function downloadRecovery(): void {
    const blob = new Blob(
        [
            JSON.stringify(
                {
                    format: 'roxifile-recovery-v1',
                    ...props.context,
                    recoverySecret: recoverySecret.value,
                    envelope: pendingEnvelope.value,
                },
                null,
                2,
            ),
        ],
        { type: 'application/json' },
    );
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = `roxifile-recovery-${props.context.connectionId}.json`;
    anchor.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function csrf(): string {
    return decodeURIComponent(
        document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '',
    );
}

async function postJson(path: string, data: object, signal: AbortSignal): Promise<Response> {
    return fetch(path, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        redirect: 'error',
        signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': csrf(),
        },
        body: JSON.stringify(data),
    });
}

async function submitPending(): Promise<void> {
    const write = pendingWrite.value;
    if (!write || saving.value) return;
    const current = generation;
    const controller = new AbortController();
    requestAbort = controller;
    saving.value = true;
    error.value = '';
    try {
        const { message, ...payload } = write;
        const response = await postJson(encryption(props.context.connectionId).url, payload, controller.signal);
        if (current !== generation) return;
        if (response.status === 423) {
            confirmationRequired.value = true;
            return;
        }
        if (!response.ok) {
            const result = await response.json().catch(() => ({}));
            if (current !== generation) return;
            error.value = response.status === 422
                ? Object.values(result.errors ?? {}).flat().join(' ') || 'Invalid vault material.'
                : 'Could not save vault credentials. Check your connection and try again.';
            return;
        }
        activeEnvelope.value = write.envelope;
        reset();
        notice.value = message;
        emit('configured');
    } catch {
        if (current === generation)
            error.value = 'Could not save vault credentials. Check your connection and try again.';
    } finally {
        if (current === generation) {
            saving.value = false;
            requestAbort = null;
        }
    }
}

async function confirmAccount(): Promise<void> {
    if (!confirmationRequired.value || !pendingWrite.value || saving.value || !accountPassword.value) return;
    const current = generation;
    const controller = new AbortController();
    requestAbort = controller;
    saving.value = true;
    error.value = '';
    try {
        const response = await postJson(confirmPassword().url, { password: accountPassword.value }, controller.signal);
        if (current !== generation) return;
        if (!response.ok) {
            error.value = response.status === 429 ? t('Too many confirmation attempts. Try again later.') : t('Account password confirmation failed.');
            return;
        }
        confirmationRequired.value = false;
    } catch {
        if (current === generation) error.value = t('Account password confirmation failed.');
        return;
    } finally {
        if (current === generation) {
            accountPassword.value = '';
            saving.value = false;
            requestAbort = null;
        }
    }
    if (current === generation) await submitPending();
}

async function confirmedWithPasskey(): Promise<void> {
    if (!confirmationRequired.value || !pendingWrite.value || saving.value) return;
    accountPassword.value = '';
    confirmationRequired.value = false;
    await submitPending();
}

async function configure(): Promise<void> {
    if (!pendingEnvelope.value || !recoverySaved.value || saving.value || confirmationRequired.value)
        return;
    pendingWrite.value = {
        envelope: pendingEnvelope.value,
        scope: props.mode === 'none' ? scope.value : undefined,
        previous_envelope: previousEnvelope.value ?? undefined,
        message: 'Vault credentials saved. Unlock with your current credentials.',
    };
    await submitPending();
}

async function unlock(): Promise<void> {
    if (!activeEnvelope.value || busy.value || saving.value || confirmationRequired.value) return;
    busy.value = true;
    const current = generation;
    error.value = '';
    try {
        const key = await unlockVault(
            activeEnvelope.value,
            password.value,
            props.context,
            useRecovery.value,
        );
        if (current !== generation) return;
        unlocked.value = true;
        if (props.compact) {
            popoverOpen.value = false;
            useRecovery.value = false;
        }
        emit('unlocked', key);
    } catch (reason) {
        if (current !== generation) return;
        error.value =
            reason instanceof Error ? reason.message : 'Unlock failed.';
    } finally {
        if (current === generation) {
            password.value = '';
            busy.value = false;
        }
    }
}
async function importRecovery(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    const current = generation;
    input.value = '';
    if (!file) return;
    error.value = '';
    try {
        if (file.size > 16384)
            throw new Error('This is not a RoxiFile recovery file.');
        const contents = await file.text();
        if (current !== generation) return;
        password.value = readRecoveryKit(contents, props.context);
        useRecovery.value = true;
    } catch (reason) {
        if (current !== generation) return;
        password.value = '';
        error.value =
            reason instanceof Error ? reason.message : 'Invalid recovery file.';
    }
}

async function prepareRecovery(): Promise<void> {
    if (!activeEnvelope.value || busy.value || saving.value || confirmationRequired.value) return;
    const current = generation;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const original = activeEnvelope.value;
        const kit = await createRecoveryKit(
            original,
            password.value,
            props.context,
            useRecovery.value,
        );
        if (current !== generation) return;
        previousEnvelope.value = original;
        pendingEnvelope.value = kit.envelope;
        recoverySecret.value = kit.recoverySecret;
        recoverySaved.value = false;
    } catch (reason) {
        if (current !== generation) return;
        error.value =
            reason instanceof Error
                ? reason.message
                : 'Recovery export failed.';
    } finally {
        if (current === generation) {
            password.value = '';
            busy.value = false;
        }
    }
}

async function changePassword(): Promise<void> {
    if (!activeEnvelope.value || busy.value || saving.value || confirmationRequired.value) return;
    const current = generation;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const original = activeEnvelope.value;
        const replacement = await changeVaultPassword(
            original,
            password.value,
            newPassword.value,
            props.context,
            useRecovery.value,
        );
        if (current !== generation) return;
        pendingWrite.value = {
            envelope: replacement,
            previous_envelope: original,
            message: 'Vault password changed. Existing files and your saved recovery key still work.',
        };
        await submitPending();
    } catch (reason) {
        if (current !== generation) return;
        error.value =
            reason instanceof Error
                ? reason.message
                : 'Password change failed.';
    } finally {
        if (current === generation) {
            password.value = '';
            newPassword.value = '';
            busy.value = false;
        }
    }
}
</script>

<template>
    <PopoverRoot
        v-if="compact && mode !== 'none'"
        :open="popoverOpen"
        @update:open="setPopoverOpen"
    >
        <PopoverTrigger as-child>
            <Button
                type="button"
                variant="outline"
                size="icon-sm"
                class="data-[state=open]:bg-accent"
                :class="unlocked ? 'text-emerald-500' : 'text-amber-500'"
                :title="unlocked ? t('Vault unlocked') : t('Vault locked')"
                :aria-label="unlocked ? t('Vault unlocked') : t('Vault locked')"
                :data-vault-state="unlocked ? 'unlocked' : 'locked'"
                data-test="vault-toolbar-trigger"
            >
                <LockKeyholeOpen v-if="unlocked" class="size-4" />
                <LockKeyhole v-else class="size-4" />
            </Button>
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                align="start"
                :side-offset="6"
                :collision-padding="8"
                :aria-label="unlocked ? t('Vault unlocked') : t('Vault locked')"
                class="bg-popover text-popover-foreground z-50 w-72 max-w-[calc(100vw-1rem)] rounded-lg border p-3 shadow-lg"
                data-test="vault-toolbar-popover"
                @escape-key-down="
                    (event) => {
                        if (busy) event.preventDefault();
                    }
                "
                @interact-outside="
                    (event) => {
                        if (busy) event.preventDefault();
                    }
                "
            >
                <div class="space-y-2">
                    <div class="flex items-center gap-2 text-sm font-medium">
                        <LockKeyholeOpen
                            v-if="unlocked"
                            class="size-4 text-emerald-500"
                        />
                        <LockKeyhole v-else class="size-4 text-amber-500" />
                        {{ unlocked ? t('Vault unlocked') : t('Vault locked') }}
                    </div>
                    <Button
                        v-if="unlocked"
                        type="button"
                        size="sm"
                        variant="outline"
                        class="w-full"
                        :title="t('Lock vault and cancel local transfers')"
                        data-test="vault-toolbar-lock"
                        @click="reset"
                    >
                        <LockKeyhole class="size-4" />{{ t('Lock') }}
                    </Button>
                    <form
                        v-else-if="activeEnvelope"
                        class="space-y-2"
                        @submit.prevent="unlock"
                    >
                        <Label :for="`vault-unlock-${context.connectionId}`">{{
                            useRecovery
                                ? t('Recovery key')
                                : t('Vault password')
                        }}</Label>
                        <Input
                            :id="`vault-unlock-${context.connectionId}`"
                            v-model="password"
                            type="password"
                            autocomplete="off"
                            :disabled="busy"
                            class="h-8"
                        />
                        <Button
                            type="submit"
                            size="sm"
                            class="w-full"
                            :disabled="busy || !password"
                            data-test="vault-toolbar-unlock"
                        >
                            {{ busy ? t('Unlocking…') : t('Unlock') }}
                        </Button>
                        <button
                            type="button"
                            class="text-muted-foreground hover:text-foreground text-xs underline-offset-2 hover:underline"
                            :disabled="busy"
                            @click="toggleCompactRecovery"
                        >
                            {{
                                useRecovery
                                    ? t('Vault password')
                                    : t('Recovery key')
                            }}
                        </button>
                        <template v-if="useRecovery">
                            <Label
                                :for="`vault-import-${context.connectionId}`"
                                class="text-xs"
                                >{{ t('Import recovery file') }}</Label
                            >
                            <input
                                :id="`vault-import-${context.connectionId}`"
                                type="file"
                                accept=".json,application/json"
                                :disabled="busy"
                                class="w-full min-w-0 text-xs"
                                @change="importRecovery"
                            />
                        </template>
                    </form>
                    <p v-else role="alert" class="text-destructive text-sm">
                        {{
                            t(
                                'Vault material is unavailable. Reload this page.',
                            )
                        }}
                    </p>
                    <p
                        v-if="error"
                        role="alert"
                        class="text-destructive text-xs"
                    >
                        {{ error }}
                    </p>
                </div>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
    <section
        v-else-if="mode !== 'none' || canConfigure"
        class="flex w-full max-w-full min-w-0 flex-col gap-3 rounded-lg border p-3 break-words sm:p-4 [&_button]:h-auto [&_button]:min-h-9 [&_button]:whitespace-normal"
        aria-label="Connection encryption"
    >
        <template v-if="confirmationRequired">
            <p class="font-medium">{{ t('Confirm account identity') }}</p>
            <p class="text-muted-foreground text-sm">
                {{ t('Confirm your RoxiFile account to save vault credentials. Your vault password and recovery key stay on this device.') }}
            </p>
            <PasskeyVerify
                :routes="{ options: confirmOptions(), submit: confirmStore() }"
                :label="t('Confirm with passkey')"
                :separator="t('Or confirm with password')"
                :disabled="saving"
                stay-on-page
                @confirmed="confirmedWithPasskey"
            />
            <form class="space-y-2" @submit.prevent="confirmAccount">
                <Label :for="`vault-account-password-${context.connectionId}`">{{ t('Account password') }}</Label>
                <Input :id="`vault-account-password-${context.connectionId}`" v-model="accountPassword" type="password" autocomplete="current-password" :disabled="saving" />
                <Button type="submit" :disabled="saving || !accountPassword">{{ t('Confirm account') }}</Button>
            </form>
            <Button type="button" variant="ghost" :disabled="saving" @click="reset">{{ t('Cancel') }}</Button>
        </template>
        <template v-else-if="mode === 'none'">
            <p class="font-medium">Enable device encryption (preview)</p>
            <p class="text-muted-foreground text-sm">
                Files are encrypted on this device. Contents-only encryption
                leaves names, types, tags and descriptions readable. Contents
                and metadata encryption protects those fields too; folder names
                and hierarchy, ciphertext sizes and transfer timing remain
                readable in both scopes. A compromised device or replaced web
                client can read unlocked files. Use a separate vault password;
                resetting your account password cannot recover this vault. Keep
                your recovery key safe. Encryption cannot be changed after
                setup; ordinary connections also lock their mode on the first
                upload. Keep the recovery file outside this browser.
            </p>
            <template v-if="!pendingEnvelope">
                <Label :for="`vault-scope-${context.connectionId}`"
                    >Encryption scope</Label
                >
                <select
                    :id="`vault-scope-${context.connectionId}`"
                    v-model="scope"
                    class="bg-background w-full max-w-full min-w-0 rounded-md border p-2 text-sm"
                    :disabled="busy"
                >
                    <option value="contents">Contents only</option>
                    <option value="contents_and_metadata">
                        Contents and metadata
                    </option>
                </select>
                <Label :for="`vault-password-${context.connectionId}`"
                    >Separate vault password (12+ characters)</Label
                >
                <Input
                    :id="`vault-password-${context.connectionId}`"
                    v-model="password"
                    type="password"
                    autocomplete="new-password"
                    :disabled="busy"
                />
                <Button type="button" :disabled="busy" @click="prepare">{{
                    busy ? 'Preparing…' : 'Prepare encryption'
                }}</Button>
            </template>
            <template v-else>
                <p class="text-sm">
                    Save the recovery file before enabling encryption. Losing
                    both credentials means losing your files.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    @click="downloadRecovery"
                    >Download recovery key</Button
                >
                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="recoverySaved" type="checkbox" />I saved
                    the recovery file safely.</label
                >
                <Button
                    type="button"
                    :disabled="!recoverySaved || saving"
                    @click="configure"
                    >Enable encryption</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="saving"
                    @click="reset"
                    >Cancel</Button
                >
            </template>
        </template>
        <template v-else>
            <p class="font-medium">
                {{
                    mode === 'contents_and_metadata'
                        ? 'Contents and metadata encrypted'
                        : 'Contents encrypted'
                }}
                ·
                {{ unlocked ? 'Unlocked on this page' : 'Locked' }}
            </p>
            <template v-if="activeEnvelope && !pendingEnvelope">
                <Label :for="`vault-credential-type-${context.connectionId}`"
                    >Unlock using</Label
                >
                <select
                    :id="`vault-credential-type-${context.connectionId}`"
                    v-model="useRecovery"
                    :disabled="busy || saving"
                    class="bg-background w-full max-w-full min-w-0 rounded-md border p-2 text-sm"
                    @change="password = ''"
                >
                    <option :value="false">Vault password</option>
                    <option :value="true">Recovery key</option>
                </select>
                <Label :for="`vault-unlock-${context.connectionId}`">{{
                    useRecovery ? 'Recovery key' : 'Vault password'
                }}</Label>
                <Input
                    :id="`vault-unlock-${context.connectionId}`"
                    v-model="password"
                    type="password"
                    autocomplete="off"
                    :disabled="busy || saving"
                    @keydown.enter.prevent="unlock"
                />
                <Label :for="`vault-import-${context.connectionId}`"
                    >Or import your saved recovery file</Label
                >
                <input
                    :id="`vault-import-${context.connectionId}`"
                    type="file"
                    accept=".json,application/json"
                    :disabled="busy || saving"
                    class="w-full max-w-full min-w-0 text-sm"
                    @change="importRecovery"
                />
                <Button
                    v-if="!unlocked"
                    type="button"
                    :disabled="busy || saving"
                    @click="unlock"
                    >{{ busy ? 'Unlocking…' : 'Unlock on this device' }}</Button
                >
                <Label :for="`vault-new-password-${context.connectionId}`"
                    >New vault password (12+ characters)</Label
                >
                <Input
                    :id="`vault-new-password-${context.connectionId}`"
                    v-model="newPassword"
                    type="password"
                    autocomplete="new-password"
                    :disabled="busy || saving"
                />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="
                        busy || saving || !password || !newPassword
                    "
                    @click="changePassword"
                    >Change vault password</Button
                >
                <Button
                    type="button"
                    variant="outline"
                    :disabled="busy || saving || !password"
                    @click="prepareRecovery"
                    >Prepare replacement recovery key</Button
                >
            </template>
            <template v-if="pendingEnvelope">
                <p class="text-sm">
                    Save this replacement recovery file, then activate it. Your
                    previous recovery key will no longer unlock the current
                    vault.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    @click="downloadRecovery"
                    >Download recovery key</Button
                >
                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="recoverySaved" type="checkbox" />I saved
                    the replacement recovery file safely.</label
                >
                <Button
                    type="button"
                    :disabled="!recoverySaved || saving"
                    @click="configure"
                    >Activate replacement recovery key</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="saving"
                    @click="reset"
                    >Cancel</Button
                >
            </template>
            <p
                v-if="!activeEnvelope"
                role="alert"
                class="text-destructive text-sm"
            >
                Vault material is unavailable. Reload this page. An account
                password reset cannot restore missing vault material.
            </p>
            <Button
                v-if="unlocked"
                :disabled="saving"
                type="button"
                variant="outline"
                @click="reset"
                >Lock vault and cancel local transfers</Button
            >
            <p class="text-muted-foreground text-sm">
                Keys stay in page memory. Leaving this page locks the vault.
                Your account password cannot unlock or recover this vault.
                Losing both vault credentials means losing access to your files.
                Changing credentials cannot revoke old credentials or ciphertext
                that someone already retained.
            </p>
        </template>
        <p v-if="notice" role="status" class="text-sm">{{ notice }}</p>
        <p v-if="error" role="alert" class="text-destructive text-sm">
            {{ error }}
        </p>
    </section>
</template>

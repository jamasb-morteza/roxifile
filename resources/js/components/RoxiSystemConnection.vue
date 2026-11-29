<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { CheckCircle2, LogIn } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import CardInfoPopover from '@/components/CardInfoPopover.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { confirm as confirmRoxiLogin } from '@/routes/telegram/roxi';
import * as roxiLoginRoutes from '@/routes/telegram/roxi/login';

type RoxiLoginStep = 'awaiting_phone' | 'awaiting_code' | 'awaiting_password' | 'connected';
type RoxiLoginResponse = { step: RoxiLoginStep };
const props = defineProps<{
    roxi_username: string | null;
    roxi_login_step: RoxiLoginStep | null;
    roxi_login_open: boolean;
    roxi_signed_in: boolean;
    workerRunning?: boolean;
    fromConnections?: boolean;
    compact?: boolean;
}>();
const emit = defineEmits<{ connected: [] }>();

const signedIn = ref(props.roxi_signed_in);
watch(() => props.roxi_signed_in, value => { signedIn.value = value; });
const roxiLoginStep = ref<RoxiLoginStep>(
    props.roxi_login_step === 'connected' ? 'awaiting_phone' : (props.roxi_login_step ?? 'awaiting_phone'),
);
const roxiLoginOpen = ref(
    props.roxi_login_open ||
        roxiLoginStep.value === 'awaiting_code' ||
        roxiLoginStep.value === 'awaiting_password',
);
const roxiPhoneForm = useHttp<{ phone: string }, RoxiLoginResponse>({
    phone: '',
});
const roxiCodeForm = useHttp<{ code: string }, RoxiLoginResponse>({ code: '' });
const roxiPasswordForm = useHttp<{ password: string }, RoxiLoginResponse>({
    password: '',
});
const roxiCancelForm = useHttp<Record<string, never>, RoxiLoginResponse>();
const roxiLoginProcessing = computed(
    () =>
        roxiPhoneForm.processing ||
        roxiCodeForm.processing ||
        roxiPasswordForm.processing ||
        roxiCancelForm.processing,
);

watch(
    () => props.roxi_login_open,
    (open) => {
        if (open) {
            if (roxiLoginStep.value === 'connected') roxiLoginStep.value = 'awaiting_phone';
            roxiLoginOpen.value = true;
        }
    },
);
watch(
    () => props.roxi_login_step,
    (step) => {
        if (step) {
            roxiLoginStep.value = step === 'connected' ? 'awaiting_phone' : step;
            roxiLoginOpen.value =
                props.roxi_login_open ||
                step === 'awaiting_code' ||
                step === 'awaiting_password';
        }
    },
);

function openRoxiLogin(): void {
    router.get(confirmRoxiLogin.url({ query: props.fromConnections ? { from: 'connections' } : {} }));
}

function updateRoxiLoginStep(response: RoxiLoginResponse): void {
    roxiLoginStep.value = response.step;
    if (response.step !== 'connected') signedIn.value = false;

    if (response.step === 'connected') {
        roxiLoginOpen.value = false;
        signedIn.value = true;
        toast.success('The configured Roxi Telegram account is connected.');
        emit('connected');
    }
}

function showRoxiLoginError(response: { data: unknown }): false {
    const body = response.data as { message?: string } | null;
    toast.error(
        body?.message ?? 'Could not sign in to the Roxi Telegram account.',
    );

    router.reload({ only: ['roxi_login_step', 'roxi_signed_in'] });
    return false;
}

function requestRoxiLoginCode(): void {
    roxiPhoneForm.post(roxiLoginRoutes.phone.url(), {
        onSuccess: (response) => {
            roxiPhoneForm.reset('phone');
            updateRoxiLoginStep(response);
        },
        onHttpException: showRoxiLoginError,
    });
}

function submitRoxiLoginCode(): void {
    roxiCodeForm.post(roxiLoginRoutes.code.url(), {
        onSuccess: (response) => {
            roxiCodeForm.reset('code');
            updateRoxiLoginStep(response);
        },
        onHttpException: (response) => {
            roxiCodeForm.reset('code');
            return showRoxiLoginError(response);
        },
    });
}

function submitRoxiLoginPassword(): void {
    roxiPasswordForm.post(roxiLoginRoutes.password.url(), {
        onSuccess: (response) => {
            roxiPasswordForm.reset('password');
            updateRoxiLoginStep(response);
        },
        onHttpException: (response) => {
            roxiPasswordForm.reset('password');
            return showRoxiLoginError(response);
        },
    });
}

function cancelRoxiLogin(): void {
    roxiCancelForm.post(roxiLoginRoutes.cancel.url(), {
        onSuccess: (response) => {
            roxiCodeForm.reset('code');
            roxiPasswordForm.reset('password');
            roxiPhoneForm.reset('phone');
            roxiLoginStep.value = response.step;
            roxiLoginOpen.value = false;
        },
        onHttpException: showRoxiLoginError,
    });
}

</script>

<template>
    <Card :class="compact ? 'gap-2 py-3' : undefined" data-test="roxi-system-connection">
        <CardHeader :class="compact ? 'px-4' : undefined">
            <div v-if="compact" class="flex items-center justify-between gap-2">
                <CardTitle class="flex min-w-0 items-center gap-2 text-sm"><LogIn class="size-4 shrink-0" /> Roxi Telegram account</CardTitle>
                <div class="flex shrink-0 items-center gap-1">
                    <Button v-if="props.roxi_username && !signedIn && !roxiLoginOpen" size="icon-sm" :disabled="roxiLoginProcessing || workerRunning" @click="openRoxiLogin" aria-label="Connect Telegram account" title="Connect Telegram account" data-test="roxi-login-open"><LogIn class="size-4" /></Button>
                    <CardInfoPopover title="Roxi account details" v-slot="{ close }">
                        <div class="space-y-3">
                            <p class="text-muted-foreground text-xs">System MTProto connection used by the Roxi worker. Check worker health to confirm the live session.</p>
                            <p v-if="!props.roxi_username" class="text-muted-foreground text-xs">Set <code>TELEGRAM_ROXI_USERNAME</code> before signing in.</p>
                            <Button v-if="props.roxi_username && !roxiLoginOpen" size="sm" variant="outline" class="w-full" :disabled="workerRunning || roxiLoginProcessing" @click="close(); openRoxiLogin"><LogIn class="size-4" /> {{ signedIn ? 'Verify or reconnect' : 'Connect Telegram account' }}</Button>
                            <p v-if="workerRunning" class="text-muted-foreground text-xs">Stop the worker before reconnecting.</p>
                            <p v-else class="text-muted-foreground text-xs">Sign-in requires password or passkey confirmation.</p>
                            <slot name="details" />
                        </div>
                    </CardInfoPopover>
                </div>
            </div>
            <template v-else>
            <CardTitle class="flex items-center gap-2 text-base">
                <LogIn class="size-4" />
                Roxi Telegram account
            </CardTitle>
            <CardDescription>
                Sign in to the system MTProto connection used by the Roxi worker.
            </CardDescription>
            </template>
        </CardHeader>
        <CardContent :class="compact ? 'space-y-2 px-4' : 'space-y-4'">
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <span v-if="!compact" class="text-muted-foreground"
                    >Configured account:</span
                >
                <code v-if="props.roxi_username" class="max-w-full truncate text-xs"
                    >@{{ props.roxi_username }}</code
                >
                <Badge
                    v-if="signedIn && !roxiLoginOpen"
                    variant="secondary"
                >
                    <CheckCircle2 class="size-3" />
                    Signed in
                </Badge>
                <Badge v-else variant="outline">{{ roxiLoginOpen ? 'Signing in' : 'Not signed in' }}</Badge>
                <slot name="summary" />
            </div>

            <p
                v-if="!props.roxi_username && !compact"
                class="text-muted-foreground text-sm"
            >
                Set <code>TELEGRAM_ROXI_USERNAME</code> before signing in.
            </p>

            <div
                v-else-if="signedIn && !roxiLoginOpen && !compact"
                class="space-y-3"
            >
                <p class="text-muted-foreground text-sm">
                    The account was signed in. Check worker health to confirm the live session.
                </p>
                <Button v-if="!workerRunning" variant="outline" @click="openRoxiLogin">Verify or reconnect account</Button>
            </div>

            <div v-else-if="!roxiLoginOpen && !compact">
                <Button
                    data-test="roxi-login-open"
                    :disabled="roxiLoginProcessing || workerRunning"
                    @click="openRoxiLogin"
                >
                    <LogIn class="size-4" />
                    Connect Telegram account
                </Button>
                <p class="text-muted-foreground mt-2 text-xs">
                    RoxiFile will ask you to confirm your password or
                    passkey first.
                </p>
            </div>

            <form
                v-else-if="props.roxi_username && roxiLoginOpen && roxiLoginStep === 'awaiting_phone'"
                class="max-w-md space-y-3"
                @submit.prevent="requestRoxiLoginCode"
            >
                <div class="grid gap-2">
                    <Label for="roxi-phone">Telegram phone number</Label>
                    <Input
                        id="roxi-phone"
                        v-model="roxiPhoneForm.phone"
                        type="tel"
                        autocomplete="tel"
                        placeholder="+12345678900"
                        required
                        :disabled="roxiLoginProcessing"
                    />
                    <InputError :message="roxiPhoneForm.errors.phone" />
                </div>
                <Button type="submit" :disabled="roxiLoginProcessing">
                    {{
                        roxiPhoneForm.processing
                            ? 'Sending code…'
                            : 'Send Telegram code'
                    }}
                </Button>
            </form>

            <form
                v-else-if="props.roxi_username && roxiLoginOpen && roxiLoginStep === 'awaiting_code'"
                class="max-w-md space-y-3"
                @submit.prevent="submitRoxiLoginCode"
            >
                <p class="text-muted-foreground text-sm">
                    Enter the login code Telegram sent to the account’s
                    phone.
                </p>
                <div class="grid gap-2">
                    <Label for="roxi-code">Telegram login code</Label>
                    <Input
                        id="roxi-code"
                        v-model="roxiCodeForm.code"
                        autocomplete="one-time-code"
                        inputmode="numeric"
                        required
                        :disabled="roxiLoginProcessing"
                    />
                    <InputError :message="roxiCodeForm.errors.code" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="roxiLoginProcessing">
                        {{
                            roxiCodeForm.processing
                                ? 'Checking code…'
                                : 'Continue'
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="roxiLoginProcessing"
                        @click="cancelRoxiLogin"
                    >
                        Cancel sign-in
                    </Button>
                </div>
            </form>

            <form
                v-else-if="props.roxi_username && roxiLoginOpen && roxiLoginStep === 'awaiting_password'"
                class="max-w-md space-y-3"
                @submit.prevent="submitRoxiLoginPassword"
            >
                <p class="text-muted-foreground text-sm">
                    This Telegram account has two-step verification enabled.
                </p>
                <div class="grid gap-2">
                    <Label for="roxi-password"
                        >Telegram two-step verification password</Label
                    >
                    <Input
                        id="roxi-password"
                        v-model="roxiPasswordForm.password"
                        type="password"
                        autocomplete="off"
                        required
                        :disabled="roxiLoginProcessing"
                    />
                    <InputError
                        :message="roxiPasswordForm.errors.password"
                    />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="roxiLoginProcessing">
                        {{
                            roxiPasswordForm.processing
                                ? 'Verifying…'
                                : 'Finish sign-in'
                        }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="roxiLoginProcessing"
                        @click="cancelRoxiLogin"
                    >
                        Cancel sign-in
                    </Button>
                </div>
            </form>
            <slot />
        </CardContent>
    </Card>
</template>

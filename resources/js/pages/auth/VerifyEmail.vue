<script setup lang="ts">
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useLocalization } from '@/composables/useLocalization';
import { logoutBrowserCopies } from '@/lib/browserDownloads';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';
import InputError from '@/components/InputError.vue';

const { t } = useLocalization();

defineOptions({
    layout: {
        title: 'Email verification',
        description:
            'Verify your email address to use sharing and collaboration.',
    },
});

const logoutError = ref('');
const page = usePage();
async function signOut(): Promise<void> {
    try {
        const release = await logoutBrowserCopies(Number(page.props.auth.user.id), true);
        router.flushAll();
        router.post(logout.url(), {}, { onFinish: () => release?.() });
    } catch {
        logoutError.value =
            t('Browser copies could not be cleared. Retry logout.');
    }
}
defineProps<{
    status?: string;
    mailAvailable: boolean;
}>();
</script>

<template>
    <Head :title="t('Email verification')" />

    <div
        v-if="status === 'verification-link-sent'"
        class="mb-4 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-center text-sm font-medium text-emerald-600 dark:text-emerald-400"
    >
        {{ t('A new verification link has been sent to the email address you provided during registration.') }}
    </div>

    <Form
        v-bind="send.form()"
        class="space-y-6 text-center"
        v-slot="{ processing, errors }"
    >
        <p v-if="!mailAvailable" class="text-muted-foreground text-sm">{{ t('Email delivery is not configured. Ask an administrator to verify your account.') }}</p>
        <InputError :message="errors.email" />
        <Button v-if="mailAvailable" :disabled="processing" variant="secondary">
            <Spinner v-if="processing" />
            {{ t('Resend verification email') }}
        </Button>

        <div class="flex flex-wrap justify-center gap-3 text-sm">
            <Link href="/dashboard" class="underline">{{ t('Dashboard') }}</Link>
            <Link href="/settings/profile" class="underline">{{ t('Profile settings') }}</Link>
            <Link v-if="page.props.auth.user.is_super_admin" href="/settings/users" class="underline">{{ t('Users') }}</Link>
            <Link v-if="page.props.auth.user.is_super_admin" href="/settings/mail" class="underline">{{ t('Email / SMTP') }}</Link>
        </div>
        <p v-if="logoutError" role="alert">{{ logoutError }}</p>
        <button
            type="button"
            @click="signOut"
            class="mx-auto block text-sm underline"
        >
            {{ t('Log out') }}
        </button>
    </Form>
</template>

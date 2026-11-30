<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, watch } from 'vue';
import {
    activateBrowserAccount,
    browserCatalogAvailable,
    reconcileBrowserCopies,
} from '@/lib/browserDownloads';
import { validScope } from '@/lib/browserStorageAccount';
import { startForegroundPinSync } from '@/lib/offlinePinTransfer';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { BreadcrumbItem } from '@/types';

const page = usePage();
function reconcile(): void {
    const id = page.props.auth.user?.id;
    if (id && browserCatalogAvailable())
        void reconcileBrowserCopies(Number(id)).catch(() => {});
}
let stopPins: (() => void) | undefined;
onMounted(() => {
    stopPins = startForegroundPinSync(() =>
        page.props.auth.user?.id ? Number(page.props.auth.user.id) : null,
    );
    reconcile();
    window.addEventListener('focus', reconcile);
});
onUnmounted(() => {
    stopPins?.();
    window.removeEventListener('focus', reconcile);
});
let activation = 0;
watch(
    [
        () => page.props.auth.user?.id,
        () =>
            validScope(page.props.offlineScope)
                ? page.props.offlineScope.instance
                : null,
        () =>
            validScope(page.props.offlineScope)
                ? page.props.offlineScope.account
                : null,
    ],
    async ([id, instance, identity]) => {
        const scope = { instance, account: identity };
        const ticket = ++activation;
        if (!id || !validScope(scope)) return;
        try {
            await activateBrowserAccount(
                Number(id),
                scope,
                () =>
                    ticket === activation &&
                    Number(page.props.auth.user?.id) === Number(id),
            );
            if (ticket === activation) reconcile();
        } catch {
            // Scope mismatch or unavailable storage must not prevent online use.
        }
    },
    { immediate: true },
);
onUnmounted(() => {
    activation++;
});

const { breadcrumbs = [] } = defineProps<{
    breadcrumbs?: BreadcrumbItem[];
}>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <slot />
    </AppLayout>
</template>

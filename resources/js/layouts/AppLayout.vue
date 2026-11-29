<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, watch } from 'vue';
import {
    setBrowserAccount,
    browserCatalogAvailable,
    reconcileBrowserCopies,
} from '@/lib/browserDownloads';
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
watch(
    () => page.props.auth.user?.id,
    (id) => {
        if (id) {
            try {
                setBrowserAccount(Number(id));
            } catch {
                /* Browser downloads report storage restrictions in their own UI. */
            }
        }
    },
    { immediate: true },
);

const { breadcrumbs = [] } = defineProps<{
    breadcrumbs?: BreadcrumbItem[];
}>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <slot />
    </AppLayout>
</template>

<script setup lang="ts">
import { Pin, PinOff } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import {
    pinChanged,
    readPins,
    setOfflinePin,
    type PinKind,
} from '@/lib/offlinePinState';
import { browserCatalogAvailable } from '@/lib/browserDownloads';
import { toast } from 'vue-sonner';
import type { TranslationKey } from '@/lib/localization.js';

const props = withDefaults(
    defineProps<{
        account: number;
        kind: PinKind;
        id: number;
        compact?: boolean;
    }>(),
    { compact: false },
);
const { t } = useLocalization();
const pinned = ref(false);
const busy = ref(false);
const supported = ref(false);
const label = computed(() =>
    t(pinned.value ? 'Unpin offline selection' : 'Pin for offline sync'),
);
function refresh(): void {
    supported.value = browserCatalogAvailable();
    try {
        pinned.value = readPins(props.account).pins.some(
            (pin) => pin.kind === props.kind && pin.id === props.id,
        );
    } catch {
        pinned.value = false;
    }
}
async function toggle(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    try {
        await setOfflinePin(props.account, props.kind, props.id, !pinned.value);
        refresh();
    } catch (cause) {
        toast.error(
            t(
                (cause instanceof Error
                    ? cause.message
                    : 'Offline pin settings are invalid.') as TranslationKey,
            ),
        );
    } finally {
        busy.value = false;
    }
}
watch(() => [props.account, props.kind, props.id], refresh);
onMounted(() => {
    refresh();
    window.addEventListener(pinChanged, refresh);
    window.addEventListener('storage', refresh);
    window.addEventListener('roxifile-browser-copies',refresh);
});
onUnmounted(() => {
    window.removeEventListener(pinChanged, refresh);
    window.removeEventListener('storage', refresh);
    window.removeEventListener('roxifile-browser-copies',refresh);
});
</script>
<template>
    <Button
        v-if="supported"
        type="button"
        :size="compact ? 'icon' : 'sm'"
        :variant="pinned ? 'secondary' : 'ghost'"
        :aria-label="label"
        :title="label"
        :aria-pressed="pinned"
        :disabled="busy"
        @click.stop="toggle"
    >
        <PinOff v-if="pinned" class="size-4" /><Pin v-else class="size-4" />
        <span v-if="!compact">{{ label }}</span>
    </Button>
</template>

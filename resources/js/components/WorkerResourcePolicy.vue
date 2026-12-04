<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { useHttp } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import * as routes from '@/routes/settings/connections';

type Mode = 'manual' | 'adaptive';
const { t } = useLocalization();
const mode = ref<Mode | null>(null);
const loading = ref(false);
const failed = ref(false);
const form = useHttp<{ mode: Mode }>({ mode: 'manual' });
let request: AbortController | undefined;
const url = routes.index.url() + '/resource-mode';

async function refresh(): Promise<void> {
    request?.abort();
    const controller = new AbortController();
    request = controller;
    loading.value = true;
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
        if (!response.ok) throw new Error('Policy unavailable');
        const result = await response.json();
        if (result.mode !== 'manual' && result.mode !== 'adaptive') throw new Error('Invalid policy');
        if (request === controller) { mode.value = result.mode; failed.value = false; }
    } catch {
        if (request === controller) { mode.value = null; failed.value = true; }
    } finally {
        clearTimeout(timeout);
        if (request === controller) loading.value = false;
    }
}

function save(next: Mode): void {
    if (mode.value === null || mode.value === next || form.processing) return;
    form.mode = next;
    form.put(url, {
        onSuccess: () => { void refresh(); },
        onHttpException: () => { failed.value = true; return false; },
    });
}
onMounted(() => { void refresh(); });
onUnmounted(() => { request?.abort(); request = undefined; });
</script>

<template>
    <Card class="gap-3 py-3" data-test="worker-resource-policy">
        <CardHeader class="px-4"><CardTitle class="text-sm">{{ t('Worker resource policy') }}</CardTitle></CardHeader>
        <CardContent class="space-y-2 px-4 text-xs">
            <div class="flex flex-wrap gap-2">
                <Button size="sm" :variant="mode === 'manual' ? 'default' : 'outline'" :aria-pressed="mode === 'manual'" :disabled="loading || form.processing || mode === null" @click="save('manual')">{{ t('Manual capacity') }}</Button>
                <Button size="sm" :variant="mode === 'adaptive' ? 'default' : 'outline'" :aria-pressed="mode === 'adaptive'" :disabled="loading || form.processing || mode === null" @click="save('adaptive')">{{ t('Adaptive capacity') }}</Button>
                <Button size="sm" variant="ghost" :disabled="loading || form.processing" @click="refresh">{{ t('Refresh') }}</Button>
            </div>
            <p v-if="failed" role="status" class="text-destructive">{{ t('Resource policy request failed.') }}</p>
            <p class="text-muted-foreground">{{ t('The worker applies the saved policy on its next heartbeat. Active transfers are not interrupted.') }}</p>
        </CardContent>
    </Card>
</template>


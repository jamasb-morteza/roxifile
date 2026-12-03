<script setup lang="ts">
import { ref, watch } from 'vue';
import { useHttp } from '@inertiajs/vue3';
import { Copy, Link2, ShieldCheck, Share2 } from '@lucide/vue';
import { toast } from 'vue-sonner';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import * as routes from '@/routes/shares';
import { localDateTime, type FileShare, type ShareTarget } from '@/lib/fileShares';

const props = defineProps<{ open: boolean; target?: ShareTarget | null; editing?: FileShare | null }>();
const emit = defineEmits<{ 'update:open': [open: boolean]; saved: [] }>();
const { t } = useLocalization();
const result = ref<FileShare | null>(null);
const expiry = ref('');
const form = useHttp({
    name: '', audience: 'recipient' as FileShare['audience'], recipient_email: '',
    permission: 'downloader' as FileShare['permission'], expires_at: null as string | null,
    download_limit: null as number | null, password: '', clear_password: false,
    kind: undefined as ShareTarget['kind'] | undefined, file_ids: undefined as number[] | undefined, directory_id: undefined as number | undefined,
});
watch(() => props.open, open => {
    if (!open) return;
    const share = props.editing;
    result.value = null;
    form.reset();
    form.clearErrors();
    form.name = share?.name ?? props.target?.name ?? '';
    form.audience = share?.audience ?? 'recipient';
    form.recipient_email = share?.recipient_email ?? '';
    form.permission = share?.permission ?? 'downloader';
    form.download_limit = share?.download_limit ?? null;
    expiry.value = share ? (share.expires_at ? localDateTime(new Date(share.expires_at)) : '') : localDateTime(new Date(Date.now() + 7 * 86400000));
    if (!share && props.target) {
        form.kind = props.target.kind;
        if (props.target.kind === 'files') form.file_ids = [...props.target.file_ids];
        else form.directory_id = props.target.directory_id;
    }
}, { immediate: true });
function save(): void {
    if (form.processing || (!props.target && !props.editing)) return;
    form.expires_at = expiry.value ? new Date(expiry.value).toISOString() : null;
    const options = {
        onSuccess: (body: unknown) => {
            result.value = (body as { share?: FileShare })?.share ?? null;
            form.password = '';
            emit('saved');
            if (!result.value) { emit('update:open', false); toast.success(t('Share saved')); }
        },
        onHttpException: () => { toast.error(t('Could not save your change.')); return false; },
        onNetworkError: () => { toast.error(t('Could not save your change.')); },
    };
    if (props.editing) form.put(routes.update.url(props.editing.id), options);
    else form.post(routes.store.url(), options);
}
async function copy(): Promise<void> {
    if (!result.value?.url) return;
    try { await navigator.clipboard.writeText(result.value.url); toast.success(t('Link copied')); }
    catch { toast.error(t('Select and copy the link manually.')); }
}
</script>

<template>
    <Dialog :open="open" @update:open="value => !form.processing && emit('update:open', value)">
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-md">
            <DialogTitle class="flex items-center gap-2"><Share2 class="size-5 text-primary" />{{ editing ? t('Edit share') : t('Secure sharing') }}</DialogTitle>
            <DialogDescription>{{ t('Create a revocable link without exposing your Telegram credentials.') }}</DialogDescription>
            <div v-if="result" class="space-y-4">
                <div class="flex items-center gap-2 text-sm font-medium text-emerald-600"><ShieldCheck class="size-5" />{{ t('Share saved') }}</div>
                <div class="flex gap-2"><Input :model-value="result.url ?? ''" readonly dir="ltr" @focus="(event: FocusEvent) => (event.target as HTMLInputElement).select()" /><Button size="icon" variant="outline" :aria-label="t('Copy link')" @click="copy"><Copy class="size-4" /></Button></div>
                <a v-if="result.url" :href="'https://t.me/share/url?url=' + encodeURIComponent(result.url)" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 text-sm text-primary"><Link2 class="size-4" />{{ t('Send via Telegram') }}</a>
                <DialogFooter><Button @click="emit('update:open', false)">{{ t('Done') }}</Button></DialogFooter>
            </div>
            <form v-else class="space-y-3" @submit.prevent="save">
                <label class="grid gap-1 text-sm">{{ t('Name') }}<Input v-model="form.name" required maxlength="100" /></label>
                <p v-if="(target?.kind ?? editing?.kind) === 'folder'" class="rounded-md border bg-muted/30 p-2 text-xs text-muted-foreground">{{ t('Folder shares include future unencrypted files added to the folder. Encrypted files are excluded.') }}</p>
                <label class="grid gap-1 text-sm">{{ t('Who can access') }}
                    <select v-model="form.audience" class="bg-background h-9 rounded-md border px-2"><option value="recipient">{{ t('Specific RoxiFile user') }}</option><option value="link">{{ t('Anyone with the link') }}</option></select>
                </label>
                <label v-if="form.audience === 'recipient'" class="grid gap-1 text-sm">{{ t('Recipient email') }}<Input v-model="form.recipient_email" type="email" required /></label>
                <label class="grid gap-1 text-sm">{{ t('Access permission') }}
                    <select v-model="form.permission" class="bg-background h-9 rounded-md border px-2"><option value="downloader">{{ t('Preview and download access') }}</option><option value="viewer">{{ t('Preview access') }}</option></select>
                </label>
                <p v-if="form.permission === 'viewer'" class="text-muted-foreground text-xs">{{ t('Preview access allows safe preview formats only. Recipients may still save displayed content.') }}</p>
                <div class="grid grid-cols-2 gap-2">
                    <label class="grid gap-1 text-sm">{{ t('Expires at') }}<Input v-model="expiry" type="datetime-local" /></label>
                    <label class="grid gap-1 text-sm">{{ t('Transfer limit') }}<Input :model-value="form.download_limit ?? ''" type="number" min="1" max="100000" :placeholder="t('Unlimited')" @update:model-value="value => form.download_limit = value === '' ? null : Number(value)" /></label>
                </div>
                <p class="text-muted-foreground text-xs">{{ t('Leave expiration or transfer limit empty for no limit. Previews count as transfers.') }}</p>
                <p class="text-muted-foreground text-xs">{{ t('Preparation and status checks are free. A transfer is counted when delivery is authorized or a library copy is accepted, even if delivery later fails or is interrupted.') }}</p>
                <p class="text-muted-foreground text-xs">{{ t('Preview is not copy protection. Recipients can retain received content. Revocation does not recall existing copies or interrupt an already authorized response.') }}</p>
                <label class="grid gap-1 text-sm">{{ t('Password') }}<Input v-model="form.password" type="password" minlength="8" maxlength="72" autocomplete="new-password" :placeholder="editing?.password_protected ? t('Keep existing password') : t('Optional password')" :disabled="form.clear_password" /></label>
                <label v-if="editing?.password_protected" class="flex gap-2 text-sm"><input v-model="form.clear_password" type="checkbox" @change="form.password = ''" />{{ t('Remove password') }}</label>
                <p v-if="form.hasErrors" role="alert" class="text-sm text-destructive">{{ Object.values(form.errors).join(' ') }}</p>
                <DialogFooter><Button type="button" variant="outline" :disabled="form.processing" @click="emit('update:open', false)">{{ t('Cancel') }}</Button><Button type="submit" :disabled="form.processing || !form.name.trim()">{{ t('Save') }}</Button></DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

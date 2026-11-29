<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import InputError from '@/components/InputError.vue';

type Settings = { host: string; port: number; scheme: 'smtp' | 'smtps'; username: string | null; from_address: string; from_name: string };
const props = defineProps<{ settings: Settings | null; hasPassword: boolean; available: boolean; environmentMailer: string }>();
const { t } = useLocalization();
const form = useForm({ host: props.settings?.host ?? '', port: props.settings?.port ?? 587, scheme: props.settings?.scheme ?? 'smtp', username: props.settings?.username ?? '', password: '', clear_password: false, from_address: props.settings?.from_address ?? '', from_name: props.settings?.from_name ?? 'RoxiFile' });
const testForm = useForm({});
defineOptions({ layout: { breadcrumbs: [{ title: 'Email / SMTP', href: '/settings/mail' }] } });
function save() {
    form.put('/settings/mail', { preserveScroll: true, onSuccess: () => { form.password = ''; form.clear_password = false; form.defaults(); toast.success(t('SMTP settings saved.')); } });
}
function reset() {
    if (!window.confirm(t('Remove saved SMTP settings and use the environment configuration?'))) return;
    router.delete('/settings/mail', { onSuccess: () => { form.host = ''; form.port = 587; form.scheme = 'smtp'; form.username = ''; form.password = ''; form.clear_password = false; form.from_address = ''; form.from_name = 'RoxiFile'; form.defaults(); toast.success(t('Environment mail settings restored.')); } });
}
function testDelivery() {
    testForm.post('/settings/mail/test', { preserveScroll: true, onSuccess: () => toast.success(t('Test email sent to your account email.')) });
}
</script>

<template>
    <Head :title="t('Email / SMTP')" />
    <Card>
        <CardHeader>
            <CardTitle>{{ t('Email / SMTP') }}</CardTitle>
            <CardDescription>{{ t('Configure email delivery for account verification and password resets. Saved settings override the environment mailer.') }}</CardDescription>
            <p class="text-sm" :class="available ? 'text-emerald-600' : 'text-amber-600'">{{ available ? t('Email delivery configured') : t('Email delivery is not configured.') }} · {{ settings ? 'SMTP' : environmentMailer }}</p>
        </CardHeader>
        <CardContent>
            <form class="space-y-4" @submit.prevent="save">
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="grid gap-2"><Label for="smtp-host">{{ t('SMTP host') }}</Label><Input id="smtp-host" v-model="form.host" required placeholder="smtp.example.com" /><InputError :message="form.errors.host" /></div>
                    <div class="grid gap-2"><Label for="smtp-port">{{ t('Port') }}</Label><Input id="smtp-port" v-model.number="form.port" type="number" min="1" max="65535" required /><InputError :message="form.errors.port" /></div>
                    <div class="grid gap-2"><Label for="smtp-scheme">{{ t('Encryption') }}</Label><select id="smtp-scheme" v-model="form.scheme" class="border-input bg-background h-10 rounded-md border px-3 text-sm"><option value="smtp">STARTTLS</option><option value="smtps">TLS / SMTPS</option></select><InputError :message="form.errors.scheme" /></div>
                    <div class="grid gap-2"><Label for="smtp-user">{{ t('Username') }}</Label><Input id="smtp-user" v-model="form.username" autocomplete="off" /><InputError :message="form.errors.username" /></div>
                    <div class="grid gap-2"><Label for="smtp-password">{{ t('Password') }}</Label><Input id="smtp-password" v-model="form.password" type="password" autocomplete="new-password" :placeholder="hasPassword ? t('Leave blank to keep existing password') : ''" :disabled="form.clear_password" /><InputError :message="form.errors.password" /><label v-if="hasPassword" class="flex items-center gap-2 text-xs text-muted-foreground"><input v-model="form.clear_password" type="checkbox" />{{ t('Clear saved password') }}</label></div>
                    <div class="grid gap-2"><Label for="smtp-from-address">{{ t('Sender email') }}</Label><Input id="smtp-from-address" v-model="form.from_address" type="email" required /><InputError :message="form.errors.from_address" /></div>
                    <div class="grid gap-2"><Label for="smtp-from-name">{{ t('Sender name') }}</Label><Input id="smtp-from-name" v-model="form.from_name" required /><InputError :message="form.errors.from_name" /></div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="submit" :disabled="form.processing">{{ t('Save changes') }}</Button>
                    <Button type="button" variant="outline" :disabled="!available || form.isDirty || testForm.processing || form.processing" @click="testDelivery">{{ t('Send test email') }}</Button>
                    <Button v-if="settings" type="button" variant="outline" @click="reset">{{ t('Use environment settings') }}</Button>
                </div>
                <InputError :message="(testForm.errors as Record<string, string>).mail" />
            </form>
        </CardContent>
    </Card>
</template>

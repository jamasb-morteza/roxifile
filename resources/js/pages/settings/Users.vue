<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { useLocalization } from '@/composables/useLocalization';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import InputError from '@/components/InputError.vue';
import * as routes from '@/routes/settings/users';
import { index as connectionsIndex } from '@/routes/settings/connections';

type User = {
    id: number;
    name: string;
    email: string;
    email_verified: boolean;
    role: 'super_admin' | 'user';
    deleting: boolean;
    connections_count: number;
    connection_limit: number | null;
    effective_connection_limit: number | null;
    personal_accounts_count: number;
    personal_telegram_account_limit: number | null;
    effective_personal_account_limit: number | null;
};
const props = defineProps<{
    default_connection_limit: number;
    default_personal_account_limit: number;
    users: {
        data: User[];
        prev_page_url: string | null;
        next_page_url: string | null;
        current_page: number;
        last_page: number;
        total: number;
    };
}>();
defineOptions({
    layout: { breadcrumbs: [{ title: 'Users', href: routes.index() }] },
});
const page = usePage();
const { t } = useLocalization();
const quotaForm = useForm({
    default_personal_account_limit: props.default_personal_account_limit,
});
watch(
    () => props.default_personal_account_limit,
    (value) => {
        quotaForm.default_personal_account_limit = value;
    },
);
function saveDefaultPersonalQuota(): void {
    quotaForm.put(routes.personalQuota.url(), {
        preserveScroll: true,
        onSuccess: () => toast.success(t('Personal Telegram quota saved.')),
    });
}
const open = ref(false);
const selected = ref<User | null>(null);
const removal = ref<User | null>(null);
const verification = ref<User | null>(null);
const verifyForm = useForm({});
function verifyEmail(): void {
    if (!verification.value) return;
    verifyForm.post(`/settings/users/${verification.value.id}/verify-email`, {
        preserveScroll: true,
        onSuccess: () => {
            verification.value = null;
            toast.success(t('Email verified.'));
        },
    });
}
const form = useForm({
    name: '',
    email: '',
    role: 'user' as User['role'],
    password: '',
    password_confirmation: '',
    connection_limit: '' as string | number,
    personal_telegram_account_limit: '' as string | number,
});
const deleteForm = useForm({ user: '' });

function edit(user: User | null = null): void {
    form.reset();
    form.clearErrors();
    selected.value = user;
    if (user) {
        form.name = user.name;
        form.email = user.email;
        form.role = user.role;
        form.connection_limit = user.connection_limit ?? '';
        form.personal_telegram_account_limit =
            user.personal_telegram_account_limit ?? '';
    }
    open.value = true;
}
function save(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset();
            toast.success('User saved.');
        },
    };
    form.transform((data) => ({
        ...data,
        connection_limit:
            data.connection_limit === '' ? null : data.connection_limit,
        personal_telegram_account_limit:
            data.personal_telegram_account_limit === ''
                ? null
                : data.personal_telegram_account_limit,
    }));
    if (selected.value) {
        form.patch(routes.update(selected.value.id).url, options);
    } else {
        form.post(routes.store.url(), options);
    }
}
function remove(): void {
    if (!removal.value) return;
    deleteForm.delete(routes.destroy(removal.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            removal.value = null;
            toast.success('Account deletion requested.');
        },
    });
}
</script>

<template>
    <div class="space-y-6">
        <Head title="User management" />
        <Card>
            <CardHeader>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-1">
                        <CardTitle>Users</CardTitle>
                        <CardDescription
                            >Manage users and their access
                            roles.</CardDescription
                        >
                    </div>
                    <Button @click="edit()">Add user</Button>
                </div>
            </CardHeader>
            <CardContent class="space-y-3">
                <form
                    class="flex flex-wrap items-end gap-3 rounded-lg border p-3"
                    @submit.prevent="saveDefaultPersonalQuota"
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <Label for="default-personal-account-limit">{{
                            t('Default personal Telegram account limit')
                        }}</Label>
                        <Input
                            id="default-personal-account-limit"
                            v-model="quotaForm.default_personal_account_limit"
                            type="number"
                            min="0"
                            max="2147483647"
                            step="1"
                            required
                        />
                        <p class="text-muted-foreground text-xs">
                            {{
                                t(
                                    'Applies to regular users without an override. Existing accounts are not removed.',
                                )
                            }}
                        </p>
                        <InputError
                            :message="
                                quotaForm.errors.default_personal_account_limit
                            "
                        />
                    </div>
                    <Button type="submit" :disabled="quotaForm.processing">{{
                        t('Save')
                    }}</Button>
                </form>
                <div
                    class="grid min-w-0 items-start gap-3 @min-[60rem]/settings:grid-cols-2"
                >
                    <div
                        v-for="user in users.data"
                        :key="user.id"
                        class="flex min-w-0 flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
                    >
                        <div class="min-w-0 flex-1 basis-48 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium break-all">{{
                                    user.name
                                }}</span>
                                <Badge
                                    :variant="
                                        user.role === 'super_admin'
                                            ? 'default'
                                            : 'secondary'
                                    "
                                    >{{
                                        user.role === 'super_admin'
                                            ? 'SuperAdmin'
                                            : 'User'
                                    }}</Badge
                                >
                                <Badge
                                    :variant="
                                        user.email_verified
                                            ? 'secondary'
                                            : 'outline'
                                    "
                                    >{{
                                        user.email_verified
                                            ? t('Email verified')
                                            : t('Unverified email')
                                    }}</Badge
                                >
                                <Badge
                                    v-if="user.deleting"
                                    variant="destructive"
                                    >Deleting</Badge
                                >
                            </div>
                            <p class="text-muted-foreground text-sm break-all">
                                {{ user.email }}
                            </p>
                            <Link
                                :href="
                                    connectionsIndex({
                                        query: { user: user.id },
                                    }).url
                                "
                                class="text-muted-foreground text-xs underline"
                                >{{ user.connections_count }} /
                                {{
                                    user.effective_connection_limit ??
                                    'Unlimited'
                                }}
                                connections</Link
                            >
                            <p
                                v-if="user.role === 'user'"
                                class="text-muted-foreground text-xs"
                            >
                                {{
                                    user.connection_limit === null
                                        ? 'Default limit'
                                        : 'Custom limit'
                                }}
                            </p>
                            <p class="text-muted-foreground text-xs">
                                {{ user.personal_accounts_count }} /
                                {{
                                    user.effective_personal_account_limit ??
                                    t('Unlimited')
                                }}
                                {{ t('Personal Telegram accounts') }}
                            </p>
                            <p
                                v-if="user.role === 'user'"
                                class="text-muted-foreground text-xs"
                            >
                                {{
                                    user.personal_telegram_account_limit ===
                                    null
                                        ? 'Default limit'
                                        : 'Custom limit'
                                }}
                            </p>
                        </div>
                        <div v-if="!user.deleting" class="flex flex-wrap gap-2">
                            <Button
                                v-if="!user.email_verified"
                                size="sm"
                                variant="outline"
                                @click="verification = user"
                                >{{ t('Verify email') }}</Button
                            >
                            <Button
                                size="sm"
                                variant="outline"
                                @click="edit(user)"
                                >Edit</Button
                            >
                            <Button
                                v-if="user.role !== 'super_admin'"
                                size="sm"
                                variant="destructive"
                                @click="
                                    deleteForm.clearErrors();
                                    removal = user;
                                "
                                >Delete</Button
                            >
                        </div>
                    </div>
                </div>
                <div
                    class="flex items-center justify-between gap-2 pt-2 text-sm"
                >
                    <Button
                        v-if="users.prev_page_url"
                        variant="outline"
                        size="sm"
                        as-child
                        ><Link :href="users.prev_page_url"
                            >Previous</Link
                        ></Button
                    >
                    <span class="text-muted-foreground"
                        >{{ users.current_page }} / {{ users.last_page }} ·
                        {{ users.total }} users</span
                    >
                    <Button
                        v-if="users.next_page_url"
                        variant="outline"
                        size="sm"
                        as-child
                        ><Link :href="users.next_page_url">Next</Link></Button
                    >
                </div>
            </CardContent>
        </Card>
        <Dialog v-model:open="open">
            <DialogContent>
                <DialogHeader
                    ><DialogTitle>{{
                        selected ? 'Edit user' : 'Add user'
                    }}</DialogTitle
                    ><DialogDescription
                        >Choose the user's account details and
                        role.</DialogDescription
                    ></DialogHeader
                >
                <form class="space-y-4" @submit.prevent="save">
                    <div class="grid gap-2">
                        <Label for="user-name">Name</Label
                        ><Input
                            id="user-name"
                            v-model="form.name"
                            required
                        /><InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="user-email">Email</Label
                        ><Input
                            id="user-email"
                            v-model="form.email"
                            type="email"
                            required
                        /><InputError :message="form.errors.email" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="user-role">Role</Label>
                        <select
                            id="user-role"
                            v-model="form.role"
                            :disabled="selected?.id === page.props.auth.user.id"
                            class="border-input bg-background h-10 rounded-md border px-3 text-sm"
                        >
                            <option value="user">User</option>
                            <option value="super_admin">SuperAdmin</option>
                        </select>
                        <InputError :message="form.errors.role" />
                    </div>
                    <div v-if="form.role === 'user'" class="grid gap-2">
                        <Label for="connection-limit">Connection limit</Label>
                        <Input
                            id="connection-limit"
                            v-model="form.connection_limit"
                            type="number"
                            min="0"
                            max="2147483647"
                            step="1"
                            :placeholder="String(default_connection_limit)"
                        />
                        <p class="text-muted-foreground text-xs">
                            Leave blank to use the default ({{
                                default_connection_limit
                            }}). Set 0 to prevent new connections. Existing
                            connections are not removed.
                        </p>
                        <InputError :message="form.errors.connection_limit" />
                    </div>
                    <p v-else class="text-muted-foreground text-xs">
                        SuperAdmin has unlimited connections and personal
                        Telegram accounts.
                    </p>
                    <div v-if="form.role === 'user'" class="grid gap-2">
                        <Label for="personal-account-limit">{{
                            t('Personal Telegram account limit')
                        }}</Label>
                        <Input
                            id="personal-account-limit"
                            v-model="form.personal_telegram_account_limit"
                            type="number"
                            min="0"
                            max="2147483647"
                            step="1"
                            :placeholder="
                                String(default_personal_account_limit)
                            "
                        />
                        <p class="text-muted-foreground text-xs">
                            {{
                                t(
                                    'Leave blank to inherit the default. Set 0 to prevent new personal accounts.',
                                )
                            }}
                            ({{ default_personal_account_limit }})
                        </p>
                        <InputError
                            :message="
                                form.errors.personal_telegram_account_limit
                            "
                        />
                    </div>
                    <template v-if="!selected">
                        <div class="grid gap-2">
                            <Label for="user-password">Password</Label
                            ><Input
                                id="user-password"
                                v-model="form.password"
                                type="password"
                                autocomplete="new-password"
                                required
                            /><InputError :message="form.errors.password" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="user-password-confirmation"
                                >Confirm password</Label
                            ><Input
                                id="user-password-confirmation"
                                v-model="form.password_confirmation"
                                type="password"
                                autocomplete="new-password"
                                required
                            />
                        </div>
                    </template>
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            @click="open = false"
                            >Cancel</Button
                        ><Button type="submit" :disabled="form.processing"
                            >Save</Button
                        >
                    </div>
                </form>
            </DialogContent>
        </Dialog>
        <Dialog
            :open="verification !== null"
            @update:open="
                (value) => {
                    if (!value) verification = null;
                }
            "
        >
            <DialogContent>
                <DialogHeader
                    ><DialogTitle>{{ t('Verify email manually?') }}</DialogTitle
                    ><DialogDescription
                        >Confirm that {{ verification?.email }} belongs to
                        {{ verification?.name }}. This grants access to
                        collaboration features without sending a verification
                        email.</DialogDescription
                    ></DialogHeader
                >
                <div class="flex justify-end gap-2">
                    <Button variant="outline" @click="verification = null"
                        >Cancel</Button
                    ><Button
                        :disabled="verifyForm.processing"
                        @click="verifyEmail"
                        >{{ t('Verify email') }}</Button
                    >
                </div>
            </DialogContent>
        </Dialog>
        <Dialog
            :open="removal !== null"
            @update:open="
                (value) => {
                    if (!value) removal = null;
                }
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Delete {{ removal?.name }}?</DialogTitle>
                    <DialogDescription
                        >This disables the user's access and requests permanent
                        cleanup of their account and stored files. This cannot
                        be undone.</DialogDescription
                    >
                </DialogHeader>
                <InputError :message="deleteForm.errors.user" />
                <div class="flex justify-end gap-2">
                    <Button variant="outline" @click="removal = null"
                        >Cancel</Button
                    ><Button
                        variant="destructive"
                        :disabled="deleteForm.processing"
                        @click="remove"
                        >Delete user</Button
                    >
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>

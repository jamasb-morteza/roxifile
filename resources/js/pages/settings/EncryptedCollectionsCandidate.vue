<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import {
    computed,
    onMounted,
    onBeforeUnmount,
    ref,
    shallowRef,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import {
    encryptedGrantClient,
    type CollectionKind,
    type CollectionSummary,
    type CollectionDetails,
} from '@/lib/encryptedGrantClient';

const { t } = useLocalization();
const page = usePage<{
    auth: { user: { id: number } };
    offlineScope?: { account: string; instance: string } | null;
}>();
function identity() {
    const scope = page.props.offlineScope,
        userId = page.props.auth?.user?.id;
    return scope && userId ? { ...scope, userId } : null;
}
type Client = ReturnType<typeof encryptedGrantClient>;
const rows = ref<CollectionSummary[]>([]),
    selected = shallowRef<CollectionDetails | null>(null);
const kind = ref<CollectionKind>('folder'),
    label = ref(''),
    root = ref<number | undefined>(),
    file = ref<number | undefined>(),
    playlist = ref<number | undefined>();
const role = ref<'reader' | 'contributor'>('reader'),
    peer = ref<number | undefined>();
const trusted = shallowRef<Awaited<ReturnType<Client['devices']>>['peer']>([]);
const memberOptions = computed(() =>
    Array.from(
        new Map(
            trusted.value
                .filter(
                    (row) =>
                        !selected.value?.members.some(
                            (m) => m.user_id === row.userId,
                        ),
                )
                .map((row) => [row.userId, row]),
        ).values(),
    ),
);
const busy = ref(false),
    error = ref(false),
    pageNumber = ref(1),
    lastPage = ref(1);
let controller: AbortController | null = null,
    generation = 0,
    alive = true;
function reset() {
    generation++;
    controller?.abort();
    controller = null;
    rows.value = [];
    selected.value = null;
    trusted.value = [];
    label.value = '';
    root.value = undefined;
    file.value = undefined;
    playlist.value = undefined;
    peer.value = undefined;
    pageNumber.value = lastPage.value = 1;
    busy.value = false;
    error.value = false;
}
function run(action: (client: Client, check: () => void) => Promise<void>) {
    const current = identity();
    if (!current || busy.value || !alive) return;
    const epoch = ++generation,
        abort = new AbortController();
    controller = abort;
    busy.value = true;
    error.value = false;
    const check = () => {
        abort.signal.throwIfAborted();
        if (
            !alive ||
            generation !== epoch ||
            identity()?.account !== current.account ||
            identity()?.instance !== current.instance ||
            identity()?.userId !== current.userId
        )
            throw new Error('Account changed');
    };
    void action(encryptedGrantClient(current, identity, abort.signal), check)
        .catch(() => {
            if (alive && generation === epoch && !abort.signal.aborted)
                error.value = true;
        })
        .finally(() => {
            if (generation === epoch) {
                busy.value = false;
                controller = null;
            }
        });
}
async function refresh(client: Client, check: () => void) {
    const [list, devices] = await Promise.all([
        client.collections(pageNumber.value),
        client.devices(),
    ]);
    check();
    rows.value = list.data;
    lastPage.value = list.last_page;
    trusted.value = devices.peer;
}
async function load(client: Client, check: () => void, id: string) {
    const details = await client.collection(id);
    check();
    selected.value = details;
    file.value = playlist.value = peer.value = undefined;
    role.value = 'reader';
}
function select(id: string) {
    selected.value = null;
    run((client, check) => load(client, check, id));
}
function create() {
    if (!label.value.trim() || (kind.value !== 'playlist' && !root.value))
        return;
    run(async (client, check) => {
        const row = await client.createCollection(
            kind.value,
            label.value.trim(),
            kind.value === 'playlist' ? null : (root.value ?? null),
        );
        check();
        label.value = '';
        root.value = undefined;
        await refresh(client, check);
        await load(client, check, row.id);
    });
}
function invite() {
    const id = selected.value?.id,
        user = peer.value;
    if (!id || !user) return;
    run(async (client, check) => {
        await client.inviteCollection(id, user, role.value);
        await load(client, check, id);
    });
}
function add() {
    const id = selected.value?.id,
        source = file.value;
    if (
        !id ||
        !source ||
        (selected.value?.kind === 'playlist' && !playlist.value)
    )
        return;
    run(async (client, check) => {
        await client.addCollectionEntry(
            id,
            source,
            selected.value?.kind === 'playlist'
                ? (playlist.value ?? null)
                : null,
        );
        await load(client, check, id);
    });
}
function retire(kind?: 'member' | 'entry', target?: string) {
    const id = selected.value?.id;
    if (
        !id ||
        !window.confirm(
            t(
                'Future access will stop. Previously downloaded copies cannot be recalled.',
            ),
        )
    )
        return;
    run(async (client, check) => {
        await client.retireCollection(id, kind, target);
        check();
        selected.value = null;
        await refresh(client, check);
        if (
            kind === 'entry' ||
            (kind === 'member' &&
                target !== undefined &&
                rows.value.some((row) => row.id === id))
        )
            await load(client, check, id);
    });
}
function paginate(delta: number) {
    pageNumber.value += delta;
    run(refresh);
}
function inboxLink(entry?: string) {
    return (
        '/encrypted-grants/manage?inbox=' +
        encodeURIComponent(selected.value?.id ?? '') +
        (entry ? '&received_entry=' + encodeURIComponent(entry) : '')
    );
}
function grantLink(entry: string) {
    return (
        '/encrypted-grants/manage?collection=' +
        encodeURIComponent(selected.value?.id ?? '') +
        '&entry=' +
        encodeURIComponent(entry)
    );
}
watch(
    () => [
        page.props.offlineScope?.account,
        page.props.offlineScope?.instance,
        page.props.auth?.user?.id,
    ],
    () => {
        reset();
        if (alive) run(refresh);
    },
    { flush: 'sync' },
);
onMounted(() => run(refresh));
onBeforeUnmount(() => {
    alive = false;
    reset();
});
</script>

<template>
    <Head :title="t('Encrypted collections')" />
    <div class="space-y-4">
        <Card
            ><CardHeader
                ><CardTitle>{{ t('Encrypted collections') }}</CardTitle
                ><CardDescription>{{
                    t(
                        'Isolated test environment only. Do not use real files or keys.',
                    )
                }}</CardDescription></CardHeader
            ><CardContent class="space-y-2">
                <a
                    href="/encrypted-grants/manage"
                    class="text-primary text-sm underline"
                    >{{ t('Encrypted grant integration') }}</a
                >
                <div class="flex gap-2">
                    <Button
                        variant="outline"
                        :disabled="busy"
                        @click="run(refresh)"
                        >{{ t('Refresh') }}</Button
                    ><Button
                        v-if="busy"
                        variant="ghost"
                        @click="controller?.abort()"
                        >{{ t('Cancel') }}</Button
                    >
                </div>
                <p v-if="error" role="alert" class="text-destructive text-sm">
                    {{
                        t(
                            'Collection operation failed. Check membership and source permissions.',
                        )
                    }}
                </p>
                <p v-if="busy" role="status" class="text-sm">
                    {{ t('Loading…') }}
                </p>
            </CardContent></Card
        >
        <Card
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Create encrypted collection')
                }}</CardTitle
                ><CardDescription>{{
                    t(
                        'Each file and recipient device requires a separate signed grant. Membership alone does not grant keys.',
                    )
                }}</CardDescription></CardHeader
            ><CardContent>
                <form class="space-y-2" @submit.prevent="create">
                    <Label for="ec-kind">{{ t('Collection type') }}</Label
                    ><select
                        id="ec-kind"
                        v-model="kind"
                        :disabled="busy"
                        class="bg-background w-full rounded border p-2 text-sm"
                    >
                        <option value="folder">{{ t('Folder') }}</option>
                        <option value="workspace">{{ t('Workspace') }}</option>
                        <option value="playlist">{{ t('Playlist') }}</option>
                    </select>
                    <Label for="ec-label">{{
                        t('Collection label (visible to members)')
                    }}</Label
                    ><Input
                        id="ec-label"
                        v-model="label"
                        maxlength="100"
                        required
                        :disabled="busy"
                    />
                    <template v-if="kind !== 'playlist'"
                        ><Label for="ec-root">{{
                            t('Owned root folder ID')
                        }}</Label
                        ><Input
                            id="ec-root"
                            v-model.number="root"
                            type="number"
                            min="1"
                            required
                            :disabled="busy"
                    /></template>
                    <Button
                        type="submit"
                        :disabled="
                            busy ||
                            !label.trim() ||
                            (kind !== 'playlist' && !root)
                        "
                        >{{ t('Create encrypted collection') }}</Button
                    >
                </form>
            </CardContent></Card
        >
        <Card
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Encrypted collections')
                }}</CardTitle></CardHeader
            ><CardContent class="space-y-2">
                <button
                    v-for="row in rows"
                    :key="row.id"
                    type="button"
                    class="w-full rounded border p-3 text-start text-sm"
                    :disabled="busy"
                    @click="select(row.id)"
                >
                    <span class="font-medium">{{ row.label }}</span
                    ><span class="text-muted-foreground block"
                        >{{ row.kind }} · {{ row.role }}</span
                    >
                </button>
                <p v-if="!rows.length" class="text-muted-foreground text-sm">
                    {{ t('No shares yet.') }}
                </p>
                <div v-if="lastPage > 1" class="flex justify-between">
                    <Button
                        variant="outline"
                        :disabled="busy || pageNumber <= 1"
                        @click="paginate(-1)"
                        >{{ t('Previous') }}</Button
                    ><Button
                        variant="outline"
                        :disabled="busy || pageNumber >= lastPage"
                        @click="paginate(1)"
                        >{{ t('Next') }}</Button
                    >
                </div>
            </CardContent></Card
        >
        <Card v-if="selected"
            ><CardHeader
                ><CardTitle class="text-base">{{ selected.label }}</CardTitle
                ><CardDescription
                    >{{ selected.kind }} · {{ selected.role }}</CardDescription
                ></CardHeader
            ><CardContent class="space-y-4">
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="selected.role === 'owner'"
                        variant="outline"
                        :disabled="busy"
                        @click="retire()"
                        >{{ t('Revoke collection') }}</Button
                    ><Button
                        v-else
                        variant="outline"
                        :disabled="busy"
                        @click="retire('member', selected.member_id)"
                        >{{ t('Leave collection') }}</Button
                    >
                </div>
                <section class="space-y-2">
                    <h3 class="text-sm font-medium">
                        {{ t('Collection members') }}
                    </h3>
                    <div
                        v-for="member in selected.members"
                        :key="member.id"
                        class="flex items-center justify-between rounded border p-2 text-sm"
                    >
                        <span>#{{ member.user_id }} · {{ member.role }}</span
                        ><Button
                            v-if="
                                selected.role === 'owner' &&
                                member.role !== 'owner'
                            "
                            size="sm"
                            variant="ghost"
                            :disabled="busy"
                            @click="retire('member', member.id)"
                            >{{ t('Remove') }}</Button
                        >
                    </div>
                    <form
                        v-if="selected.role === 'owner'"
                        class="space-y-2"
                        @submit.prevent="invite"
                    >
                        <Label for="ec-peer">{{
                            t('Trusted recipients')
                        }}</Label
                        ><select
                            id="ec-peer"
                            v-model.number="peer"
                            :disabled="busy"
                            class="bg-background w-full rounded border p-2 text-sm"
                        >
                            <option :value="undefined" disabled>
                                {{ t('Select device') }}
                            </option>
                            <option
                                v-for="row in memberOptions"
                                :key="row.userId"
                                :value="row.userId"
                            >
                                {{ row.label }} · #{{ row.userId }}
                            </option>
                        </select>
                        <Label for="ec-role">{{ t('Role') }}</Label
                        ><select
                            id="ec-role"
                            v-model="role"
                            :disabled="busy"
                            class="bg-background w-full rounded border p-2 text-sm"
                        >
                            <option value="reader">{{ t('Reader') }}</option>
                            <option
                                v-if="selected.kind === 'playlist'"
                                value="contributor"
                            >
                                {{ t('Contributor') }}
                            </option></select
                        ><Button type="submit" :disabled="busy || !peer">{{
                            t('Add member')
                        }}</Button>
                    </form>
                </section>
                <section class="space-y-2 border-t pt-3">
                    <h3 class="text-sm font-medium">
                        {{ t('Collection entries') }}
                    </h3>
                    <a
                        :href="inboxLink()"
                        class="text-primary text-sm underline"
                        >{{ t('Shared with me') }}</a
                    >
                    <div
                        v-for="entry in selected.entries"
                        :key="entry.id"
                        class="space-y-1 rounded border p-2 text-sm"
                    >
                        <p>
                            {{ entry.position }} · #{{ entry.contributor_id }}
                            <span v-if="entry.file_id"
                                >· {{ t('Source file ID') }}
                                {{ entry.file_id }}</span
                            >
                        </p>
                        <code class="block text-xs break-all" dir="ltr">{{
                            entry.id
                        }}</code>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-if="entry.file_id"
                                as-child
                                variant="outline"
                                size="sm"
                                ><a :href="grantLink(entry.id)">{{
                                    t('Create encrypted grant')
                                }}</a></Button
                            >
                            <Button v-else as-child variant="outline" size="sm"
                                ><a :href="inboxLink(entry.id)">{{
                                    t('Open encrypted file')
                                }}</a></Button
                            >
                            <Button
                                v-if="
                                    selected.role === 'owner' ||
                                    entry.contributor_id ===
                                        page.props.auth.user.id
                                "
                                variant="ghost"
                                size="sm"
                                :disabled="busy"
                                @click="retire('entry', entry.id)"
                                >{{ t('Remove') }}</Button
                            >
                        </div>
                    </div>
                    <form
                        v-if="
                            selected.role === 'owner' ||
                            selected.role === 'contributor'
                        "
                        class="space-y-2"
                        @submit.prevent="add"
                    >
                        <Label for="ec-file">{{ t('Source file ID') }}</Label
                        ><Input
                            id="ec-file"
                            v-model.number="file"
                            type="number"
                            min="1"
                            required
                            :disabled="busy"
                        /><template v-if="selected.kind === 'playlist'"
                            ><Label for="ec-playlist">{{
                                t('Owned manual playlist ID')
                            }}</Label
                            ><Input
                                id="ec-playlist"
                                v-model.number="playlist"
                                type="number"
                                min="1"
                                required
                                :disabled="busy" /></template
                        ><Button
                            type="submit"
                            :disabled="
                                busy ||
                                !file ||
                                (selected.kind === 'playlist' && !playlist)
                            "
                            >{{ t('Add encrypted entry') }}</Button
                        >
                    </form>
                </section>
            </CardContent></Card
        >
    </div>
</template>

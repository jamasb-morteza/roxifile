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
    CardHeader,
    CardTitle,
    CardDescription,
    CardContent,
} from '@/components/ui/card';
import { useLocalization } from '@/composables/useLocalization';
import {
    encryptedGrantClient,
    type ReceivedGrant,
    type OwnedGrant,
    type Destination,
    type CollectionDetails,
} from '@/lib/encryptedGrantClient';
import {
    inertTextPreview,
    type DisclosedDetails,
} from '@/lib/encryptedSharePresentation';

const { t } = useLocalization();
const page = usePage<{
    auth: { user: { id: number } };
    offlineScope?: { account: string; instance: string } | null;
}>();
function identityNow() {
    const scope = page.props.offlineScope;
    const userId = page.props.auth?.user?.id;
    return scope && userId ? { ...scope, userId } : null;
}
type Client = ReturnType<typeof encryptedGrantClient>;
const owned = ref<OwnedGrant[]>([]),
    received = ref<ReceivedGrant[]>([]);
const choices = shallowRef<Awaited<ReturnType<Client['devices']>>>({
    own: [],
    peer: [],
});
const destinations = shallowRef<Destination[]>([]);
const contextCollection = shallowRef<CollectionDetails | null>(null);
const contextEntry = ref('');
const audioUrl = ref<string | null>(null);
const collectionRequested = ref(false);
const peerOptions = computed(() =>
    contextCollection.value
        ? choices.value.peer.filter((peer) =>
              contextCollection.value?.members.some(
                  (member) =>
                      member.user_id === peer.userId &&
                      member.id !== contextCollection.value?.member_id,
              ),
          )
        : choices.value.peer,
);

const fileId = ref<number | undefined>(undefined),
    sender = ref(''),
    recipient = ref(''),
    password = ref(''),
    destinationPassword = ref('');
const selection = ref({ name: false, mime: false, description: false });
const replacingGrant = ref<OwnedGrant|null>(null);
const replacementBatch = ref('');
const replacementCollection = shallowRef<CollectionDetails|null>(null);
const replacementEntry = ref('');
const replacementEntries = computed(()=>replacementCollection.value?.entries.filter(row=>row.file_id!==null&&row.file_id!==replacingGrant.value?.file_id&&row.id!==replacingGrant.value?.collection_entry_id)??[]);
function selectReplacement(row:OwnedGrant){
    if(collectionRequested.value||busy.value||row.revoked_at||row.download_count>=row.download_limit||Date.parse(row.expires_at)<=Date.now())return;
    clearReplacement();
    replacingGrant.value={...row};
    recipient.value=row.recipient_digest;selection.value={name:false,mime:false,description:false};
    limit.value=row.download_limit-row.download_count;
    minutes.value=Math.min(43200,Math.max(1,Math.floor((Date.parse(row.expires_at)-Date.now())/60000)));
    if(row.collection_id){
        run(async(client,check)=>{
            const details=await client.collection(row.collection_id!);
            check();
            if(details.member_id!==row.collection_sender_id||!details.members.some(member=>member.id===row.collection_recipient_id&&member.user_id===row.recipient_id)
                ||!details.entries.some(entry=>entry.id===row.collection_entry_id&&entry.file_id===row.file_id))throw new Error('Collection context changed');
            replacementCollection.value=details;
        });
    }
}
function selectReplacementEntry(value: string){
    replacementEntry.value=value;
    fileId.value=replacementEntries.value.find(row=>row.id===value)?.file_id??undefined;
}
function clearReplacement(){
    replacingGrant.value=null;replacementBatch.value='';replacementCollection.value=null;replacementEntry.value='';fileId.value=undefined;password.value='';
}

const minutes = ref(30),
    limit = ref(2),
    destinationId = ref<number | null>(null);
const busy = ref(false),
    error = ref(false),
    stage = ref<'prepare' | 'status' | 'download' | 'verify' | null>(null);
const opened = shallowRef<{
    file: Blob;
    details: DisclosedDetails;
    preview: string | null;
} | null>(null);
const url = ref<string | null>(null),
    result = ref<{
        operation_id: number;
        file_id: number;
        status: string;
    } | null>(null);
const ownedPage = ref(1),
    ownedLast = ref(1),
    receivedPage = ref(1),
    receivedLast = ref(1);
let controller: AbortController | null = null,
    generation = 0,
    alive = true;
const canCreate = computed(
    () =>
        (!collectionRequested.value || !!contextCollection.value) &&
        (!replacingGrant.value || (/^[a-f0-9-]{36}$/i.test(replacementBatch.value) && recipient.value===replacingGrant.value.recipient_digest &&
            fileId.value!==replacingGrant.value.file_id && (!replacingGrant.value.collection_id || replacementEntries.value.some(row=>row.id===replacementEntry.value&&row.file_id===fileId.value)) && Date.parse(replacingGrant.value.expires_at)>Date.now() &&
            limit.value<=replacingGrant.value.download_limit-replacingGrant.value.download_count)) &&
        !!fileId.value &&
        !!sender.value &&
        !!recipient.value &&
        !!password.value &&
        Number.isInteger(minutes.value) &&
        minutes.value >= 1 &&
        minutes.value <= 43200 &&
        Number.isInteger(limit.value) &&
        limit.value >= 1 &&
        limit.value <= 100,
);
function clearOpened() {
    if (url.value) URL.revokeObjectURL(url.value);
    url.value = null;
    if (audioUrl.value) URL.revokeObjectURL(audioUrl.value);
    audioUrl.value = null;
    opened.value = null;
    destinationPassword.value = '';
    result.value = null;
}
function reset() {
    generation++;
    controller?.abort();
    controller = null;
    owned.value = [];
    received.value = [];
    choices.value = { own: [], peer: [] };
    destinations.value = [];
    contextCollection.value = null;
    contextEntry.value = '';
    collectionRequested.value =
        new URLSearchParams(window.location.search).has('collection') ||
        new URLSearchParams(window.location.search).has('entry');
    clearReplacement();
    sender.value = '';
    recipient.value = '';
    password.value = '';
    selection.value = { name: false, mime: false, description: false };
    destinationId.value = null;
    ownedPage.value = receivedPage.value = 1;
    ownedLast.value = receivedLast.value = 1;
    clearOpened();
    busy.value = false;
    error.value = false;
    stage.value = null;
}
function run(operation: (client: Client, check: () => void) => Promise<void>) {
    const identity = identityNow();
    if (!identity || busy.value || !alive) return;
    const current = ++generation,
        abort = new AbortController();
    controller = abort;
    busy.value = true;
    error.value = false;
    stage.value = null;
    const check = () => {
        abort.signal.throwIfAborted();
        if (
            !alive ||
            generation !== current ||
            identityNow()?.account !== identity.account ||
            identityNow()?.instance !== identity.instance ||
            identityNow()?.userId !== identity.userId
        )
            throw new Error('Account changed');
    };
    const client = encryptedGrantClient(identity, identityNow, abort.signal);
    void operation(client, check)
        .catch(() => {
            if (alive && generation === current && !abort.signal.aborted)
                error.value = true;
        })
        .finally(() => {
            if (generation === current) {
                busy.value = false;
                stage.value = null;
                controller = null;
            }
        });
}
async function refresh(client: Client, check: () => void) {
    const [sent, inbox, devices, targets] = await Promise.all([
        client.owned(ownedPage.value),
        client.received(
            receivedPage.value,
            new URLSearchParams(window.location.search).get('inbox'),
            new URLSearchParams(window.location.search).get('received_entry'),
        ),
        client.devices(),
        client.destinations(),
    ]);
    check();
    owned.value = sent.data;
    received.value = inbox.data;
    ownedLast.value = sent.last_page;
    receivedLast.value = inbox.last_page;
    choices.value = devices;
    destinations.value = targets;
}
function create() {
    if (!canCreate.value || !fileId.value) return;
    const replacement=replacingGrant.value;
    if(replacement&&!window.confirm(t('Issue the new signed grant and revoke the old grant atomically? Previously downloaded data cannot be recalled.')))return;
    const credential = password.value;
    password.value = '';
    const collection = contextCollection.value;
    const peer = choices.value.peer.find(
        (row) => row.digest === recipient.value,
    );
    const entry = collection?.entries.find(
        (row) => row.id === contextEntry.value && row.file_id === fileId.value,
    );
    const member = collection?.members.find(
        (row) => row.user_id === peer?.userId,
    );
    if (
        collectionRequested.value &&
        (!collection || !entry || !member || !peer)
    ) {
        error.value = true;
        return;
    }
    const collectionContext =
        replacement?.collection_id && replacementCollection.value && replacementEntry.value
            ? ([replacement.collection_id,replacementEntry.value,replacement.collection_sender_id!,replacement.collection_recipient_id!] as const)
            : collection && entry && member
            ? ([
                  collection.id,
                  entry.id,
                  collection.member_id,
                  member.id,
              ] as const)
            : null;
    const input = {
        fileId: fileId.value,
        credential,
        senderDigest: sender.value,
        recipientDigest: recipient.value,
        selection: { ...selection.value },
        expiresAt: new Date(Math.min(Date.now() + minutes.value * 60000,replacement?Date.parse(replacement.expires_at):Infinity))
            .toISOString()
            .replace(/\.\d{3}Z$/, 'Z'),
        downloadLimit: limit.value,
        collectionContext,
        ...(replacement?{replacement:{grantId:replacement.id,batch:replacementBatch.value.trim().toLowerCase()}}:{}),
    };
    run(async (client, check) => {
        await client.create(input);
        check();if(replacement)clearReplacement();
        await refresh(client, check);
    });
}
function open(row: ReceivedGrant) {
    clearOpened();
    run(async (client, check) => {
        const file = await client.open(row, (value) => {
            check();
            stage.value = value;
        });
        const preview = await inertTextPreview(file.file, file.details).catch(
            () => null,
        );
        check();
        opened.value = { ...file, preview };
        url.value = URL.createObjectURL(file.file);
        if (
            row.collection_context &&
            [
                'audio/mpeg',
                'audio/ogg',
                'audio/wav',
                'audio/flac',
                'audio/mp4',
                'audio/webm',
                'audio/aac',
            ].includes(file.details.mime ?? '')
        ) {
            audioUrl.value = URL.createObjectURL(
                new Blob([file.file], { type: file.details.mime }),
            );
        }
        await refresh(client, check);
    });
}
function revoke(row: OwnedGrant) {
    if (
        !window.confirm(
            t(
                'Future access will stop. Previously downloaded copies cannot be recalled.',
            ),
        )
    )
        return;
    run(async (client, check) => {
        await client.revoke(row.id);
        await refresh(client, check);
    });
}
function save() {
    const file = opened.value,
        target = destinationId.value,
        credential = destinationPassword.value;
    destinationPassword.value = '';
    if (!file || !target || !credential) return;
    run(async (client, check) => {
        const saved = await client.saveCopy(file, target, credential);
        check();
        result.value = saved;
    });
}
function cancel() {
    controller?.abort();
    password.value = '';
    clearOpened();
}
function movePage(kind: 'owned' | 'received', delta: number) {
    if (kind === 'owned') ownedPage.value += delta;
    else receivedPage.value += delta;
    run(refresh);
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
onMounted(() =>
    run(async (client, check) => {
        const params = new URLSearchParams(window.location.search);
        const collection = params.get('collection'),
            entry = params.get('entry');
        collectionRequested.value = collection !== null || entry !== null;
        await refresh(client, check);
        if (collectionRequested.value) {
            if (!collection || !entry)
                throw new Error('Incomplete collection context');
            const details = await client.collection(collection);
            check();
            const selected = details.entries.find(
                (row) => row.id === entry && row.file_id !== null,
            );
            if (!selected || selected.file_id === null)
                throw new Error('Invalid collection entry');
            contextCollection.value = details;
            contextEntry.value = entry;
            fileId.value = selected.file_id;
        }
    }),
);
onBeforeUnmount(() => {
    alive = false;
    reset();
});
</script>

<template>
    <Head :title="t('Encrypted grant integration')" />
    <div class="space-y-4">
        <Card
            ><CardHeader
                ><CardTitle>{{ t('Encrypted grant integration') }}</CardTitle
                ><CardDescription>{{
                    t(
                        'Isolated test environment only. Do not use real files or keys.',
                    )
                }}</CardDescription></CardHeader
            >
            <CardContent class="space-y-2"
                ><Button
                    variant="outline"
                    :disabled="busy"
                    @click="run(refresh)"
                    >{{ t('Refresh') }}</Button
                ><Button v-if="busy" variant="ghost" @click="cancel">{{
                    t('Cancel')
                }}</Button>
                <p v-if="busy" role="status" class="text-sm">
                    {{ t('Loading…') }}
                    <span v-if="stage" dir="ltr">{{ stage }}</span>
                </p>
                <p v-if="error" role="alert" class="text-destructive text-sm">
                    {{
                        t(
                            'Encrypted grant operation failed. Check the vault, device, trust and expiry.',
                        )
                    }}
                </p>
            </CardContent></Card
        >
        <Card
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Create encrypted grant')
                }}</CardTitle
                ><CardDescription>{{
                    t(
                        'Enter the owned encrypted file ID and select an independently verified recipient device.',
                    )
                }}</CardDescription></CardHeader
            >
            <CardContent
                ><form class="space-y-3" @submit.prevent="create">
                    <p
                        v-if="contextCollection"
                        class="rounded border p-2 text-sm"
                    >
                        {{ contextCollection.label }} ·
                        {{ t('Collection grant') }}
                    </p>
                    <a
                        href="/encrypted-collections/manage"
                        class="text-primary text-sm underline"
                        >{{ t('Encrypted collections') }}</a
                    >
                    <div v-if="replacingGrant" class="space-y-2 rounded border p-3 text-sm">
                        <p>{{ t('Replace encrypted grant') }} · <code dir="ltr">{{ replacingGrant.id }}</code></p>
                        <p>{{ t('Enter the verified migration plan ID and destination file ID. The original recipient, remaining limit and expiry are preserved; metadata disclosure is disabled.') }}</p>
                        <Label for="grant-migration-batch">{{ t('Migration plan ID') }}</Label>
                        <Input id="grant-migration-batch" v-model="replacementBatch" maxlength="36" dir="ltr" :disabled="busy" required/>
                        <template v-if="replacingGrant.collection_id">
                            <p>{{ t('Choose an existing destination entry in the same encrypted collection. Other members and grants are unchanged.') }}</p>
                            <Label for="replacement-entry">{{ t('Destination collection entry') }}</Label>
                            <select id="replacement-entry" :value="replacementEntry" :disabled="busy" @change="selectReplacementEntry(($event.target as HTMLSelectElement).value)" class="bg-background w-full rounded border p-2 text-sm">
                                <option value="">{{ t('Choose a destination entry') }}</option>
                                <option v-for="row in replacementEntries" :key="row.id" :value="row.id">#{{ row.file_id }} · {{ row.id }}</option>
                            </select>
                            <p v-if="!replacementEntries.length&&!busy" class="text-muted-foreground">{{ t('Add the verified destination file to this collection first.') }}</p>
                        </template>
                        <Button type="button" size="sm" variant="outline" :disabled="busy" @click="clearReplacement">{{ t('Cancel') }}</Button>
                    </div>
                    <Label for="grant-source">{{ t(replacingGrant?'Destination file ID':'Source file ID') }}</Label
                    ><Input
                        id="grant-source"
                        v-model.number="fileId"
                        :readonly="collectionRequested||!!replacingGrant?.collection_id"
                        type="number"
                        min="1"
                        required
                        :disabled="busy"
                    />
                    <Label for="grant-sender">{{
                        t('Own signing device')
                    }}</Label
                    ><select
                        id="grant-sender"
                        v-model="sender"
                        :disabled="busy"
                        class="bg-background w-full rounded border p-2 text-sm"
                    >
                        <option value="" disabled>
                            {{ t('Select device') }}
                        </option>
                        <option
                            v-for="row in choices.own"
                            :key="row.digest"
                            :value="row.digest"
                        >
                            {{ row.digest }}
                        </option>
                    </select>
                    <Label for="grant-recipient">{{
                        t('Trusted recipients')
                    }}</Label
                    ><select
                        id="grant-recipient"
                        v-model="recipient"
                        :disabled="busy||!!replacingGrant"
                        class="bg-background w-full rounded border p-2 text-sm"
                    >
                        <option value="" disabled>
                            {{ t('Select device') }}
                        </option>
                        <option
                            v-for="row in peerOptions"
                            :key="row.digest"
                            :value="row.digest"
                        >
                            {{ row.label }} · {{ row.digest }}
                        </option>
                    </select>
                    <Label for="grant-vault">{{
                        t('Source vault password')
                    }}</Label
                    ><Input
                        id="grant-vault"
                        v-model="password"
                        type="password"
                        autocomplete="off"
                        required
                        :disabled="busy"
                    />
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div>
                            <Label for="grant-expiry">{{
                                t('Expiry in minutes')
                            }}</Label
                            ><Input
                                id="grant-expiry"
                                v-model.number="minutes"
                                type="number"
                                min="1"
                                max="43200"
                                :disabled="busy"
                            />
                        </div>
                        <div>
                            <Label for="grant-limit">{{
                                t('Download limit')
                            }}</Label
                            ><Input
                                id="grant-limit"
                                v-model.number="limit"
                                type="number"
                                min="1"
                                max="100"
                                :disabled="busy"
                            />
                        </div>
                    </div>
                    <fieldset
                        class="space-y-1 rounded border p-2"
                        :disabled="busy||!!replacingGrant"
                    >
                        <legend class="text-sm">
                            {{ t('Protected metadata disclosure') }}
                        </legend>
                        <label class="flex gap-2 text-sm"
                            ><input
                                v-model="selection.name"
                                type="checkbox"
                            />{{ t('Share filename') }}</label
                        ><label class="flex gap-2 text-sm"
                            ><input
                                v-model="selection.mime"
                                type="checkbox"
                            />{{ t('Share file type') }}</label
                        ><label class="flex gap-2 text-sm"
                            ><input
                                v-model="selection.description"
                                type="checkbox"
                            />{{ t('Share description') }}</label
                        >
                    </fieldset>
                    <Button :disabled="busy || !canCreate" type="submit">{{
                        t(replacingGrant?'Replace encrypted grant':'Create encrypted grant')
                    }}</Button>
                </form></CardContent
            ></Card
        >
        <Card
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Shared by me')
                }}</CardTitle></CardHeader
            ><CardContent class="space-y-2">
                <div
                    v-for="row in owned"
                    :key="row.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded border p-3"
                >
                    <div class="min-w-0 text-sm">
                        <code dir="ltr" class="break-all">{{ row.id }}</code>
                        <p>
                            #{{ row.file_id }} · {{ row.download_count }} /
                            {{ row.download_limit }} ·
                            {{ new Date(row.expires_at).toLocaleString() }}
                        </p>
                    </div>
                    <p v-if="row.reissued_from" class="text-xs text-muted-foreground">{{ t('Reissued from') }} <code dir="ltr">{{ row.reissued_from }}</code></p>
                    <Button v-if="!collectionRequested&&!row.revoked_at&&row.download_count<row.download_limit" size="sm" variant="outline" :disabled="busy" @click="selectReplacement(row)">{{ t('Replace encrypted grant') }}</Button>
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="busy || !!row.revoked_at"
                        @click="revoke(row)"
                        >{{ t('Revoke share') }}</Button
                    >
                </div>
                <p v-if="!owned.length" class="text-muted-foreground text-sm">
                    {{ t('No shares yet.') }}
                </p>
                <div v-if="ownedLast > 1" class="flex justify-between">
                    <Button
                        variant="outline"
                        :disabled="busy || ownedPage <= 1"
                        @click="movePage('owned', -1)"
                        >{{ t('Previous') }}</Button
                    ><Button
                        variant="outline"
                        :disabled="busy || ownedPage >= ownedLast"
                        @click="movePage('owned', 1)"
                        >{{ t('Next') }}</Button
                    >
                </div>
            </CardContent></Card
        >
        <Card
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Shared with me')
                }}</CardTitle
                ><CardDescription>{{
                    t(
                        'Opening a grant consumes one authorized transfer. Verify both contact cards first.',
                    )
                }}</CardDescription></CardHeader
            ><CardContent class="space-y-2">
                <div
                    v-for="row in received"
                    :key="row.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded border p-3"
                >
                    <div class="min-w-0 text-sm">
                        <code dir="ltr" class="break-all">{{ row.id }}</code>
                        <p>
                            <span v-if="row.collection_position != null"
                                >{{ row.collection_position }} · </span
                            >#{{ row.owner_id }} · {{ row.download_count }} /
                            {{ row.download_limit }} ·
                            {{ new Date(row.expires_at).toLocaleString() }}
                        </p>
                    </div>
                    <Button size="sm" :disabled="busy" @click="open(row)">{{
                        t('Open encrypted file')
                    }}</Button>
                </div>
                <p
                    v-if="!received.length"
                    class="text-muted-foreground text-sm"
                >
                    {{ t('No shares yet.') }}
                </p>
                <div v-if="receivedLast > 1" class="flex justify-between">
                    <Button
                        variant="outline"
                        :disabled="busy || receivedPage <= 1"
                        @click="movePage('received', -1)"
                        >{{ t('Previous') }}</Button
                    ><Button
                        variant="outline"
                        :disabled="busy || receivedPage >= receivedLast"
                        @click="movePage('received', 1)"
                        >{{ t('Next') }}</Button
                    >
                </div>
            </CardContent></Card
        >
        <Card v-if="opened"
            ><CardHeader
                ><CardTitle class="text-base">{{
                    t('Authenticated file')
                }}</CardTitle
                ><CardDescription>{{
                    t('Previously downloaded copies cannot be recalled.')
                }}</CardDescription></CardHeader
            ><CardContent class="space-y-3">
                <p class="font-medium break-all">
                    {{ opened.details.name ?? t('Undisclosed filename') }}
                </p>
                <p
                    v-if="opened.details.description"
                    class="text-sm break-all whitespace-pre-wrap"
                >
                    {{ opened.details.description }}
                </p>
                <pre
                    v-if="opened.preview !== null"
                    class="bg-muted rounded p-3 text-sm break-all whitespace-pre-wrap"
                    >{{ opened.preview }}</pre>
                <audio
                    v-if="audioUrl"
                    :src="audioUrl"
                    controls
                    preload="none"
                    class="w-full"
                />
                <div class="flex gap-2">
                    <Button v-if="url" as-child variant="outline"
                        ><a :href="url" download="shared-file.bin">{{
                            t('Download')
                        }}</a></Button
                    ><Button
                        variant="ghost"
                        :disabled="busy"
                        @click="clearOpened"
                        >{{ t('Close') }}</Button
                    >
                </div>
                <form class="space-y-2 border-t pt-3" @submit.prevent="save">
                    <Label for="copy-destination">{{
                        t('Protected destination')
                    }}</Label
                    ><select
                        id="copy-destination"
                        v-model.number="destinationId"
                        :disabled="busy"
                        class="bg-background w-full rounded border p-2 text-sm"
                    >
                        <option :value="null" disabled>
                            {{ t('Select device') }}
                        </option>
                        <option
                            v-for="row in destinations"
                            :key="row.id"
                            :value="row.id"
                        >
                            {{ row.name }}
                        </option>
                    </select>
                    <Label for="copy-password">{{
                        t('Destination vault password')
                    }}</Label
                    ><Input
                        id="copy-password"
                        v-model="destinationPassword"
                        type="password"
                        autocomplete="off"
                        :disabled="busy"
                        required
                    /><Button
                        :disabled="
                            busy || !destinationId || !destinationPassword
                        "
                        type="submit"
                        >{{ t('Save to Personal Library') }}</Button
                    >
                </form>
                <p v-if="result" role="status" class="text-sm">
                    {{ t('Copy upload operation') }} #{{
                        result.operation_id
                    }}
                    · {{ result.status }}
                </p>
            </CardContent></Card
        >
    </div>
</template>

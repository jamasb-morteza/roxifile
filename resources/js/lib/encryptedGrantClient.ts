import {
    encryptMetadata,
    decryptMetadata,
    unlockVault,
    type VaultEnvelope,
    encryptedSize,
    stageDownload,
    type SharedFileKeyScope,
    type MetadataEnvelope,
    type VaultContext,
} from './contentsEncryption.ts';
import {
    createDisclosure,
    selectDisclosedDetails,
    type DisclosureSelection,
    openSharePresentation,
    reencryptShareCopy,
    SHARING_PRESENTATION_LIMIT,
    type DisclosedDetails,
    type Disclosure,
} from './encryptedSharePresentation.ts';
import {
    verifyContactCard,
    wrapAuthenticatedFileKey,
    signGrantPresentation,
    verifyGrantPresentation,
    validContactDigest,
    type PresentationCommitment,
    type CollectionGrantContext,
} from './sharingContactCrypto.ts';
import { ownContactCards, trustedContacts } from './sharingContactStore.ts';
import {
    localSharingDevices,
    proveEncryptedGrant,
    type DeviceChallenge,
} from './sharingDeviceIdentity.ts';
import { sha256OfflineFile } from './offlineSha256.ts';

type Identity = Readonly<{ account: string; instance: string; userId: number }>;
export type ReceivedGrant = Readonly<{
    id: string;
    owner_id: number;
    recipient_id: number;
    file_id: number;
    connection_id: number;
    header: string;
    sender_fingerprint: string;
    sender_digest: string;
    recipient_fingerprint: string;
    recipient_digest: string;
    expires_at: string;
    download_limit: number;
    download_count: number;
    collection_context?: CollectionGrantContext | null;
    collection_position?: number | null;
}>;
type SidecarWire = {
    header: string;
    ciphertext: string;
    signed_envelope: string;
};
type KeyDelivery = {
    signed_envelope: string;
    presentation_manifest: string;
    size: number;
    checksum: string;
    metadata_sidecar: SidecarWire | null;
};
type Source = {
    file_id: number;
    connection_id: number;
    header: string;
    size: number;
    checksum: string;
    vault_envelope: VaultEnvelope;
    metadata_protected: boolean;
    storage_name: string;
    protected_metadata: MetadataEnvelope | null;
    name: string | null;
    mime: string | null;
    description: string | null;
};
export type Destination = {
    id: number;
    name: string;
    vault_envelope: VaultEnvelope;
};
export type OwnedGrant = {
    id: string;
    file_id: number;
    recipient_id: number;
    recipient_digest: string;
    collection_id: string | null;
    collection_entry_id: string | null;
    collection_sender_id: string | null;
    collection_recipient_id: string | null;
    reissued_from: string | null;
    expires_at: string;
    download_limit: number;
    download_count: number;
    revoked_at: string | null;
};
export type CollectionKind = 'folder' | 'workspace' | 'playlist';
export type CollectionSummary = {
    id: string;
    kind: CollectionKind;
    label: string;
    owner_id: number;
    role: 'owner' | 'reader' | 'contributor';
    member_id: string;
};
export type CollectionDetails = Omit<CollectionSummary, 'owner_id'> & {
    root_id: number | null;
    members: { id: string; user_id: number; role: CollectionSummary['role'] }[];
    entries: {
        id: string;
        position: number;
        contributor_id: number;
        file_id: number | null;
        source_playlist_id: number | null;
    }[];
};
type Operation = 'prepare' | 'status' | 'key' | 'download';
const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
const id = (v: unknown): v is number =>
    typeof v === 'number' && Number.isSafeInteger(v) && v > 0;
const reject = (): never => {
    throw new Error('Encrypted grant unavailable or unverified.');
};
const hash = (blob: Blob, signal?: AbortSignal) =>
    sha256OfflineFile(blob, () => signal?.throwIfAborted());
function scopeFor(row: ReceivedGrant, identity: Identity): SharedFileKeyScope {
    if (
        !uuid.test(row.id) ||
        row.recipient_id !== identity.userId ||
        !id(row.owner_id) ||
        row.owner_id === identity.userId ||
        !id(row.file_id) ||
        !id(row.connection_id) ||
        !validContactDigest(row.sender_digest) ||
        !validContactDigest(row.recipient_digest) ||
        !validContactDigest(row.sender_fingerprint) ||
        !validContactDigest(row.recipient_fingerprint) ||
        typeof row.header !== 'string' ||
        row.header.length !== 88 ||
        !Number.isFinite(Date.parse(row.expires_at)) ||
        Date.parse(row.expires_at) <= Date.now() ||
        !Number.isInteger(row.download_limit) ||
        row.download_limit < 1 ||
        row.download_limit > 100 ||
        !Number.isInteger(row.download_count) ||
        row.download_count < 0 ||
        row.download_count >= row.download_limit
    )
        return reject();
    return {
        instance: identity.instance,
        grantId: row.id,
        owner: { userId: row.owner_id, connectionId: row.connection_id },
        fileId: row.file_id,
        recipientId: identity.userId,
        recipientFingerprint: row.recipient_fingerprint,
        header: row.header,
    };
}
async function encodeBlob(blob: Blob): Promise<string> {
    if (blob.size > encryptedSize(16384)) return reject();
    return btoa(
        String.fromCharCode(...new Uint8Array(await blob.arrayBuffer())),
    );
}
function decodeSidecar(wire: SidecarWire | null): Disclosure | null {
    if (wire === null) return null;
    if (
        !wire ||
        typeof wire.ciphertext !== 'string' ||
        wire.ciphertext.length > 22032 ||
        typeof wire.header !== 'string' ||
        typeof wire.signed_envelope !== 'string'
    )
        return reject();
    const bytes = Uint8Array.from(atob(wire.ciphertext), (c) =>
        c.charCodeAt(0),
    );
    if (
        btoa(String.fromCharCode(...bytes)) !== wire.ciphertext ||
        bytes.length > encryptedSize(16384)
    )
        return reject();
    return {
        header: wire.header,
        ciphertext: new Blob([bytes]),
        signedEnvelope: wire.signed_envelope,
        dispose: async () => {},
    };
}
async function commitment(
    data: KeyDelivery,
    expiresAt: string,
    downloadLimit: number,
    disclosure: Disclosure | null,
    signal?: AbortSignal,
    collectionContext?: CollectionGrantContext | null,
): Promise<PresentationCommitment> {
    return {
        collectionContext,
        size: data.size,
        checksum: data.checksum,
        expiresAt,
        downloadLimit,
        envelope: data.signed_envelope,
        sidecar:
            disclosure === null
                ? null
                : {
                      header: disclosure.header,
                      checksum: await hash(disclosure.ciphertext, signal),
                      envelope: disclosure.signedEnvelope,
                  },
    };
}

/** Same-origin candidate API. No production caller; server still enforces isolated testing.
 * identityNow must read the actual current Inertia account, never a cached grant. */
export function encryptedGrantClient(
    identityInput: Identity,
    identityNow: () => Identity | null,
    signal: AbortSignal,
) {
    const identity = Object.freeze({ ...identityInput });
    function check(): void {
        signal.throwIfAborted();
        const active = identityNow();
        if (
            !active ||
            active.account !== identity.account ||
            active.instance !== identity.instance ||
            active.userId !== identity.userId ||
            !validContactDigest(identity.account) ||
            !validContactDigest(identity.instance) ||
            !id(identity.userId)
        )
            reject();
    }
    async function request(
        path: string,
        method = 'GET',
        body?: object,
    ): Promise<Response> {
        check();
        const csrf = decodeURIComponent(
            document.cookie
                .split('; ')
                .find((c) => c.startsWith('XSRF-TOKEN='))
                ?.slice(11) ?? '',
        );
        const response = await fetch(path, {
            method,
            credentials: 'same-origin',
            redirect: 'error',
            cache: 'no-store',
            signal,
            headers: {
                Accept: 'application/json',
                'X-Roxifile-Sharing-Scope': identity.account,
                ...(method === 'GET'
                    ? {}
                    : {
                          'Content-Type': 'application/json',
                          'X-XSRF-TOKEN': csrf,
                      }),
            },
            ...(body === undefined ? {} : { body: JSON.stringify(body) }),
        });
        check();
        if (!response.ok) {
            await response.body?.cancel().catch(() => {});
            reject();
        }
        return response;
    }
    async function json<T>(
        path: string,
        method = 'GET',
        body?: object,
    ): Promise<T> {
        const result = (await (await request(path, method, body)).json()) as T;
        check();
        return result;
    }
    async function online(
        userId: number,
        fingerprint: string,
        digest: string,
    ): Promise<void> {
        const status = await json<{ active: boolean }>(
            '/settings/trusted-recipients/status',
            'POST',
            { recipient_id: userId, fingerprint, digest },
        );
        if (status.active !== true) reject();
    }
    async function localPins(senderDigest: string, recipientDigest: string) {
        check();
        const own = await ownContactCards(
            identity.account,
            identity.instance,
            identity.userId,
        );
        const trusted = await trustedContacts(
            identity.account,
            identity.instance,
        );
        check();
        return {
            own: own.find((row) => row.digest === senderDigest),
            peer: trusted.find(
                (row) => row.digest === recipientDigest && !row.revoked,
            ),
        };
    }
    return {
        async received(
            page = 1,
            collection?: string | null,
            entry?: string | null,
        ) {
            if (
                (collection && !uuid.test(collection)) ||
                (entry && (!collection || !uuid.test(entry)))
            )
                return reject();
            return json<{
                data: ReceivedGrant[];
                current_page: number;
                last_page: number;
            }>(
                '/encrypted-grants/received?page=' +
                    Math.max(1, Math.floor(page)) +
                    (collection ? '&collection=' + collection : '') +
                    (entry ? '&entry=' + entry : ''),
            );
        },
        async owned(page = 1) {
            return json<{
                data: OwnedGrant[];
                current_page: number;
                last_page: number;
            }>('/encrypted-grants?page=' + Math.max(1, Math.floor(page)));
        },
        async revoke(grantId: string) {
            if (!uuid.test(grantId)) reject();
            await request('/encrypted-grants/' + grantId, 'DELETE');
        },
        async collections(page = 1) {
            return json<{
                data: CollectionSummary[];
                last_page: number;
                current_page: number;
            }>('/encrypted-collections?page=' + Math.max(1, Math.floor(page)));
        },
        async collection(collectionId: string) {
            if (!uuid.test(collectionId)) return reject();
            return json<CollectionDetails>(
                '/encrypted-collections/' + collectionId,
            );
        },
        async createCollection(
            kind: CollectionKind,
            label: string,
            rootId: number | null,
        ) {
            return json<{ id: string }>('/encrypted-collections', 'POST', {
                kind,
                label,
                root_id: rootId,
            });
        },
        async inviteCollection(
            collectionId: string,
            userId: number,
            role: 'reader' | 'contributor',
        ) {
            if (!uuid.test(collectionId) || !id(userId)) return reject();
            return json<{ id: string }>(
                '/encrypted-collections/' + collectionId + '/members',
                'POST',
                { user_id: userId, role },
            );
        },
        async addCollectionEntry(
            collectionId: string,
            fileId: number,
            sourcePlaylistId: number | null,
        ) {
            if (!uuid.test(collectionId) || !id(fileId)) return reject();
            return json<{ id: string }>(
                '/encrypted-collections/' + collectionId + '/entries',
                'POST',
                { file_id: fileId, source_playlist_id: sourcePlaylistId },
            );
        },
        async retireCollection(
            collectionId: string,
            kind?: 'member' | 'entry',
            target?: string,
        ) {
            if (
                !uuid.test(collectionId) ||
                (kind && (!target || !uuid.test(target)))
            )
                return reject();
            await request(
                '/encrypted-collections/' +
                    collectionId +
                    (kind ? '/' + kind + '/' + target : ''),
                'DELETE',
            );
        },
        async devices() {
            check();
            const [own, peer] = await Promise.all([
                ownContactCards(
                    identity.account,
                    identity.instance,
                    identity.userId,
                ),
                trustedContacts(identity.account, identity.instance),
            ]);
            check();
            return {
                own: own.map((row) => ({
                    digest: row.digest,
                    fingerprint: row.fingerprint,
                })),
                peer: peer
                    .filter((row) => !row.revoked)
                    .map((row) => ({
                        digest: row.digest,
                        label: row.label,
                        userId: row.userId,
                        fingerprint: row.fingerprint,
                    })),
            };
        },
        async destinations() {
            return (
                await json<{ connections: Destination[] }>(
                    '/encrypted-grants/destinations',
                )
            ).connections;
        },
        async create(input: {
            fileId: number;
            credential: string;
            senderDigest: string;
            recipientDigest: string;
            selection: DisclosureSelection;
            expiresAt: string;
            downloadLimit: number;
            collectionContext?: CollectionGrantContext | null;
            replacement?: { grantId: string; batch: string };
        }) {
            const {
                fileId,
                senderDigest,
                recipientDigest,
                expiresAt,
                downloadLimit,
                credential,
            } = input;
            const selection = { ...input.selection };
            const context =
                input.collectionContext == null
                    ? null
                    : (Object.freeze([
                          ...input.collectionContext,
                      ]) as CollectionGrantContext);
            if (input.replacement && (!uuid.test(input.replacement.grantId) || !uuid.test(input.replacement.batch) || selection.name || selection.mime || selection.description)) reject();
            if (!id(fileId)) reject();
            const source = await json<Source>(
                '/encrypted-grants/source/' + fileId,
            );
            if (
                source.file_id !== fileId ||
                !id(source.connection_id) ||
                source.size > encryptedSize(SHARING_PRESENTATION_LIMIT) ||
                !validContactDigest(source.checksum)
            )
                reject();
            const pins = await localPins(senderDigest, recipientDigest);
            if (!pins.own || !pins.peer) return reject();
            const own = pins.own,
                peer = pins.peer;
            const scope: SharedFileKeyScope = {
                instance: identity.instance,
                grantId: crypto.randomUUID(),
                owner: {
                    userId: identity.userId,
                    connectionId: source.connection_id,
                },
                fileId,
                recipientId: peer.userId,
                recipientFingerprint: peer.fingerprint,
                header: source.header,
            };
            const assertCurrent = async () => {
                const next = await localPins(senderDigest, recipientDigest);
                if (
                    !next.own ||
                    !next.peer ||
                    next.own.jws !== own.jws ||
                    next.peer.jws !== peer.jws
                )
                    reject();
                await online(identity.userId, own.fingerprint, own.digest);
                await online(peer.userId, peer.fingerprint, peer.digest);
                check();
            };
            await assertCurrent();
            const vault = await unlockVault(
                source.vault_envelope,
                credential,
                scope.owner,
            );
            let details: DisclosedDetails = {};
            if (selection.name || selection.mime || selection.description) {
                const metadata = source.metadata_protected
                    ? await decryptMetadata(
                          source.protected_metadata ?? reject(),
                          vault,
                          scope.owner,
                          source.storage_name,
                      )
                    : {
                          name: source.name ?? 'shared-file',
                          mime: source.mime ?? 'application/octet-stream',
                          description: source.description ?? '',
                      };
                details = selectDisclosedDetails(metadata, selection);
            }
            await assertCurrent();
            const signedEnvelope = await wrapAuthenticatedFileKey(
                vault,
                own.jws,
                own.digest,
                own.signingKeys.privateKey,
                peer.jws,
                peer.digest,
                scope,
            );
            const sidecar = await createDisclosure(
                details,
                scope,
                own,
                own.signingKeys.privateKey,
                peer,
                signal,
            );
            try {
                const delivery: KeyDelivery = {
                    size: source.size,
                    checksum: source.checksum,
                    signed_envelope: signedEnvelope,
                    presentation_manifest: '',
                    metadata_sidecar:
                        sidecar === null
                            ? null
                            : {
                                  header: sidecar.header,
                                  ciphertext: await encodeBlob(
                                      sidecar.ciphertext,
                                  ),
                                  signed_envelope: sidecar.signedEnvelope,
                              },
                };
                const sender = await verifyContactCard(
                    own.jws,
                    identity.instance,
                    own.digest,
                );
                delivery.presentation_manifest = await signGrantPresentation(
                    scope,
                    sender,
                    peer.digest,
                    await commitment(
                        delivery,
                        expiresAt,
                        downloadLimit,
                        sidecar,
                        signal,
                        context,
                    ),
                    own.signingKeys.privateKey,
                );
                await assertCurrent();
                return await json<{ id: string }>(input.replacement ? '/encrypted-grants/'+input.replacement.grantId+'/reissue/'+input.replacement.batch : '/encrypted-grants', 'POST', {
                    id: scope.grantId,
                    file_id: scope.fileId,
                    recipient_id: scope.recipientId,
                    sender_card: own.jws,
                    recipient_card: peer.jws,
                    sender_digest: own.digest,
                    recipient_digest: peer.digest,
                    signed_envelope: delivery.signed_envelope,
                    presentation_manifest: delivery.presentation_manifest,
                    metadata_sidecar: delivery.metadata_sidecar,
                    collection_context: context,
                    expires_at: expiresAt,
                    download_limit: downloadLimit,
                });
            } finally {
                await sidecar?.dispose();
            }
        },
        async saveCopy(
            opened: { file: Blob; details: DisclosedDetails },
            destinationId: number,
            credential: string,
        ) {
            const destination = (
                await json<{ connections: Destination[] }>(
                    '/encrypted-grants/destinations',
                )
            ).connections.find((row) => row.id === destinationId);
            if (!destination) return reject();
            const context = {
                userId: identity.userId,
                connectionId: destination.id,
            };
            const key = await unlockVault(
                destination.vault_envelope,
                credential,
                context,
            );
            const prepared = await prepareProtectedLibraryCopy({
                ...opened,
                recipientId: identity.userId,
                destination: context,
                destinationKey: key,
                assertCurrent: async () => check(),
                signal,
            });
            try {
                const form = new FormData();
                form.append('file', prepared.file, prepared.storageName);
                form.append('connection_id', String(prepared.connectionId));
                form.append('encrypted', '1');
                for (const [name, value] of Object.entries(
                    prepared.protectedMetadata,
                ))
                    form.append(
                        'protected_metadata[' + name + ']',
                        String(value),
                    );
                check();
                const csrf = decodeURIComponent(
                    document.cookie
                        .split('; ')
                        .find((c) => c.startsWith('XSRF-TOKEN='))
                        ?.slice(11) ?? '',
                );
                const response = await fetch('/encrypted-grants/library-copy', {
                    method: 'POST',
                    credentials: 'same-origin',
                    redirect: 'error',
                    cache: 'no-store',
                    signal,
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': csrf,
                        'X-Roxifile-Sharing-Scope': identity.account,
                    },
                    body: form,
                });
                check();
                if (!response.ok) reject();
                const result = (await response.json()) as {
                    operation_id: number;
                    file_id: number;
                    status: string;
                };
                check();
                return result;
            } finally {
                await prepared.dispose();
            }
        },
        async open(
            rowInput: ReceivedGrant,
            onProgress?: (
                stage: 'prepare' | 'status' | 'download' | 'verify',
            ) => void,
        ) {
            const row = Object.freeze({
                ...rowInput,
                collection_context:
                    rowInput.collection_context == null
                        ? null
                        : (Object.freeze([
                              ...rowInput.collection_context,
                          ]) as CollectionGrantContext),
            });
            const scope = scopeFor(row, identity);
            const pins = await localPins(
                row.recipient_digest,
                row.sender_digest,
            );
            if (
                !pins.own ||
                !pins.peer ||
                pins.own.fingerprint !== row.recipient_fingerprint ||
                pins.peer.fingerprint !== row.sender_fingerprint ||
                pins.peer.userId !== row.owner_id
            )
                return reject();
            const own = pins.own,
                peer = pins.peer;
            const device = (await localSharingDevices(identity.account)).find(
                (d) => d.fingerprint === row.recipient_fingerprint,
            );
            if (!device) return reject();
            const sender = await verifyContactCard(
                peer.jws,
                identity.instance,
                peer.digest,
            );
            const assertLocal = async () => {
                const next = await localPins(own.digest, peer.digest);
                if (
                    !next.own ||
                    !next.peer ||
                    next.own.jws !== own.jws ||
                    next.peer.jws !== peer.jws ||
                    !(await localSharingDevices(identity.account)).some(
                        (d) => d.fingerprint === device.fingerprint,
                    )
                )
                    reject();
                check();
            };
            const access = async (operation: Operation) => {
                await assertLocal();
                const base = '/encrypted-grants/' + row.id;
                const challenge = await json<DeviceChallenge>(
                    base + '/challenge/' + operation,
                    'POST',
                );
                const proof = await proveEncryptedGrant(
                    device,
                    identity.account,
                    row.id,
                    operation,
                    row.recipient_fingerprint,
                    challenge,
                );
                await assertLocal();
                return request(base + '/access/' + operation, 'POST', {
                    challenge_id: challenge.challenge_id,
                    proof,
                });
            };
            // Key and signed policy are verified before spending a transfer.
            const delivery = (await (
                await access('key')
            ).json()) as KeyDelivery;
            check();
            if (
                !Number.isSafeInteger(delivery.size) ||
                delivery.size < 80 ||
                delivery.size > encryptedSize(SHARING_PRESENTATION_LIMIT)
            )
                reject();
            const disclosure = decodeSidecar(delivery.metadata_sidecar);
            await verifyGrantPresentation(
                delivery.presentation_manifest,
                scope,
                sender,
                own.digest,
                await commitment(
                    delivery,
                    row.expires_at,
                    row.download_limit,
                    disclosure,
                    signal,
                    row.collection_context,
                ),
            );
            await online(row.owner_id, peer.fingerprint, peer.digest);
            await online(identity.userId, own.fingerprint, own.digest);
            onProgress?.('prepare');
            await (await access('prepare')).json();
            onProgress?.('status');
            let ready = false;
            for (let attempt = 0; attempt < 20; attempt++) {
                const status = (await (await access('status')).json()) as {
                    ready: boolean;
                    status: string | null;
                };
                check();
                if (status.ready === true) {
                    ready = true;
                    break;
                }
                if (status.status === 'failed' || status.status === 'cancelled')
                    reject();
                await new Promise<void>((resolve, rejectPromise) => {
                    const abort = () => {
                        clearTimeout(timer);
                        rejectPromise(signal.reason);
                    };
                    const timer = setTimeout(() => {
                        signal.removeEventListener('abort', abort);
                        resolve();
                    }, 1500);
                    signal.addEventListener('abort', abort, { once: true });
                    if (signal.aborted) abort();
                });
            }
            if (!ready) reject();
            onProgress?.('download');
            const response = await access('download');
            if (
                response.headers.get('Content-Type')?.split(';')[0] !==
                'application/octet-stream'
            ) {
                await response.body?.cancel();
                return reject();
            }
            const staged = await stageDownload(response, delivery.size, signal);
            try {
                onProgress?.('verify');
                // The server already charged/authorized this response. Do not request
                // another grant proof after the final transfer; the quota may be exhausted.
                return await openSharePresentation({
                    presentation: {
                        scope,
                        ciphertext: staged.file,
                        signedEnvelope: delivery.signed_envelope,
                        checksum: delivery.checksum,
                        disclosure,
                    },
                    expectedScope: scope,
                    sender: peer,
                    recipient: own,
                    privateKey: device.privateKey,
                    assertCurrent: assertLocal,
                    signal,
                });
            } finally {
                await staged.dispose();
            }
        },
    };
}

/** Prepare only an encrypted, opaque upload for a separately unlocked protected
 * destination vault. No upload side effect; existing library upload must authorize it. */
export async function prepareProtectedLibraryCopy(input: {
    file: Blob;
    details: DisclosedDetails;
    recipientId: number;
    destination: VaultContext;
    destinationKey: CryptoKey;
    assertCurrent: () => Promise<void>;
    signal?: AbortSignal;
}): Promise<{
    file: Blob;
    storageName: string;
    protectedMetadata: MetadataEnvelope;
    connectionId: number;
    dispose: () => Promise<void>;
}> {
    const destination = Object.freeze({ ...input.destination });
    const details = { ...input.details };
    const staged = await reencryptShareCopy(
        input.file,
        input.recipientId,
        input.destinationKey,
        destination,
        input.assertCurrent,
        input.signal,
    );
    try {
        const storageName = crypto.randomUUID();
        const protectedMetadata = await encryptMetadata(
            {
                name: details.name ?? 'shared-file',
                mime: details.mime ?? 'application/octet-stream',
                description: details.description ?? '',
                tags: [],
            },
            input.destinationKey,
            destination,
            storageName,
        );
        await input.assertCurrent();
        input.signal?.throwIfAborted();
        return {
            file: staged.file,
            storageName,
            protectedMetadata,
            connectionId: destination.connectionId,
            dispose: staged.dispose,
        };
    } catch (error) {
        await staged.dispose();
        throw error;
    }
}

import {
    createVault,
    encryptFile,
    encryptMetadata,
    decryptMetadata,
    decryptFileStream,
} from '../../resources/js/lib/contentsEncryption.ts';
import { encryptedGrantClient } from '../../resources/js/lib/encryptedGrantClient.ts';
import { createLocalSharingDevice } from '../../resources/js/lib/sharingDeviceIdentity.ts';
import {
    newOwnContactCard,
    pinContact,
} from '../../resources/js/lib/sharingContactStore.ts';

export async function runGrantIntegrationBrowser() {
    const hex = (bytes) =>
        Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    const digest = async (blob) =>
        hex(
            new Uint8Array(
                await crypto.subtle.digest('SHA-256', await blob.arrayBuffer()),
            ),
        );
    const instance = 'd'.repeat(64),
        owner = { account: 'e'.repeat(64), instance, userId: 101 },
        recipient = { account: 'f'.repeat(64), instance, userId: 102 };
    const senderDevice = await createLocalSharingDevice(
            owner.account,
            'Sender',
        ),
        receiverDevice = await createLocalSharingDevice(
            recipient.account,
            'Receiver',
        );
    const sender = await newOwnContactCard(
            owner.account,
            instance,
            owner.userId,
            senderDevice,
        ),
        receiver = await newOwnContactCard(
            recipient.account,
            instance,
            recipient.userId,
            receiverDevice,
        );
    await pinContact(
        owner.account,
        instance,
        owner.userId,
        receiver.jws,
        receiver.digest,
        'Receiver',
    );
    await pinContact(
        recipient.account,
        instance,
        recipient.userId,
        sender.jws,
        sender.digest,
        'Sender',
    );
    const collectionContext = Array.from({ length: 4 }, () =>
        crypto.randomUUID(),
    );
    const credential = 'test-vault-password-123';
    const originContext = { userId: owner.userId, connectionId: 71 },
        destination = { userId: recipient.userId, connectionId: 72 };
    const sourceVault = await createVault(credential, originContext),
        targetVault = await createVault(credential, destination);
    const content = 'Authenticated browser integration fixture',
        ciphertext = await encryptFile(
            new Blob([content]),
            sourceVault.key,
            originContext,
        );
    const header = btoa(
        String.fromCharCode(
            ...new Uint8Array(await ciphertext.file.slice(0, 64).arrayBuffer()),
        ),
    );
    const checksum = await digest(ciphertext.file);
    const sourceName = 'opaque-source';
    const metadata = await encryptMetadata(
        {
            name: 'private.txt',
            mime: 'text/plain',
            description: 'secret',
            tags: ['hidden'],
        },
        sourceVault.key,
        originContext,
        sourceName,
    );
    let active = owner,
        stored = null,
        used = 0,
        uploadVerified = false,
        proofs = 0;
    const originalFetch = globalThis.fetch;
    const json = (data, status = 200) =>
        new Response(JSON.stringify(data), {
            status,
            headers: { 'Content-Type': 'application/json' },
        });
    const challenges = new Map();
    globalThis.fetch = async (path, options = {}) => {
        const method = options.method ?? 'GET';
        if (options.headers['X-Roxifile-Sharing-Scope'] !== active.account)
            throw new Error('Account header mismatch');
        if (path.startsWith('/settings/trusted-recipients/status'))
            return json({ active: true });
        if (path === '/encrypted-grants/source/8' && active === owner)
            return json({
                file_id: 8,
                connection_id: 71,
                header,
                size: ciphertext.file.size,
                checksum,
                vault_envelope: sourceVault.envelope,
                metadata_protected: true,
                storage_name: sourceName,
                protected_metadata: metadata,
                name: null,
                mime: null,
                description: null,
            });
        if (
            path === '/encrypted-grants' &&
            method === 'POST' &&
            active === owner
        ) {
            stored = JSON.parse(options.body);
            if (
                options.body.includes(credential) ||
                options.body.includes('private.txt') ||
                options.body.includes('hidden')
            )
                throw new Error('Leaked plaintext');
            return json({ id: stored.id }, 201);
        }
        if (
            path.startsWith('/encrypted-grants/received') &&
            active === recipient
        )
            return json({
                data: used
                    ? []
                    : [
                          {
                              id: stored.id,
                              owner_id: 101,
                              recipient_id: 102,
                              file_id: 8,
                              connection_id: 71,
                              header,
                              sender_fingerprint: sender.fingerprint,
                              sender_digest: sender.digest,
                              recipient_fingerprint: receiver.fingerprint,
                              recipient_digest: receiver.digest,
                              expires_at: stored.expires_at,
                              collection_context: stored.collection_context,
                              download_limit: 1,
                              download_count: 0,
                          },
                      ],
                current_page: 1,
                last_page: 1,
            });
        if (path === '/encrypted-grants/destinations' && active === recipient)
            return json({
                connections: [
                    {
                        id: 72,
                        name: 'Protected',
                        vault_envelope: targetVault.envelope,
                    },
                ],
            });
        if (path === '/encrypted-grants/library-copy' && active === recipient) {
            const f = options.body.get('file');
            const meta = Object.fromEntries(
                ['salt', 'iv', 'ciphertext'].map((k) => [
                    k,
                    options.body.get('protected_metadata[' + k + ']'),
                ]),
            );
            meta.version = Number(
                options.body.get('protected_metadata[version]'),
            );
            const decoded = await decryptMetadata(
                meta,
                targetVault.key,
                destination,
                f.name,
            );
            uploadVerified =
                decoded.name === 'private.txt' &&
                decoded.description === '' &&
                decoded.tags.length === 0 &&
                (await new Response(
                    await decryptFileStream(f, targetVault.key, destination),
                ).text()) === content &&
                f.name !== 'private.txt' &&
                options.body.get('connection_id') === '72';
            return json(
                { operation_id: 1, file_id: 99, status: 'completed' },
                202,
            );
        }
        const match =
            /^\/encrypted-grants\/([^/]+)\/(challenge|access)\/(key|prepare|status|download)$/.exec(
                path,
            );
        if (match && active === recipient && match[1] === stored.id && !used) {
            const [, grant, kind, operation] = match;
            if (kind === 'challenge') {
                const challenge_id = crypto.randomUUID(),
                    secret = crypto.getRandomValues(new Uint8Array(32));
                const key = await crypto.subtle.importKey(
                    'raw',
                    secret,
                    { name: 'HMAC', hash: 'SHA-256' },
                    true,
                    ['sign'],
                );
                const wrapped = await crypto.subtle.wrapKey(
                    'raw',
                    key,
                    receiverDevice.publicKey,
                    { name: 'RSA-OAEP' },
                );
                const proof = hex(
                    new Uint8Array(
                        await crypto.subtle.sign(
                            'HMAC',
                            key,
                            new TextEncoder().encode(
                                [
                                    'roxifile:encrypted-grant-proof:v1',
                                    grant,
                                    challenge_id,
                                    operation,
                                    recipient.account,
                                    receiver.fingerprint,
                                ].join(':'),
                            ),
                        ),
                    ),
                );
                challenges.set(challenge_id, { operation, proof });
                return json({
                    challenge_id,
                    ciphertext: btoa(
                        String.fromCharCode(...new Uint8Array(wrapped)),
                    ),
                });
            }
            const { challenge_id, proof } = JSON.parse(options.body);
            const expected = challenges.get(challenge_id);
            challenges.delete(challenge_id);
            if (
                !expected ||
                expected.operation !== operation ||
                expected.proof !== proof
            )
                return json({}, 422);
            proofs++;
            if (operation === 'key')
                return json({
                    signed_envelope: stored.signed_envelope,
                    presentation_manifest: stored.presentation_manifest,
                    metadata_sidecar: stored.metadata_sidecar,
                    size: ciphertext.file.size,
                    checksum,
                });
            if (operation === 'prepare') return json({ accepted: true }, 202);
            if (operation === 'status')
                return json({ ready: true, status: 'completed' });
            used++;
            return new Response(ciphertext.file, {
                headers: { 'Content-Type': 'application/octet-stream' },
            });
        }
        return json({}, 404);
    };
    try {
        const signal = new AbortController().signal;
        const senderClient = encryptedGrantClient(owner, () => active, signal);
        const created = await senderClient.create({
            collectionContext,
            fileId: 8,
            credential,
            senderDigest: sender.digest,
            recipientDigest: receiver.digest,
            selection: { name: true, mime: true, description: false },
            expiresAt: new Date(Date.now() + 600000)
                .toISOString()
                .replace(/\.\d{3}Z$/, 'Z'),
            downloadLimit: 1,
        });
        if (
            JSON.stringify(stored.collection_context) !==
            JSON.stringify(collectionContext)
        )
            throw new Error('Collection context not sent');
        active = recipient;
        let staleDenied = false;
        try {
            await senderClient.owned();
        } catch {
            staleDenied = true;
        }
        const receiverClient = encryptedGrantClient(
            recipient,
            () => active,
            signal,
        );
        const inbox = await receiverClient.received();
        const result = await receiverClient.open(inbox.data[0]);
        const saved = await receiverClient.saveCopy(result, 72, credential);
        return {
            created: created.id === stored.id,
            opened: (await result.file.text()) === content,
            metadataHidden:
                !('description' in result.details) &&
                result.details.name === 'private.txt',
            uploadVerified,
            proofs,
            staleDenied,
            saved: saved.file_id === 99,
        };
    } finally {
        globalThis.fetch = originalFetch;
        await ciphertext.dispose();
    }
}

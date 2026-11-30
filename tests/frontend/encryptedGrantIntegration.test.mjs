import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createPublicKey, verify } from 'node:crypto';
import {
    createSharingDeviceKey,
    decryptFileStream,
    decryptMetadata,
} from '../../resources/js/lib/contentsEncryption.ts';
import {
    createContactCard,
    createContactSigningKey,
    signGrantPresentation,
    verifyGrantPresentation,
} from '../../resources/js/lib/sharingContactCrypto.ts';
import { prepareProtectedLibraryCopy } from '../../resources/js/lib/encryptedGrantClient.ts';

void test('signed presentation commits exact bytes, both pins, policy and optional sidecar', async () => {
    const instance = 'a'.repeat(64),
        keys = await createSharingDeviceKey(),
        signing = await createContactSigningKey();
    const sender = await createContactCard(
        instance,
        7,
        keys.publicKey,
        signing,
    );
    const scope = {
        instance,
        grantId: crypto.randomUUID(),
        owner: { userId: 7, connectionId: 8 },
        fileId: 9,
        recipientId: 10,
        recipientFingerprint: 'b'.repeat(64),
        header: 'header',
    };
    const recipientDigest = 'c'.repeat(64);
    const data = {
        size: 100,
        checksum: 'd'.repeat(64),
        expiresAt: '2026-12-01T00:00:00Z',
        downloadLimit: 2,
        envelope: 'opaque-envelope',
        sidecar: {
            header: 'other-header',
            checksum: 'e'.repeat(64),
            envelope: 'opaque-sidecar-envelope',
        },
    };
    const manifest = await signGrantPresentation(
        scope,
        sender,
        recipientDigest,
        data,
        signing.privateKey,
    );
    await verifyGrantPresentation(
        manifest,
        scope,
        sender,
        recipientDigest,
        data,
    );
    const [header, payload, signature] = manifest.split('.');
    assert.equal(
        verify(
            'sha256',
            Buffer.from(header + '.' + payload),
            {
                key: createPublicKey({
                    key: Buffer.from(
                        await crypto.subtle.exportKey(
                            'spki',
                            sender.signingKey,
                        ),
                    ),
                    type: 'spki',
                    format: 'der',
                }),
                dsaEncoding: 'ieee-p1363',
            },
            Buffer.from(signature, 'base64url'),
        ),
        true,
    );
    const decoded = JSON.parse(Buffer.from(payload, 'base64url'));
    assert.deepEqual(decoded, [
        'roxifile:grant-presentation:experimental:1',
        instance,
        scope.grantId,
        7,
        8,
        9,
        10,
        scope.recipientFingerprint,
        scope.header,
        sender.digest,
        recipientDigest,
        100,
        data.checksum,
        data.expiresAt,
        2,
        createHash('sha256').update(data.envelope).digest('hex'),
        [
            data.sidecar.header,
            data.sidecar.checksum,
            createHash('sha256').update(data.sidecar.envelope).digest('hex'),
        ],
    ]);
    for (const changed of [
        { ...data, downloadLimit: 3 },
        { ...data, expiresAt: '2026-12-02T00:00:00Z' },
        { ...data, checksum: 'f'.repeat(64) },
        { ...data, sidecar: null },
        { ...data, sidecar: { ...data.sidecar, checksum: 'f'.repeat(64) } },
        { ...data, envelope: 'changed' },
    ])
        await assert.rejects(
            verifyGrantPresentation(
                manifest,
                scope,
                sender,
                recipientDigest,
                changed,
            ),
        );
    await assert.rejects(
        verifyGrantPresentation(
            manifest,
            { ...scope, fileId: 99 },
            sender,
            recipientDigest,
            data,
        ),
    );
    await assert.rejects(
        verifyGrantPresentation(manifest, scope, sender, 'f'.repeat(64), data),
    );
    const collectionContext = Array.from({ length: 4 }, () =>
        crypto.randomUUID(),
    );
    const collectionData = { ...data, collectionContext };
    const bound = await signGrantPresentation(
        scope,
        sender,
        recipientDigest,
        collectionData,
        signing.privateKey,
    );
    await verifyGrantPresentation(
        bound,
        scope,
        sender,
        recipientDigest,
        collectionData,
    );
    const collectionPayload = JSON.parse(
        Buffer.from(bound.split('.')[1], 'base64url'),
    );
    assert.equal(
        collectionPayload[0],
        'roxifile:grant-presentation:experimental:2',
    );
    assert.deepEqual(collectionPayload.at(-1), collectionContext);
    await assert.rejects(
        verifyGrantPresentation(bound, scope, sender, recipientDigest, data),
    );
    await assert.rejects(
        verifyGrantPresentation(
            manifest,
            scope,
            sender,
            recipientDigest,
            collectionData,
        ),
    );
    for (let i = 0; i < 4; i++) {
        const changed = [...collectionContext];
        changed[i] = crypto.randomUUID();
        await assert.rejects(
            verifyGrantPresentation(bound, scope, sender, recipientDigest, {
                ...data,
                collectionContext: changed,
            }),
        );
    }
    const absent = await signGrantPresentation(
        scope,
        sender,
        recipientDigest,
        { ...data, sidecar: null },
        signing.privateKey,
    );
    await assert.rejects(
        verifyGrantPresentation(absent, scope, sender, recipientDigest, data),
    );
});

void test('protected library copy has fresh opaque identity, independently encrypted content and metadata', async () => {
    const destination = { userId: 9, connectionId: 11 };
    const key = await crypto.subtle.importKey(
        'raw',
        crypto.getRandomValues(new Uint8Array(32)),
        'HKDF',
        false,
        ['deriveKey'],
    );
    const file = new Blob(['private shared bytes']),
        details = {
            name: 'secret.txt',
            mime: 'text/plain',
            description: 'private description',
        };
    const input = {
        file,
        details,
        recipientId: 9,
        destination,
        destinationKey: key,
        assertCurrent: async () => {},
    };
    const copy = await prepareProtectedLibraryCopy(input);
    try {
        assert.match(copy.storageName, /^[a-f0-9-]{36}$/);
        assert.equal(copy.connectionId, 11);
        assert.equal(
            await new Response(
                await decryptFileStream(copy.file, key, destination),
            ).text(),
            'private shared bytes',
        );
        assert.deepEqual(
            await decryptMetadata(
                copy.protectedMetadata,
                key,
                destination,
                copy.storageName,
            ),
            { ...details, tags: [] },
        );
        assert.equal(
            JSON.stringify(copy.protectedMetadata).includes('secret.txt'),
            false,
        );
        assert.equal(
            Buffer.from(await copy.file.arrayBuffer()).includes(
                'private shared bytes',
            ),
            false,
        );
        await assert.rejects(
            prepareProtectedLibraryCopy({
                ...input,
                destination: { userId: 7, connectionId: 11 },
            }),
        );
        const controller = new AbortController();
        controller.abort();
        await assert.rejects(
            prepareProtectedLibraryCopy({
                ...input,
                signal: controller.signal,
            }),
        );
    } finally {
        await copy.dispose();
    }
});

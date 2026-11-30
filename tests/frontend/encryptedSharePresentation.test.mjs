import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import {
    createSharingDeviceKey,
    encryptFile,
    decryptFileStream,
} from '../../resources/js/lib/contentsEncryption.ts';
import {
    createContactCard,
    createContactSigningKey,
} from '../../resources/js/lib/sharingContactCrypto.ts';
import {
    buildSharePresentation,
    createDisclosure,
    openSharePresentation,
    openDisclosure,
    selectDisclosedDetails,
    inertTextPreview,
    reencryptShareCopy,
} from '../../resources/js/lib/encryptedSharePresentation.ts';
import { createSharingDemo } from '../../resources/js/lib/encryptedSharingDemo.ts';

const instance = 'a'.repeat(64),
    accountScope = 'b'.repeat(64);
const owner = { userId: 7, connectionId: 19 };
const senderKeys = await createSharingDeviceKey();
const receiverKeys = await createSharingDeviceKey();
const senderSigning = await createContactSigningKey();
const senderCard = await createContactCard(
    instance,
    owner.userId,
    senderKeys.publicKey,
    senderSigning,
);
const receiverCard = await createContactCard(
    instance,
    9,
    receiverKeys.publicKey,
    await createContactSigningKey(),
);
const sender = {
    scope: accountScope,
    fingerprint: senderCard.fingerprint,
    jws: senderCard.jws,
    digest: senderCard.digest,
    signingKeys: senderSigning,
};
const recipient = {
    scope: accountScope,
    fingerprint: receiverCard.fingerprint,
    userId: 9,
    jws: receiverCard.jws,
    digest: receiverCard.digest,
    label: 'Fixture',
    revoked: false,
};
const current = async () => {};
const vault = async () =>
    crypto.subtle.importKey(
        'raw',
        crypto.getRandomValues(new Uint8Array(32)),
        'HKDF',
        false,
        ['deriveKey'],
    );
const metadata = {
    name: 'demo.txt',
    mime: 'text/plain',
    description: 'secret description',
    tags: ['private-tag'],
    media: { title: 'private-track' },
};

async function fixture(
    details = { name: 'demo.txt', mime: 'text/plain' },
    text = 'authenticated fixture',
) {
    const key = await vault();
    const encrypted = await encryptFile(new Blob([text]), key, owner);
    const scope = {
        instance,
        grantId: crypto.randomUUID(),
        owner,
        fileId: 23,
        recipientId: 9,
        recipientFingerprint: recipient.fingerprint,
        header: Buffer.from(
            await encrypted.file.slice(0, 64).arrayBuffer(),
        ).toString('base64'),
    };
    const input = {
        scope,
        ciphertext: encrypted.file,
        vault: key,
        sender,
        recipient,
        accountScope,
        details,
        assertCurrent: current,
    };
    const presentation = await buildSharePresentation(input);
    const open = {
        presentation,
        expectedScope: scope,
        sender: senderCard,
        recipient: receiverCard,
        privateKey: receiverKeys.privateKey,
        assertCurrent: current,
    };
    return {
        input,
        presentation,
        open,
        encrypted,
        scope,
        text,
        async dispose() {
            await presentation.disclosure?.dispose();
            await encrypted.dispose();
        },
    };
}
void test('selective metadata is opt-in and excludes private fields and invalid names', async () => {
    assert.deepEqual(
        selectDisclosedDetails(metadata, {
            name: false,
            mime: false,
            description: false,
        }),
        {},
    );
    assert.deepEqual(
        selectDisclosedDetails(metadata, {
            name: true,
            mime: false,
            description: false,
        }),
        { name: 'demo.txt' },
    );
    assert.throws(() =>
        selectDisclosedDetails(
            { ...metadata, name: '../secret' },
            { name: true, mime: false, description: false },
        ),
    );
    const f = await fixture(
        selectDisclosedDetails(metadata, {
            name: true,
            mime: false,
            description: false,
        }),
    );
    try {
        assert.ok(f.presentation.disclosure);
        assert.notEqual(f.presentation.disclosure.header, f.scope.header);
        const raw = Buffer.from(
            await f.presentation.disclosure.ciphertext.arrayBuffer(),
        );
        for (const secret of [
            'demo.txt',
            'secret description',
            'private-tag',
            'private-track',
        ])
            assert.equal(raw.includes(secret), false);
        const result = await openSharePresentation(f.open);
        assert.deepEqual(result.details, { name: 'demo.txt' });
        assert.equal(await result.file.text(), f.text);
        assert.equal(await inertTextPreview(result.file, result.details), null);
        assert.equal(
            await createDisclosure(
                {},
                f.scope,
                senderCard,
                senderSigning.privateKey,
                receiverCard,
            ),
            null,
        );
        await assert.rejects(
            createDisclosure(
                { tags: ['private'] },
                f.scope,
                senderCard,
                senderSigning.privateKey,
                receiverCard,
            ),
        );
    } finally {
        await f.dispose();
    }
});

void test('protected details cannot be opened with a substituted scope, recipient, signature or sidecar', async () => {
    const f = await fixture();
    const other = await fixture({ name: 'other.txt' });
    try {
        const d = f.presentation.disclosure;
        await assert.rejects(
            openDisclosure(
                d,
                { ...f.scope, grantId: crypto.randomUUID() },
                senderCard,
                receiverCard,
                receiverKeys.privateKey,
            ),
        );
        await assert.rejects(
            openDisclosure(
                d,
                f.scope,
                senderCard,
                receiverCard,
                senderKeys.privateKey,
            ),
        );
        await assert.rejects(
            openDisclosure(
                other.presentation.disclosure,
                f.scope,
                senderCard,
                receiverCard,
                receiverKeys.privateKey,
            ),
        );
        await assert.rejects(
            openDisclosure(
                { ...d, header: f.scope.header },
                f.scope,
                senderCard,
                receiverCard,
                receiverKeys.privateKey,
            ),
        );
        const bytes = new Uint8Array(await d.ciphertext.arrayBuffer());
        bytes[bytes.length - 1] ^= 1;
        await assert.rejects(
            openDisclosure(
                { ...d, ciphertext: new Blob([bytes]) },
                f.scope,
                senderCard,
                receiverCard,
                receiverKeys.privateKey,
            ),
        );
        await assert.rejects(
            openSharePresentation({
                ...f.open,
                sender: { ...senderCard, digest: 'f'.repeat(64) },
            }),
        );
        await assert.rejects(
            buildSharePresentation({
                ...f.input,
                recipient: { ...recipient, revoked: true },
            }),
        );
        await assert.rejects(
            buildSharePresentation({
                ...f.input,
                accountScope: 'f'.repeat(64),
            }),
        );
        let checks = 0;
        await assert.rejects(
            buildSharePresentation({
                ...f.input,
                assertCurrent: async () => {
                    if (++checks > 1) throw new Error('Revoked');
                },
            }),
        );
    } finally {
        await f.dispose();
        await other.dispose();
    }
});

void test('full authenticated EOF is required even when the transport checksum matches tampered bytes', async () => {
    const f = await fixture({ mime: 'text/plain' }, 'a'.repeat(1048576 + 19));
    try {
        const bytes = new Uint8Array(
            await f.presentation.ciphertext.arrayBuffer(),
        );
        bytes[bytes.length - 1] ^= 1;
        const changed = {
            ...f.presentation,
            ciphertext: new Blob([bytes]),
            checksum: createHash('sha256').update(bytes).digest('hex'),
        };
        await assert.rejects(
            openSharePresentation({ ...f.open, presentation: changed }),
        );
        await assert.rejects(
            openSharePresentation({
                ...f.open,
                presentation: {
                    ...f.presentation,
                    ciphertext: f.presentation.ciphertext.slice(0, -1),
                },
            }),
        );
        const abort = new AbortController();
        abort.abort();
        await assert.rejects(
            openSharePresentation({ ...f.open, signal: abort.signal }),
        );
        let checks = 0;
        await assert.rejects(
            openSharePresentation({
                ...f.open,
                assertCurrent: async () => {
                    if (++checks > 1) throw new Error('Account changed');
                },
            }),
        );
        const opened = await openSharePresentation(f.open);
        assert.equal(await inertTextPreview(opened.file, opened.details), null); // size exceeds safe preview
        assert.equal(await opened.file.text(), f.text);
    } finally {
        await f.dispose();
    }
});

void test('text preview is inert and independent copy uses only a new destination vault', async () => {
    const f = await fixture(
        { mime: 'text/plain' },
        '<script>alert(1)</script>',
    );
    const destinationKey = await vault();
    const destination = { userId: 9, connectionId: 88 };
    let copied;
    try {
        const opened = await openSharePresentation(f.open);
        assert.equal(
            await inertTextPreview(opened.file, opened.details),
            f.text,
        );
        assert.equal(
            await inertTextPreview(opened.file, { mime: 'text/html' }),
            null,
        );
        assert.equal(
            await inertTextPreview(opened.file, { mime: 'image/svg+xml' }),
            null,
        );
        await assert.rejects(
            reencryptShareCopy(opened.file, 9, destinationKey, owner, current),
        );
        copied = await reencryptShareCopy(
            opened.file,
            9,
            destinationKey,
            destination,
            current,
        );
        assert.notDeepEqual(
            Buffer.from(await copied.file.slice(0, 64).arrayBuffer()),
            Buffer.from(
                await f.presentation.ciphertext.slice(0, 64).arrayBuffer(),
            ),
        );
        assert.equal(
            await new Response(
                await decryptFileStream(
                    copied.file,
                    destinationKey,
                    destination,
                ),
            ).text(),
            f.text,
        );
        await assert.rejects(async () =>
            new Response(
                await decryptFileStream(
                    copied.file,
                    f.input.vault,
                    destination,
                ),
            ).text(),
        );
        let checks = 0;
        await assert.rejects(
            reencryptShareCopy(
                opened.file,
                9,
                destinationKey,
                destination,
                async () => {
                    if (++checks > 1) throw new Error('Cancelled');
                },
            ),
        );
    } finally {
        await copied?.dispose();
        await f.dispose();
    }
});

void test('local demo denies wrong devices, exhausted, expired and revoked grants and verifies independent copy', async () => {
    const signal = new AbortController().signal;
    const demo = await createSharingDemo(signal);
    try {
        assert.equal(demo.devices.length, 2);
        const select = { name: true, mime: true, description: false };
        const grant = await demo.create(0, select, 10, 1, signal);
        await assert.rejects(demo.open(grant, 1, signal));
        assert.equal(grant.used, 0);
        const opened = await demo.open(grant, 0, signal);
        assert.equal(grant.used, 1);
        assert.equal(opened.details.name, 'demo.txt');
        assert.equal(await demo.copy(opened.file, signal), true);
        await assert.rejects(demo.open(grant, 0, signal));
        const revoked = await demo.create(1, select, 10, 2, signal);
        demo.revoke(revoked);
        await assert.rejects(demo.open(revoked, 1, signal));
        const expired = await demo.create(1, select, 10, 2, signal);
        expired.expiresAt = Date.now() - 1;
        await assert.rejects(demo.open(expired, 1, signal));
    } finally {
        await demo.dispose();
    }
});

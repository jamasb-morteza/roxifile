import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, createPublicKey, verify as nodeVerify } from 'node:crypto';
import {
    createSharingDeviceKey,
    encryptFile,
} from '../../resources/js/lib/contentsEncryption.ts';
import {
    createContactSigningKey,
    createContactCard,
    inspectContactCard,
    verifyContactCard,
    wrapAuthenticatedFileKey,
    openAuthenticatedFileStream,
} from '../../resources/js/lib/sharingContactCrypto.ts';

const instance = 'a'.repeat(64);
const owner = { userId: 7, connectionId: 19 };
const senderKeys = await createSharingDeviceKey();
const recipientKeys = await createSharingDeviceKey();
const senderSigning = await createContactSigningKey();
const recipientSigning = await createContactSigningKey();
const sender = await createContactCard(
    instance,
    owner.userId,
    senderKeys.publicKey,
    senderSigning,
);
const recipient = await createContactCard(
    instance,
    9,
    recipientKeys.publicKey,
    recipientSigning,
);

function alter(jws, index, value) {
    const [header, payload, signature] = jws.split('.');
    const data = JSON.parse(Buffer.from(payload, 'base64url'));
    data[index] = value;
    return [
        header,
        Buffer.from(JSON.stringify(data)).toString('base64url'),
        signature,
    ].join('.');
}
function changeSignature(jws) {
    const parts = jws.split('.');
    const bytes = Buffer.from(parts[2], 'base64url');
    bytes[0] ^= 1;
    parts[2] = bytes.toString('base64url');
    return parts.join('.');
}
async function fixture() {
    const vault = await crypto.subtle.importKey(
        'raw',
        crypto.getRandomValues(new Uint8Array(32)),
        'HKDF',
        false,
        ['deriveKey'],
    );
    const bytes = Buffer.alloc(1048576 + 9, 27);
    const encrypted = await encryptFile(new Blob([bytes]), vault, owner);
    const header = Buffer.from(
        await encrypted.file.slice(0, 64).arrayBuffer(),
    ).toString('base64');
    const scope = {
        instance,
        grantId: 'grant-1',
        owner,
        fileId: 23,
        recipientId: 9,
        recipientFingerprint: recipient.fingerprint,
        header,
    };
    const jws = await wrapAuthenticatedFileKey(
        vault,
        sender.jws,
        sender.digest,
        senderSigning.privateKey,
        recipient.jws,
        recipient.digest,
        scope,
    );
    return { vault, bytes, encrypted, scope, jws };
}
function open(
    f,
    jws = f.jws,
    scope = f.scope,
    senderCard = sender,
    recipientCard = recipient,
    privateKey = recipientKeys.privateKey,
) {
    return openAuthenticatedFileStream(
        f.encrypted.file,
        privateKey,
        senderCard.jws,
        senderCard.digest,
        recipientCard.jws,
        recipientCard.digest,
        scope,
        jws,
    );
}

void test('card uses standard JWS ES256 signature and a stable independently verifiable digest of the exact identity', async () => {
    assert.equal(senderSigning.privateKey.extractable, false);
    await assert.rejects(
        crypto.subtle.exportKey('pkcs8', senderSigning.privateKey),
    );
    const [header, payload, signature] = sender.jws.split('.');
    assert.deepEqual(JSON.parse(Buffer.from(header, 'base64url')), {
        alg: 'ES256',
        typ: 'roxifile-contact-card+jws',
    });
    assert.equal(
        sender.digest,
        createHash('sha256')
            .update(Buffer.from(payload, 'base64url'))
            .digest('hex'),
    );
    const spki = await crypto.subtle.exportKey('spki', sender.signingKey);
    assert.equal(
        nodeVerify(
            'sha256',
            Buffer.from(header + '.' + payload),
            {
                key: createPublicKey({
                    key: Buffer.from(spki),
                    format: 'der',
                    type: 'spki',
                }),
                dsaEncoding: 'ieee-p1363',
            },
            Buffer.from(signature, 'base64url'),
        ),
        true,
    );
    assert.equal(
        (await verifyContactCard(sender.jws, instance, sender.digest))
            .fingerprint,
        sender.fingerprint,
    );
    await assert.rejects(
        verifyContactCard(sender.jws, instance, recipient.digest),
    );
    await assert.rejects(inspectContactCard(sender.jws, 'b'.repeat(64)));
    await assert.rejects(
        inspectContactCard(alter(sender.jws, 2, 999), instance),
    );
    await assert.rejects(
        inspectContactCard(
            alter(sender.jws, 3, recipient.fingerprint),
            instance,
        ),
    );
    await assert.rejects(
        inspectContactCard(changeSignature(sender.jws), instance),
    );
    await assert.rejects(
        inspectContactCard(
            sender.jws.replace(
                /^[^.]+/,
                Buffer.from('{"alg":"none"}').toString('base64url'),
            ),
            instance,
        ),
    );
});

void test('replacement signing key or card is never accepted under the old trust pin', async () => {
    const replacement = await createContactCard(
        instance,
        owner.userId,
        senderKeys.publicKey,
        await createContactSigningKey(),
    );
    assert.equal(replacement.fingerprint, sender.fingerprint);
    assert.notEqual(replacement.digest, sender.digest);
    await assert.rejects(
        verifyContactCard(replacement.jws, instance, sender.digest),
    );
    const secondDevice = await createContactCard(
        instance,
        owner.userId,
        recipientKeys.publicKey,
        await createContactSigningKey(),
    );
    assert.notEqual(secondDevice.digest, sender.digest);
    await assert.rejects(
        verifyContactCard(secondDevice.jws, instance, sender.digest),
    );
});

void test('only an independently pinned sender and recipient with exact grant scope can open the signed wrapped file key', async () => {
    const f = await fixture();
    try {
        const stream = await open(f);
        assert.deepEqual(
            Buffer.from(await new Response(stream).arrayBuffer()),
            f.bytes,
        );
        const parts = f.jws.split('.');
        const key = createPublicKey({
            key: Buffer.from(
                await crypto.subtle.exportKey('spki', sender.signingKey),
            ),
            format: 'der',
            type: 'spki',
        });
        assert.equal(
            nodeVerify(
                'sha256',
                Buffer.from(parts[0] + '.' + parts[1]),
                { key, dsaEncoding: 'ieee-p1363' },
                Buffer.from(parts[2], 'base64url'),
            ),
            true,
        );
        const replacement = await createContactCard(
            instance,
            owner.userId,
            senderKeys.publicKey,
            await createContactSigningKey(),
        );
        const rotatedRecipient = await createContactCard(
            instance,
            9,
            recipientKeys.publicKey,
            await createContactSigningKey(),
        );
        await assert.rejects(open(f, f.jws, f.scope, replacement));
        await assert.rejects(open(f, f.jws, f.scope, sender, rotatedRecipient));
        await assert.rejects(
            open(f, f.jws, f.scope, sender, recipient, senderKeys.privateKey),
        );
        await assert.rejects(open(f, changeSignature(f.jws)));
        await assert.rejects(open(f, alter(f.jws, 13, 'A'.repeat(512))));
        await assert.rejects(
            open(f, f.jws, { ...f.scope, grantId: 'grant-2' }),
        );
        await assert.rejects(open(f, f.jws, { ...f.scope, fileId: 24 }));
        await assert.rejects(
            open(f, f.jws, {
                ...f.scope,
                owner: { ...owner, connectionId: 20 },
            }),
        );
        await assert.rejects(
            wrapAuthenticatedFileKey(
                f.vault,
                sender.jws,
                sender.digest,
                recipientSigning.privateKey,
                recipient.jws,
                recipient.digest,
                f.scope,
            ),
        );
        await assert.rejects(
            wrapAuthenticatedFileKey(
                f.vault,
                sender.jws,
                sender.digest,
                senderSigning.privateKey,
                recipient.jws,
                replacement.digest,
                f.scope,
            ),
        );
    } finally {
        await f.encrypted.dispose();
    }
});

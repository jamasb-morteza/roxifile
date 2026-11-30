import test from 'node:test';
import assert from 'node:assert/strict';
import {
    constants,
    generateKeyPairSync,
    hkdfSync,
    privateDecrypt,
} from 'node:crypto';
import {
    createSharingDeviceKey,
    sharingDeviceFingerprint,
    wrapSharedFileKey,
    openSharedFileStream,
    encryptFile,
    encryptMetadata,
    decryptMetadata,
    decryptFileStream,
} from '../../resources/js/lib/contentsEncryption.ts';

const owner = { userId: 7, connectionId: 19 };
const master = Buffer.alloc(32, 0x6b);
const vault = await crypto.subtle.importKey('raw', master, 'HKDF', false, [
    'deriveKey',
]);
const device = await createSharingDeviceKey();
const otherDevice = await createSharingDeviceKey();
const fingerprint = await sharingDeviceFingerprint(device.publicKey);

async function fixture(bytes = Buffer.from('recipient-only file')) {
    const encrypted = await encryptFile(new Blob([bytes]), vault, owner);
    const header = Buffer.from(
        await encrypted.file.slice(0, 64).arrayBuffer(),
    ).toString('base64');
    const scope = {
        instance: 'instance-test',
        grantId: 'grant-a',
        owner,
        fileId: 23,
        recipientId: 9,
        recipientFingerprint: fingerprint,
        header,
    };
    const envelope = await wrapSharedFileKey(vault, device.publicKey, scope);
    return { ...encrypted, scope, envelope, bytes };
}

async function readStream(stream) {
    return Buffer.from(await new Response(stream).arrayBuffer());
}

void test('recipient opens only the scoped existing ROXIF001 file, including multiple chunks and empty files', async () => {
    assert.equal(device.privateKey.extractable, false);
    await assert.rejects(crypto.subtle.exportKey('pkcs8', device.privateKey));
    assert.match(fingerprint, /^[0-9a-f]{64}$/);
    assert.equal(vault.extractable, false);
    for (const bytes of [Buffer.alloc(0), Buffer.alloc(1048576 + 19, 0x25)]) {
        const f = await fixture(bytes);
        try {
            const stream = await openSharedFileStream(
                f.file,
                device.privateKey,
                f.scope,
                f.envelope,
            );
            assert.deepEqual(await readStream(stream), bytes);
            assert.deepEqual(
                await readStream(
                    await decryptFileStream(
                        f.file,
                        vault,
                        owner,
                        undefined,
                        f.scope.header,
                    ),
                ),
                bytes,
            );
            assert.deepEqual(Object.keys(f.envelope).sort(), [
                'algorithm',
                'version',
                'wrappedKey',
            ]);
            assert.equal(
                Buffer.from(f.envelope.wrappedKey, 'base64').length,
                384,
            );
        } finally {
            await f.dispose();
        }
    }
});

void test('independent RSA-OAEP and HKDF implementations recover only the per-file AES key, not the vault or metadata key', async () => {
    const f = await fixture();
    try {
        const { publicKey, privateKey } = generateKeyPairSync('rsa', {
            modulusLength: 3072,
            publicExponent: 65537,
        });
        const imported = await crypto.subtle.importKey(
            'spki',
            publicKey.export({ type: 'spki', format: 'der' }),
            { name: 'RSA-OAEP', hash: 'SHA-256' },
            true,
            ['wrapKey'],
        );
        const scope = {
            ...f.scope,
            recipientFingerprint: await sharingDeviceFingerprint(imported),
        };
        const envelope = await wrapSharedFileKey(vault, imported, scope);
        const label = Buffer.from(
            JSON.stringify([
                'roxifile:sharing:file-key:experimental:1',
                scope.instance,
                scope.grantId,
                'roxifile:vault:1:7:19',
                scope.fileId,
                scope.recipientId,
                scope.recipientFingerprint,
                scope.header,
            ]),
        );
        const derived = privateDecrypt(
            {
                key: privateKey,
                padding: constants.RSA_PKCS1_OAEP_PADDING,
                oaepHash: 'sha256',
                oaepLabel: label,
            },
            Buffer.from(envelope.wrappedKey, 'base64'),
        );
        const header = Buffer.from(scope.header, 'base64');
        assert.deepEqual(
            derived,
            Buffer.from(
                hkdfSync(
                    'sha256',
                    master,
                    header.subarray(8, 40),
                    'roxifile:vault:1:7:19:contents:1',
                    32,
                ),
            ),
        );
        assert.notDeepEqual(derived, master);
        const derivedAsMaster = await crypto.subtle.importKey(
            'raw',
            derived,
            'HKDF',
            false,
            ['deriveKey'],
        );
        const metadata = await encryptMetadata(
            {
                name: 'private.pdf',
                mime: 'application/pdf',
                tags: ['private'],
                description: 'secret',
            },
            vault,
            owner,
            'opaque-file',
        );
        await assert.rejects(
            decryptMetadata(metadata, derivedAsMaster, owner, 'opaque-file'),
        );
        const second = await fixture(Buffer.from('a different encrypted file'));
        try {
            await assert.rejects(
                readStream(
                    await decryptFileStream(
                        second.file,
                        derivedAsMaster,
                        owner,
                    ),
                ),
            );
            assert.notEqual(second.scope.header, f.scope.header);
            const secondKey = Buffer.from(
                hkdfSync(
                    'sha256',
                    master,
                    Buffer.from(second.scope.header, 'base64').subarray(8, 40),
                    'roxifile:vault:1:7:19:contents:1',
                    32,
                ),
            );
            assert.notDeepEqual(derived, secondKey);
        } finally {
            await second.dispose();
        }
    } finally {
        await f.dispose();
    }
});

void test('wrong device, substituted fingerprint, account, grant, file, and instance are rejected', async () => {
    const f = await fixture();
    try {
        await assert.rejects(
            wrapSharedFileKey(vault, otherDevice.publicKey, f.scope),
            /fingerprint/,
        );
        await assert.rejects(
            openSharedFileStream(
                f.file,
                otherDevice.privateKey,
                f.scope,
                f.envelope,
            ),
        );
        for (const scope of [
            { ...f.scope, instance: 'different-instance' },
            { ...f.scope, grantId: 'grant-b' },
            { ...f.scope, owner: { ...owner, userId: 8 } },
            { ...f.scope, owner: { ...owner, connectionId: 20 } },
            { ...f.scope, fileId: 24 },
            { ...f.scope, recipientId: 10 },
            {
                ...f.scope,
                recipientFingerprint: await sharingDeviceFingerprint(
                    otherDevice.publicKey,
                ),
            },
        ]) {
            await assert.rejects(
                openSharedFileStream(
                    f.file,
                    device.privateKey,
                    scope,
                    f.envelope,
                ),
            );
        }
        await assert.rejects(
            wrapSharedFileKey(vault, device.publicKey, {
                ...f.scope,
                recipientId: owner.userId,
            }),
        );
        await assert.rejects(
            wrapSharedFileKey(vault, device.publicKey, {
                ...f.scope,
                fileId: 0,
            }),
        );
        await assert.rejects(
            wrapSharedFileKey(vault, device.publicKey, {
                ...f.scope,
                header: 'x'.repeat(88),
            }),
        );
        const weaker = await crypto.subtle.generateKey(
            {
                name: 'RSA-OAEP',
                modulusLength: 2048,
                publicExponent: new Uint8Array([1, 0, 1]),
                hash: 'SHA-256',
            },
            false,
            ['wrapKey', 'unwrapKey'],
        );
        await assert.rejects(
            sharingDeviceFingerprint(weaker.publicKey),
            /Invalid sharing device key/,
        );
    } finally {
        await f.dispose();
    }
});

void test('tampering, truncated file, malformed envelope and cancellation fail closed', async () => {
    const f = await fixture(Buffer.alloc(1048576 + 1, 0x31));
    try {
        const bytes = Buffer.from(await f.file.arrayBuffer());
        const wrongHeader = Buffer.from(bytes);
        wrongHeader[8] ^= 1;
        await assert.rejects(
            openSharedFileStream(
                new Blob([wrongHeader]),
                device.privateKey,
                f.scope,
                f.envelope,
            ),
        );
        await assert.rejects(
            openSharedFileStream(
                f.file.slice(0, -1),
                device.privateKey,
                f.scope,
                f.envelope,
            ),
        );
        const corrupt = Buffer.from(f.envelope.wrappedKey, 'base64');
        corrupt[0] ^= 1;
        for (const envelope of [
            { ...f.envelope, version: 2 },
            { ...f.envelope, algorithm: 'RSA-OAEP' },
            { ...f.envelope, wrappedKey: 'invalid' },
            { ...f.envelope, wrappedKey: corrupt.toString('base64') },
        ]) {
            await assert.rejects(
                openSharedFileStream(
                    f.file,
                    device.privateKey,
                    f.scope,
                    envelope,
                ),
            );
        }
        bytes[bytes.length - 1] ^= 1;
        const tampered = await openSharedFileStream(
            new Blob([bytes]),
            device.privateKey,
            f.scope,
            f.envelope,
        );
        await assert.rejects(readStream(tampered));
        const abort = new AbortController();
        abort.abort();
        await assert.rejects(
            openSharedFileStream(
                f.file,
                device.privateKey,
                f.scope,
                f.envelope,
                abort.signal,
            ),
            { name: 'AbortError' },
        );
        const later = new AbortController();
        const stream = await openSharedFileStream(
            f.file,
            device.privateKey,
            f.scope,
            f.envelope,
            later.signal,
        );
        const reader = stream.getReader();
        assert.equal((await reader.read()).value.length, 1048576);
        later.abort();
        await assert.rejects(reader.read(), { name: 'AbortError' });
    } finally {
        await f.dispose();
    }
});

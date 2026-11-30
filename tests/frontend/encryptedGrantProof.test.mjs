import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createHmac,
    publicEncrypt,
    constants,
    randomBytes,
    randomUUID,
} from 'node:crypto';
import {
    createSharingDeviceKey,
    sharingDeviceFingerprint,
} from '../../resources/js/lib/contentsEncryption.ts';
import {
    proveEncryptedGrant,
    proveSharingDevice,
} from '../../resources/js/lib/sharingDeviceIdentity.ts';

void test('grant proof matches independent OpenSSL RSA-OAEP and HMAC for exact grant, operation, scope and device', async () => {
    const keys = await createSharingDeviceKey();
    const scope = 'a'.repeat(64);
    const fingerprint = await sharingDeviceFingerprint(keys.publicKey);
    const device = { ...keys, scope, fingerprint, name: 'Fixture' };
    const secret = randomBytes(32);
    const grantId = randomUUID();
    const challenge_id = randomUUID();
    const ciphertext = publicEncrypt(
        {
            key: Buffer.from(
                await crypto.subtle.exportKey('spki', keys.publicKey),
            ),
            type: 'spki',
            format: 'der',
            padding: constants.RSA_PKCS1_OAEP_PADDING,
            oaepHash: 'sha256',
        },
        secret,
    ).toString('base64');
    const challenge = { challenge_id, ciphertext };
    const expected = createHmac('sha256', secret)
        .update(
            'roxifile:encrypted-grant-proof:v1:' +
                grantId +
                ':' +
                challenge_id +
                ':key:' +
                scope +
                ':' +
                fingerprint,
        )
        .digest('hex');
    const proof = await proveEncryptedGrant(
        device,
        scope,
        grantId,
        'key',
        fingerprint,
        challenge,
    );
    assert.equal(proof, expected);
    assert.notEqual(
        await proveEncryptedGrant(
            device,
            scope,
            grantId,
            'download',
            fingerprint,
            challenge,
        ),
        proof,
    );
    assert.notEqual(
        await proveEncryptedGrant(
            device,
            scope,
            randomUUID(),
            'key',
            fingerprint,
            challenge,
        ),
        proof,
    );
    assert.notEqual(await proveSharingDevice(device, scope, challenge), proof);
    await assert.rejects(
        proveEncryptedGrant(
            device,
            'b'.repeat(64),
            grantId,
            'key',
            fingerprint,
            challenge,
        ),
    );
    await assert.rejects(
        proveEncryptedGrant(
            device,
            scope,
            grantId,
            'key',
            'c'.repeat(64),
            challenge,
        ),
    );
    await assert.rejects(
        proveEncryptedGrant(device, scope, grantId, 'key', fingerprint, {
            ...challenge,
            ciphertext: 'A'.repeat(512),
        }),
    );
    const other = await createSharingDeviceKey();
    const otherFingerprint = await sharingDeviceFingerprint(other.publicKey);
    await assert.rejects(
        proveEncryptedGrant(
            { ...other, scope, fingerprint: otherFingerprint, name: 'Other' },
            scope,
            grantId,
            'key',
            otherFingerprint,
            challenge,
        ),
    );
});

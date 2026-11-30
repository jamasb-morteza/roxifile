import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createRecoveryCode,
    parseRecoveryCode,
    sealRecoveryManifest,
    openRecoveryManifest,
    offlineFingerprint,
} from '../../resources/js/lib/offlineRecoveryManifest.ts';

test('fingerprint covers the final partial chunk and supports cancellation without a whole-file buffer', async () => {
    const data = new Uint8Array(2 * 1024 * 1024 + 7).fill(42);
    const original = await offlineFingerprint(new Blob([data]), () => {});
    data[data.length - 1] = 43;
    assert.notEqual(
        await offlineFingerprint(new Blob([data]), () => {}),
        original,
    );
    assert.notEqual(await offlineFingerprint(new Blob([]), () => {}), original);
    const controller = new AbortController();
    controller.abort();
    await assert.rejects(
        offlineFingerprint(new Blob([data]), () =>
            controller.signal.throwIfAborted(),
        ),
        { name: 'AbortError' },
    );
});

test('manifest authentication is bound to its version and directory and rejects malformed recovery codes', async (context) => {
    const descriptor = Object.getOwnPropertyDescriptor(globalThis, 'location');
    Object.defineProperty(globalThis, 'location', {
        configurable: true,
        value: { origin: 'https://roxifile.test' },
    });
    context.after(() => {
        if (descriptor)
            Object.defineProperty(globalThis, 'location', descriptor);
        else delete globalThis.location;
    });
    const directory = crypto.randomUUID();
    const code = createRecoveryCode(directory);
    const binding = parseRecoveryCode(code);
    const manifest = await sealRecoveryManifest(7, directory, binding, [
        { name: 'private' },
    ]);
    assert.deepEqual(
        await openRecoveryManifest(7, directory, binding, manifest),
        [{ name: 'private' }],
    );
    await assert.rejects(
        openRecoveryManifest(7, crypto.randomUUID(), binding, manifest),
        /authenticated/,
    );
    await assert.rejects(
        openRecoveryManifest(
            7,
            directory,
            binding,
            new Blob(['ROXIR999', await manifest.slice(8).arrayBuffer()]),
        ),
        /authenticated/,
    );
    assert.throws(() => parseRecoveryCode(code.replace('v1', 'v2')), /Invalid/);
    assert.throws(
        () => parseRecoveryCode(code.replace(directory, '../folder')),
        /Invalid/,
    );
});

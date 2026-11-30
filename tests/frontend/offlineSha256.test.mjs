import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { sha256OfflineFile } from '../../resources/js/lib/offlineSha256.ts';
import {
    fingerprintFor,
    fingerprintWithChecksum,
    offlineFingerprint,
    validOfflineFingerprint,
} from '../../resources/js/lib/offlineRecoveryManifest.ts';

const MiB = 1024 * 1024;
const digest = (bytes) => createHash('sha256').update(bytes).digest('hex');

test('SHA-256 matches known vectors and native SHA-256 at incremental padding boundaries', async () => {
    assert.equal(
        await sha256OfflineFile(new Blob([]), () => {}),
        'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
    );
    assert.equal(
        await sha256OfflineFile(new Blob(['abc']), () => {}),
        'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
    );
    for (const length of [
        MiB - 1,
        MiB,
        MiB + 1,
        MiB + 55,
        MiB + 56,
        MiB + 63,
        MiB + 64,
        2 * MiB + 17,
    ]) {
        const bytes = Buffer.alloc(length);
        for (let i = 0; i < bytes.length; i++)
            bytes[i] = (i * 31 + (i % 113)) & 255;
        assert.equal(
            await sha256OfflineFile(new Blob([bytes]), () => {}),
            digest(bytes),
            String(length),
        );
    }
});

test('large SHA-256 reads at most one MiB per slice and checks the last byte', async () => {
    const chunk = Buffer.alloc(MiB, 0x61);
    const parts = Array.from({ length: 33 }, () => chunk);
    parts.push(Buffer.from([0xff]));
    const blob = new Blob(parts);
    const expected = createHash('sha256');
    for (const part of parts) expected.update(part);
    const reads = [];
    const source = {
        size: blob.size,
        arrayBuffer() {
            throw Error('whole file read forbidden');
        },
        slice(start, end) {
            reads.push(end - start);
            return blob.slice(start, end);
        },
    };
    const progress = [];
    assert.equal(
        await sha256OfflineFile(
            source,
            () => {},
            (bytes) => progress.push(bytes),
        ),
        expected.digest('hex'),
    );
    assert.equal(reads.length, 34);
    assert.ok(reads.every((size) => size <= MiB));
    assert.equal(progress.at(-1), blob.size);
});

test('incremental hashing stops on cancellation and rejects truncated reads', async () => {
    const blob = new Blob([new Uint8Array(2 * MiB + 1)]);
    const controller = new AbortController();
    let reads = 0;
    const source = {
        size: blob.size,
        slice(start, end) {
            reads++;
            return blob.slice(start, end);
        },
    };
    await assert.rejects(
        sha256OfflineFile(
            source,
            () => controller.signal.throwIfAborted(),
            () => controller.abort(),
        ),
        { name: 'AbortError' },
    );
    assert.equal(reads, 1);
    await assert.rejects(
        sha256OfflineFile(
            { size: blob.size, slice: () => new Blob(['x']) },
            () => {},
        ),
        /changed during verification/,
    );
});

test('legacy fingerprints remain distinct from verified standard server digests', async () => {
    const file = new Blob(['hello']);
    const old = await offlineFingerprint(file, () => {});
    const verified = await fingerprintWithChecksum(
        file,
        digest('hello'),
        () => {},
    );
    assert.ok(validOfflineFingerprint(old));
    assert.ok(validOfflineFingerprint(verified));
    assert.equal(verified, 'sha256:' + digest('hello'));
    assert.equal(await fingerprintFor(file, old, () => {}), old);
    assert.equal(await fingerprintFor(file, verified, () => {}), verified);
    assert.notEqual(old, verified);
    assert.equal(await fingerprintWithChecksum(file, null, () => {}), old);
    await assert.rejects(
        fingerprintWithChecksum(file, digest('world'), () => {}),
        /server checksum/,
    );
});

test('standard SHA-256 handles bit lengths beyond 32 bits without buffering a large file', async () => {
    const chunk = Buffer.alloc(MiB, 0xa5);
    const length = 513 * MiB + 17;
    const native = createHash('sha256');
    for (let i = 0; i < 513; i++) native.update(chunk);
    native.update(chunk.subarray(0, 17));
    const source = {
        size: length,
        arrayBuffer() {
            throw Error('whole file read forbidden');
        },
        slice(from, to) {
            return {
                async arrayBuffer() {
                    return chunk.buffer.slice(
                        chunk.byteOffset,
                        chunk.byteOffset + Math.min(to - from, length - from),
                    );
                },
            };
        },
    };
    assert.equal(
        await sha256OfflineFile(source, () => {}),
        native.digest('hex'),
    );
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { equalOfflineBytes } from '../../resources/js/lib/offlineCopyVerification.ts';

test('byte verification checks the complete source in bounded chunks, including the final partial chunk', async () => {
    const size = 2 * 1024 * 1024 + 13;
    const source = new Uint8Array(size).fill(42);
    const destination = source.slice();
    const progress = [];
    assert.equal(
        await equalOfflineBytes(
            new Blob([source]),
            new Blob([destination]),
            () => {},
            (n) => progress.push(n),
        ),
        true,
    );
    assert.deepEqual(progress, [1024 * 1024, 2 * 1024 * 1024, size]);
    destination[size - 1] = 43;
    assert.equal(
        await equalOfflineBytes(
            new Blob([source]),
            new Blob([destination]),
            () => {},
            () => {},
        ),
        false,
    );
    assert.equal(
        await equalOfflineBytes(
            new Blob([source]),
            new Blob([]),
            () => {},
            () => {},
        ),
        false,
    );
    assert.equal(
        await equalOfflineBytes(
            new Blob([]),
            new Blob([]),
            () => {},
            () => {},
        ),
        true,
    );
});

test('byte verification stops immediately on cancellation after a completed chunk', async () => {
    const blob = new Blob([new Uint8Array(2 * 1024 * 1024)]);
    const controller = new AbortController();
    const progress = [];
    await assert.rejects(
        equalOfflineBytes(
            blob,
            blob,
            () => controller.signal.throwIfAborted(),
            (bytes) => {
                progress.push(bytes);
                controller.abort();
            },
        ),
        { name: 'AbortError' },
    );
    assert.deepEqual(progress, [1024 * 1024]);
});

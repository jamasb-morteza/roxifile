import test from 'node:test';
import assert from 'node:assert/strict';
import {
    defaultOfflineStorageDriver,
    offlineStorageDriver,
} from '../../resources/js/lib/offlineStorage.ts';

function fakeDirectory() {
    const entries = new Map();
    const notFound = () => new DOMException('Missing', 'NotFoundError');
    const directory = {
        entries,
        writeError: null,
        async getDirectoryHandle(name, { create } = {}) {
            if (!entries.has(name)) {
                if (!create) throw notFound();
                entries.set(name, fakeDirectory());
            }
            return entries.get(name);
        },
        async getFileHandle(name, { create } = {}) {
            if (!entries.has(name)) {
                if (!create) throw notFound();
                entries.set(name, new File([], name));
            }
            return {
                getFile: async () => entries.get(name),
                async createWritable() {
                    const chunks = [];
                    return {
                        async write(chunk) {
                            if (directory.writeError) throw directory.writeError;
                            chunks.push(chunk);
                        },
                        async close() {
                            entries.set(name, new File(chunks, name));
                        },
                        async abort() {},
                    };
                },
            };
        },
        async *keys() {
            yield* entries.keys();
        },
        async removeEntry(name) {
            if (!entries.delete(name)) throw notFound();
        },
    };
    return directory;
}

function setup(context) {
    const root = fakeDirectory();
    const original = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { storage: { getDirectory: async () => root, persist: async () => true } },
    });
    context.after(() => Object.defineProperty(globalThis, 'navigator', original));
    return root;
}

function options(text, overrides = {}) {
    return {
        stream: new Blob([text]).stream(),
        size: new Blob([text]).size,
        signal: new AbortController().signal,
        progress: () => {},
        ...overrides,
    };
}

test('OPFS driver retains legacy directory layout and isolates account bytes and cleanup', async (context) => {
    const root = setup(context);
    const driver = defaultOfflineStorageDriver;
    assert.equal(offlineStorageDriver('opfs'), driver);
    assert.equal(driver.available(), true);
    assert.equal(await driver.persist(), true);
    const first = await driver.open(7);
    const second = await driver.open(8);
    const progress = [];
    await first.write('same-id', options('hello', { progress: (bytes) => progress.push(bytes) }));
    await second.write('same-id', options('other'));

    assert.deepEqual(progress, [5]);
    assert.equal(await (await first.read('same-id')).text(), 'hello');
    assert.equal(await (await second.read('same-id')).text(), 'other');
    assert.equal(await first.validate('same-id', 5), true);
    assert.equal(await first.validate('same-id', 4), false);
    assert.equal(await first.validate('missing', 5), false);
    assert.deepEqual(await Array.fromAsync(first.list()), ['same-id']);
    assert.equal(await root.entries.get('roxifile-browser-copies').entries.get('7').entries.get('same-id').text(), 'hello');

    await first.remove('same-id');
    assert.equal(await first.validate('same-id', 5), false);
    await driver.clear(7);
    await driver.clear(7);
    assert.equal(await (await second.read('same-id')).text(), 'other');
});

test('streamed writes reject short, oversized and aborted input without committing bytes', async (context) => {
    setup(context);
    const folder = await defaultOfflineStorageDriver.open(7);
    await assert.rejects(folder.write('short', options('ab', { size: 5 })), /interrupted/);
    await assert.rejects(folder.write('oversized', options('abcdef', { size: 5 })), /size changed/);
    const controller = new AbortController();
    await assert.rejects(
        folder.write('cancelled', options('hello', {
            signal: controller.signal,
            progress: () => controller.abort(),
        })),
        { name: 'AbortError' },
    );

    assert.equal(await folder.validate('short', 2), false);
    assert.equal(await folder.validate('oversized', 6), false);
    assert.equal(await folder.validate('cancelled', 5), false);
});

test('an unavailable or unknown driver is not silently replaced', async (context) => {
    setup(context);
    delete navigator.storage.getDirectory;
    navigator.storage.persist = async () => { throw new Error('denied'); };

    assert.equal(defaultOfflineStorageDriver.available(), false);
    assert.equal(await defaultOfflineStorageDriver.persist(), false);
    assert.throws(() => offlineStorageDriver('unknown'), /unavailable/);
});

test('aborting a stalled stream cancels its reader and releases the stream lock', async (context) => {
    setup(context);
    const folder = await defaultOfflineStorageDriver.open(7);
    const controller = new AbortController();
    let cancelled = false;
    let pulled;
    const reading = new Promise((resolve) => { pulled = resolve; });
    const stream = new ReadableStream({
        pull() { pulled(); },
        cancel() { cancelled = true; },
    });
    const saving = folder.write('pending', {
        stream,
        size: 5,
        signal: controller.signal,
        progress: () => {},
    });
    await reading;
    controller.abort();

    await assert.rejects(saving, { name: 'AbortError' });
    assert.equal(cancelled, true);
    assert.equal(stream.locked, false);
    assert.equal(await folder.validate('pending', 5), false);
});

test('a quota failure aborts the staged write without changing existing opaque bytes', async (context) => {
    const root = setup(context);
    const folder = await defaultOfflineStorageDriver.open(7);
    const ciphertext = Uint8Array.from([0, 255, 19, 128, 7]);
    await folder.write('existing', options(ciphertext));
    const storage = root.entries.get('roxifile-browser-copies').entries.get('7');
    storage.writeError = new DOMException('Full', 'QuotaExceededError');
    const failed = options('new bytes');

    await assert.rejects(folder.write('staged', failed), { name: 'QuotaExceededError' });

    assert.equal(failed.stream.locked, false);
    assert.deepEqual(new Uint8Array(await (await folder.read('existing')).arrayBuffer()), ciphertext);
    assert.equal(await folder.validate('staged', failed.size), false);
    await folder.remove('staged');
    assert.deepEqual(await Array.fromAsync(folder.list()), ['existing']);
});

test('existing staging identifier is never overwritten by a new write', async (context) => {
    setup(context);
    const folder = await defaultOfflineStorageDriver.open(7);
    await folder.write('existing', options('hello'));
    await assert.rejects(
        folder.write('existing', options('world')),
        /already exists/,
    );
    assert.equal(await (await folder.read('existing')).text(), 'hello');
});

test('missing native writable API is capability-detected without user agent sniffing', (context) => {
    setup(context);
    const old = Object.getOwnPropertyDescriptor(
        globalThis,
        'FileSystemFileHandle',
    );
    Object.defineProperty(globalThis, 'FileSystemFileHandle', {
        configurable: true,
        value: class {},
    });
    context.after(() => {
        if (old) Object.defineProperty(globalThis, 'FileSystemFileHandle', old);
        else delete globalThis.FileSystemFileHandle;
    });
    assert.equal(defaultOfflineStorageDriver.available(), false);
});

test('an unanswered persistence permission prompt cannot block saving indefinitely', async context => {
    setup(context);
    const {requestOfflinePersistence} = await import('../../resources/js/lib/offlineStorageStream.ts');
    navigator.storage.persist = () => new Promise(() => {});
    assert.equal(await requestOfflinePersistence(5), false);
});

import test from 'node:test';
import assert from 'node:assert/strict';
import { createLocalFilesystemStorage, localFilesystemStorageDriver } from '../../resources/js/lib/localFilesystemStorage.ts';
import { defaultOfflineStorageDriver, offlineStorageDriver } from '../../resources/js/lib/offlineStorage.ts';

function fakeDirectory() {
    const entries = new Map();
    const missing = () => new DOMException('Missing', 'NotFoundError');
    const mismatch = () => new DOMException('Wrong kind', 'TypeMismatchError');
    const directory = {
        entries,
        permission: 'granted',
        requests: 0,
        writeError: null,
        async queryPermission(options) {
            assert.deepEqual(options, { mode: 'readwrite' });
            return directory.permission;
        },
        async requestPermission(options) {
            assert.deepEqual(options, { mode: 'readwrite' });
            directory.requests++;
            return directory.permission;
        },
        async isSameEntry(other) { return directory === other; },
        async getDirectoryHandle(name, { create } = {}) {
            if (!entries.has(name)) {
                if (!create) throw missing();
                entries.set(name, fakeDirectory());
            }
            const entry = entries.get(name);
            if (entry instanceof File) throw mismatch();
            return entry;
        },
        async getFileHandle(name, { create } = {}) {
            if (!entries.has(name)) {
                if (!create) throw missing();
                entries.set(name, new File([], name));
            }
            if (!(entries.get(name) instanceof File)) throw mismatch();
            return {
                getFile: async () => entries.get(name),
                async createWritable() {
                    const chunks = [];
                    return {
                        async write(chunk) {
                            if (directory.writeError) throw directory.writeError;
                            chunks.push(chunk);
                        },
                        async close() { entries.set(name, new File(chunks, name)); },
                        async abort() {},
                    };
                },
            };
        },
        async *keys() { yield* entries.keys(); },
        async removeEntry(name) {
            if (!entries.delete(name)) throw missing();
        },
    };
    return directory;
}

function setup(context) {
    const root = fakeDirectory();
    const records = new Map();
    const values = new Map([['roxifile.browser-account', '7']]);
    const environment = {
        isSecureContext: true,
        indexedDB: {},
        navigator: {
            locks: { request: async (_name, action) => action() },
            storage: { getDirectory: async () => fakeDirectory() },
        },
        localStorage: {
            getItem: (key) => values.get(key) ?? null,
        },
        showDirectoryPicker: async (options) => {
            assert.deepEqual(options, { mode: 'readwrite' });
            return root;
        },
    };
    for (const [key, value] of Object.entries(environment)) {
        const original = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
        context.after(() => {
            if (original) Object.defineProperty(globalThis, key, original);
            else delete globalThis[key];
        });
    }
    const store = {
        async get(account) {
            const record = records.get(account);
            return record && { ...record, paths: [...record.paths] };
        },
        async put(record) {
            records.set(record.account, { ...record, paths: [...record.paths] });
        },
    };
    return { root, store, records, values, storage: createLocalFilesystemStorage(store) };
}

function bytes(content, overrides = {}) {
    const blob = new Blob([content]);
    return { stream: blob.stream(), size: blob.size, signal: new AbortController().signal, progress: () => {}, ...overrides };
}

test('unsupported contexts leave OPFS as the default and never invoke the picker', async (context) => {
    const { storage } = setup(context);
    let calls = 0;
    globalThis.showDirectoryPicker = () => { calls++; throw new Error('unexpected'); };
    globalThis.isSecureContext = false;
    assert.equal(storage.driver.available(), false);
    assert.equal(await storage.status(7), 'unsupported');
    await assert.rejects(storage.select(7), /Browser Storage/);
    assert.equal(calls, 0);
    assert.equal(defaultOfflineStorageDriver.id, 'opfs');
    assert.equal(offlineStorageDriver('local'), localFilesystemStorageDriver);
    globalThis.isSecureContext = true;
    delete globalThis.showDirectoryPicker;
    assert.equal(storage.driver.available(), false);
    assert.equal(defaultOfflineStorageDriver.available(), true);
});

test('selection calls the picker immediately and persists a reusable private account directory', async (context) => {
    const { root, storage, store, records } = setup(context);
    assert.equal(await storage.status(7), 'unconfigured');
    let called = false;
    globalThis.showDirectoryPicker = async () => { called = true; return root; };
    const selecting = storage.select(7);
    assert.equal(called, true);
    assert.equal(await selecting, 'ready');
    const record = records.get(7);
    assert.match(record.directory, /^roxifile-offline-/);
    const restored = createLocalFilesystemStorage(store);
    const directory = await restored.driver.open(7);
    const path = crypto.randomUUID();
    const ciphertext = Uint8Array.from([0, 255, 42, 128]);
    await directory.write(path, bytes(ciphertext));
    assert.deepEqual(new Uint8Array(await (await directory.read(path)).arrayBuffer()), ciphertext);
    assert.equal(await directory.validate(path, 4), true);
    assert.equal(await directory.validate(path, 3), false);
    assert.deepEqual(await Array.fromAsync(directory.list()), [path]);
    assert.equal(await storage.select(7), 'ready');
    assert.equal(records.get(7).directory, record.directory);
    globalThis.showDirectoryPicker = async () => fakeDirectory();
    await assert.rejects(storage.select(7), /Migrate/);
    assert.equal(records.get(7).directory, record.directory);
});

test('permission checks never prompt during access and reconnect calls permission directly', async (context) => {
    const { root, storage } = setup(context);
    await storage.select(7);
    const directory = await storage.driver.open(7);
    const path = crypto.randomUUID();
    await directory.write(path, bytes('hello'));
    root.permission = 'prompt';
    assert.equal(await storage.status(7), 'permission-required');
    await assert.rejects(directory.read(path), { name: 'NotAllowedError' });
    assert.equal(await directory.validate(path, 5), false);
    assert.equal(root.requests, 0);
    const reconnect = await storage.prepareReconnect(7);
    root.permission = 'denied';
    const pending = reconnect();
    assert.equal(root.requests, 1);
    assert.equal(await pending, 'permission-denied');
    root.permission = 'granted';
    assert.equal(await reconnect(), 'ready');
    assert.equal(await (await directory.read(path)).text(), 'hello');
});

test('account switches and logout invalidate old directory and reconnect capabilities', async (context) => {
    const { root, storage, records, values } = setup(context);
    await storage.select(7);
    const first = await storage.driver.open(7);
    const reconnect = await storage.prepareReconnect(7);
    const path = crypto.randomUUID();
    await first.write(path, bytes('first'));
    values.set('roxifile.browser-account', '8');
    await assert.rejects(first.read(path), /active account changed/);
    await assert.rejects(reconnect(), /active account changed/);
    assert.equal(root.requests, 0);
    await storage.select(8);
    const second = await storage.driver.open(8);
    await second.write(path, bytes('second'));
    assert.notEqual(records.get(7).directory, records.get(8).directory);
    await storage.driver.clear(8);
    values.set('roxifile.browser-account', '7');
    assert.equal(await (await first.read(path)).text(), 'first');
    values.set('roxifile.browser-epoch.7', 'logged-out');
    await assert.rejects(first.read(path), /active account changed/);
    await assert.rejects(reconnect(), /active account changed/);
});

test('unregistered entries and arbitrary paths cannot be read, overwritten or removed', async (context) => {
    const { root, storage, records } = setup(context);
    root.entries.set('personal.txt', new File(['personal'], 'personal.txt'));
    await storage.select(7);
    const folder = root.entries.get(records.get(7).directory);
    const unrelated = crypto.randomUUID();
    folder.entries.set(unrelated, new File(['unrelated'], unrelated));
    const directory = await storage.driver.open(7);
    const managed = crypto.randomUUID();
    await directory.write(managed, bytes('managed'));
    for (const path of ['../personal.txt', '/absolute', 'personal.txt']) {
        await assert.rejects(directory.write(path, bytes('bad')), /Invalid/);
        await assert.rejects(directory.remove(path), /Invalid/);
    }
    await assert.rejects(directory.read(unrelated), { name: 'NotFoundError' });
    await assert.rejects(directory.write(unrelated, bytes('bad')), /already exists/);
    await assert.rejects(directory.write(managed, bytes('bad')), /already exists/);
    await directory.remove(unrelated);
    assert.deepEqual(await Array.fromAsync(directory.list()), [managed]);
    await storage.driver.clear(7);
    assert.equal(await folder.entries.get(unrelated).text(), 'unrelated');
    assert.equal(await root.entries.get('personal.txt').text(), 'personal');
    assert.equal(folder.entries.has(managed), false);
});

test('cancelled picker and externally missing directory never create replacement storage', async (context) => {
    const { root, storage, records } = setup(context);
    globalThis.showDirectoryPicker = async () => { throw new DOMException('Cancelled', 'AbortError'); };
    await assert.rejects(storage.select(7), { name: 'AbortError' });
    assert.equal(records.size, 0);
    globalThis.showDirectoryPicker = async () => root;
    await storage.select(7);
    const name = records.get(7).directory;
    root.entries.delete(name);
    assert.equal(await storage.status(7), 'missing-directory');
    await assert.rejects(storage.driver.open(7), { name: 'NotFoundError' });
    assert.equal(root.entries.has(name), false);
});

test('failed and cancelled streamed writes remove only their reserved entries', async (context) => {
    const { root, storage, records } = setup(context);
    await storage.select(7);
    const directory = await storage.driver.open(7);
    const existing = crypto.randomUUID();
    await directory.write(existing, bytes('hello'));
    const folder = root.entries.get(records.get(7).directory);
    const short = crypto.randomUUID();
    await assert.rejects(directory.write(short, bytes('ab', { size: 5 })), /interrupted/);
    const cancelled = crypto.randomUUID();
    const controller = new AbortController();
    await assert.rejects(directory.write(cancelled, bytes('hello', {
        signal: controller.signal, progress: () => controller.abort(),
    })), { name: 'AbortError' });
    folder.writeError = new DOMException('Full', 'QuotaExceededError');
    await assert.rejects(directory.write(crypto.randomUUID(), bytes('new')), { name: 'QuotaExceededError' });
    assert.deepEqual([...folder.entries.keys()], [existing]);
    assert.deepEqual(records.get(7).paths, [existing]);
    assert.equal(await (await directory.read(existing)).text(), 'hello');
});

test('cleanup refuses a directory substituted for a managed file', async (context) => {
    const { root, storage, records } = setup(context);
    await storage.select(7);
    const directory = await storage.driver.open(7);
    const path = crypto.randomUUID();
    await directory.write(path, bytes('hello'));
    const folder = root.entries.get(records.get(7).directory);
    const replacement = fakeDirectory();
    replacement.entries.set('personal.txt', new File(['keep'], 'personal.txt'));
    folder.entries.set(path, replacement);
    await assert.rejects(storage.driver.clear(7), { name: 'TypeMismatchError' });
    assert.equal(await replacement.entries.get('personal.txt').text(), 'keep');
    assert.deepEqual(records.get(7).paths, [path]);
});

test('a denied selection or account switch while the picker is open saves no connection', async (context) => {
    const { root, storage, records, values } = setup(context);
    root.permission = 'denied';
    assert.equal(await storage.select(7), 'permission-denied');
    assert.equal(records.size, 0);
    assert.equal(root.entries.size, 0);
    root.permission = 'granted';
    let finish;
    globalThis.showDirectoryPicker = () => new Promise((resolve) => { finish = resolve; });
    const selection = storage.select(7);
    values.set('roxifile.browser-account', '8');
    finish(root);
    await assert.rejects(selection, /active account changed/);
    assert.equal(records.size, 0);
    assert.equal(root.entries.size, 0);
});

test('a file appearing during catalog reservation is not overwritten or deleted', async (context) => {
    const { root, store, records, storage } = setup(context);
    await storage.select(7);
    const folder = root.entries.get(records.get(7).directory);
    const path = crypto.randomUUID();
    const put = store.put;
    store.put = async (record) => {
        await put(record);
        if (record.paths.includes(path)) folder.entries.set(path, new File(['external'], path));
    };
    const directory = await storage.driver.open(7);
    await assert.rejects(directory.write(path, bytes('new')), /already exists/);
    assert.equal(await folder.entries.get(path).text(), 'external');
    assert.deepEqual(records.get(7).paths, []);
});

test('an empty directory binding can be changed explicitly without deleting previous contents', async (context) => {
    const { root, storage, records } = setup(context);
    root.name = 'First folder';
    await storage.select(7);
    assert.equal(await storage.directoryName(7), 'First folder');
    const original = records.get(7).directory;
    root.entries.get(original).entries.set('personal.txt', new File(['keep'], 'personal.txt'));
    const replacement = fakeDirectory();
    replacement.name = 'Second folder';
    globalThis.showDirectoryPicker = async () => replacement;
    assert.equal(await storage.select(7), 'ready');
    assert.equal(await storage.directoryName(7), 'Second folder');
    assert.notEqual(records.get(7).directory, original);
    assert.equal(await root.entries.get(original).entries.get('personal.txt').text(), 'keep');
    assert.deepEqual(records.get(7).paths, []);
});

test('an open directory cannot redirect writes to a replacement empty binding', async (context) => {
    const { storage, records } = setup(context);
    await storage.select(7);
    const opened = await storage.driver.open(7);
    const replacement = fakeDirectory();
    globalThis.showDirectoryPicker = async () => replacement;
    await storage.select(7);
    await assert.rejects(
        opened.write(crypto.randomUUID(), bytes('new')),
        /directory changed/,
    );
    assert.deepEqual(records.get(7).paths, []);
    assert.equal(
        replacement.entries.get(records.get(7).directory).entries.size,
        0,
    );
});

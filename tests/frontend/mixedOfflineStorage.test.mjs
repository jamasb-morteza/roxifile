import test from 'node:test';
import assert from 'node:assert/strict';
import {
    listBrowserCopies, saveBrowserCopy, resolveBrowserCopy, readBrowserCopy,
    removeBrowserCopy, logoutBrowserCopies, retainBrowserCopies, setBrowserAccount,
    selectedDownloadDriver, preferredBrowserCopies, availableBrowserCopyIds,
} from '../../resources/js/lib/browserDownloads.ts';
import { localFilesystemStorage } from '../../resources/js/lib/localFilesystemStorage.ts';
import { preferredOfflineDriver, setPreferredOfflineDriver } from '../../resources/js/lib/offlineStorageSettings.ts';

// Minimal async IndexedDB double for the catalog and native-handle registry.
// Native schema upgrades/structured cloning remain covered by the browser suite.
function memoryDatabase() {
    const databases = new Map();
    const keys = (value, path) => JSON.stringify(Array.isArray(path) ? path.map(k => value[k]) : value[path]);
    return {
        databases,
        open(name, version) {
            const request = {};
            queueMicrotask(() => {
                const old = databases.get(name);
                const record = old ?? { version, stores: new Map() };
                const db = {
                    close() {},
                    createObjectStore(name, {keyPath}) {
                        const store = {keyPath, rows: new Map()};
                        record.stores.set(name, store);
                        return {add(value) { store.rows.set(keys(value, keyPath), {...value}); }};
                    },
                    deleteObjectStore(name) { record.stores.delete(name); },
                    transaction(name) {
                        const tx = {};
                        const store = record.stores.get(name);
                        const run = fn => {
                            const req = {};
                            queueMicrotask(() => {
                                try { req.result = fn(); tx.oncomplete?.(); }
                                catch (e) { req.error = e; tx.onerror?.(); }
                            });
                            return req;
                        };
                        tx.objectStore = () => ({
                            get(key) { return run(() => store.rows.get(JSON.stringify(key))); },
                            getAll(range) { return run(() => [...store.rows.values()].filter(row => !range || row.account === range.lower[0])); },
                            put(value) { return run(() => store.rows.set(keys(value, store.keyPath), {...value})); },
                            delete(key) { return run(() => store.rows.delete(JSON.stringify(key))); },
                        });
                        return tx;
                    },
                };
                request.result = db;
                if (!old) {
                    databases.set(name, record);
                    request.onupgradeneeded?.({oldVersion: 0});
                }
                request.onsuccess?.();
            });
            return request;
        },
    };
}

function directory() {
    const entries = new Map();
    const missing = () => new DOMException('Missing', 'NotFoundError');
    const dir = {
        name: 'test', entries, permission: 'granted',
        async queryPermission() { return dir.permission; },
        async requestPermission() { return dir.permission; },
        async isSameEntry(other) { return other === dir; },
        async getDirectoryHandle(name, {create} = {}) {
            if (!entries.has(name)) {
                if (!create) throw missing();
                entries.set(name, directory());
            }
            if (entries.get(name) instanceof File) throw new DOMException('Not a directory', 'TypeMismatchError');
            return entries.get(name);
        },
        async getFileHandle(name, {create} = {}) {
            if (!entries.has(name)) {
                if (!create) throw missing();
                entries.set(name, new File([], name));
            }
            if (!(entries.get(name) instanceof File)) throw new DOMException('Not a file', 'TypeMismatchError');
            return {
                async getFile() { return entries.get(name); },
                async createWritable() {
                    const chunks = [];
                    return { async write(chunk) { chunks.push(chunk); },
                        async close() { entries.set(name, new File(chunks, name)); }, async abort() {} };
                },
            };
        },
        async *keys() { yield* entries.keys(); },
        async removeEntry(name) { if (!entries.delete(name)) throw missing(); },
    };
    return dir;
}

function setup(context) {
    const values = new Map();
    const root = directory();
    const local = directory();
    const db = memoryDatabase();
    const locks = new Map();
    const environment = {
        indexedDB: db,
        IDBKeyRange: { bound(lower, upper) { return {lower, upper}; } },
        localStorage: { getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: key => values.delete(key) },
        navigator: { storage: {getDirectory: async () => root, persist: async () => true},
            locks: { async request(name, options, action) {
                if (typeof options === 'function') { action = options; options = {}; }
                const prior = locks.get(name) ?? Promise.resolve();
                const current = prior.catch(() => {}).then(() => {options.signal?.throwIfAborted(); return action();});
                locks.set(name, current);
                try { return await current; } finally { if (locks.get(name) === current) locks.delete(name); }
            }} },
        isSecureContext: true,
        showDirectoryPicker: async () => local,
        window: new EventTarget(),
    };
    for (const [key, value] of Object.entries(environment)) {
        const original = Object.getOwnPropertyDescriptor(globalThis, key);
        Object.defineProperty(globalThis, key, {configurable: true, writable: true, value});
        context.after(() => { if (original) Object.defineProperty(globalThis, key, original); else delete globalThis[key]; });
    }
    setBrowserAccount(7);
    return {root, local, db, values};
}
const snapshot = {id: 1, name:'saved.txt', mime_type:'text/plain', size:5, directory_path:'', description:null, tags:[]};
const save = (text, details = {}, signal = new AbortController().signal, progress = () => {}) =>
    saveBrowserCopy(7, {...snapshot, ...details}, new Response(text), signal, progress);

test('selected driver writes bytes separately, reads local before OPFS, and preserves exact copy identity', async context => {
    const {root, local} = setup(context);
    await save('hello');
    assert.equal(await localFilesystemStorage.select(7), 'ready');
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('world');
    const rows = await listBrowserCopies(7);
    assert.equal(rows.length, 2);
    const opfs = rows.find(row => row.storage_driver === 'opfs');
    const external = rows.find(row => row.storage_driver === 'local');
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'world');
    assert.equal(await (await readBrowserCopy(7, 1, opfs)).text(), 'hello');
    assert.equal((await resolveBrowserCopy(7, 1)).copy.path, external.path);
    assert.equal(preferredBrowserCopies(rows)[0].storage_driver, 'local');
    assert.equal(await root.entries.get('roxifile-browser-copies').entries.get('7').entries.get(opfs.path).text(), 'hello');
    local.permission = 'denied';
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    assert.equal(preferredBrowserCopies(await listBrowserCopies(7))[0].storage_driver, 'opfs');
    await assert.rejects(readBrowserCopy(7, 1, external), {name: 'NotAllowedError'});
    await assert.rejects(save('other'), /Reconnect or choose Browser Storage/);
    assert.equal(preferredOfflineDriver(7), 'local');
    assert.equal(await (await readBrowserCopy(7, 1, opfs)).text(), 'hello');
    setPreferredOfflineDriver(7, 'opfs', 'permission-denied');
    await save('other');
    assert.equal((await listBrowserCopies(7)).length, 2);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'other');
    local.permission = 'granted';
    await removeBrowserCopy(7, 1, external);
    assert.equal((await listBrowserCopies(7)).length, 1);
});

test('local downloads work without OPFS and interrupted writes preserve prior ciphertext bytes', async context => {
    setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    delete navigator.storage.getDirectory;
    assert.equal(await selectedDownloadDriver(7), 'local');
    const encrypted = {
        encryption_mode: 'contents', encryption_header: 'header', connection_id: 2,
        vault_envelope: {version:1,iterations:600000,salt:'salt',password:{iv:'iv',ciphertext:'wrapped'},recovery:{iv:'iv',ciphertext:'wrapped'}},
    };
    const bytes = Uint8Array.of(0,255,42,128,12);
    await save(bytes, encrypted);
    assert.deepEqual([...await availableBrowserCopyIds(7)], [1]);
    await assert.rejects(save('bad', encrypted), /interrupted/);
    const controller = new AbortController();
    await assert.rejects(save('other', encrypted, controller.signal, () => controller.abort()), {name:'AbortError'});
    assert.deepEqual(new Uint8Array(await (await readBrowserCopy(7, 1)).arrayBuffer()), bytes);
    assert.equal((await listBrowserCopies(7)).length, 1);
});

test('logout preserves inaccessible local catalog and never deletes unrelated files; reconnect permits cleanup', async context => {
    const {local, values} = setup(context);
    local.entries.set('personal.txt', new File(['keep'], 'personal.txt'));
    await save('hello');
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('world', {id:2});
    local.permission = 'denied';
    await assert.rejects(logoutBrowserCopies(7));
    assert.equal(values.get('roxifile.browser-account'), '7');
    assert.equal((await listBrowserCopies(7)).length, 2);
    retainBrowserCopies(7, true);
    await logoutBrowserCopies(7);
    assert.equal((await listBrowserCopies(7)).length, 2);
    retainBrowserCopies(7, false);
    local.permission = 'granted';
    await logoutBrowserCopies(7);
    assert.equal(values.has('roxifile.browser-account'), false);
    assert.equal(await local.entries.get('personal.txt').text(), 'keep');
    setBrowserAccount(7);
    assert.deepEqual(await listBrowserCopies(7), []);
});

test('account switch during save cannot publish a new catalog entry', async context => {
    setup(context);
    await save('hello');
    await assert.rejects(save('other', {}, undefined, () => setBrowserAccount(8)));
    assert.deepEqual(await listBrowserCopies(8), []);
    setBrowserAccount(7);
    assert.equal(await (await readBrowserCopy(7,1)).text(), 'hello');
});

test('a changed preference cannot silently redirect a prepared transfer', async context => {
    setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    const selected = await selectedDownloadDriver(7);
    setPreferredOfflineDriver(7, 'opfs', 'ready');
    await assert.rejects(saveBrowserCopy(7, snapshot, new Response('hello'), new AbortController().signal, () => {}, selected), /preference changed/);
    assert.deepEqual(await listBrowserCopies(7), []);
});

test('an exact old snapshot cannot read or delete the newly refreshed copy', async context => {
    setup(context);
    await save('hello');
    const previous = (await listBrowserCopies(7))[0];
    await save('world');
    await assert.rejects(readBrowserCopy(7, 1, previous), /missing/);
    await removeBrowserCopy(7, 1, previous);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'world');
});

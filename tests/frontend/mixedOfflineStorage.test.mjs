import test from 'node:test';
import assert from 'node:assert/strict';
import {
    listBrowserCopies, saveBrowserCopy, resolveBrowserCopy, readBrowserCopy,
    removeBrowserCopy, logoutBrowserCopies, retainBrowserCopies, setBrowserAccount, activateBrowserAccount, browserAccount,
    selectedDownloadDriver, preferredBrowserCopies, availableBrowserCopyIds, freeUnpinnedOfflineSpace, cacheMediaPlaylists, cachedMediaPlaylists,
    migrateOfflineCopies, removeVerifiedMigrationSources,
    inspectOfflineRecovery, enableOfflineRecovery, recoverOfflineCatalog, cleanRegisteredOfflineOrphans, cleanPrivateOfflineOrphans, reconcileBrowserCopies,
} from '../../resources/js/lib/browserDownloads.ts';
import { createHash } from 'node:crypto';
import { parseRecoveryCode, recoveryManifestName, sealRecoveryManifest, offlineFingerprint } from '../../resources/js/lib/offlineRecoveryManifest.ts';
import { readPins, setOfflinePin, setPinBudget, setPinPaused, pinMembers, mutatePins } from '../../resources/js/lib/offlinePinState.ts';
import { runOfflinePinSync } from '../../resources/js/lib/offlinePinSync.ts';
import { localFilesystemStorage } from '../../resources/js/lib/localFilesystemStorage.ts';
import { preferredOfflineDriver, setPreferredOfflineDriver } from '../../resources/js/lib/offlineStorageSettings.ts';

// Minimal async IndexedDB double for the catalog and native-handle registry.
// Native schema upgrades/structured cloning remain covered by the browser suite.
function memoryDatabase() {
    const databases = new Map();
    const counts={getAll:0,connectionGet:0};
    const keys = (value, path) => JSON.stringify(Array.isArray(path) ? path.map(k => value[k]) : value[path]);
    return {
        databases,counts,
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
                            get(key) { if(name==='connections')counts.connectionGet++; return run(() => store.rows.get(JSON.stringify(key))); },
                            getAll(range) { counts.getAll++; return run(() => [...store.rows.values()].filter(row => !range || row.account === range.lower[0])); },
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
        location: {origin: 'https://roxifile.test'},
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

const migrate = (
    source,
    signal = new AbortController().signal,
    progress = () => {},
) => migrateOfflineCopies(7, source, signal, progress);
const removeVerified = (
    source,
    confirmed = true,
    signal = new AbortController().signal,
    progress = () => {},
) => removeVerifiedMigrationSources(7, source, confirmed, signal, progress);

test('migration copies opaque encrypted bytes and protected metadata both directions without network or preference changes', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    const previousFetch = globalThis.fetch;
    globalThis.fetch = () => {
        throw new Error('Unexpected network request');
    };
    context.after(() => {
        globalThis.fetch = previousFetch;
    });
    const bytes = Uint8Array.of(0, 255, 42, 128, 12);
    const encrypted = {
        encryption_mode: 'contents_and_metadata',
        encryption_header: 'header',
        connection_id: 2,
        metadata_protected: true,
        protected_metadata: {
            version: 1,
            salt: 'salt',
            iv: 'iv',
            ciphertext: 'opaque',
        },
        vault_envelope: {
            version: 1,
            iterations: 600000,
            salt: 'salt',
            password: { iv: 'iv', ciphertext: 'wrapped' },
            recovery: { iv: 'iv', ciphertext: 'wrapped' },
        },
        storage_name: 'opaque-storage-name',
    };
    await save(bytes, encrypted);
    const original = (await listBrowserCopies(7))[0];
    const result = await migrate('opfs');
    assert.equal(result.copied, 1);
    assert.deepEqual(result.failures, []);
    const rows = await listBrowserCopies(7);
    const local = rows.find((row) => row.storage_driver === 'local');
    assert.equal(rows.length, 2);
    assert.deepEqual(local.protected_metadata, original.protected_metadata);
    assert.deepEqual(local.vault_envelope, original.vault_envelope);
    assert.equal(local.name, 'Protected file');
    assert.equal(local.saved_at, original.saved_at);
    assert.deepEqual(
        new Uint8Array(
            await (await readBrowserCopy(7, 1, local)).arrayBuffer(),
        ),
        bytes,
    );
    assert.equal(preferredOfflineDriver(7), 'opfs');
    const cleaned = await removeVerified('opfs');
    assert.equal(cleaned.removed, 1);
    assert.equal((await listBrowserCopies(7))[0].storage_driver, 'local');
    assert.equal((await migrate('local')).copied, 1);
    assert.equal((await removeVerified('local')).removed, 1);
    assert.equal((await listBrowserCopies(7))[0].storage_driver, 'opfs');
    assert.deepEqual(
        new Uint8Array(await (await readBrowserCopy(7, 1)).arrayBuffer()),
        bytes,
    );
});

test('cancelled migration resumes at the next file and reuses verified destinations', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    await save('first');
    await save('other', { id: 2 });
    const controller = new AbortController();
    const progress = [];
    const paused = await migrate('opfs', controller.signal, (update) => {
        progress.push(update);
        if (update.id === 2 && update.phase === 'copying' && update.bytes > 0)
            controller.abort();
    });
    assert.equal(paused.cancelled, true);
    assert.equal(paused.copied, 1);
    const saved = (await listBrowserCopies(7)).find(
        (row) => row.id === 1 && row.storage_driver === 'local',
    );
    assert.ok(saved);
    assert.equal(
        (await listBrowserCopies(7)).filter(
            (row) => row.storage_driver === 'opfs',
        ).length,
        2,
    );
    assert.ok(
        progress.some(
            (update) => update.phase === 'verifying' && update.bytes === 5,
        ),
    );
    const resumed = await migrate('opfs');
    assert.equal(resumed.verified, 1);
    assert.equal(resumed.copied, 1);
    assert.equal(
        (await listBrowserCopies(7)).find(
            (row) => row.id === 1 && row.storage_driver === 'local',
        ).path,
        saved.path,
    );
    assert.equal((await listBrowserCopies(7)).length, 4);
});

test('same-size different destination bytes never overwrite or permit source removal', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    await save('hello');
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('world');
    const result = await migrate('opfs');
    assert.match(result.failures[0].message, /bytes do not match/);
    assert.equal(result.copied, 0);
    assert.equal((await removeVerified('opfs')).removed, 0);
    const rows = await listBrowserCopies(7);
    assert.equal(rows.length, 2);
    assert.equal(
        await (
            await readBrowserCopy(
                7,
                1,
                rows.find((row) => row.storage_driver === 'opfs'),
            )
        ).text(),
        'hello',
    );
    assert.equal(
        await (
            await readBrowserCopy(
                7,
                1,
                rows.find((row) => row.storage_driver === 'local'),
            )
        ).text(),
        'world',
    );
});

test('explicit confirmation and fresh destination verification are required before deleting source', async (context) => {
    const { local } = setup(context);
    await localFilesystemStorage.select(7);
    await save('hello');
    await save('other', { id: 2 });
    await assert.rejects(removeVerified('opfs', false), /Confirm removal/);
    assert.equal((await removeVerified('opfs')).skipped, 2);
    await migrate('opfs');
    const rows = await listBrowserCopies(7);
    const external = rows.find(
        (row) => row.id === 1 && row.storage_driver === 'local',
    );
    const managed = [...local.entries.values()].find((entry) => entry.entries);
    managed.entries.set(external.path, new File(['wrong'], external.path));
    const result = await removeVerified('opfs');
    assert.equal(result.removed, 1);
    assert.equal(result.failures.length, 1);
    assert.equal(result.failures[0].id, 1);
    assert.ok(
        (await listBrowserCopies(7)).some(
            (row) => row.id === 1 && row.storage_driver === 'opfs',
        ),
    );
    assert.ok(
        !(await listBrowserCopies(7)).some(
            (row) => row.id === 2 && row.storage_driver === 'opfs',
        ),
    );
});

test('migration fails safely when OPFS capacity is insufficient or local permission is revoked', async (context) => {
    const { local } = setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    navigator.storage.estimate = async () => ({ quota: 10, usage: 8 });
    const result = await migrate('local');
    assert.match(result.failures[0].message, /Not enough Browser Storage/);
    assert.equal((await listBrowserCopies(7)).length, 1);
    local.permission = 'denied';
    await assert.rejects(migrate('local'), /Connect both/);
    await assert.rejects(removeVerified('local'), /Connect both/);
    local.permission = 'granted';
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('migration preserves source and does not publish partial destination on account change', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    await save('hello');
    const result = await migrate('opfs', undefined, (update) => {
        if (update.phase === 'verifying') setBrowserAccount(8);
    });
    assert.equal(result.cancelled, true);
    assert.deepEqual(await listBrowserCopies(8), []);
    setBrowserAccount(7);
    assert.equal((await listBrowserCopies(7)).length, 1);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('matching bytes with different metadata are not treated as an equivalent snapshot', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    await save('hello');
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello', { name: 'different.txt' });
    const result = await migrate('opfs');
    assert.match(result.failures[0].message, /different snapshot/);
    assert.equal((await removeVerified('opfs')).removed, 0);
    assert.equal((await listBrowserCopies(7)).length, 2);
});

test('a failed destination write or read-back mismatch never publishes a migrated row', async (context) => {
    const { local } = setup(context);
    await localFilesystemStorage.select(7);
    await save('hello');
    const managed = [...local.entries.values()].find((entry) => entry.entries);
    const originalHandle = managed.getFileHandle;
    managed.getFileHandle = async (name, options) => {
        const handle = await originalHandle(name, options);
        if (options?.create)
            handle.createWritable = async () => ({
                async write() {
                    throw new DOMException('Full', 'QuotaExceededError');
                },
                async close() {},
                async abort() {},
            });
        return handle;
    };
    const full = await migrate('opfs');
    assert.match(full.failures[0].message, /Not enough space/);
    assert.equal(managed.entries.size, 0);
    managed.getFileHandle = async (name, options) => {
        const handle = await originalHandle(name, options);
        if (options?.create)
            handle.createWritable = async () => ({
                async write() {},
                async close() {
                    managed.entries.set(name, new File(['wrong'], name));
                },
                async abort() {},
            });
        return handle;
    };
    const corrupted = await migrate('opfs');
    assert.match(corrupted.failures[0].message, /bytes do not match/);
    assert.equal(managed.entries.size, 0);
    assert.equal((await listBrowserCopies(7)).length, 1);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    managed.getFileHandle = originalHandle;
    assert.equal((await migrate('opfs')).copied, 1);
});

async function localSetup(context) {
    const env = setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    const managed = [...env.local.entries.values()].find(
        (entry) => entry.entries,
    );
    return { ...env, managed };
}

function loseBrowserData(db) {
    db.databases.delete('roxifile-browser-downloads');
    db.databases.delete('roxifile-local-filesystem');
    setPreferredOfflineDriver(7, 'opfs', 'ready');
}

test('reconciliation distinguishes same-size modifications, missing files, possible renames and disconnected permission states', async (context) => {
    const { local, managed } = await localSetup(context);
    await save('hello');
    await save('world', { id: 2 });
    await save('third', { id: 3 });
    const rows = await listBrowserCopies(7);
    const first = rows.find((row) => row.id === 1);
    const second = rows.find((row) => row.id === 2);
    const third = rows.find((row) => row.id === 3);
    managed.entries.set(first.path, new File(['wrong'], first.path));
    managed.entries.set('renamed.data', managed.entries.get(second.path));
    managed.entries.delete(second.path);
    managed.entries.delete(third.path);
    const states = new Map(
        (await listBrowserCopies(7)).map((row) => [row.id, row]),
    );
    assert.equal(states.get(1).health, 'modified');
    assert.equal(states.get(2).health, 'renamed');
    assert.equal(states.get(3).health, 'missing');
    assert.ok(
        [...states.values()].every(
            (row) => !row.available && !row.original_missing,
        ),
    );
    await assert.rejects(readBrowserCopy(7, 1), /contents changed/);
    local.permission = 'denied';
    assert.ok(
        (await listBrowserCopies(7)).every(
            (row) => row.health === 'permission-denied',
        ),
    );
    local.permission = 'granted';
    local.entries.clear();
    assert.ok(
        (await listBrowserCopies(7)).every(
            (row) => row.health === 'disconnected',
        ),
    );
});

test('encrypted manifest updates automatically and restores only matching records after both browser databases are lost', async (context) => {
    const { db, managed } = await localSetup(context);
    await save('hello', { name: 'private-name.txt' });
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const binding = parseRecoveryCode(code);
    const name = recoveryManifestName(binding);
    const encrypted = await managed.entries.get(name).text();
    assert.ok(!encrypted.includes('private-name.txt'));
    assert.ok(!encrypted.includes(binding.secret));
    await save('world', { id: 2 });
    await save('third', { id: 3 });
    const original = await listBrowserCopies(7);
    const changed = original.find((row) => row.id === 2);
    const missing = original.find((row) => row.id === 3);
    managed.entries.set(changed.path, new File(['wrong'], changed.path));
    managed.entries.delete(missing.path);
    managed.entries.set('personal.txt', new File(['keep'], 'personal.txt'));
    loseBrowserData(db);
    const restored = await recoverOfflineCatalog(7, code);
    assert.deepEqual(restored, { restored: 1, skipped: 2 });
    assert.equal(preferredOfflineDriver(7), 'opfs');
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    assert.equal((await listBrowserCopies(7)).length, 1);
    assert.deepEqual(await localFilesystemStorage.registeredPaths(7), [
        original.find((row) => row.id === 1).path,
    ]);
    // Refresh must not discard skipped recovery records; restoring the original
    // bytes later allows a second attempt without overwriting existing copies.
    await inspectOfflineRecovery(7, true);
    managed.entries.set(changed.path, new File(['world'], changed.path));
    managed.entries.set(missing.path, new File(['third'], missing.path));
    assert.deepEqual(await recoverOfflineCatalog(7, code), {
        restored: 3,
        skipped: 0,
    });
    assert.equal((await listBrowserCopies(7)).length, 3);
    assert.equal(await managed.entries.get('personal.txt').text(), 'keep');
});

test('wrong account, origin, code, or tampered encrypted manifest never adopts filesystem paths', async (context) => {
    const { db, managed } = await localSetup(context);
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const binding = parseRecoveryCode(code);
    const name = recoveryManifestName(binding);
    const file = managed.entries.get(name);
    loseBrowserData(db);
    setBrowserAccount(8);
    await assert.rejects(recoverOfflineCatalog(8, code), /authenticated/);
    assert.deepEqual(await localFilesystemStorage.registeredPaths(8), []);
    setBrowserAccount(7);
    location.origin = 'https://other.example';
    await assert.rejects(recoverOfflineCatalog(7, code), /authenticated/);
    location.origin = 'https://roxifile.test';
    const wrong = code.slice(0, -1) + (code.endsWith('0') ? '1' : '0');
    await assert.rejects(recoverOfflineCatalog(7, wrong), /authenticated/);
    const bytes = new Uint8Array(await file.arrayBuffer());
    bytes[bytes.length - 1] ^= 1;
    managed.entries.set(name, new File([bytes], name));
    await assert.rejects(recoverOfflineCatalog(7, code), /authenticated/);
    assert.deepEqual(await listBrowserCopies(7), []);
    assert.deepEqual(await localFilesystemStorage.registeredPaths(7), []);
    assert.equal(await localFilesystemStorage.status(7), 'unconfigured');
});

test('authenticated but malformed recovery records cannot claim traversal paths, duplicates or other accounts', async (context) => {
    const { db, managed } = await localSetup(context);
    await save('hello');
    const row = (await listBrowserCopies(7))[0];
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const binding = parseRecoveryCode(code);
    const name = recoveryManifestName(binding);
    loseBrowserData(db);
    for (const records of [
        [{ ...row, path: '../personal.txt' }],
        [row, row],
        [{ ...row, account: 8 }],
        [{ ...row, storage_driver: 'opfs' }],
    ]) {
        const sealed = await sealRecoveryManifest(
            7,
            binding.directory,
            binding,
            records,
        );
        managed.entries.set(name, new File([sealed], name));
        await assert.rejects(
            recoverOfflineCatalog(7, code),
            /Invalid offline recovery records/,
        );
        assert.deepEqual(await listBrowserCopies(7), []);
        assert.deepEqual(await localFilesystemStorage.registeredPaths(7), []);
    }
});

test('confirmed orphan cleanup preserves manifest-only records, unknown files and renamed data', async (context) => {
    const { db, managed } = await localSetup(context);
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const original = (await listBrowserCopies(7))[0];
    const folder = await localFilesystemStorage.driver.open(7);
    const orphan = crypto.randomUUID();
    await folder.write(orphan, {
        stream: new Blob(['orphan']).stream(),
        size: 6,
        signal: new AbortController().signal,
        progress: () => {},
    });
    managed.entries.set('unknown.txt', new File(['keep'], 'unknown.txt'));
    // Simulate catalog-only data loss. The manifest still owns the original.
    db.databases.delete('roxifile-browser-downloads');
    const report = await inspectOfflineRecovery(7, true);
    assert.equal(report.registeredOrphans, 1);
    await assert.rejects(cleanRegisteredOfflineOrphans(7, false), /Confirm/);
    assert.equal(await cleanRegisteredOfflineOrphans(7, true), 1);
    assert.ok(!managed.entries.has(orphan));
    assert.ok(managed.entries.has(original.path));
    assert.equal(await managed.entries.get('unknown.txt').text(), 'keep');
    assert.deepEqual(await recoverOfflineCatalog(7, code), {
        restored: 1,
        skipped: 0,
    });
});

test('manifest follows explicit source removals and logout never removes unrelated local files', async (context) => {
    const { managed } = await localSetup(context);
    await save('hello');
    await save('world', { id: 2 });
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    await removeBrowserCopy(7, 1);
    const records = await localFilesystemStorage.manifestRecords(7);
    assert.deepEqual(
        records.map((row) => row.id),
        [2],
    );
    managed.entries.set('personal.txt', new File(['keep'], 'personal.txt'));
    await logoutBrowserCopies(7);
    assert.deepEqual([...managed.entries.keys()], ['personal.txt']);
    setBrowserAccount(7);
    assert.equal(await localFilesystemStorage.recoveryEnabled(7), false);
    assert.deepEqual(await listBrowserCopies(7), []);
});

test('legacy copies acquire an integrity baseline and later same-size changes are rejected', async (context) => {
    const { db, managed } = await localSetup(context);
    await save('hello');
    const store = db.databases
        .get('roxifile-browser-downloads')
        .stores.get('driverCopies').rows;
    const row = [...store.values()][0];
    delete row.fingerprint;
    assert.equal((await listBrowserCopies(7))[0].health, 'unverified');
    await reconcileBrowserCopies(7);
    const verified = (await listBrowserCopies(7))[0];
    assert.equal(verified.health, 'ready');
    assert.equal(
        verified.fingerprint,
        await offlineFingerprint(new Blob(['hello']), () => {}),
    );
    managed.entries.set(row.path, new File(['wrong'], row.path));
    await reconcileBrowserCopies(7);
    assert.equal((await listBrowserCopies(7))[0].health, 'modified');
});

test('recovery preserves encrypted vault details and allows a verified moved directory to reconnect', async (context) => {
    const { local, managed } = await localSetup(context);
    const ciphertext = Uint8Array.of(4, 255, 17, 128, 0);
    await save(ciphertext, {
        encryption_mode: 'contents_and_metadata',
        encryption_header: 'header',
        connection_id: 2,
        metadata_protected: true,
        storage_name: 'opaque',
        protected_metadata: {
            version: 1,
            salt: 'salt',
            iv: 'iv',
            ciphertext: 'sealed-metadata',
        },
        vault_envelope: {
            version: 1,
            iterations: 600000,
            salt: 'salt',
            password: { iv: 'iv', ciphertext: 'wrapped' },
            recovery: { iv: 'iv', ciphertext: 'wrapped' },
        },
    });
    const before = (await listBrowserCopies(7))[0];
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const newParent = directory();
    const [name] = local.entries.keys();
    local.entries.delete(name);
    newParent.entries.set(name, managed);
    assert.equal(await localFilesystemStorage.status(7), 'missing-directory');
    globalThis.showDirectoryPicker = async () => newParent;
    assert.deepEqual(await recoverOfflineCatalog(7, code), {
        restored: 1,
        skipped: 0,
    });
    assert.equal(await localFilesystemStorage.status(7), 'ready');
    const after = (await listBrowserCopies(7))[0];
    assert.deepEqual(after.vault_envelope, before.vault_envelope);
    assert.deepEqual(after.protected_metadata, before.protected_metadata);
    assert.equal(after.name, 'Protected file');
    assert.deepEqual(
        new Uint8Array(await (await readBrowserCopy(7, 1)).arrayBuffer()),
        ciphertext,
    );
});

test('an unavailable authenticated manifest blocks orphan cleanup rather than discarding recovery data', async (context) => {
    const { managed } = await localSetup(context);
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const name = recoveryManifestName(parseRecoveryCode(code));
    const folder = await localFilesystemStorage.driver.open(7);
    const orphan = crypto.randomUUID();
    await folder.write(orphan, {
        stream: new Blob(['orphan']).stream(),
        size: 6,
        signal: new AbortController().signal,
        progress: () => {},
    });
    const tampered = new File(['untrusted'], name);
    managed.entries.set(name, tampered);
    const report = await inspectOfflineRecovery(7, true);
    assert.equal(report.manifest, 'unavailable');
    await assert.rejects(cleanRegisteredOfflineOrphans(7, true), /manifest/);
    assert.equal(managed.entries.get(name), tampered);
    assert.ok(managed.entries.has(orphan));
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('private OPFS orphan bytes survive reconciliation and are cleaned only after explicit confirmation', async (context) => {
    const { root, db } = setup(context);
    await save('hello');
    const row = (await listBrowserCopies(7))[0];
    const privateFolder = root.entries
        .get('roxifile-browser-copies')
        .entries.get('7');
    const unknown = 'legacy-unidentified';
    privateFolder.entries.set(unknown, new File(['keep'], unknown));
    db.databases.delete('roxifile-browser-downloads');
    await reconcileBrowserCopies(7);
    assert.ok(privateFolder.entries.has(row.path));
    assert.equal((await inspectOfflineRecovery(7)).opfsOrphans, 1);
    await assert.rejects(cleanPrivateOfflineOrphans(7, false), /Confirm/);
    assert.equal(await cleanPrivateOfflineOrphans(7, true), 1);
    assert.equal(await privateFolder.entries.get(unknown).text(), 'keep');
});

test('recovery account switch while the directory picker is open does not adopt a folder', async (context) => {
    const { db, local } = await localSetup(context);
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    loseBrowserData(db);
    globalThis.showDirectoryPicker = async () => {
        setBrowserAccount(8);
        return local;
    };
    await assert.rejects(
        recoverOfflineCatalog(7, code),
        /active account changed/,
    );
    assert.deepEqual(await listBrowserCopies(8), []);
    setBrowserAccount(7);
    assert.deepEqual(await localFilesystemStorage.registeredPaths(7), []);
});

function pinDependencies(members, downloads = [], resolveOverride) {
    return {
        resolve:
            resolveOverride ??
            (async (pin) => members[pin.kind + ':' + pin.id] ?? []),
        list: () => listBrowserCopies(7),
        driver: () => selectedDownloadDriver(7),
        async download(member, driver, signal, progress) {
            downloads.push(member.id);
            const details =
                member.id < 0
                    ? { media_source: 'telegram-chat', mime_type: 'audio/mpeg' }
                    : {};
            const data = 'x'.repeat(member.size);
            await saveBrowserCopy(
                7,
                { ...snapshot, id: member.id, size: member.size, ...details },
                new Response(data),
                signal,
                (bytes) => progress(bytes, member.size),
                driver,
                true,
            );
        },
    };
}

test('overlapping file folder and playlist pins download once and membership changes never delete saved snapshots', async (context) => {
    setup(context);
    await setOfflinePin(7, 'file', 1, true);
    await setOfflinePin(7, 'folder', 9, true);
    await setOfflinePin(7, 'playlist', 8, true);
    const members = {
        'file:1': [{ id: 1, size: 5 }],
        'folder:9': [
            { id: 1, size: 5 },
            { id: 2, size: 5 },
        ],
        'playlist:8': [{ id: 2, size: 5 }],
    };
    const downloads = [];
    const deps = pinDependencies(members, downloads);
    const signal = new AbortController().signal;
    const progress = [];
    const first = await runOfflinePinSync(7, signal, deps, (update) =>
        progress.push(update),
    );
    assert.equal(first.saved, 2);
    assert.deepEqual(downloads, [1, 2]);
    assert.deepEqual([...pinMembers(readPins(7))], [1, 2]);
    assert.ok(
        progress.some(
            (update) => update.phase === 'download' && update.bytes === 5,
        ),
    );
    members['folder:9'] = [{ id: 3, size: 5 }];
    members['playlist:8'] = [];
    const second = await runOfflinePinSync(7, signal, deps, () => {});
    assert.equal(second.saved, 1);
    assert.equal(second.reused, 1);
    assert.deepEqual(downloads, [1, 2, 3]);
    assert.equal((await listBrowserCopies(7)).length, 3);
    await setOfflinePin(7, 'file', 1, false);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'xxxxx');
    assert.deepEqual([...pinMembers(readPins(7))], [3]);
});

test('failed membership resolution retains previous protection and does not download stale members', async (context) => {
    setup(context);
    await setOfflinePin(7, 'folder', 4, true);
    const signal = new AbortController().signal;
    await runOfflinePinSync(
        7,
        signal,
        pinDependencies({ 'folder:4': [{ id: 1, size: 5 }] }),
        () => {},
    );
    const row = (await listBrowserCopies(7))[0];
    await removeBrowserCopy(7, 1);
    const downloads = [];
    const result = await runOfflinePinSync(
        7,
        signal,
        pinDependencies({}, downloads, async () => {
            throw new Error('Offline selection is no longer available.');
        }),
        () => {},
    );
    assert.equal(result.failures.length, 1);
    assert.deepEqual(downloads, []);
    assert.deepEqual(readPins(7).pins[0].members, [1]);
    assert.equal(readPins(7).pins[0].status, 'unavailable');
    await assert.rejects(
        freeUnpinnedOfflineSpace(7, row, true),
        /Sync or unpin/,
    );
});

test('budget blocks writes and migration without discarding old copies and permits explicit free up after unpin', async (context) => {
    const { local } = setup(context);
    await save('hello');
    await localFilesystemStorage.select(7);
    await setPinBudget(7, 9);
    await assert.rejects(save('world', { id: 2 }), /budget reached/);
    const migration = await migrateOfflineCopies(
        7,
        'opfs',
        new AbortController().signal,
        () => {},
    );
    assert.equal(migration.copied, 0);
    assert.match(migration.failures[0].message, /budget reached/);
    await setOfflinePin(7, 'file', 1, true);
    const row = (await listBrowserCopies(7))[0];
    await assert.rejects(
        freeUnpinnedOfflineSpace(7, row, true),
        /Sync or unpin/,
    );
    await setOfflinePin(7, 'file', 1, false);
    await assert.rejects(freeUnpinnedOfflineSpace(7, row, false), /Confirm/);
    assert.equal(await freeUnpinnedOfflineSpace(7, row, true), 5);
    assert.deepEqual(await listBrowserCopies(7), []);
    await save('world', { id: 2 });
    assert.equal(await (await readBrowserCopy(7, 2)).text(), 'world');
    assert.equal(local.entries.size, 1);
});

test('pin sync budget preflight avoids oversized network transfer and reuses a verified copy in either driver', async (context) => {
    setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    setPreferredOfflineDriver(7, 'opfs', 'ready');
    await setOfflinePin(7, 'favorites', 0, true);
    await setPinBudget(7, 10);
    const downloads = [];
    const result = await runOfflinePinSync(
        7,
        new AbortController().signal,
        pinDependencies(
            {
                'favorites:0': [
                    { id: 1, size: 5 },
                    { id: 2, size: 6 },
                    { id: 3, size: 5 },
                ],
            },
            downloads,
        ),
        () => {},
    );
    assert.deepEqual(downloads, [3]);
    assert.equal(result.reused, 1);
    assert.equal(result.saved, 1);
    assert.match(result.failures[0].message, /budget reached/);
    assert.equal(
        (await listBrowserCopies(7)).find((row) => row.id === 3).storage_driver,
        'opfs',
    );
});

test('pause and cancellation preserve completed downloads and resume only missing members', async (context) => {
    setup(context);
    await setOfflinePin(7, 'playlist', 1, true);
    const members = {
        'playlist:1': [
            { id: 1, size: 5 },
            { id: 2, size: 5 },
        ],
    };
    const controller = new AbortController();
    const deps = pinDependencies(members);
    const result = await runOfflinePinSync(
        7,
        controller.signal,
        deps,
        (update) => {
            if (
                update.id === 2 &&
                update.phase === 'download' &&
                update.bytes === 0
            )
                controller.abort();
        },
    );
    assert.equal(result.cancelled, true);
    assert.equal((await listBrowserCopies(7)).length, 1);
    await setPinPaused(7, true);
    const paused = await runOfflinePinSync(
        7,
        new AbortController().signal,
        deps,
        () => {},
    );
    assert.equal(paused.cancelled, true);
    await setPinPaused(7, false);
    const resumed = await runOfflinePinSync(
        7,
        new AbortController().signal,
        deps,
        () => {},
    );
    assert.equal(resumed.saved, 1);
    assert.equal(resumed.reused, 1);
    assert.equal((await listBrowserCopies(7)).length, 2);
});

test('pin-only saves recheck membership and deduplicate concurrent manual copies under the catalog lock', async (context) => {
    setup(context);
    await save('hello');
    await setOfflinePin(7, 'file', 1, true);
    const row = (await listBrowserCopies(7))[0];
    await saveBrowserCopy(
        7,
        snapshot,
        new Response('world'),
        new AbortController().signal,
        () => {},
        'opfs',
        true,
    );
    assert.equal((await listBrowserCopies(7))[0].path, row.path);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    await setOfflinePin(7, 'file', 1, false);
    await assert.rejects(
        saveBrowserCopy(
            7,
            snapshot,
            new Response('world'),
            new AbortController().signal,
            () => {},
            'opfs',
            true,
        ),
        /membership changed/,
    );
});

test('pin state is account-scoped, persists IDs only and follows explicit logout retention', async (context) => {
    const { values } = setup(context);
    await setOfflinePin(7, 'folder', 4, true);
    await setPinBudget(7, 42);
    await mutatePins(7, (state) => {
        state.pins[0].members = [1, -2];
        state.pins[0].status = 'current';
    });
    const encoded = values.get('roxifile.offline-pins.7');
    assert.deepEqual(JSON.parse(encoded).pins[0].members, [1, -2]);
    assert.ok(!encoded.includes('name'));
    setBrowserAccount(8);
    assert.deepEqual(readPins(8).pins, []);
    assert.throws(() => readPins(7), /active account changed/);
    setBrowserAccount(7);
    retainBrowserCopies(7, true);
    await logoutBrowserCopies(7);
    assert.equal(readPins(7).budget, 42);
    retainBrowserCopies(7, false);
    await logoutBrowserCopies(7);
    setBrowserAccount(7);
    assert.deepEqual(readPins(7), { pins: [], budget: null, paused: true });
});

test('account changes or an unpin during membership resolution cannot publish stale selection', async (context) => {
    setup(context);
    await setOfflinePin(7, 'folder', 4, true);
    const signal = new AbortController().signal;
    let downloads = [];
    const result = await runOfflinePinSync(
        7,
        signal,
        pinDependencies({}, downloads, async () => {
            await setOfflinePin(7, 'folder', 4, false);
            return [{ id: 1, size: 5 }];
        }),
        () => {},
    );
    assert.equal(result.saved, 0);
    assert.deepEqual(downloads, []);
    await setOfflinePin(7, 'file', 1, true);
    await assert.rejects(
        runOfflinePinSync(
            7,
            signal,
            pinDependencies({}, downloads, async () => {
                setBrowserAccount(8);
                return [{ id: 1, size: 5 }];
            }),
            () => {},
        ),
        /active account changed/,
    );
    assert.deepEqual(readPins(8).pins, []);
    assert.deepEqual(await listBrowserCopies(8), []);
});

test('chat pins preserve negative IDs and invalid member metadata cannot start downloads', async (context) => {
    setup(context);
    await setOfflinePin(7, 'chat', 2, true);
    const signal = new AbortController().signal;
    const invalid = await runOfflinePinSync(
        7,
        signal,
        pinDependencies({ 'chat:2': [{ id: -2, size: 5 }] }),
        () => {},
    );
    assert.equal(invalid.saved, 0);
    assert.match(invalid.failures[0].message, /Invalid offline pin membership/);
    const member = {
        id: -2,
        size: 5,
        track: {
            id: 2,
            name: 'track.mp3',
            size: 5,
            mime_type: 'audio/mpeg',
            details: null,
        },
    };
    const valid = await runOfflinePinSync(
        7,
        signal,
        pinDependencies({ 'chat:2': [member] }),
        () => {},
    );
    assert.equal(valid.saved, 1);
    assert.equal((await listBrowserCopies(7))[0].id, -2);
});

test('offline playlist playback sees reconciled pin membership without revisiting media', async context => {
    setup(context);
    const playlist={id:8,name:'Mix',file_ids:[1],chat_track_ids:[2]};
    cacheMediaPlaylists(7,[playlist]);
    await setOfflinePin(7,'playlist',8,true);
    await mutatePins(7,state=>{state.pins[0].members=[3,1,-4];state.pins[0].status='current';});
    assert.deepEqual(cachedMediaPlaylists(7),[{...playlist,file_ids:[3,1],chat_track_ids:[4]}]);
    await setOfflinePin(7,'playlist',8,false);
    assert.deepEqual(cachedMediaPlaylists(7),[playlist]);
});

test('pinned encrypted file writes preserve ciphertext and protected snapshot metadata', async context => {
    setup(context);
    await setOfflinePin(7,'file',1,true);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7,'local','ready');
    const ciphertext=Uint8Array.of(4,255,0,11,7);
    const snapshotEncrypted={...snapshot,encryption_mode:'contents_and_metadata',encryption_header:'header',connection_id:2,metadata_protected:true,storage_name:'opaque',protected_metadata:{version:1,salt:'salt',iv:'iv',ciphertext:'sealed'},vault_envelope:{version:1,iterations:600000,salt:'salt',password:{iv:'iv',ciphertext:'wrapped'},recovery:{iv:'iv',ciphertext:'wrapped'}}};
    await saveBrowserCopy(7,snapshotEncrypted,new Response(ciphertext),new AbortController().signal,()=>{},'local',true);
    const row=(await listBrowserCopies(7))[0];
    assert.equal(row.name,'Protected file');
    assert.equal(row.storage_driver,'local');
    assert.deepEqual(row.protected_metadata,snapshotEncrypted.protected_metadata);
    assert.deepEqual(new Uint8Array(await (await readBrowserCopy(7,1)).arrayBuffer()),ciphertext);
    assert.ok(!JSON.stringify(readPins(7)).includes('sealed'));
});

async function scopedSetup(context, existing) {
    const env = existing ?? setup(context);
    const scope = { instance: 'a'.repeat(64), account: 'b'.repeat(64) };
    const server = {
        scope,
        authenticated: true,
        anchors: new Map(),
        losePutResponse: false,
    };
    const fetchBefore = globalThis.fetch;
    context.after(() => {
        globalThis.fetch = fetchBefore;
    });
    globalThis.fetch = async (url, options) => {
        if (
            !server.authenticated ||
            options.headers['X-Roxifile-Offline-Scope'] !== server.scope.account
        )
            return new Response(null, { status: 409 });
        if (url === '/offline/scope') return Response.json(server.scope);
        assert.match(url, /^\/offline\/recovery-anchor\//);
        const id = url.split('/').at(-1);
        const existing = server.anchors.get(id) ?? {
            digest: null,
            revoked: false,
        };
        if (options.method === 'GET') return Response.json(existing);
        const { expected, digest, revoke } = JSON.parse(options.body);
        if (!(existing.digest === digest && existing.revoked === revoke)) {
            if (existing.revoked || existing.digest !== expected)
                return new Response(null, { status: 409 });
            server.anchors.set(id, { digest, revoked: revoke });
        }
        if (server.losePutResponse) {
            server.losePutResponse = false;
            return new Response(null, { status: 503 });
        }
        return Response.json(server.anchors.get(id));
    };
    await activateBrowserAccount(7, scope, () => true);
    return { ...env, scope, server };
}

test('server instance and reused numeric account are quarantined without destroying existing OPFS bytes', async (context) => {
    const { scope, server, values, db } = await scopedSetup(context);
    await save('hello');
    const original = (await listBrowserCopies(7))[0];
    server.scope = { instance: 'c'.repeat(64), account: 'd'.repeat(64) };
    await assert.rejects(
        activateBrowserAccount(7, server.scope, () => true),
        /different server or account/,
    );
    assert.equal(browserAccount(), null);
    await assert.rejects(readBrowserCopy(7, 1));
    await logoutBrowserCopies(7); // Must not delete quarantined bytes.
    // localStorage-only loss must not permit binding a different installation.
    values.clear();
    await assert.rejects(
        activateBrowserAccount(7, server.scope, () => true),
        /different server or account/,
    );
    assert.equal(browserAccount(), null);
    server.scope = { ...scope, account: 'e'.repeat(64) };
    values.clear();
    await assert.rejects(
        activateBrowserAccount(7, server.scope, () => true),
        /different server or account/,
    );
    assert.ok(db.databases.has('roxifile-browser-downloads'));
    server.scope = scope;
    await activateBrowserAccount(7, scope, () => true);
    assert.equal((await listBrowserCopies(7))[0].path, original.path);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('server anchor rejects an older authentic manifest after complete browser data loss and revokes on logout', async (context) => {
    const { local, db, values, scope, server } = await scopedSetup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const binding = parseRecoveryCode(code);
    const managed = [...local.entries.values()].find((entry) => entry.entries);
    const name = recoveryManifestName(binding);
    const old = managed.entries.get(name);
    assert.equal(await old.slice(0, 8).text(), 'ROXIR002');
    const oldDigest = server.anchors.get(binding.id).digest;
    await save('world', { id: 2 });
    const latest = managed.entries.get(name);
    assert.notEqual(server.anchors.get(binding.id).digest, oldDigest);
    managed.entries.set(name, old);
    assert.equal(
        (await inspectOfflineRecovery(7, true)).manifest,
        'unavailable',
    );
    values.clear();
    db.databases.clear();
    await activateBrowserAccount(7, scope, () => true);
    await assert.rejects(recoverOfflineCatalog(7, code), /stale or revoked/);
    assert.deepEqual(await localFilesystemStorage.registeredPaths(7), []);
    managed.entries.set(name, latest);
    assert.deepEqual(await recoverOfflineCatalog(7, code), {
        restored: 2,
        skipped: 0,
    });
    const backup = new Map(managed.entries);
    await logoutBrowserCopies(7);
    assert.equal(server.anchors.get(binding.id).revoked, true);
    for (const [path, file] of backup) managed.entries.set(path, file);
    values.clear();
    db.databases.clear();
    await activateBrowserAccount(7, scope, () => true);
    await assert.rejects(recoverOfflineCatalog(7, code), /stale or revoked/);
    assert.deepEqual(await listBrowserCopies(7), []);
});

test('lost anchor response is retried idempotently and offline changes keep the last anchored manifest until reconnect', async (context) => {
    const { local, server } = await scopedSetup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    server.losePutResponse = true;
    await save('world', { id: 2 });
    assert.equal(await localFilesystemStorage.recoveryNeedsAnchor(7), true);
    assert.equal((await inspectOfflineRecovery(7, true)).manifest, 'current');
    assert.equal(await localFilesystemStorage.recoveryNeedsAnchor(7), false);
    const name = recoveryManifestName(parseRecoveryCode(code));
    const managed = [...local.entries.values()].find((entry) => entry.entries);
    const before = managed.entries.get(name);
    navigator.onLine = false;
    await save('third', { id: 3 });
    assert.equal(managed.entries.get(name), before);
    assert.equal(
        (await inspectOfflineRecovery(7, true)).manifest,
        'unavailable',
    );
    navigator.onLine = true;
    assert.equal((await inspectOfflineRecovery(7, true)).manifest, 'current');
    assert.notEqual(managed.entries.get(name), before);
    assert.equal((await localFilesystemStorage.manifestRecords(7)).length, 3);
});

test('existing v1 manifest upgrades from its trusted local binding without losing copies', async (context) => {
    const env = setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const binding = parseRecoveryCode(code);
    const managed = [...env.local.entries.values()].find(
        (entry) => entry.entries,
    );
    const name = recoveryManifestName(binding);
    const legacy = managed.entries.get(name);
    assert.equal(await legacy.slice(0, 8).text(), 'ROXIR001');
    const { server } = await scopedSetup(context, env);
    assert.equal((await inspectOfflineRecovery(7, true)).manifest, 'current');
    assert.equal(
        await managed.entries.get(name).slice(0, 8).text(),
        'ROXIR002',
    );
    assert.ok(server.anchors.get(binding.id).digest);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    managed.entries.set(name, legacy);
    assert.equal(
        (await inspectOfflineRecovery(7, true)).manifest,
        'unavailable',
    );
});

test('retained logout holds its lock through server sign-out and denies new writes until fresh authentication', async (context) => {
    const { scope, server } = await scopedSetup(context);
    await save('hello');
    await logoutBrowserCopies(8);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    retainBrowserCopies(7, true);
    const release = await logoutBrowserCopies(7, true);
    assert.equal(typeof release, 'function');
    let settled = false;
    const stale = activateBrowserAccount(7, scope, () => true).finally(() => {
        settled = true;
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(settled, false);
    server.authenticated = false;
    release();
    await assert.rejects(stale, /Sign in/);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
    await assert.rejects(save('world'), /Sign in/);
    await assert.rejects(setOfflinePin(7, 'file', 1, true), /Sign in/);
    server.authenticated = true;
    await activateBrowserAccount(7, scope, () => true);
    await save('world');
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'world');
});

test('same-size response with wrong server checksum cannot replace a complete copy', async (context) => {
    setup(context);
    const checksum = createHash('sha256').update('hello').digest('hex');
    await save('hello', { checksum });
    const old = (await listBrowserCopies(7))[0];
    assert.equal(old.checksum, checksum);
    await assert.rejects(save('world', { checksum }), /server checksum/);
    assert.equal((await listBrowserCopies(7))[0].path, old.path);
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('selected membership scan reads only selected bytes and a targeted read checks current contents', async (context) => {
    const { root } = setup(context);
    for (let id = 1; id <= 50; id++) await save('hello', { id });
    const folder = root.entries.get('roxifile-browser-copies').entries.get('7');
    const original = folder.getFileHandle;
    let reads = 0;
    folder.getFileHandle = async (...args) => {
        reads++;
        return original(...args);
    };
    const rows = await listBrowserCopies(7, new Set([1]));
    assert.equal(rows.length, 50);
    assert.equal(reads, 1);
    assert.equal(rows.filter((row) => row.available).length, 1);
    reads = 0;
    await Promise.all([
        listBrowserCopies(7),
        listBrowserCopies(7),
        listBrowserCopies(7),
    ]);
    assert.equal(reads, 50);
    const row = rows.find((row) => row.id === 1);
    folder.entries.set(row.path, new File(['wrong'], row.path));
    await assert.rejects(readBrowserCopy(7, 1), /contents changed/);
});

test('rapid account switch back to same numeric ID invalidates an in-flight copy', async (context) => {
    setup(context);
    await save('hello');
    await assert.rejects(
        save('world', {}, undefined, () => {
            setBrowserAccount(8);
            setBrowserAccount(7);
        }),
    );
    assert.equal(await (await readBrowserCopy(7, 1)).text(), 'hello');
});

test('confirmed offline removal leaves a durable tombstone until the server-anchored manifest catches up', async (context) => {
    const { local, server } = await scopedSetup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7, 'local', 'ready');
    await save('hello');
    await save('world', { id: 2 });
    const code = await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7, code);
    const row = (await listBrowserCopies(7)).find((copy) => copy.id === 1);
    const binding = parseRecoveryCode(code);
    const digest = server.anchors.get(binding.id).digest;
    navigator.onLine = false;
    await removeBrowserCopy(7, 1);
    assert.deepEqual(await localFilesystemStorage.retiredPaths(7), [row.path]);
    assert.equal(server.anchors.get(binding.id).digest, digest);
    navigator.onLine = true;
    assert.equal((await inspectOfflineRecovery(7, true)).manifest, 'current');
    assert.deepEqual(
        (await localFilesystemStorage.manifestRecords(7)).map(
            (copy) => copy.id,
        ),
        [2],
    );
    assert.deepEqual(await localFilesystemStorage.retiredPaths(7), []);
    assert.notEqual(server.anchors.get(binding.id).digest, digest);
});

test('large checksummed snapshots retain the full digest and reject same-size corruption before replacement',async context=>{
    const {root}=setup(context);
    const bytes=Buffer.alloc(33*1024*1024+1,0x61);
    const checksum=createHash('sha256').update(bytes).digest('hex');
    const details={...snapshot,size:bytes.length,checksum};
    await saveBrowserCopy(7,details,new Response(bytes),new AbortController().signal,()=>{});
    const old=(await listBrowserCopies(7))[0];
    assert.equal(old.checksum,checksum);
    assert.equal(old.fingerprint,'sha256:'+checksum);
    bytes[bytes.length-1]^=1;
    await assert.rejects(saveBrowserCopy(7,details,new Response(bytes),new AbortController().signal,()=>{}),/server checksum/);
    assert.equal((await listBrowserCopies(7))[0].path,old.path);
    const folder=root.entries.get('roxifile-browser-copies').entries.get('7');
    folder.entries.set(old.path,new File([bytes],old.path));
    assert.equal((await listBrowserCopies(7))[0].health,'modified');
    await assert.rejects(readBrowserCopy(7,1),/contents changed/);
});

test('standard server-checksum fingerprints survive migration, encrypted manifest recovery and exact reads',async context=>{
    const {db}=setup(context);
    const checksum=createHash('sha256').update('hello').digest('hex');
    await save('hello',{checksum});
    await localFilesystemStorage.select(7);
    const moved=await migrateOfflineCopies(7,'opfs',new AbortController().signal,()=>{});
    assert.equal(moved.copied,1);
    const code=await localFilesystemStorage.prepareRecoveryCode(7);
    await enableOfflineRecovery(7,code);
    assert.ok((await localFilesystemStorage.manifestRecords(7)).every(row=>row.fingerprint==='sha256:'+checksum));
    db.databases.delete('roxifile-browser-downloads');
    db.databases.delete('roxifile-local-filesystem');
    assert.deepEqual(await recoverOfflineCatalog(7,code),{restored:1,skipped:0});
    assert.equal(await(await readBrowserCopy(7,1)).text(),'hello');
    assert.equal((await listBrowserCopies(7))[0].checksum,checksum);
});

test('unlimited manual and pin-only downloads avoid cloning unrelated catalog rows while a configured budget still counts them',async context=>{
    const {db}=setup(context);
    await save('hello');
    db.counts.getAll=0;
    await save('world',{id:2});
    assert.equal(db.counts.getAll,0);
    await setOfflinePin(7,'file',1,true);
    db.counts.getAll=0;
    const result=await saveBrowserCopy(7,snapshot,new Response('hello'),new AbortController().signal,()=>{},'opfs',true);
    assert.equal(result.reused,true);
    assert.equal(db.counts.getAll,0);
    await setPinBudget(7,10);
    await assert.rejects(save('third',{id:3}),/budget reached/);
    assert.equal(db.counts.getAll,1);
});

test('local integrity scans load ownership once per bounded batch and still detect missing and modified bytes',async context=>{
    const {local,db}=setup(context);
    await localFilesystemStorage.select(7);
    setPreferredOfflineDriver(7,'local','ready');
    for(let id=1;id<=130;id++)await save('hello',{id});
    const copies=await listBrowserCopies(7);
    const managed=[...local.entries.values()].find(entry=>entry.entries);
    managed.entries.delete(copies.find(copy=>copy.id===1).path);
    const changed=copies.find(copy=>copy.id===2).path;
    managed.entries.set(changed,new File(['wrong'],changed));
    db.counts.connectionGet=0;
    const rows=await listBrowserCopies(7);
    assert.equal(rows.find(row=>row.id===1).health,'missing');
    assert.equal(rows.find(row=>row.id===2).health,'modified');
    assert.equal(rows.filter(row=>row.health==='ready').length,128);
    assert.ok(db.counts.connectionGet>0&&db.counts.connectionGet<15,JSON.stringify(db.counts));
});

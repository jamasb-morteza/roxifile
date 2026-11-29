import {
    browserAccount,
    browserLogoutEpoch,
} from './browserStorageAccount.ts';
import type { OfflineStorageDriver } from './offlineStorage.ts';
import { writeOfflineFile } from './offlineStorageStream.ts';
import { createRecoveryCode, parseRecoveryCode, recoveryManifestName, sealRecoveryManifest, openRecoveryManifest, offlineFingerprint, type RecoveryBinding } from './offlineRecoveryManifest.ts';

type PermissionOptions = { mode: 'readwrite' };
type LocalDirectoryHandle = FileSystemDirectoryHandle & {
    queryPermission(options: PermissionOptions): Promise<PermissionState>;
    requestPermission(options: PermissionOptions): Promise<PermissionState>;
};
type DirectoryPicker = (options: PermissionOptions) => Promise<LocalDirectoryHandle>;
type Connection = {
    account: number;
    root: LocalDirectoryHandle;
    directory: string;
    paths: string[];
    recovery?: RecoveryBinding;
};
type ConnectionStore = {
    get(account: number): Promise<Connection | undefined>;
    put(connection: Connection): Promise<void>;
};

export type LocalFilesystemStatus =
    | 'unsupported'
    | 'unconfigured'
    | 'permission-required'
    | 'permission-denied'
    | 'missing-directory'
    | 'ready';

const databaseName = 'roxifile-local-filesystem';
const permissionOptions = { mode: 'readwrite' } as const;
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const directoryPrefix = 'roxifile-offline-';

function picker(): DirectoryPicker | undefined {
    return (globalThis as typeof globalThis & {
        showDirectoryPicker?: DirectoryPicker;
    }).showDirectoryPicker;
}

function supported(): boolean {
    return !!(
        globalThis.isSecureContext &&
        typeof picker() === 'function' &&
        globalThis.indexedDB &&
        globalThis.navigator?.locks
    );
}

async function connectionTransaction<T>(
    mode: IDBTransactionMode,
    action: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(databaseName, 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('connections', { keyPath: 'account' });
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
    try {
        return await new Promise<T>((resolve, reject) => {
            const tx = db.transaction('connections', mode);
            const request = action(tx.objectStore('connections'));
            tx.oncomplete = () => resolve(request.result);
            tx.onabort = tx.onerror = () =>
                reject(tx.error ?? request.error ?? new Error('Local storage catalog failed.'));
        });
    } finally {
        db.close();
    }
}

const indexedConnections: ConnectionStore = {
    get: (account) => connectionTransaction('readonly', (store) => store.get(account)),
    async put(connection) {
        await connectionTransaction('readwrite', (store) => store.put(connection));
    },
};

function accountGuard(account: number): () => void {
    const epoch = browserLogoutEpoch(account);
    const check = () => {
        if (
            !Number.isSafeInteger(account) ||
            account <= 0 ||
            browserAccount() !== account ||
            browserLogoutEpoch(account) !== epoch
        ) {
            throw new Error('The active account changed. Reopen Offline storage.');
        }
    };
    check();
    return check;
}

function validPath(path: string): void {
    if (!uuid.test(path)) throw new Error('Invalid local offline copy identifier.');
}

function isMissing(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'NotFoundError';
}

function requireSupported(): void {
    if (!supported()) throw new Error('Local filesystem storage is unavailable. Use Browser Storage instead.');
}

async function lock<T>(account: number, action: () => Promise<T>): Promise<T> {
    return await navigator.locks.request(`roxifile-local-filesystem-${account}`, action);
}

async function permissionStatus(root: LocalDirectoryHandle): Promise<LocalFilesystemStatus> {
    const permission = await root.queryPermission(permissionOptions);
    return permission === 'granted'
        ? 'ready'
        : permission === 'prompt'
          ? 'permission-required'
          : 'permission-denied';
}

async function requireUnusedPath(
    folder: FileSystemDirectoryHandle,
    path: string,
): Promise<void> {
    try {
        await folder.getFileHandle(path);
        throw new Error('Local offline copy already exists.');
    } catch (error) {
        if (!isMissing(error)) throw error;
    }
}

async function removeManagedFile(
    folder: FileSystemDirectoryHandle,
    path: string,
    check: () => void,
): Promise<void> {
    try {
        // Refuse to remove a directory substituted for a registered file.
        await folder.getFileHandle(path);
        check();
        await folder.removeEntry(path);
    } catch (error) {
        if (!isMissing(error)) throw error;
    }
}

async function managedDirectory(connection: Connection): Promise<FileSystemDirectoryHandle> {
    if (
        !connection.directory.startsWith(directoryPrefix) ||
        !uuid.test(connection.directory.slice(directoryPrefix.length))
    ) throw new Error('Invalid local offline directory.');
    return connection.root.getDirectoryHandle(connection.directory);
}

// The injected store is used only by unit tests; the registered driver uses
// IndexedDB structured cloning for the actual FileSystemDirectoryHandle.
export function createLocalFilesystemStorage(store: ConnectionStore = indexedConnections) {
    async function getConnection(account: number): Promise<Connection> {
        const connection = await store.get(account);
        if (!connection || connection.account !== account)
            throw new Error('Select a local offline directory first.');
        return connection;
    }

    async function status(account: number): Promise<LocalFilesystemStatus> {
        const check = accountGuard(account);
        if (!supported()) return 'unsupported';
        const connection = await store.get(account);
        check();
        if (!connection) return 'unconfigured';
        const permission = await permissionStatus(connection.root);
        check();
        if (permission !== 'ready') return permission;
        try {
            await managedDirectory(connection);
            check();
            return 'ready';
        } catch (error) {
            if (isMissing(error)) return 'missing-directory';
            throw error;
        }
    }

    async function directoryName(account: number): Promise<string | null> {
        const check = accountGuard(account);
        if (!supported()) return null;
        const connection = await store.get(account);
        check();
        return connection?.root.name ?? null;
    }

    // Invoke directly in a click handler, before any asynchronous database work.
    async function select(account: number): Promise<LocalFilesystemStatus> {
        const check = accountGuard(account);
        requireSupported();
        const root = await picker()!.call(globalThis, permissionOptions);
        check();
        return lock(account, async () => {
            check();
            const existing = await store.get(account);
            check();
            if (existing) {
                const same = await existing.root.isSameEntry(root);
                check();
                if (same) return status(account);
                if (existing.paths.length > 0 || existing.recovery)
                    throw new Error('A local offline directory is already connected. Migrate its copies before changing directories.');
                // An empty binding may be replaced explicitly. Leave the former
                // directory untouched, including any unrelated external files.
            }
            const permission = await permissionStatus(root);
            check();
            if (permission !== 'ready') return permission;
            const directory = directoryPrefix + crypto.randomUUID();
            // Never adopt a pre-existing user directory, even on a name collision.
            try {
                await root.getDirectoryHandle(directory);
                throw new Error('Local offline directory already exists.');
            } catch (error) {
                if (!isMissing(error)) throw error;
            }
            check();
            await root.getDirectoryHandle(directory, { create: true });
            check();
            await store.put({ account, root, directory, paths: [] });
            check();
            return 'ready';
        });
    }

    // Load the persisted handle before rendering a reconnect button. The returned
    // callback calls requestPermission synchronously within the user gesture.
    async function prepareReconnect(account: number): Promise<() => Promise<LocalFilesystemStatus>> {
        const check = accountGuard(account);
        requireSupported();
        const connection = await getConnection(account);
        check();
        return async () => {
            check();
            requireSupported();
            const permission = await connection.root.requestPermission(permissionOptions);
            check();
            const current = await getConnection(account);
            check();
            if (current.directory !== connection.directory)
                throw new Error('The local offline directory changed. Reopen Offline storage.');
            if (permission !== 'granted')
                return permission === 'prompt' ? 'permission-required' : 'permission-denied';
            return status(account);
        };
    }

    async function useDirectory<T>(
        account: number,
        check: () => void,
        action: (connection: Connection, folder: FileSystemDirectoryHandle) => Promise<T>,
    ): Promise<T> {
        check();
        requireSupported();
        return lock(account, async () => {
            check();
            const connection = await getConnection(account);
            check();
            if (await permissionStatus(connection.root) !== 'ready')
                throw new DOMException('Reconnect the local offline directory.', 'NotAllowedError');
            const folder = await managedDirectory(connection);
            check();
            const result = await action(connection, folder);
            check();
            return result;
        });
    }

    const driver: OfflineStorageDriver = {
        id: 'local',
        available: supported,
        // External bytes are not subject to OPFS eviction; the catalog still is.
        async persist() { return (await navigator.storage?.persist?.().catch(() => false)) ?? false; },
        async open(account) {
            const check = accountGuard(account);
            const directory = await useDirectory(account, check, async (connection) => connection.directory);
            // Bind opened directories to the selected handle. Another tab may
            // replace an empty binding, but must never redirect an open writer.
            const useBoundDirectory = <T>(action: (connection: Connection, folder: FileSystemDirectoryHandle) => Promise<T>): Promise<T> =>
                useDirectory(account, check, async (connection, folder) => {
                    if (connection.directory !== directory)
                        throw new Error('The local offline directory changed. Reopen Offline storage.');
                    return action(connection, folder);
                });
            const read = (path: string) => useBoundDirectory(async (connection, folder) => {
                validPath(path);
                if (!connection.paths.includes(path))
                    throw new DOMException('Unknown offline copy.', 'NotFoundError');
                return (await folder.getFileHandle(path)).getFile();
            });
            const remove = (path: string) => useBoundDirectory(async (connection, folder) => {
                validPath(path);
                if (!connection.paths.includes(path)) return;
                await removeManagedFile(folder, path, check);
                check();
                await store.put({ ...connection, paths: connection.paths.filter((entry) => entry !== path) });
            });
            return {
                read,
                async validate(path, size) {
                    try {
                        return (await read(path)).size === size;
                    } catch {
                        return false;
                    }
                },
                async *list() {
                    const paths = await useBoundDirectory(async (connection, folder) => {
                        const owned = new Set(connection.paths);
                        const paths: string[] = [];
                        for await (const name of (folder as unknown as { keys(): AsyncIterable<string> }).keys()) {
                            check();
                            if (owned.has(name)) paths.push(name);
                        }
                        return paths;
                    });
                    for (const path of paths) {
                        check();
                        yield path;
                    }
                },
                write: (path, options) => useBoundDirectory(async (connection, folder) => {
                    validPath(path);
                    options.signal.throwIfAborted();
                    if (connection.paths.includes(path))
                        throw new Error('Local offline copy already exists.');
                    await requireUnusedPath(folder, path);
                    check();
                    options.signal.throwIfAborted();
                    // Reserve the opaque path before writing so interrupted writes
                    // can be cleaned up without touching unrelated directory entries.
                    const reserved = { ...connection, paths: [...connection.paths, path] };
                    await store.put(reserved);
                    let started = false;
                    try {
                        check();
                        options.signal.throwIfAborted();
                        // Recheck after the asynchronous catalog reservation.
                        await requireUnusedPath(folder, path);
                        check();
                        options.signal.throwIfAborted();
                        started = true;
                        await writeOfflineFile(folder, path, {
                            ...options,
                            progress(bytes) {
                                check();
                                options.progress(bytes);
                            },
                        });
                        check();
                    } catch (error) {
                        try {
                            if (started) await removeManagedFile(folder, path, () => {});
                            await store.put(connection);
                        } catch {
                            // Keep the reservation if cleanup failed (e.g. revoked permission).
                        }
                        throw error;
                    }
                }),
                remove,
            };
        },
        async clear(account) {
            const check = accountGuard(account);
            await useDirectory(account, check, async (connection, folder) => {
                // Never recursively delete an external directory or unregistered files.
                for (const path of connection.paths) {
                    check();
                    validPath(path);
                    await removeManagedFile(folder, path, check);
                }
                check();
                await store.put({ ...connection, paths: [] });
            });
        },
    };

    async function prepareRecoveryCode(account: number): Promise<string> {
        const check = accountGuard(account);
        return useDirectory(account, check, async connection => {
            if (connection.recovery) throw new Error('Offline recovery is already enabled.');
            return createRecoveryCode(connection.directory.slice(directoryPrefix.length));
        });
    }

    async function recoveryEnabled(account: number): Promise<boolean> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        return !!connection?.recovery;
    }

    async function readManifest(account: number, connection: Connection, folder: FileSystemDirectoryHandle, binding: RecoveryBinding): Promise<unknown[]> {
        const file = await (await folder.getFileHandle(recoveryManifestName(binding))).getFile();
        return openRecoveryManifest(account, connection.directory.slice(directoryPrefix.length), binding, file);
    }

    async function writeManifest(account: number, records: unknown[], code?: string): Promise<boolean> {
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) => {
            const directory = connection.directory.slice(directoryPrefix.length);
            const parsed = code ? parseRecoveryCode(code) : undefined;
            if (parsed && (parsed.directory !== directory || connection.recovery))
                throw new Error('Offline recovery binding changed. Generate a new code.');
            const binding = parsed ? {id: parsed.id, secret: parsed.secret} : connection.recovery;
            if (!binding) return false;
            const name = recoveryManifestName(binding);
            try {
                await folder.getFileHandle(name);
                // Never overwrite an unrelated or tampered file.
                if (parsed) throw new Error('Offline recovery manifest already exists.');
                await readManifest(account, connection, folder, binding);
            } catch (cause) {
                if (!isMissing(cause)) throw cause;
            }
            const blob = await sealRecoveryManifest(account, directory, binding, records);
            check();
            if (parsed) {
                try {
                    await folder.getFileHandle(name);
                    throw new Error('Offline recovery manifest already exists.');
                } catch (cause) {
                    if (!isMissing(cause)) throw cause;
                }
            }
            check();
            const handle = await folder.getFileHandle(name, {create: true});
            const writer = await handle.createWritable();
            try {
                check();
                await writer.write(blob);
                check();
                await writer.close();
            } catch (cause) {
                await writer.abort().catch(() => {});
                throw cause;
            }
            check();
            if (parsed) await store.put({...connection, recovery: binding});
            return true;
        });
    }

    async function manifestRecords(account: number): Promise<unknown[] | null> {
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) =>
            connection.recovery ? readManifest(account, connection, folder, connection.recovery) : null);
    }

    // The picker is invoked synchronously. No connection is adopted before the
    // authenticated manifest and its file records are verified by the catalog.
    async function prepareRecovery(account: number, code: string) {
        const check = accountGuard(account);
        requireSupported();
        const parsed = parseRecoveryCode(code);
        const root = await picker()!.call(globalThis, permissionOptions);
        check();
        const directory = directoryPrefix + parsed.directory;
        const binding = {id: parsed.id, secret: parsed.secret};
        if (await permissionStatus(root) !== 'ready') throw new DOMException('Reconnect the local offline directory.', 'NotAllowedError');
        const folder = await root.getDirectoryHandle(directory);
        const connection: Connection = {account, root, directory, paths: [], recovery: binding};
        const records = await readManifest(account, connection, folder, binding);
        check();
        return {
            records,
            async read(path: string): Promise<File> {
                check();
                validPath(path);
                const file = await (await folder.getFileHandle(path)).getFile();
                check();
                return file;
            },
            async adopt(entries: {path: string; size: number; fingerprint: string}[]): Promise<void> {
                check();
                const paths = entries.map(entry => entry.path);
                paths.forEach(validPath);
                await lock(account, async () => {
                    check();
                    const existing = await store.get(account);
                    check();
                    if (existing && (existing.paths.length || existing.recovery)) {
                        if (existing.directory !== directory || (existing.recovery &&
                            (existing.recovery.id !== binding.id || existing.recovery.secret !== binding.secret)))
                            throw new Error('Existing local storage must be emptied before recovery.');
                        const sameRoot = await existing.root.isSameEntry(root).catch(() => false);
                        // The managed directory may have moved to a different parent.
                        // Rebind only when every existing owned path was verified there.
                        if ((!sameRoot || !existing.recovery) && existing.paths.some(path => !paths.includes(path)))
                            throw new Error('Existing local storage must be emptied before recovery.');
                    }
                    if (await permissionStatus(root) !== 'ready') throw new DOMException('Reconnect the local offline directory.', 'NotAllowedError');
                    // Reauthenticate the selected folder before writing registry.
                    const latest = await readManifest(account, connection, folder, binding);
                    if (JSON.stringify(latest) !== JSON.stringify(records))
                        throw new Error('Offline recovery manifest changed. Retry recovery.');
                    for (const entry of entries) {
                        check();
                        if (!records.some(value => {
                            if (!value || typeof value !== 'object') return false;
                            const row = value as { account?: unknown; storage_driver?: unknown; path?: unknown; size?: unknown; fingerprint?: unknown };
                            return row.account === account && row.storage_driver === 'local' && row.path === entry.path &&
                                row.size === entry.size && row.fingerprint === entry.fingerprint;
                        })) throw new Error('Invalid offline recovery records.');
                        const file = await (await folder.getFileHandle(entry.path)).getFile();
                        if (file.size !== entry.size || await offlineFingerprint(file, check) !== entry.fingerprint)
                            throw new Error('Offline file changed during verification.');
                    }
                    check();
                    await store.put({...connection, paths: [...new Set([...(existing?.paths ?? []), ...paths])]});
                });
            },
        };
    }

    async function registeredPaths(account: number): Promise<string[]> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        return [...(connection?.paths ?? [])];
    }

    // Only inspect names of regular files within the managed subdirectory.
    // Do not adopt, rename or delete unregistered files.
    async function renameCandidates(account: number, limit = 128): Promise<File[]> {
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) => {
            const registered = new Set(connection.paths);
            const candidates: File[] = [];
            let inspected = 0;
            for await (const name of (folder as unknown as { keys(): AsyncIterable<string> }).keys()) {
                check();
                if (++inspected > 4096 || candidates.length >= limit) break;
                if (registered.has(name) || name.startsWith('roxifile-recovery-')) continue;
                try { candidates.push(await (await folder.getFileHandle(name)).getFile()); }
                catch (cause) {
                    if (!(cause instanceof DOMException && ['NotFoundError','TypeMismatchError'].includes(cause.name))) throw cause;
                }
            }
            return candidates;
        });
    }

    async function clearRecovery(account: number): Promise<void> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        if (!connection?.recovery) return;
        await useDirectory(account, check, async (current, folder) => {
            if (!current.recovery) return;
            try {
                await readManifest(account, current, folder, current.recovery);
                check();
                await removeManagedFile(folder, recoveryManifestName(current.recovery), check);
            } catch (cause) {
                if (!isMissing(cause)) throw cause;
            }
            check();
            const {recovery: _recovery, ...remaining} = current;
            await store.put(remaining);
        });
    }

    async function clearRegistered(account: number): Promise<boolean> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        if (!connection) return false;
        if (connection.paths.length) await driver.clear(account);
        if (connection.recovery) await clearRecovery(account);
        return true;
    }

    return { driver, status, directoryName, select, prepareReconnect, clearRegistered, prepareRecoveryCode, recoveryEnabled, writeManifest, manifestRecords, prepareRecovery, registeredPaths, renameCandidates };
}

export const localFilesystemStorage = createLocalFilesystemStorage();
export const localFilesystemStorageDriver = localFilesystemStorage.driver;

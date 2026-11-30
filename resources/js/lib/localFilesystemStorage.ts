import {
    browserAccount,
    browserLogoutEpoch,
    browserAccountScope,
    requireOfflineWrite,
} from './browserStorageAccount.ts';
import type { OfflineStorageDriver } from './offlineStorage.ts';
import {
    writeOfflineFile,
    requestOfflinePersistence,
    OfflineStagingCleanupError,
} from './offlineStorageStream.ts';
import {
    createRecoveryCode,
    parseRecoveryCode,
    recoveryManifestName,
    sealRecoveryManifest,
    openRecoveryManifest,
    fingerprintFor,
    recoveryManifestDigest,
    type RecoveryBinding,
} from './offlineRecoveryManifest.ts';

import {
    readRecoveryAnchor,
    commitRecoveryAnchor,
    verifyRecoveryAnchor,
    revokeRecoveryAnchor,
} from './offlineRecoveryTrust.ts';

type PermissionOptions = { mode: 'readwrite' };
type LocalDirectoryHandle = FileSystemDirectoryHandle & {
    queryPermission(options: PermissionOptions): Promise<PermissionState>;
    requestPermission(options: PermissionOptions): Promise<PermissionState>;
};
type DirectoryPicker = (
    options: PermissionOptions,
) => Promise<LocalDirectoryHandle>;
type Connection = {
    account: number;
    root: LocalDirectoryHandle;
    directory: string;
    paths: string[];
    recovery?: RecoveryBinding;
    retiredPaths?: string[];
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
const uuid =
    /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const directoryPrefix = 'roxifile-offline-';

function picker(): DirectoryPicker | undefined {
    return (
        globalThis as typeof globalThis & {
            showDirectoryPicker?: DirectoryPicker;
        }
    ).showDirectoryPicker;
}

function supported(): boolean {
    return !!(
        globalThis.isSecureContext &&
        typeof picker() === 'function' &&
        globalThis.indexedDB &&
        globalThis.navigator?.locks &&
        globalThis.crypto?.subtle &&
        (typeof globalThis.FileSystemFileHandle === 'undefined' ||
            typeof globalThis.FileSystemFileHandle.prototype.createWritable ===
                'function')
    );
}

async function connectionTransaction<T>(
    mode: IDBTransactionMode,
    action: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(databaseName, 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('connections', {
                keyPath: 'account',
            });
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
                reject(
                    tx.error ??
                        request.error ??
                        new Error('Local storage catalog failed.'),
                );
        });
    } finally {
        db.close();
    }
}

const indexedConnections: ConnectionStore = {
    get: (account) =>
        connectionTransaction('readonly', (store) => store.get(account)),
    async put(connection) {
        await connectionTransaction('readwrite', (store) =>
            store.put(connection),
        );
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
            throw new Error(
                'The active account changed. Reopen Offline storage.',
            );
        }
    };
    check();
    return check;
}

function validPath(path: string): void {
    if (!uuid.test(path))
        throw new Error('Invalid local offline copy identifier.');
}

function isMissing(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'NotFoundError';
}

function requireSupported(): void {
    if (!supported())
        throw new Error(
            'Local filesystem storage is unavailable. Use Browser Storage instead.',
        );
}

async function lock<T>(account: number, action: () => Promise<T>): Promise<T> {
    return await navigator.locks.request(
        `roxifile-local-filesystem-${account}`,
        action,
    );
}

async function permissionStatus(
    root: LocalDirectoryHandle,
): Promise<LocalFilesystemStatus> {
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

async function managedDirectory(
    connection: Connection,
): Promise<FileSystemDirectoryHandle> {
    if (
        !connection.directory.startsWith(directoryPrefix) ||
        !uuid.test(connection.directory.slice(directoryPrefix.length))
    )
        throw new Error('Invalid local offline directory.');
    return connection.root.getDirectoryHandle(connection.directory);
}

// The injected store is used only by unit tests; the registered driver uses
// IndexedDB structured cloning for the actual FileSystemDirectoryHandle.
export function createLocalFilesystemStorage(
    store: ConnectionStore = indexedConnections,
) {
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
        requireOfflineWrite(account);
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
                    throw new Error(
                        'A local offline directory is already connected. Migrate its copies before changing directories.',
                    );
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
    async function prepareReconnect(
        account: number,
    ): Promise<() => Promise<LocalFilesystemStatus>> {
        requireOfflineWrite(account);
        const check = accountGuard(account);
        requireSupported();
        const connection = await getConnection(account);
        check();
        return async () => {
            check();
            requireSupported();
            const permission =
                await connection.root.requestPermission(permissionOptions);
            check();
            const current = await getConnection(account);
            check();
            if (current.directory !== connection.directory)
                throw new Error(
                    'The local offline directory changed. Reopen Offline storage.',
                );
            if (permission !== 'granted')
                return permission === 'prompt'
                    ? 'permission-required'
                    : 'permission-denied';
            return status(account);
        };
    }

    async function useDirectory<T>(
        account: number,
        check: () => void,
        action: (
            connection: Connection,
            folder: FileSystemDirectoryHandle,
        ) => Promise<T>,
    ): Promise<T> {
        check();
        requireSupported();
        return lock(account, async () => {
            check();
            const connection = await getConnection(account);
            check();
            if ((await permissionStatus(connection.root)) !== 'ready')
                throw new DOMException(
                    'Reconnect the local offline directory.',
                    'NotAllowedError',
                );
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
        async persist() {
            return requestOfflinePersistence();
        },
        async open(account) {
            const check = accountGuard(account);
            const binding = await useDirectory(
                account,
                check,
                async (connection) => ({
                    directory: connection.directory,
                    root: connection.root,
                }),
            );
            // Bind opened directories to the selected handle. Another tab may
            // replace an empty binding, but must never redirect an open writer.
            const useBoundDirectory = <T>(
                action: (
                    connection: Connection,
                    folder: FileSystemDirectoryHandle,
                ) => Promise<T>,
            ): Promise<T> =>
                useDirectory(account, check, async (connection, folder) => {
                    if (
                        connection.directory !== binding.directory ||
                        !(await connection.root.isSameEntry(binding.root))
                    )
                        throw new Error(
                            'The local offline directory changed. Reopen Offline storage.',
                        );
                    check();
                    return action(connection, folder);
                });
            const read = (path: string) =>
                useBoundDirectory(async (connection, folder) => {
                    validPath(path);
                    if (!connection.paths.includes(path))
                        throw new DOMException(
                            'Unknown offline copy.',
                            'NotFoundError',
                        );
                    return (await folder.getFileHandle(path)).getFile();
                });
            const remove = (path: string) =>
                useBoundDirectory(async (connection, folder) => {
                    validPath(path);
                    if (!connection.paths.includes(path)) return;
                    await removeManagedFile(folder, path, check);
                    check();
                    await store.put({
                        ...connection,
                        paths: connection.paths.filter(
                            (entry) => entry !== path,
                        ),
                        ...(connection.recovery
                            ? {
                                  retiredPaths: [
                                      ...new Set([
                                          ...(connection.retiredPaths ?? []),
                                          path,
                                      ]),
                                  ],
                              }
                            : {}),
                    });
                });
            return {
                read,
                async readBatch(paths) {
                    if (paths.length > 64)
                        throw new Error('Offline read batch is too large.');
                    return useBoundDirectory(async (connection, folder) => {
                        const owned = new Set(connection.paths);
                        const results = new Map<
                            string,
                            { file: File } | { error: unknown }
                        >();
                        for (const path of paths) {
                            check();
                            try {
                                validPath(path);
                                if (!owned.has(path))
                                    throw new DOMException(
                                        'Unknown offline copy.',
                                        'NotFoundError',
                                    );
                                const file = await (
                                    await folder.getFileHandle(path)
                                ).getFile();
                                check();
                                results.set(path, { file });
                            } catch (error) {
                                check();
                                results.set(path, { error });
                            }
                        }
                        return results;
                    });
                },
                async validate(path, size) {
                    try {
                        return (await read(path)).size === size;
                    } catch {
                        return false;
                    }
                },
                async *list() {
                    const paths = await useBoundDirectory(
                        async (connection, folder) => {
                            const owned = new Set(connection.paths);
                            const paths: string[] = [];
                            for await (const name of (
                                folder as unknown as {
                                    keys(): AsyncIterable<string>;
                                }
                            ).keys()) {
                                check();
                                if (owned.has(name)) paths.push(name);
                            }
                            return paths;
                        },
                    );
                    for (const path of paths) {
                        check();
                        yield path;
                    }
                },
                write: (path, options) =>
                    useBoundDirectory(async (connection, folder) => {
                        validPath(path);
                        options.signal.throwIfAborted();
                        if (connection.paths.includes(path))
                            throw new Error(
                                'Local offline copy already exists.',
                            );
                        await requireUnusedPath(folder, path);
                        check();
                        options.signal.throwIfAborted();
                        // Reserve the opaque path before writing so interrupted writes
                        // can be cleaned up without touching unrelated directory entries.
                        const reserved = {
                            ...connection,
                            paths: [...connection.paths, path],
                        };
                        await store.put(reserved);
                        let written = false;
                        try {
                            check();
                            options.signal.throwIfAborted();
                            // Recheck after the asynchronous catalog reservation.
                            await requireUnusedPath(folder, path);
                            check();
                            options.signal.throwIfAborted();
                            await writeOfflineFile(folder, path, {
                                ...options,
                                progress(bytes) {
                                    check();
                                    options.progress(bytes);
                                },
                            });
                            written = true;
                            check();
                        } catch (error) {
                            try {
                                if (error instanceof OfflineStagingCleanupError)
                                    throw error;
                                if (written)
                                    await removeManagedFile(
                                        folder,
                                        path,
                                        () => {},
                                    );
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
        requireOfflineWrite(account);
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection) => {
            if (connection.recovery)
                throw new Error('Offline recovery is already enabled.');
            return createRecoveryCode(
                connection.directory.slice(directoryPrefix.length),
            );
        });
    }

    async function recoveryEnabled(account: number): Promise<boolean> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        return !!connection?.recovery;
    }

    async function readManifestFile(
        folder: FileSystemDirectoryHandle,
        binding: RecoveryBinding,
    ): Promise<File> {
        return (
            await folder.getFileHandle(recoveryManifestName(binding))
        ).getFile();
    }

    async function readManifest(
        account: number,
        connection: Connection,
        folder: FileSystemDirectoryHandle,
        binding: RecoveryBinding,
    ): Promise<unknown[]> {
        const file = await readManifestFile(folder, binding);
        const digest = await recoveryManifestDigest(file);
        // A local digest is independent of the external file. A pending
        // publication allows only the exact old or new authorized bytes.
        if (
            binding.trustedDigest &&
            digest !== binding.trustedDigest &&
            digest !== binding.pending?.digest
        )
            throw new Error('Offline recovery manifest is stale or revoked.');
        const reader =
            binding.pending?.digest === digest && browserAccountScope(account)
                ? { ...binding, scope: browserAccountScope(account)! }
                : binding;
        return openRecoveryManifest(
            account,
            connection.directory.slice(directoryPrefix.length),
            reader,
            file,
        );
    }

    async function writeManifest(
        account: number,
        records: unknown[],
        code?: string,
    ): Promise<boolean> {
        requireOfflineWrite(account);
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) => {
            const directory = connection.directory.slice(
                directoryPrefix.length,
            );
            const parsed = code ? parseRecoveryCode(code) : undefined;
            if (
                parsed &&
                (parsed.directory !== directory || connection.recovery)
            )
                throw new Error(
                    'Offline recovery binding changed. Generate a new code.',
                );
            let binding = parsed
                ? ({ id: parsed.id, secret: parsed.secret } as RecoveryBinding)
                : connection.recovery;
            if (!binding) return false;
            const scope = browserAccountScope(account);
            if (binding.scope && binding.scope !== scope)
                throw new Error('Offline recovery scope changed.');
            const name = recoveryManifestName(binding);
            let previousFile: File | undefined;
            let previousDigest: string | null = null;
            try {
                previousFile = await readManifestFile(folder, binding);
                if (parsed)
                    throw new Error(
                        'Offline recovery manifest already exists.',
                    );
                previousDigest = await recoveryManifestDigest(previousFile);
                // On first scoped upgrade of a legacy binding, authenticate
                // the existing v1 file before publishing the new v2 envelope.
                const reader =
                    binding.pending && previousDigest === binding.pending.digest
                        ? { ...binding, scope: scope ?? binding.scope }
                        : binding;
                await readManifest(account, connection, folder, reader);
            } catch (cause) {
                if (!isMissing(cause)) throw cause;
                if (binding.trustedDigest)
                    throw new Error('Offline recovery manifest is missing.');
            }
            check();
            if (scope) {
                const scoped = { ...binding, scope };
                let remote = await readRecoveryAnchor(account, scoped);
                check();
                if (remote.revoked)
                    throw new Error(
                        'Offline recovery manifest is stale or revoked.',
                    );
                if (
                    binding.pending &&
                    previousDigest === binding.pending.digest
                ) {
                    // Retry the exact publication after a lost response/crash.
                    await commitRecoveryAnchor(
                        account,
                        scoped,
                        binding.pending.previous,
                        binding.pending.digest,
                    );
                    remote = { digest: binding.pending.digest, revoked: false };
                    binding = {
                        ...scoped,
                        trustedDigest: remote.digest!,
                        pending: undefined,
                    };
                    check();
                    await store.put({ ...connection, recovery: binding });
                }
                if (remote.digest !== null && remote.digest !== previousDigest)
                    throw new Error(
                        'Offline recovery manifest is stale or revoked.',
                    );
                if (
                    binding.scope &&
                    binding.trustedDigest &&
                    remote.digest !== binding.trustedDigest
                )
                    throw new Error(
                        'Offline recovery manifest is stale or revoked.',
                    );
                if (
                    remote.digest === null &&
                    binding.scope &&
                    binding.trustedDigest
                )
                    throw new Error(
                        'Offline recovery manifest is not registered.',
                    );
                const blob = await sealRecoveryManifest(
                    account,
                    directory,
                    scoped,
                    records,
                );
                const digest = await recoveryManifestDigest(blob);
                // Persist intent before the filesystem commit. Never accept a
                // digest obtained from an untrusted file as a new server anchor.
                const pending: RecoveryBinding = {
                    ...binding,
                    pending: { previous: remote.digest, digest },
                };
                check();
                await store.put({ ...connection, recovery: pending });
                await publishManifest(folder, name, blob, check, !previousFile);
                check();
                await commitRecoveryAnchor(
                    account,
                    scoped,
                    remote.digest,
                    digest,
                );
                check();
                await store.put({
                    ...connection,
                    recovery: {
                        id: binding.id,
                        secret: binding.secret,
                        scope,
                        trustedDigest: digest,
                    },
                    retiredPaths: [],
                });
                return true;
            }
            // Legacy/test mode: local anchor prevents rollback while browser
            // data remains. Production authenticated sessions use scoped v2.
            const blob = await sealRecoveryManifest(
                account,
                directory,
                binding,
                records,
            );
            const digest = await recoveryManifestDigest(blob);
            check();
            await publishManifest(folder, name, blob, check, !previousFile);
            check();
            await store.put({
                ...connection,
                recovery: { ...binding, trustedDigest: digest },
                retiredPaths: [],
            });
            return true;
        });
    }

    async function publishManifest(
        folder: FileSystemDirectoryHandle,
        name: string,
        blob: Blob,
        check: () => void,
        unused: boolean,
    ): Promise<void> {
        if (unused) await requireUnusedPath(folder, name);
        check();
        const handle = await folder.getFileHandle(name, { create: true });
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
    }

    async function recoveryNeedsAnchor(account: number): Promise<boolean> {
        const check = accountGuard(account);
        const binding = (await store.get(account))?.recovery;
        check();
        return !!(
            browserAccountScope(account) &&
            binding &&
            (!binding.scope || binding.pending || !binding.trustedDigest)
        );
    }

    async function verifyManifestAnchor(account: number): Promise<void> {
        const check = accountGuard(account);
        await useDirectory(account, check, async (connection, folder) => {
            const binding = connection.recovery;
            if (!binding || !browserAccountScope(account)) return;
            if (!binding.scope || binding.pending)
                throw new Error(
                    'Sign in online to verify the recovery manifest.',
                );
            const file = await readManifestFile(folder, binding);
            const digest = await recoveryManifestDigest(file);
            await verifyRecoveryAnchor(account, binding, digest);
            check();
        });
    }
    async function manifestRecords(account: number): Promise<unknown[] | null> {
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) =>
            connection.recovery
                ? readManifest(account, connection, folder, connection.recovery)
                : null,
        );
    }

    // The picker is invoked synchronously. No connection is adopted before the
    // authenticated manifest and its file records are verified by the catalog.
    async function prepareRecovery(account: number, code: string) {
        requireOfflineWrite(account);
        const check = accountGuard(account);
        requireSupported();
        const parsed = parseRecoveryCode(code);
        const root = await picker()!.call(globalThis, permissionOptions);
        check();
        const directory = directoryPrefix + parsed.directory;
        const scope = browserAccountScope(account);
        const binding: RecoveryBinding = {
            id: parsed.id,
            secret: parsed.secret,
            ...(scope ? { scope } : {}),
        };
        if ((await permissionStatus(root)) !== 'ready')
            throw new DOMException(
                'Reconnect the local offline directory.',
                'NotAllowedError',
            );
        const folder = await root.getDirectoryHandle(directory);
        const connection: Connection = {
            account,
            root,
            directory,
            paths: [],
            recovery: binding,
        };
        const initialFile = await readManifestFile(folder, binding);
        const digest = await recoveryManifestDigest(initialFile);
        if (scope) await verifyRecoveryAnchor(account, binding, digest);
        binding.trustedDigest = digest;
        const records = await readManifest(
            account,
            connection,
            folder,
            binding,
        );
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
            async adopt(
                entries: { path: string; size: number; fingerprint: string }[],
            ): Promise<void> {
                check();
                const paths = entries.map((entry) => entry.path);
                paths.forEach(validPath);
                await lock(account, async () => {
                    check();
                    const existing = await store.get(account);
                    check();
                    if (
                        existing &&
                        (existing.paths.length || existing.recovery)
                    ) {
                        if (
                            existing.directory !== directory ||
                            (existing.recovery &&
                                (existing.recovery.id !== binding.id ||
                                    existing.recovery.secret !==
                                        binding.secret))
                        )
                            throw new Error(
                                'Existing local storage must be emptied before recovery.',
                            );
                        const sameRoot = await existing.root
                            .isSameEntry(root)
                            .catch(() => false);
                        // The managed directory may have moved to a different parent.
                        // Rebind only when every existing owned path was verified there.
                        if (
                            (!sameRoot || !existing.recovery) &&
                            existing.paths.some((path) => !paths.includes(path))
                        )
                            throw new Error(
                                'Existing local storage must be emptied before recovery.',
                            );
                    }
                    if ((await permissionStatus(root)) !== 'ready')
                        throw new DOMException(
                            'Reconnect the local offline directory.',
                            'NotAllowedError',
                        );
                    // Reauthenticate the selected folder before writing registry.
                    const latest = await readManifest(
                        account,
                        connection,
                        folder,
                        binding,
                    );
                    if (scope)
                        await verifyRecoveryAnchor(account, binding, digest);
                    if (JSON.stringify(latest) !== JSON.stringify(records))
                        throw new Error(
                            'Offline recovery manifest changed. Retry recovery.',
                        );
                    const byPath = new Map(
                        records
                            .filter(
                                (value) => value && typeof value === 'object',
                            )
                            .map((value) => {
                                const row = value as {
                                    account?: unknown;
                                    storage_driver?: unknown;
                                    path?: unknown;
                                    size?: unknown;
                                    fingerprint?: unknown;
                                };
                                return [row.path, row] as const;
                            }),
                    );
                    for (const entry of entries) {
                        check();
                        const row = byPath.get(entry.path);
                        if (
                            !row ||
                            row.account !== account ||
                            row.storage_driver !== 'local' ||
                            row.size !== entry.size ||
                            row.fingerprint !== entry.fingerprint
                        )
                            throw new Error(
                                'Invalid offline recovery records.',
                            );
                        const file = await (
                            await folder.getFileHandle(entry.path)
                        ).getFile();
                        if (
                            file.size !== entry.size ||
                            (await fingerprintFor(
                                file,
                                entry.fingerprint,
                                check,
                            )) !== entry.fingerprint
                        )
                            throw new Error(
                                'Offline file changed during verification.',
                            );
                    }
                    check();
                    await store.put({
                        ...connection,
                        paths: [
                            ...new Set([...(existing?.paths ?? []), ...paths]),
                        ],
                        retiredPaths: existing?.retiredPaths ?? [],
                    });
                });
            },
        };
    }

    async function retiredPaths(account: number): Promise<string[]> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        return [...(connection?.retiredPaths ?? [])];
    }

    async function registeredPaths(account: number): Promise<string[]> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        return [...(connection?.paths ?? [])];
    }

    // Only inspect names of regular files within the managed subdirectory.
    // Do not adopt, rename or delete unregistered files.
    async function renameCandidates(
        account: number,
        limit = 128,
    ): Promise<File[]> {
        const check = accountGuard(account);
        return useDirectory(account, check, async (connection, folder) => {
            const registered = new Set(connection.paths);
            const candidates: File[] = [];
            let inspected = 0;
            for await (const name of (
                folder as unknown as { keys(): AsyncIterable<string> }
            ).keys()) {
                check();
                if (++inspected > 4096 || candidates.length >= limit) break;
                if (
                    registered.has(name) ||
                    name.startsWith('roxifile-recovery-')
                )
                    continue;
                try {
                    candidates.push(
                        await (await folder.getFileHandle(name)).getFile(),
                    );
                } catch (cause) {
                    if (
                        !(
                            cause instanceof DOMException &&
                            ['NotFoundError', 'TypeMismatchError'].includes(
                                cause.name,
                            )
                        )
                    )
                        throw cause;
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
                const scope = browserAccountScope(account);
                if (
                    scope &&
                    (current.recovery.scope || current.recovery.pending)
                )
                    await revokeRecoveryAnchor(
                        account,
                        { ...current.recovery, scope },
                        current.recovery.pending?.digest ??
                            current.recovery.trustedDigest,
                    );
                check();
                await removeManagedFile(
                    folder,
                    recoveryManifestName(current.recovery),
                    check,
                );
            } catch (cause) {
                if (!isMissing(cause)) throw cause;
                const scope = browserAccountScope(account);
                if (
                    scope &&
                    (current.recovery.scope || current.recovery.pending)
                )
                    await revokeRecoveryAnchor(
                        account,
                        { ...current.recovery, scope },
                        current.recovery.pending?.digest ??
                            current.recovery.trustedDigest,
                    );
            }
            check();
            const {
                recovery: _recovery,
                retiredPaths: _retired,
                ...remaining
            } = current;
            await store.put(remaining);
        });
    }

    async function clearRegistered(account: number): Promise<boolean> {
        const check = accountGuard(account);
        const connection = await store.get(account);
        check();
        if (!connection) return false;
        if (connection.recovery) await clearRecovery(account);
        if (connection.paths.length) await driver.clear(account);
        return true;
    }

    return {
        driver,
        status,
        directoryName,
        select,
        prepareReconnect,
        clearRegistered,
        prepareRecoveryCode,
        recoveryEnabled,
        writeManifest,
        recoveryNeedsAnchor,
        verifyManifestAnchor,
        manifestRecords,
        prepareRecovery,
        registeredPaths,
        retiredPaths,
        renameCandidates,
    };
}

export const localFilesystemStorage = createLocalFilesystemStorage();
export const localFilesystemStorageDriver = localFilesystemStorage.driver;

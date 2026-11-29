import {
    browserAccount,
    browserLogoutEpoch,
    browserStorageAccountKey,
} from './browserStorageAccount.ts';
export { browserAccount, browserLogoutEpoch } from './browserStorageAccount.ts';

import type { MetadataEnvelope, VaultEnvelope } from './contentsEncryption';
import {
    defaultOfflineStorageDriver,
    offlineStorageDriver,
} from './offlineStorage.ts';
import type { OfflineStorageDriverId } from './offlineStorage.ts';
import { preferredOfflineDriver } from './offlineStorageSettings.ts';
import { localFilesystemStorage } from './localFilesystemStorage.ts';
import { equalOfflineBytes } from './offlineCopyVerification.ts';

export type BrowserSnapshot = {
    id: number;
    media_source?: 'telegram-chat';
    name: string;
    storage_name: string;
    mime_type: string;
    size: number;
    directory_path: string;
    description: string | null;
    tags: { id: number; name: string }[];
    connection_id: number | null;
    encryption_mode: 'none' | 'contents' | 'contents_and_metadata';
    encryption_header: string | null;
    metadata_protected: boolean;
    protected_metadata: MetadataEnvelope | null;
    vault_envelope: VaultEnvelope | null;
};
export type BrowserCopy = BrowserSnapshot & {
    account: number;
    storage_driver?: OfflineStorageDriverId;
    path: string;
    saved_at: string;
    original_missing: boolean;
    available?: boolean;
};
// Transient online media snapshots also use BrowserCopy, but persisted rows
// always have a driver after the catalog upgrade.
type StoredBrowserCopy = BrowserCopy & {
    storage_driver: OfflineStorageDriverId;
};

const accountKey = browserStorageAccountKey;
const changed = 'roxifile-browser-copies';
const active = new Set<AbortController>();
export const offlineShell = '/build/resources/offline.html';

function safeKeyWrap(
    value: unknown,
): { iv: string; ciphertext: string } | null {
    if (
        !value ||
        typeof value !== 'object' ||
        typeof (value as { iv?: unknown }).iv !== 'string' ||
        typeof (value as { ciphertext?: unknown }).ciphertext !== 'string'
    ) {
        return null;
    }
    const wrap = value as { iv: string; ciphertext: string };
    if (wrap.iv.length > 64 || wrap.ciphertext.length > 256) return null;
    return { iv: wrap.iv, ciphertext: wrap.ciphertext };
}

function safeVaultEnvelope(value: unknown): VaultEnvelope | null {
    if (!value || typeof value !== 'object') return null;
    const envelope = value as Partial<VaultEnvelope>;
    const password = safeKeyWrap(envelope.password);
    const recovery = safeKeyWrap(envelope.recovery);
    if (
        envelope.version !== 1 ||
        envelope.iterations !== 600000 ||
        typeof envelope.salt !== 'string' ||
        envelope.salt.length > 64 ||
        !password ||
        !recovery
    ) {
        return null;
    }
    return {
        version: 1,
        salt: envelope.salt,
        iterations: 600000,
        password,
        recovery,
    };
}

function safeMetadataEnvelope(value: unknown): MetadataEnvelope | null {
    if (!value || typeof value !== 'object') return null;
    const envelope = value as Partial<MetadataEnvelope>;
    if (
        envelope.version !== 1 ||
        typeof envelope.salt !== 'string' ||
        envelope.salt.length > 64 ||
        typeof envelope.iv !== 'string' ||
        envelope.iv.length > 64 ||
        typeof envelope.ciphertext !== 'string' ||
        envelope.ciphertext.length > 100000
    ) {
        return null;
    }
    return {
        version: 1,
        salt: envelope.salt,
        iv: envelope.iv,
        ciphertext: envelope.ciphertext,
    };
}

export function sanitizeBrowserSnapshot(
    value: BrowserSnapshot,
): BrowserSnapshot {
    const snapshot = {
        ...value,
        storage_name: value.storage_name ?? value.name,
        connection_id: value.connection_id ?? null,
        encryption_mode: value.encryption_mode ?? 'none',
        encryption_header: value.encryption_header ?? null,
        metadata_protected: value.metadata_protected ?? false,
        protected_metadata: value.protected_metadata ?? null,
        vault_envelope: value.vault_envelope ?? null,
    };
    const encrypted = snapshot.encryption_header !== null;
    const mode = snapshot.encryption_mode;
    if (
        !Number.isSafeInteger(snapshot.id) ||
        snapshot.id === 0 ||
        (snapshot.id < 0 && snapshot.media_source !== 'telegram-chat') ||
        (snapshot.media_source !== undefined && (snapshot.media_source !== 'telegram-chat' || snapshot.id > 0 || encrypted || mode !== 'none' || snapshot.connection_id !== null || typeof snapshot.mime_type !== 'string' || !snapshot.mime_type.startsWith('audio/'))) ||
        typeof snapshot.name !== 'string' ||
        snapshot.name.length > 255 ||
        typeof snapshot.storage_name !== 'string' ||
        snapshot.storage_name.length > 255 ||
        typeof snapshot.mime_type !== 'string' ||
        snapshot.mime_type.length > 255 ||
        (snapshot.encryption_header !== null &&
            (typeof snapshot.encryption_header !== 'string' ||
                snapshot.encryption_header.length > 256)) ||
        !Number.isSafeInteger(snapshot.size) ||
        snapshot.size < 0 ||
        typeof snapshot.directory_path !== 'string' ||
        snapshot.directory_path.length > 4096 ||
        (snapshot.description !== null &&
            typeof snapshot.description !== 'string') ||
        !Array.isArray(snapshot.tags) ||
        !['none', 'contents', 'contents_and_metadata'].includes(mode ?? '') ||
        (snapshot.connection_id !== null &&
            (!Number.isSafeInteger(snapshot.connection_id) ||
                snapshot.connection_id < 1)) ||
        typeof snapshot.metadata_protected !== 'boolean'
    ) {
        throw new Error('Invalid browser copy details.');
    }

    const vaultEnvelope = snapshot.vault_envelope
        ? safeVaultEnvelope(snapshot.vault_envelope)
        : null;
    const protectedMetadata = snapshot.protected_metadata
        ? safeMetadataEnvelope(snapshot.protected_metadata)
        : null;
    if (
        encrypted &&
        (mode === 'none' ||
            !snapshot.connection_id ||
            !vaultEnvelope ||
            (snapshot.metadata_protected && !protectedMetadata))
    ) {
        throw new Error('Encrypted file details are incomplete.');
    }
    if (!encrypted && (mode !== 'none' || snapshot.metadata_protected)) {
        throw new Error('File encryption details do not match the file.');
    }
    if (
        snapshot.metadata_protected !== (mode === 'contents_and_metadata') ||
        (protectedMetadata !== null && !snapshot.metadata_protected) ||
        (!encrypted && snapshot.vault_envelope)
    ) {
        throw new Error('File encryption details do not match the file.');
    }
    const protectedScope = snapshot.metadata_protected === true;
    const tags = snapshot.tags.map((tag) => {
        if (
            !tag ||
            !Number.isSafeInteger(tag.id) ||
            typeof tag.name !== 'string' ||
            tag.name.length > 255
        ) {
            throw new Error('Invalid browser copy details.');
        }
        return { id: tag.id, name: tag.name };
    });

    return {
        id: snapshot.id,
        ...(snapshot.media_source === 'telegram-chat' ? { media_source: snapshot.media_source } : {}),
        name: protectedScope ? 'Protected file' : snapshot.name,
        storage_name: snapshot.storage_name,
        mime_type: protectedScope
            ? 'application/octet-stream'
            : snapshot.mime_type,
        size: snapshot.size,
        directory_path: snapshot.directory_path,
        description: protectedScope ? null : snapshot.description,
        tags: protectedScope ? [] : tags,
        connection_id: snapshot.connection_id,
        encryption_mode: mode as BrowserSnapshot['encryption_mode'],
        encryption_header: snapshot.encryption_header,
        metadata_protected: protectedScope,
        protected_metadata: protectedMetadata,
        vault_envelope: vaultEnvelope,
    };
}

export function setBrowserAccount(account: number): void {
    if (browserAccount() !== account) {
        for (const controller of active) controller.abort();
        localStorage.setItem(accountKey, String(account));
        window.dispatchEvent(new Event(changed));
    }
}
export function retainsBrowserCopies(account: number): boolean {
    try {
        return (
            localStorage.getItem(`roxifile.browser-retain.${account}`) === 'yes'
        );
    } catch {
        return false;
    }
}
export function retainBrowserCopies(account: number, retain: boolean): void {
    localStorage.setItem(
        `roxifile.browser-retain.${account}`,
        retain ? 'yes' : 'no',
    );
}
const logoutKey = (account: number) => `roxifile.browser-logout-pending.${account}`;
function requireAccount(account: number): void {
    if (browserAccount() !== account || localStorage.getItem(logoutKey(account)))
        throw new Error(
            'The active account changed. Reopen Browser downloads.',
        );
}
export type MediaTag = { id: number; name: string; color?: string | null; icon?: string | null; aliases?: string[] };

export type MediaSmartRules = {
    tag_id?: number | null;
    tag?: string | null;
    minimum_rating?: number | null;
    favorite_only?: boolean;
    metadata?: string | null;
    minimum_plays?: number | null;
};

export type MediaPlaylist = {
    tags?: MediaTag[];
    media_source_id?: number | null;
    chat_track_ids?: number[];
    track_count?: number;
    id: number;
    name: string;
    file_ids: number[];
    folder_id?: number | null;
    cover_file_id?: number | null;
    smart_rules?: MediaSmartRules | null;
};

export function cacheMediaPlaylists(
    account: number,
    playlists: MediaPlaylist[],
): void {
    if (browserAccount() !== account) return;
    localStorage.setItem(
        `roxifile.media-playlists.${account}`,
        JSON.stringify({
            epoch: browserLogoutEpoch(account),
            playlists,
        }),
    );
}

export function cachedMediaPlaylists(account: number): MediaPlaylist[] {
    if (browserAccount() !== account) return [];
    try {
        const saved = JSON.parse(
            localStorage.getItem(`roxifile.media-playlists.${account}`) ??
                'null',
        );
        if (
            !saved ||
            (!retainsBrowserCopies(account) &&
                saved.epoch !== browserLogoutEpoch(account))
        )
            return [];
        return Array.isArray(saved.playlists) ? saved.playlists : [];
    } catch {
        return [];
    }
}

export function browserCatalogAvailable(): boolean {
    return !!(globalThis.indexedDB && globalThis.navigator?.locks);
}

// Retain the OPFS-specific capability for the storage settings card.
export function browserStorageAvailable(): boolean {
    return browserCatalogAvailable() && defaultOfflineStorageDriver.available();
}

export async function selectedDownloadDriver(account: number): Promise<OfflineStorageDriverId> {
    requireAccount(account);
    const id = preferredOfflineDriver(account);
    if (!browserCatalogAvailable() || !offlineStorageDriver(id).available()) {
        if (id === 'local') throw new Error('Local offline storage is unavailable. Reconnect or choose Browser Storage in settings.');
        throw new Error('This browser does not support offline file storage. Use a regular download.');
    }
    if (id === 'local' && await localFilesystemStorage.status(account).catch(() => null) !== 'ready')
        throw new Error('Local offline storage is unavailable. Reconnect or choose Browser Storage in settings.');
    requireAccount(account);
    return id;
}

function database(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('roxifile-browser-downloads', 3);
        request.onupgradeneeded = (event) => {
            const copies = request.result.createObjectStore('driverCopies', {
                keyPath: ['account', 'id', 'storage_driver'],
            });
            if (event.oldVersion > 0) {
                const cursor = request.transaction!.objectStore('copies').openCursor();
                cursor.onsuccess = () => {
                    const row = cursor.result;
                    if (!row) {
                        request.result.deleteObjectStore('copies');
                        return;
                    }
                    copies.add({ ...row.value, storage_driver: row.value.storage_driver ?? 'opfs' });
                    row.continue();
                };
            }
        };
        let blocked = false;
        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => db.close();
            if (blocked) db.close();
            else resolve(db);
        };
        request.onerror = () => reject(request.error);
        request.onblocked = () => {
            blocked = true;
            reject(new Error('Close other RoxiFile tabs and retry the offline catalog upgrade.'));
        };
    });
}
async function catalog<T>(
    mode: IDBTransactionMode,
    action: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await database();
    try {
        return await new Promise<T>((resolve, reject) => {
            const transaction = db.transaction('driverCopies', mode);
            const request = action(transaction.objectStore('driverCopies'));
            transaction.oncomplete = () => resolve(request.result);
            transaction.onabort = transaction.onerror = () =>
                reject(
                    transaction.error ??
                        request.error ??
                        new Error('Browser catalog could not be committed.'),
                );
        });
    } finally {
        db.close();
    }
}
function announce(): void {
    window.dispatchEvent(new Event(changed));
}
export function onBrowserCopiesChanged(callback: () => void): () => void {
    window.addEventListener(changed, callback);
    window.addEventListener('storage', callback);
    return () => {
        window.removeEventListener(changed, callback);
        window.removeEventListener('storage', callback);
    };
}
async function accountRows(account: number): Promise<StoredBrowserCopy[]> {
    return (await catalog('readonly', (store) => store.getAll(
        IDBKeyRange.bound([account], [account, []], false, true),
    ))) as StoredBrowserCopy[];
}

function copyKey(copy: StoredBrowserCopy): [number, number, OfflineStorageDriverId] {
    return [copy.account, copy.id, copy.storage_driver];
}

export async function listBrowserCopies(
    account: number,
): Promise<BrowserCopy[]> {
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    const rows = await accountRows(account);
    requireAccount(account);
    const directories = new Map<
        OfflineStorageDriverId,
        ReturnType<typeof defaultOfflineStorageDriver.open>
    >();
    const copies = await Promise.all(
        rows
            .filter((row) => row.account === account)
            .map(async (row) => {
                try {
                    let directory = directories.get(row.storage_driver);
                    if (!directory) {
                        directory = offlineStorageDriver(row.storage_driver).open(
                            account,
                        );
                        directories.set(row.storage_driver, directory);
                    }
                    const folder = await directory;
                    return {
                        ...row,
                        available: await folder.validate(row.path, row.size),
                    };
                } catch {
                    return { ...row, available: false };
                }
            }),
    );
    requireAccount(account);
    if (browserLogoutEpoch(account) !== epoch) throw new Error('The active account changed. Reopen Browser downloads.');
    return copies.sort((a, b) => b.saved_at.localeCompare(a.saved_at));
}
export function fileBrowserCopies(
    copies: BrowserCopy[],
    fileId?: number,
): BrowserCopy[] {
    return fileId === undefined
        ? copies.filter(copy => copy.id > 0)
        : copies.filter((copy) => copy.id > 0 && copy.id === fileId);
}

export function localBrowserCopyIds(
    copies: BrowserCopy[],
): ReadonlySet<number> {
    return new Set(
        copies.filter((copy) => copy.available).map((copy) => copy.id),
    );
}
export async function availableBrowserCopyIds(
    account: number,
): Promise<ReadonlySet<number>> {
    if (!browserCatalogAvailable() || browserAccount() !== account)
        return new Set();
    try {
        return localBrowserCopyIds(fileBrowserCopies(await listBrowserCopies(account)));
    } catch {
        return new Set();
    }
}
// Prefer an available local copy, then OPFS. Explicit copy actions must
// use the exact snapshot so ciphertext and metadata cannot be mixed.
export function preferredBrowserCopies(copies: BrowserCopy[]): BrowserCopy[] {
    const selected = new Map<number, BrowserCopy>();
    for (const copy of copies) {
        const previous = selected.get(copy.id);
        if (!previous || (copy.available && !previous.available) ||
            (copy.available === previous.available && copy.storage_driver === 'local' && previous.storage_driver !== 'local'))
            selected.set(copy.id, copy);
    }
    return [...selected.values()];
}

export async function resolveBrowserCopy(
    account: number,
    id: number,
    exact?: Pick<BrowserCopy, 'storage_driver' | 'path' | 'saved_at'>,
    matches?: (copy: BrowserCopy) => boolean,
): Promise<{ copy: BrowserCopy; file: File }> {
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    const check = () => {
        requireAccount(account);
        if (browserLogoutEpoch(account) !== epoch)
            throw new Error('The active account changed. Reopen Browser downloads.');
    };
    const rows = (await accountRows(account)).filter(row => row.id === id &&
        (!exact || (row.storage_driver === (exact.storage_driver ?? 'opfs') && row.path === exact.path && row.saved_at === exact.saved_at)) &&
        (!matches || matches(row)));
    check();
    rows.sort((a, b) => Number(b.storage_driver === 'local') - Number(a.storage_driver === 'local'));
    let failure: unknown = new Error('This browser copy is missing. Save it again while online.');
    for (const row of rows) {
        try {
            const folder = await offlineStorageDriver(row.storage_driver).open(account);
            const file = await folder.read(row.path);
            check();
            if (file.size !== row.size) throw new Error('Incomplete browser copy. Refresh it while online.');
            return { copy: { ...row, available: true }, file };
        } catch (error) {
            check();
            failure = error instanceof DOMException && error.name === 'NotFoundError'
                ? new Error('This browser copy was removed or evicted. Refresh it while online.')
                : error;
        }
    }
    throw failure;
}

export async function readBrowserCopy(
    account: number,
    id: number,
    exact?: Pick<BrowserCopy, 'storage_driver' | 'path' | 'saved_at'>,
): Promise<File> {
    return (await resolveBrowserCopy(account, id, exact)).file;
}
export async function reconcileBrowserCopies(account: number): Promise<void> {
    requireAccount(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        requireAccount(account);
        const rows = await listBrowserCopies(account);
        const driver = defaultOfflineStorageDriver;
        if (!driver.available()) return;
        const keep = new Set(
            rows
                .filter((row) => row.storage_driver === driver.id)
                .map((row) => row.path),
        );
        const folder = await driver.open(account);
        for await (const name of folder.list()) {
            requireAccount(account);
            if (!keep.has(name)) await folder.remove(name).catch(() => {});
        }
    });
}
export async function installOfflineShell(): Promise<void> {
    if (!('serviceWorker' in navigator))
        throw new Error(
            'Offline access is unavailable. Use a regular download.',
        );
    const registration = await navigator.serviceWorker.register(
        '/browser-downloads-sw.js',
    );
    if (!registration.active) {
        const worker = registration.installing ?? registration.waiting;
        if (!worker)
            throw new Error(
                'Offline access is not ready. Retry Browser download.',
            );
        await new Promise<void>((resolve, reject) => {
            const timeout = setTimeout(
                () =>
                    finish(
                        new Error(
                            'Offline setup timed out. Retry while online.',
                        ),
                    ),
                30000,
            );
            function finish(error?: Error): void {
                clearTimeout(timeout);
                worker!.removeEventListener('statechange', check);
                if (error) reject(error);
                else resolve();
            }
            function check(): void {
                if (worker!.state === 'activated') finish();
                else if (worker!.state === 'redundant')
                    finish(
                        new Error(
                            'Offline shell is unavailable. Build the application, then retry.',
                        ),
                    );
            }
            worker.addEventListener('statechange', check);
            check();
        });
    }
    if (!(await (await caches.open('roxifile-offline-v1')).match(offlineShell)))
        throw new Error(
            'Offline shell is unavailable. Build the application, then retry.',
        );
}
export async function saveBrowserCopy(
    account: number,
    snapshot: BrowserSnapshot,
    response: Response,
    signal: AbortSignal,
    progress: (bytes: number) => void,
    selected?: OfflineStorageDriverId,
): Promise<{ persistent: boolean }> {
    snapshot = sanitizeBrowserSnapshot(snapshot);
    requireAccount(account);
    if (!response.ok || !response.body)
        throw new Error(
            'The prepared download expired or failed. Prepare it again.',
        );
    const controller = new AbortController();
    const abort = () => controller.abort();
    const epochKey = `roxifile.browser-epoch.${account}`;
    const epoch = localStorage.getItem(epochKey);
    const accountChanged = () => {
        if (
            browserAccount() !== account ||
            localStorage.getItem(epochKey) !== epoch
        )
            abort();
    };
    signal.addEventListener('abort', abort, { once: true });
    window.addEventListener('storage', accountChanged);
    active.add(controller);
    if (signal.aborted) abort();
    try {
        const id = await selectedDownloadDriver(account);
        if (selected && selected !== id)
            throw new Error('Offline storage preference changed. Retry the download.');
        const driver = offlineStorageDriver(id);
        const persistent = await driver.persist();
        await navigator.locks.request(
            `roxifile-browser-${account}`,
            { signal: controller.signal },
            async () => {
                requireAccount(account);
                controller.signal.throwIfAborted();
                if (preferredOfflineDriver(account) !== driver.id)
                    throw new Error('Offline storage preference changed. Retry the download.');
                const folder = await driver.open(account);
                const path = crypto.randomUUID();
                let committed = false;
                try {
                    await folder.write(path, {
                        stream: response.body!,
                        size: snapshot.size,
                        signal: controller.signal,
                        progress,
                    });
                    requireAccount(account);
                    if (!(await folder.validate(path, snapshot.size)))
                        throw new Error('Incomplete browser copy. Refresh it while online.');
                    const old = (await catalog('readonly', (store) =>
                        store.get([account, snapshot.id, driver.id]),
                    )) as StoredBrowserCopy | undefined;
                    requireAccount(account);
                    if (browserLogoutEpoch(account) !== epoch) controller.abort();
                    controller.signal.throwIfAborted();
                    await catalog('readwrite', (store) =>
                        store.put({
                            ...snapshot,
                            account,
                            storage_driver: driver.id,
                            path,
                            saved_at: new Date().toISOString(),
                            original_missing: false,
                        } satisfies StoredBrowserCopy),
                    );
                    committed = true;
                    if (old) {
                        await offlineStorageDriver(old.storage_driver)
                            .open(account)
                            .then((directory) => directory.remove(old.path))
                            .catch(() => {});
                    }
                    announce();
                } finally {
                    if (!committed)
                        await folder.remove(path).catch(() => {});
                }
            },
        );
        return { persistent };
    } finally {
        await response.body?.cancel().catch(() => {});
        active.delete(controller);
        signal.removeEventListener('abort', abort);
        window.removeEventListener('storage', accountChanged);
    }
}
export type OfflineMigrationProgress = {
    id: number;
    position: number;
    count: number;
    phase: 'copying' | 'verifying';
    bytes: number;
    total: number;
};

export type OfflineMigrationResult = {
    copied: number;
    verified: number;
    removed: number;
    skipped: number;
    failures: { id: number; message: string }[];
    cancelled: boolean;
};

function migrationTarget(
    source: OfflineStorageDriverId,
): OfflineStorageDriverId {
    if (source === 'opfs') return 'local';
    if (source === 'local') return 'opfs';
    throw new Error('Unknown offline storage driver.');
}

function sameMigrationMetadata(
    a: StoredBrowserCopy,
    b: StoredBrowserCopy,
): boolean {
    return (
        a.original_missing === b.original_missing &&
        JSON.stringify(sanitizeBrowserSnapshot(a)) ===
            JSON.stringify(sanitizeBrowserSnapshot(b))
    );
}

async function ensureMigrationSpace(
    destination: OfflineStorageDriverId,
    bytes: number,
): Promise<void> {
    if (destination !== 'opfs') return;
    const estimate = await navigator.storage
        .estimate?.()
        .catch(() => undefined);
    if (
        typeof estimate?.quota === 'number' &&
        typeof estimate.usage === 'number' &&
        bytes > Math.max(0, estimate.quota - estimate.usage)
    )
        throw new Error('Not enough Browser Storage space for this copy.');
}

async function runOfflineMigration(
    account: number,
    source: OfflineStorageDriverId,
    removeSources: boolean,
    signal: AbortSignal,
    progress: (update: OfflineMigrationProgress) => void,
): Promise<OfflineMigrationResult> {
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    const destination = migrationTarget(source);
    if (
        !browserCatalogAvailable() ||
        !offlineStorageDriver(source).available() ||
        !offlineStorageDriver(destination).available() ||
        (await localFilesystemStorage.status(account).catch(() => null)) !==
            'ready'
    )
        throw new Error(
            'Connect both storage drivers before migrating copies.',
        );

    const controller = new AbortController();
    const abort = () => controller.abort();
    const accountChanged = () => {
        if (
            browserAccount() !== account ||
            browserLogoutEpoch(account) !== epoch ||
            localStorage.getItem(logoutKey(account))
        )
            abort();
    };
    const check = () => {
        accountChanged();
        controller.signal.throwIfAborted();
        requireAccount(account);
    };
    signal.addEventListener('abort', abort, { once: true });
    window.addEventListener('storage', accountChanged);
    active.add(controller);
    if (signal.aborted) abort();
    const result: OfflineMigrationResult = {
        copied: 0,
        verified: 0,
        removed: 0,
        skipped: 0,
        failures: [],
        cancelled: false,
    };

    try {
        check();
        const rows = (await accountRows(account)).filter(
            (row) => row.storage_driver === source,
        );
        check();
        if (!rows.length) return result;
        // Open both drivers once to pin the local binding for this batch.
        const from = await offlineStorageDriver(source).open(account);
        const to = await offlineStorageDriver(destination).open(account);
        check();
        for (const [index, planned] of rows.entries()) {
            if (controller.signal.aborted) break;
            const report = (
                phase: OfflineMigrationProgress['phase'],
                bytes: number,
            ) => {
                check();
                progress({
                    id: planned.id,
                    position: index + 1,
                    count: rows.length,
                    phase,
                    bytes,
                    total: planned.size,
                });
                check();
            };
            try {
                await navigator.locks.request(
                    `roxifile-browser-${account}`,
                    { signal: controller.signal },
                    async () => {
                        check();
                        const current = (await catalog('readonly', (store) =>
                            store.get(copyKey(planned)),
                        )) as StoredBrowserCopy | undefined;
                        check();
                        if (
                            !current ||
                            current.path !== planned.path ||
                            current.saved_at !== planned.saved_at
                        )
                            throw new Error(
                                'Source copy changed. Refresh and retry migration.',
                            );
                        const snapshot = sanitizeBrowserSnapshot(current);
                        const existing = (await catalog('readonly', (store) =>
                            store.get([account, current.id, destination]),
                        )) as StoredBrowserCopy | undefined;
                        check();
                        if (removeSources && !existing) {
                            result.skipped++;
                            return;
                        }
                        const original = await from.read(current.path);
                        check();
                        if (original.size !== snapshot.size)
                            throw new Error(
                                'Source copy is incomplete. It was preserved.',
                            );

                        const verify = async (path: string) => {
                            report('verifying', 0);
                            const copied = await to.read(path);
                            if (
                                !(await equalOfflineBytes(
                                    original,
                                    copied,
                                    check,
                                    (bytes) => report('verifying', bytes),
                                ))
                            )
                                throw new Error(
                                    'Destination bytes do not match the source. Both copies are preserved.',
                                );
                            // Detect common external edits between the initial read and commit.
                            const latest = await from.read(current.path);
                            const latestTarget = await to.read(path);
                            check();
                            if (
                                latest.size !== original.size ||
                                latest.lastModified !== original.lastModified ||
                                latestTarget.size !== copied.size ||
                                latestTarget.lastModified !==
                                    copied.lastModified
                            )
                                throw new Error(
                                    'A copy changed during verification. Retry migration.',
                                );
                        };

                        if (existing) {
                            if (!sameMigrationMetadata(current, existing))
                                throw new Error(
                                    'Destination has a different snapshot. Both copies are preserved.',
                                );
                            await verify(existing.path);
                            check();
                            if (removeSources) {
                                // The destination was verified in this same account lock.
                                // Never remove a source based on a stale progress result.
                                await from.remove(current.path);
                                await catalog('readwrite', (store) =>
                                    store.delete(copyKey(current)),
                                );
                                result.removed++;
                            } else {
                                result.verified++;
                            }
                            return;
                        }

                        await ensureMigrationSpace(destination, snapshot.size);
                        check();
                        const path = crypto.randomUUID();
                        let committed = false;
                        try {
                            report('copying', 0);
                            await to.write(path, {
                                stream: original.stream(),
                                size: snapshot.size,
                                signal: controller.signal,
                                progress: (bytes) => report('copying', bytes),
                            });
                            await verify(path);
                            check();
                            await catalog('readwrite', (store) => {
                                check();
                                return store.put({
                                    ...snapshot,
                                    account,
                                    storage_driver: destination,
                                    path,
                                    saved_at: current.saved_at,
                                    original_missing: current.original_missing,
                                } satisfies StoredBrowserCopy);
                            });
                            committed = true;
                            result.copied++;
                        } finally {
                            if (!committed)
                                await to.remove(path).catch(() => {});
                        }
                    },
                );
            } catch (cause) {
                if (controller.signal.aborted) break;
                result.failures.push({
                    id: planned.id,
                    message:
                        cause instanceof DOMException &&
                        cause.name === 'QuotaExceededError'
                            ? 'Not enough space for this offline copy.'
                            : cause instanceof DOMException &&
                                cause.name === 'NotAllowedError'
                              ? 'Connect both storage drivers before migrating copies.'
                              : cause instanceof Error
                                ? cause.message
                                : 'Offline copy migration failed.',
                });
            }
        }
        result.cancelled = controller.signal.aborted;
        return result;
    } catch (cause) {
        if (!controller.signal.aborted) throw cause;
        return { ...result, cancelled: true };
    } finally {
        active.delete(controller);
        signal.removeEventListener('abort', abort);
        window.removeEventListener('storage', accountChanged);
        announce();
    }
}

// Resume by re-running the same direction: committed destination rows are
// verified and reused, while a partial file is copied again from its source.
export function migrateOfflineCopies(
    account: number,
    source: OfflineStorageDriverId,
    signal: AbortSignal,
    progress: (update: OfflineMigrationProgress) => void,
): Promise<OfflineMigrationResult> {
    return runOfflineMigration(account, source, false, signal, progress);
}

// Deliberately separate from migration. Only explicitly confirmed removal of
// a matching, freshly verified destination is permitted.
export function removeVerifiedMigrationSources(
    account: number,
    source: OfflineStorageDriverId,
    confirmed: boolean,
    signal: AbortSignal,
    progress: (update: OfflineMigrationProgress) => void,
): Promise<OfflineMigrationResult> {
    if (confirmed !== true)
        return Promise.reject(
            new Error('Confirm removal of verified source copies first.'),
        );
    return runOfflineMigration(account, source, true, signal, progress);
}

export async function removeBrowserCopy(
    account: number,
    id: number,
    exact?: Pick<BrowserCopy, 'storage_driver' | 'path' | 'saved_at'>,
): Promise<void> {
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    const check = () => {
        requireAccount(account);
        if (browserLogoutEpoch(account) !== epoch) throw new Error('The active account changed. Reopen Browser downloads.');
    };
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const rows = (await accountRows(account)).filter(row => row.id === id &&
            (!exact || (row.storage_driver === (exact.storage_driver ?? 'opfs') && row.path === exact.path && row.saved_at === exact.saved_at)));
        for (const row of rows) {
            check();
            const folder = await offlineStorageDriver(row.storage_driver).open(account);
            check();
            await folder.remove(row.path).catch(error => {
                if (!(error instanceof DOMException && error.name === 'NotFoundError')) throw error;
            });
            await catalog('readwrite', store => store.delete(copyKey(row)));
        }
    });
    announce();
}
export async function markBrowserOriginalMissing(
    account: number,
    id: number,
    missing: boolean,
): Promise<void> {
    requireAccount(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        requireAccount(account);
        for (const row of (await accountRows(account)).filter(row => row.id === id)) {
            requireAccount(account);
            await catalog('readwrite', store => store.put({ ...row, original_missing: missing }));
        }
    });
    announce();
}
export async function logoutBrowserCopies(account: number): Promise<void> {
    const retain = retainsBrowserCopies(account);
    const key = logoutKey(account);
    const token = crypto.randomUUID();
    const hadAccount = browserAccount() === account;
    // Block new catalog work while the account lock drains. A failed cleanup
    // remains retryable; concurrent attempts may not clear another attempt's marker.
    if (!retain && hadAccount) localStorage.setItem(key, token);
    try {
        localStorage.setItem(`roxifile.browser-epoch.${account}`, token);
        localStorage.removeItem(`roxifile.media-resume.${account}`);
        if (!retain) localStorage.removeItem(`roxifile.media-playlists.${account}`);
    } catch {
        /* Do not skip filesystem cleanup when metadata storage is restricted. */
    }
    for (const controller of active) controller.abort();
    announce();
    try {
        if (retain) return;
        if (!browserCatalogAvailable()) {
            if (globalThis.indexedDB && (await accountRows(account)).length)
                throw new Error('Browser file storage is unavailable; saved copies could not be cleared.');
            if (browserAccount() === account) localStorage.removeItem(accountKey);
            return;
        }
        await navigator.locks.request(`roxifile-browser-${account}`, async () => {
            const check = () => {
                if (hadAccount && (browserAccount() !== account || localStorage.getItem(key) !== token || browserLogoutEpoch(account) !== token))
                    throw new Error('The active account changed. Reopen Browser downloads.');
            };
            check();
            const rows = await accountRows(account);
            check();
            const localRows = rows.filter(row => row.storage_driver === 'local');
            // Local cleanup requires the authenticated account and a still-valid
            // directory permission. Never discard rows for an inaccessible folder.
            if (browserAccount() === account) {
                const connected = await localFilesystemStorage.clearRegistered(account);
                if (!connected && localRows.length)
                    throw new Error('Reconnect local offline storage before logout.');
            } else if (localRows.length) {
                throw new Error('Reconnect local offline storage before logout.');
            }
            check();
            for (const row of localRows)
                await catalog('readwrite', store => store.delete(copyKey(row)));
            const opfsRows = rows.filter(row => row.storage_driver === 'opfs');
            check();
            if (defaultOfflineStorageDriver.available()) await defaultOfflineStorageDriver.clear(account);
            else if (opfsRows.length) throw new Error('Browser file storage is unavailable; saved copies could not be cleared.');
            for (const row of opfsRows)
                await catalog('readwrite', store => store.delete(copyKey(row)));
            check();
            if (browserAccount() === account) localStorage.removeItem(accountKey);
        });
    } finally {
        try {
            if (localStorage.getItem(key) === token || retain) localStorage.removeItem(key);
        } catch {
            /* Storage may be disabled. */
        }
        announce();
    }
}

import type { MetadataEnvelope, VaultEnvelope } from './contentsEncryption';
import {
    defaultOfflineStorageDriver,
    offlineStorageDriver,
} from './offlineStorage.ts';
import type { OfflineStorageDriverId } from './offlineStorage.ts';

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
// always have a driver after the v2 catalog upgrade.
type StoredBrowserCopy = BrowserCopy & {
    storage_driver: OfflineStorageDriverId;
};

const accountKey = 'roxifile.browser-account';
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

export function browserAccount(): number | null {
    try {
        const id = Number(localStorage.getItem(accountKey));
        return Number.isSafeInteger(id) && id > 0 ? id : null;
    } catch {
        return null;
    }
}
export function browserLogoutEpoch(account: number): string | null {
    try {
        return localStorage.getItem(`roxifile.browser-epoch.${account}`);
    } catch {
        return null;
    }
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
function requireAccount(account: number): void {
    if (browserAccount() !== account)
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

export function browserStorageAvailable(): boolean {
    return !!(
        globalThis.indexedDB &&
        defaultOfflineStorageDriver.available() &&
        globalThis.navigator?.locks
    );
}
function database(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('roxifile-browser-downloads', 2);
        request.onupgradeneeded = (event) => {
            if (event.oldVersion === 0) {
                request.result.createObjectStore('copies', {
                    keyPath: ['account', 'id'],
                });
            } else if (event.oldVersion === 1) {
                // Existing rows reference the original account-scoped OPFS paths.
                const cursor = request.transaction!
                    .objectStore('copies')
                    .openCursor();
                cursor.onsuccess = () => {
                    const row = cursor.result;
                    if (!row) return;
                    row.update({ ...row.value, storage_driver: 'opfs' });
                    row.continue();
                };
            }
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}
async function catalog<T>(
    mode: IDBTransactionMode,
    action: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await database();
    try {
        return await new Promise<T>((resolve, reject) => {
            const transaction = db.transaction('copies', mode);
            const request = action(transaction.objectStore('copies'));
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
export async function listBrowserCopies(
    account: number,
): Promise<BrowserCopy[]> {
    requireAccount(account);
    const rows = (await catalog('readonly', (store) =>
        store.getAll(),
    )) as StoredBrowserCopy[];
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
    if (!browserStorageAvailable() || browserAccount() !== account)
        return new Set();
    try {
        return localBrowserCopyIds(fileBrowserCopies(await listBrowserCopies(account)));
    } catch {
        return new Set();
    }
}
export async function readBrowserCopy(
    account: number,
    id: number,
): Promise<File> {
    requireAccount(account);
    const row = (await catalog('readonly', (store) =>
        store.get([account, id]),
    )) as StoredBrowserCopy | undefined;
    if (!row)
        throw new Error(
            'This browser copy is missing. Save it again while online.',
        );
    try {
        const folder = await offlineStorageDriver(row.storage_driver).open(
            account,
        );
        const file = await folder.read(row.path);
        requireAccount(account);
        if (file.size !== row.size)
            throw new Error(
                'Incomplete browser copy. Refresh it while online.',
            );
        return file;
    } catch (error) {
        if (error instanceof DOMException && error.name === 'NotFoundError')
            throw new Error(
                'This browser copy was removed or evicted. Refresh it while online.',
            );
        throw error;
    }
}
export async function reconcileBrowserCopies(account: number): Promise<void> {
    requireAccount(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        requireAccount(account);
        const rows = await listBrowserCopies(account);
        const driver = defaultOfflineStorageDriver;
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
): Promise<{ persistent: boolean }> {
    snapshot = sanitizeBrowserSnapshot(snapshot);
    if (!browserStorageAvailable())
        throw new Error(
            'This browser does not support offline file storage. Use a regular download.',
        );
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
        const driver = defaultOfflineStorageDriver;
        const persistent = await driver.persist();
        await navigator.locks.request(
            `roxifile-browser-${account}`,
            { signal: controller.signal },
            async () => {
                requireAccount(account);
                controller.signal.throwIfAborted();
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
                    const old = (await catalog('readonly', (store) =>
                        store.get([account, snapshot.id]),
                    )) as StoredBrowserCopy | undefined;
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
        active.delete(controller);
        signal.removeEventListener('abort', abort);
        window.removeEventListener('storage', accountChanged);
    }
}
export async function removeBrowserCopy(
    account: number,
    id: number,
): Promise<void> {
    requireAccount(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        requireAccount(account);
        const row = (await catalog('readonly', (store) =>
            store.get([account, id]),
        )) as StoredBrowserCopy | undefined;
        await catalog('readwrite', (store) => store.delete([account, id]));
        if (row)
            await offlineStorageDriver(row.storage_driver)
                .open(account)
                .then((directory) => directory.remove(row.path))
                .catch(() => {});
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
        const row = (await catalog('readonly', (store) =>
            store.get([account, id]),
        )) as StoredBrowserCopy | undefined;
        if (row)
            await catalog('readwrite', (store) =>
                store.put({ ...row, original_missing: missing }),
            );
    });
    announce();
}
export async function logoutBrowserCopies(account: number): Promise<void> {
    try {
        localStorage.setItem(
            `roxifile.browser-epoch.${account}`,
            crypto.randomUUID(),
        );
        localStorage.removeItem(`roxifile.media-resume.${account}`);
    } catch {
        /* Cleanup must still run when browser settings disable local storage. */
    }
    if (!retainsBrowserCopies(account)) {
        try {
            localStorage.removeItem(`roxifile.media-playlists.${account}`);
        } catch {
            /* Continue removing the saved file bytes. */
        }
    }
    for (const controller of active) controller.abort();
    if (!browserStorageAvailable()) {
        if (globalThis.indexedDB && !retainsBrowserCopies(account)) {
            const rows = (await catalog('readonly', (store) =>
                store.getAll(),
            )) as StoredBrowserCopy[];
            if (rows.some((row) => row.account === account))
                throw new Error(
                    'Browser file storage is unavailable; saved copies could not be cleared.',
                );
        }
        if (!retainsBrowserCopies(account) && browserAccount() === account)
            localStorage.removeItem(accountKey);
        return;
    }
    if (!retainsBrowserCopies(account)) {
        if (browserAccount() === account) localStorage.removeItem(accountKey);
        await navigator.locks.request(
            `roxifile-browser-${account}`,
            async () => {
                const rows = (await catalog('readonly', (store) =>
                    store.getAll(),
                )) as StoredBrowserCopy[];
                for (const row of rows.filter((row) => row.account === account))
                    await catalog('readwrite', (store) =>
                        store.delete([account, row.id]),
                    );
                await defaultOfflineStorageDriver.clear(account);
            },
        );
        if (browserAccount() === account) localStorage.removeItem(accountKey);
    }
    announce();
}

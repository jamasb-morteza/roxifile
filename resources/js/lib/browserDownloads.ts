import {
    assertPinBudget,
    clearOfflinePins,
    pinMembers,
    readPins,
} from './offlinePinState.ts';
import {
    browserAccount,
    browserLogoutEpoch,
    browserStorageAccountKey,
    bindBrowserScope,
    verifyAuthenticatedScope,
    rejectMismatchedBrowserScope,
    requireOfflineWrite,
    setRetainedLogout,
    type OfflineScope,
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
import { logoutTusStorage } from './tusStorageLifecycle.ts';
import {
    fingerprintFor,
    fingerprintWithChecksum,
    validOfflineFingerprint,
    managedCopyPath,
} from './offlineRecoveryManifest.ts';

export type BrowserSnapshot = {
    id: number;
    media_source?: 'telegram-chat';
    name: string;
    storage_name: string;
    mime_type: string;
    size: number;
    checksum?: string | null;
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
    fingerprint?: string;
    health?: OfflineCopyHealth;
};
// Transient online media snapshots also use BrowserCopy, but persisted rows
// always have a driver after the catalog upgrade.
type StoredBrowserCopy = BrowserCopy & {
    storage_driver: OfflineStorageDriverId;
};

const accountKey = browserStorageAccountKey;
const changed = 'roxifile-browser-copies';
const revisionKey = 'roxifile.browser-copies-revision';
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
        storage_name: value.metadata_protected
            ? value.storage_name
            : (value.storage_name ?? value.name),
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
        (snapshot.media_source !== undefined &&
            (snapshot.media_source !== 'telegram-chat' ||
                snapshot.id > 0 ||
                encrypted ||
                mode !== 'none' ||
                snapshot.connection_id !== null ||
                typeof snapshot.mime_type !== 'string' ||
                !snapshot.mime_type.startsWith('audio/'))) ||
        typeof snapshot.name !== 'string' ||
        snapshot.name.length > 255 ||
        typeof snapshot.storage_name !== 'string' ||
        snapshot.storage_name.length > 255 ||
        typeof snapshot.mime_type !== 'string' ||
        snapshot.mime_type.length > 255 ||
        (snapshot.encryption_header !== null &&
            (typeof snapshot.encryption_header !== 'string' ||
                snapshot.encryption_header.length > 256)) ||
        (snapshot.checksum != null &&
            (typeof snapshot.checksum !== 'string' ||
                !/^[a-f0-9]{64}$/.test(snapshot.checksum))) ||
        !Number.isSafeInteger(snapshot.size) ||
        snapshot.size < 0 ||
        typeof snapshot.directory_path !== 'string' ||
        snapshot.directory_path.length > 4096 ||
        (snapshot.description !== null &&
            (typeof snapshot.description !== 'string' ||
                snapshot.description.length > 65536)) ||
        !Array.isArray(snapshot.tags) ||
        snapshot.tags.length > 10000 ||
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
        ...(snapshot.media_source === 'telegram-chat'
            ? { media_source: snapshot.media_source }
            : {}),
        name: protectedScope ? 'Protected file' : snapshot.name,
        storage_name: snapshot.storage_name,
        mime_type: protectedScope
            ? 'application/octet-stream'
            : snapshot.mime_type,
        size: snapshot.size,
        ...(snapshot.checksum ? { checksum: snapshot.checksum } : {}),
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
    if (!Number.isSafeInteger(account) || account <= 0)
        throw new Error('Invalid offline account.');
    const previous = browserAccount();
    if (previous !== account) {
        for (const controller of active) controller.abort();
        if (previous !== null)
            localStorage.setItem(
                `roxifile.browser-epoch.${previous}`,
                crypto.randomUUID(),
            );
        localStorage.setItem(
            `roxifile.browser-epoch.${account}`,
            crypto.randomUUID(),
        );
        localStorage.setItem(accountKey, String(account));
        window.dispatchEvent(new Event(changed));
    }
}

export async function activateBrowserAccount(
    account: number,
    scope: OfflineScope,
    valid: () => boolean,
): Promise<void> {
    if (!valid()) return;
    rejectMismatchedBrowserScope(account, scope);
    if (!navigator.locks)
        throw new Error('Offline storage scope is unavailable.');
    await navigator.locks.request(`roxifile-logout-${account}`, async () => {
        if (!valid()) return;
        await verifyAuthenticatedScope(scope);
        if (!valid()) return;
        await bindBrowserScope(account, scope, valid);
        if (!valid()) return;
        // The logout lock is held through the server request. A remaining
        // marker here belongs to a crashed/abandoned cleanup, not a live tab.
        localStorage.removeItem(logoutKey(account));
        setBrowserAccount(account);
        setRetainedLogout(account, false);
        announce();
        window.dispatchEvent(new Event('roxifile-offline-pin-sync-requested'));
    });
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
    requireAccount(account);
    localStorage.setItem(
        `roxifile.browser-retain.${account}`,
        retain ? 'yes' : 'no',
    );
}
const logoutKey = (account: number) =>
    `roxifile.browser-logout-pending.${account}`;
function requireAccount(account: number): void {
    if (
        browserAccount() !== account ||
        localStorage.getItem(logoutKey(account))
    )
        throw new Error(
            'The active account changed. Reopen Browser downloads.',
        );
}
export type MediaTag = {
    id: number;
    name: string;
    color?: string | null;
    icon?: string | null;
    aliases?: string[];
};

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
        if (!Array.isArray(saved.playlists)) return [];
        const playlists = saved.playlists as MediaPlaylist[];
        // A pinned playlist can be reconciled on any active page, not just Media.
        // Its current persisted membership overrides stale cached page props.
        let pins: ReturnType<typeof readPins>['pins'] = [];
        try {
            pins = readPins(account).pins.filter(
                (pin) =>
                    pin.kind === 'playlist' &&
                    (pin.status === 'current' ||
                        (pin.status === 'unavailable' && pin.members.length)),
            );
        } catch {
            /* Keep the previous offline playlist cache. */
        }
        return playlists.map((playlist) => {
            const pin = pins.find((item) => item.id === playlist.id);
            return pin
                ? {
                      ...playlist,
                      file_ids: pin.members.filter((id) => id > 0),
                      chat_track_ids: pin.members
                          .filter((id) => id < 0)
                          .map((id) => -id),
                  }
                : playlist;
        });
    } catch {
        return [];
    }
}

export function browserCatalogAvailable(): boolean {
    return !!(
        globalThis.isSecureContext !== false &&
        globalThis.indexedDB &&
        globalThis.navigator?.locks &&
        globalThis.crypto?.subtle &&
        globalThis.ReadableStream
    );
}

// Retain the OPFS-specific capability for the storage settings card.
export function browserStorageAvailable(): boolean {
    return browserCatalogAvailable() && defaultOfflineStorageDriver.available();
}

export async function selectedDownloadDriver(
    account: number,
): Promise<OfflineStorageDriverId> {
    requireAccount(account);
    requireOfflineWrite(account);
    const id = preferredOfflineDriver(account);
    if (!browserCatalogAvailable() || !offlineStorageDriver(id).available()) {
        if (id === 'local')
            throw new Error(
                'Local offline storage is unavailable. Reconnect or choose Browser Storage in settings.',
            );
        throw new Error(
            'This browser does not support offline file storage. Use a regular download.',
        );
    }
    if (
        id === 'local' &&
        (await localFilesystemStorage.status(account).catch(() => null)) !==
            'ready'
    )
        throw new Error(
            'Local offline storage is unavailable. Reconnect or choose Browser Storage in settings.',
        );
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
                const cursor = request
                    .transaction!.objectStore('copies')
                    .openCursor();
                cursor.onsuccess = () => {
                    const row = cursor.result;
                    if (!row) {
                        request.result.deleteObjectStore('copies');
                        return;
                    }
                    copies.add({
                        ...row.value,
                        storage_driver: row.value.storage_driver ?? 'opfs',
                    });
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
            reject(
                new Error(
                    'Close other RoxiFile tabs and retry the offline catalog upgrade.',
                ),
            );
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
    copyScans.clear();
    try {
        localStorage.setItem(revisionKey, crypto.randomUUID());
    } catch {
        /* storage may be disabled */
    }
    window.dispatchEvent(new Event(changed));
}
export function onBrowserCopiesChanged(callback: () => void): () => void {
    const storageChanged = (event: StorageEvent) => {
        if (
            event.key &&
            event.key !== revisionKey &&
            event.key !== accountKey &&
            !event.key.startsWith('roxifile.browser-epoch.') &&
            !event.key.startsWith('roxifile.browser-logout-pending.') &&
            !event.key.startsWith('roxifile.offline-scope') &&
            !event.key.startsWith('roxifile.offline-account-scope.') &&
            !event.key.startsWith('roxifile.offline-retained-logout.')
        )
            return;
        copyScans.clear();
        callback();
    };
    window.addEventListener(changed, callback);
    window.addEventListener('storage', storageChanged);
    return () => {
        window.removeEventListener(changed, callback);
        window.removeEventListener('storage', storageChanged);
    };
}
async function accountRows(account: number): Promise<StoredBrowserCopy[]> {
    return (await catalog('readonly', (store) =>
        store.getAll(IDBKeyRange.bound([account], [account, []], false, true)),
    )) as StoredBrowserCopy[];
}

async function rowsForId(
    account: number,
    id: number,
): Promise<StoredBrowserCopy[]> {
    const rows = await Promise.all(
        (['local', 'opfs'] as const).map((driver) =>
            catalog('readonly', (store) => store.get([account, id, driver])),
        ),
    );
    return rows.filter((row): row is StoredBrowserCopy => !!row);
}

async function checkCatalogBudget(
    account: number,
    additional: number,
): Promise<void> {
    // Call only inside the catalog's account lock. A null budget requires
    // neither a full metadata clone nor summation of unrelated copies.
    if (readPins(account).budget === null) return;
    assertPinBudget(
        account,
        (await accountRows(account)).reduce((sum, row) => sum + row.size, 0),
        additional,
    );
}

function copyKey(
    copy: StoredBrowserCopy,
): [number, number, OfflineStorageDriverId] {
    return [copy.account, copy.id, copy.storage_driver];
}

export type OfflineCopyHealth =
    | 'ready'
    | 'unverified'
    | 'missing'
    | 'modified'
    | 'renamed'
    | 'permission-denied'
    | 'disconnected';

function catalogGuard(account: number): () => void {
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    return () => {
        requireAccount(account);
        if (browserLogoutEpoch(account) !== epoch)
            throw new Error(
                'The active account changed. Reopen Browser downloads.',
            );
    };
}

const copyScans = new Map<
    number,
    { epoch: string | null; work: Promise<BrowserCopy[]> }
>();
export async function listBrowserCopies(
    account: number,
    verifyIds?: ReadonlySet<number>,
): Promise<BrowserCopy[]> {
    if (verifyIds) return scanBrowserCopies(account, verifyIds);
    const check = catalogGuard(account);
    const epoch = browserLogoutEpoch(account);
    const pending = copyScans.get(account);
    if (pending?.epoch === epoch) {
        const copies = await pending.work;
        check();
        return copies;
    }
    const work = scanBrowserCopies(account);
    copyScans.set(account, { epoch, work });
    try {
        const copies = await work;
        check();
        return copies;
    } finally {
        if (copyScans.get(account)?.work === work) copyScans.delete(account);
    }
}
async function scanBrowserCopies(
    account: number,
    verifyIds?: ReadonlySet<number>,
): Promise<BrowserCopy[]> {
    const check = catalogGuard(account);
    const rows = await accountRows(account);
    check();
    const directories = new Map<
        OfflineStorageDriverId,
        ReturnType<typeof defaultOfflineStorageDriver.open>
    >();
    const copies: BrowserCopy[] = [];
    // Sequential fingerprints keep peak memory bounded even for large libraries.
    for (let offset = 0; offset < rows.length; offset += 64) {
        const batch = rows.slice(offset, offset + 64);
        const localPaths = batch
            .filter(
                (row) =>
                    row.storage_driver === 'local' &&
                    (!verifyIds || verifyIds.has(row.id)),
            )
            .map((row) => row.path);
        let localFiles:
            | Map<string, { file: File } | { error: unknown }>
            | undefined;
        if (localPaths.length) {
            try {
                let directory = directories.get('local');
                if (!directory) {
                    directory = offlineStorageDriver('local').open(account);
                    directories.set('local', directory);
                }
                const folder = await directory;
                localFiles = await folder.readBatch?.(localPaths);
            } catch (error) {
                check();
                localFiles = new Map(
                    localPaths.map((path) => [path, { error }]),
                );
            }
        }
        for (const row of batch) {
            check();
            if (verifyIds && !verifyIds.has(row.id)) {
                copies.push({ ...row, health: 'unverified', available: false });
                continue;
            }
            let health: OfflineCopyHealth = 'disconnected';
            try {
                let directory = directories.get(row.storage_driver);
                if (!directory) {
                    directory = offlineStorageDriver(row.storage_driver).open(
                        account,
                    );
                    directories.set(row.storage_driver, directory);
                }
                const folder = await directory;
                try {
                    const prefetched =
                        row.storage_driver === 'local'
                            ? localFiles?.get(row.path)
                            : undefined;
                    if (prefetched && 'error' in prefetched)
                        throw prefetched.error;
                    const file = prefetched
                        ? prefetched.file
                        : await folder.read(row.path);
                    check();
                    health =
                        file.size !== row.size
                            ? 'modified'
                            : !validOfflineFingerprint(row.fingerprint)
                              ? row.checksum
                                  ? await fingerprintWithChecksum(
                                        file,
                                        row.checksum,
                                        check,
                                    ).then(
                                        () => 'ready' as const,
                                        () => 'modified' as const,
                                    )
                                  : 'unverified'
                              : (await fingerprintFor(
                                      file,
                                      row.fingerprint,
                                      check,
                                  )) === row.fingerprint
                                ? 'ready'
                                : 'modified';
                } catch (cause) {
                    check();
                    health =
                        cause instanceof DOMException &&
                        cause.name === 'NotFoundError'
                            ? 'missing'
                            : cause instanceof DOMException &&
                                cause.name === 'NotAllowedError'
                              ? 'permission-denied'
                              : cause instanceof DOMException &&
                                  cause.name === 'TypeMismatchError'
                                ? 'modified'
                                : 'disconnected';
                }
            } catch (cause) {
                check();
                if (
                    cause instanceof DOMException &&
                    cause.name === 'NotAllowedError'
                )
                    health = 'permission-denied';
            }
            copies.push({
                ...row,
                health,
                available: health === 'ready' || health === 'unverified',
            });
        }
    }
    // A rename is only a suggestion based on matching opaque bytes. Never
    // adopt or remove unknown names; limit the scan of unrelated entries.
    const missing = copies.filter(
        (row) =>
            row.storage_driver === 'local' &&
            row.health === 'missing' &&
            validOfflineFingerprint(row.fingerprint),
    );
    if (missing.length && !verifyIds) {
        try {
            let budget = 256 * 1024 * 1024;
            const missingBySize = new Map<number, BrowserCopy[]>();
            for (const row of missing) {
                const group = missingBySize.get(row.size) ?? [];
                group.push(row);
                missingBySize.set(row.size, group);
            }
            for (const candidate of await localFilesystemStorage.renameCandidates(
                account,
            )) {
                check();
                const matches = (
                    missingBySize.get(candidate.size) ?? []
                ).filter((row) => row.health === 'missing');
                if (!matches.length || candidate.size > budget) continue;
                budget -= candidate.size;
                const fingerprints = new Map<string, string>();
                for (const row of matches) {
                    const version = row.fingerprint!.split(':')[0];
                    if (!fingerprints.has(version))
                        fingerprints.set(
                            version,
                            await fingerprintFor(
                                candidate,
                                row.fingerprint,
                                check,
                            ),
                        );
                    if (row.fingerprint === fingerprints.get(version))
                        row.health = 'renamed';
                }
            }
        } catch {
            check();
        }
    }
    check();
    return copies.sort((a, b) => b.saved_at.localeCompare(a.saved_at));
}

export function fileBrowserCopies(
    copies: BrowserCopy[],
    fileId?: number,
): BrowserCopy[] {
    return fileId === undefined
        ? copies.filter((copy) => copy.id > 0)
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
        return localBrowserCopyIds(
            fileBrowserCopies(await listBrowserCopies(account)),
        );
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
        if (
            !previous ||
            (copy.available && !previous.available) ||
            (copy.available === previous.available &&
                copy.storage_driver === 'local' &&
                previous.storage_driver !== 'local')
        )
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
            throw new Error(
                'The active account changed. Reopen Browser downloads.',
            );
    };
    const rows = (await rowsForId(account, id)).filter(
        (row) =>
            (!exact ||
                (row.storage_driver === (exact.storage_driver ?? 'opfs') &&
                    row.path === exact.path &&
                    row.saved_at === exact.saved_at)) &&
            (!matches || matches(row)),
    );
    check();
    rows.sort(
        (a, b) =>
            Number(b.storage_driver === 'local') -
            Number(a.storage_driver === 'local'),
    );
    let failure: unknown = new Error(
        'This browser copy is missing. Save it again while online.',
    );
    for (const row of rows) {
        try {
            const folder = await offlineStorageDriver(row.storage_driver).open(
                account,
            );
            const file = await folder.read(row.path);
            check();
            if (file.size !== row.size)
                throw new Error(
                    'Incomplete browser copy. Refresh it while online.',
                );
            if (
                validOfflineFingerprint(row.fingerprint) &&
                (await fingerprintFor(file, row.fingerprint, check)) !==
                    row.fingerprint
            )
                throw new Error(
                    'Offline copy contents changed. Restore or refresh the copy.',
                );
            if (!validOfflineFingerprint(row.fingerprint) && row.checksum)
                await fingerprintWithChecksum(file, row.checksum, check);
            check();
            return { copy: { ...row, available: true }, file };
        } catch (error) {
            check();
            failure =
                error instanceof DOMException && error.name === 'NotFoundError'
                    ? new Error(
                          'This browser copy was removed or evicted. Refresh it while online.',
                      )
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
export type OfflineRecoveryReport = {
    copies: BrowserCopy[];
    registeredOrphans: number;
    opfsOrphans: number;
    manifest: 'disabled' | 'current' | 'partial' | 'unavailable';
};

// Validate authenticated records independently of their envelope. Do not trust
// path, account, driver, status, extra keys or arbitrary metadata from disk.
function recoveryRecords(
    records: unknown[],
    account: number,
): StoredBrowserCopy[] {
    const ids = new Set<number>();
    const paths = new Set<string>();
    return records.map((value) => {
        if (!value || typeof value !== 'object')
            throw new Error('Invalid offline recovery records.');
        const row = value as StoredBrowserCopy;
        if (
            row.account !== account ||
            row.storage_driver !== 'local' ||
            typeof row.path !== 'string' ||
            !managedCopyPath.test(row.path) ||
            !validOfflineFingerprint(row.fingerprint) ||
            typeof row.saved_at !== 'string' ||
            !Number.isFinite(Date.parse(row.saved_at)) ||
            typeof row.original_missing !== 'boolean' ||
            ids.has(row.id) ||
            paths.has(row.path)
        )
            throw new Error('Invalid offline recovery records.');
        const snapshot = sanitizeBrowserSnapshot(row);
        if (
            snapshot.checksum &&
            row.fingerprint.startsWith('sha256:') &&
            row.fingerprint !== 'sha256:' + snapshot.checksum
        )
            throw new Error('Invalid offline recovery records.');
        ids.add(row.id);
        paths.add(row.path);
        return {
            ...snapshot,
            account,
            storage_driver: 'local',
            path: row.path,
            saved_at: row.saved_at,
            original_missing: row.original_missing,
            fingerprint: row.fingerprint,
        };
    });
}

async function syncRecoveryManifest(
    account: number,
    check: () => void,
    code?: string,
    removedPaths: string[] = [],
): Promise<OfflineRecoveryReport['manifest']> {
    check();
    if (!code && !(await localFilesystemStorage.recoveryEnabled(account)))
        return 'disabled';
    const rows = (await accountRows(account)).filter(
        (row) => row.storage_driver === 'local',
    );
    const records = recoveryRecords(
        rows.filter((row) => validOfflineFingerprint(row.fingerprint)),
        account,
    );
    if (!code) {
        // Never overwrite the only recovery index after partial catalog loss.
        const prior = await localFilesystemStorage
            .manifestRecords(account)
            .catch((cause) => {
                if (
                    cause instanceof DOMException &&
                    cause.name === 'NotFoundError'
                )
                    return null;
                throw cause;
            });
        // Preserve records missing from the catalog, including records skipped
        // during partial restore. Only an explicit successful removal retires
        // their exact path. A replacement must itself have a fingerprint.
        const currentIds = new Set(records.map((row) => row.id));
        const removed = new Set([
            ...removedPaths,
            ...(await localFilesystemStorage.retiredPaths(account)),
        ]);
        for (const row of recoveryRecords(prior ?? [], account)) {
            if (!removed.has(row.path) && !currentIds.has(row.id))
                records.push(row);
        }
        records.sort((a, b) => a.id - b.id);
        if (
            prior &&
            JSON.stringify(prior) === JSON.stringify(records) &&
            !(await localFilesystemStorage.recoveryNeedsAnchor(account))
        )
            return 'current';
    }
    check();
    records.sort((a, b) => a.id - b.id);
    await localFilesystemStorage.writeManifest(
        account,
        recoveryRecords(records, account),
        code,
    );
    check();
    return 'current';
}

// Called under the account lock after local mutations. An unavailable manifest
// does not roll back a committed copy. Settings expose the repair state.
async function updateRecoveryAfterMutation(
    account: number,
    removedPaths: string[] = [],
): Promise<void> {
    try {
        await syncRecoveryManifest(
            account,
            catalogGuard(account),
            undefined,
            removedPaths,
        );
    } catch {
        /* Reconcile/refresh reports an unavailable manifest. */
    }
}

async function baselineLegacyCopies(
    account: number,
    check: () => void,
): Promise<void> {
    for (const row of await accountRows(account)) {
        check();
        if (validOfflineFingerprint(row.fingerprint)) continue;
        try {
            const folder = await offlineStorageDriver(row.storage_driver).open(
                account,
            );
            const file = await folder.read(row.path);
            if (file.size !== row.size) continue;
            const fingerprint = await fingerprintWithChecksum(
                file,
                row.checksum,
                check,
            );
            check();
            await catalog('readwrite', (store) => {
                check();
                return store.put({ ...row, fingerprint });
            });
        } catch {
            check();
        }
    }
}

async function privateOrphanPaths(
    account: number,
    rows: BrowserCopy[],
    check: () => void,
): Promise<string[]> {
    if (!defaultOfflineStorageDriver.available()) return [];
    const keep = new Set(
        rows
            .filter((row) => row.storage_driver === 'opfs')
            .map((row) => row.path),
    );
    const folder = await defaultOfflineStorageDriver.open(account);
    const paths: string[] = [];
    for await (const name of folder.list()) {
        check();
        if (keep.has(name) || !managedCopyPath.test(name)) continue;
        try {
            await folder.read(name);
            paths.push(name);
        } catch {
            check();
        }
    }
    return paths;
}

export async function inspectOfflineRecovery(
    account: number,
    refreshManifest = false,
): Promise<OfflineRecoveryReport> {
    const check = catalogGuard(account);
    const initial = await navigator.locks.request(
        `roxifile-browser-${account}`,
        async () => {
            check();
            if (refreshManifest) {
                requireOfflineWrite(account);
                await baselineLegacyCopies(account, check);
            }
            const registered =
                await localFilesystemStorage.registeredPaths(account);
            let manifest: OfflineRecoveryReport['manifest'] = 'disabled';
            let records: StoredBrowserCopy[] = [];
            try {
                if (await localFilesystemStorage.recoveryEnabled(account)) {
                    manifest = refreshManifest
                        ? await syncRecoveryManifest(account, check)
                        : 'current';
                    records = recoveryRecords(
                        (await localFilesystemStorage.manifestRecords(
                            account,
                        )) ?? [],
                        account,
                    );
                    if (refreshManifest)
                        await localFilesystemStorage.verifyManifestAnchor(
                            account,
                        );
                }
            } catch {
                manifest = 'unavailable';
            }
            check();
            return { registered, manifest, records };
        },
    );
    // Hashing a large library is read-only; never hold the write lock for it.
    const copies = await listBrowserCopies(account);
    check();
    const known = new Set(
        copies
            .filter((row) => row.storage_driver === 'local')
            .map((row) => row.path),
    );
    for (const row of initial.records) known.add(row.path);
    let manifest = initial.manifest;
    if (manifest === 'current') {
        const localRows = new Map(
            copies
                .filter((row) => row.storage_driver === 'local')
                .map((row) => [row.id, row]),
        );
        const recoveryRows = new Map(
            initial.records.map((row) => [row.id, row]),
        );
        if (
            [...localRows.values()].some((row) => {
                const record = recoveryRows.get(row.id);
                return (
                    !row.available ||
                    record?.path !== row.path ||
                    record.fingerprint !== row.fingerprint
                );
            }) ||
            initial.records.some(
                (row) => localRows.get(row.id)?.path !== row.path,
            )
        )
            manifest = 'partial';
    }
    const opfsOrphans = (
        await privateOrphanPaths(account, copies, check).catch(() => [])
    ).length;
    check();
    return {
        copies,
        registeredOrphans: initial.registered.filter((path) => !known.has(path))
            .length,
        opfsOrphans,
        manifest,
    };
}

const reconciliations = new Map<number, Promise<void>>();
export async function reconcileBrowserCopies(account: number): Promise<void> {
    const pending = reconciliations.get(account);
    if (pending) return pending;
    const check = catalogGuard(account);
    try {
        requireOfflineWrite(account);
    } catch {
        return;
    }
    const work = navigator.locks
        .request(`roxifile-browser-${account}`, async () => {
            check();
            await baselineLegacyCopies(account, check);
            // Reconciliation is non-destructive. Even private OPFS orphans
            // may be surviving bytes after catalog-only loss; require confirmation.
            await updateRecoveryAfterMutation(account);
            check();
        })
        .then(() => {});
    reconciliations.set(account, work);
    try {
        await work;
        check();
        announce();
    } finally {
        if (reconciliations.get(account) === work)
            reconciliations.delete(account);
    }
}

export async function enableOfflineRecovery(
    account: number,
    code: string,
): Promise<void> {
    requireOfflineWrite(account);
    const check = catalogGuard(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        await baselineLegacyCopies(account, check);
        await syncRecoveryManifest(account, check, code);
    });
}

export async function recoverOfflineCatalog(
    account: number,
    code: string,
): Promise<{ restored: number; skipped: number }> {
    requireOfflineWrite(account);
    const check = catalogGuard(account);
    // Start picker directly within the user gesture, before waiting on Web Locks.
    const prepared = await localFilesystemStorage.prepareRecovery(
        account,
        code,
    );
    check();
    const records = recoveryRecords(prepared.records, account);
    return navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const current = (await accountRows(account)).filter(
            (row) => row.storage_driver === 'local',
        );
        const retired = new Set(
            await localFilesystemStorage.retiredPaths(account),
        );
        if (records.some((row) => retired.has(row.path)))
            throw new Error('Offline recovery manifest is stale or revoked.');
        const recordById = new Map(records.map((row) => [row.id, row]));
        const currentById = new Map(current.map((row) => [row.id, row]));
        const currentByPath = new Map(current.map((row) => [row.path, row]));
        if (current.some((copy) => recordById.get(copy.id)?.path !== copy.path))
            throw new Error(
                'Existing local catalog conflicts with recovery. Preserve both copies.',
            );
        const verified: StoredBrowserCopy[] = [];
        let skipped = 0;
        for (const row of records) {
            check();
            const existing = currentById.get(row.id);
            if (
                currentByPath.has(row.path) &&
                currentByPath.get(row.path)!.id !== row.id
            )
                throw new Error(
                    'Existing local catalog conflicts with recovery. Preserve both copies.',
                );
            if (
                existing &&
                (existing.path !== row.path ||
                    existing.fingerprint !== row.fingerprint ||
                    !sameMigrationMetadata(existing, row))
            )
                throw new Error(
                    'Existing local catalog conflicts with recovery. Preserve both copies.',
                );
            try {
                const file = await prepared.read(row.path);
                if (
                    file.size !== row.size ||
                    (await fingerprintFor(file, row.fingerprint, check)) !==
                        row.fingerprint
                ) {
                    skipped++;
                    continue;
                }
                verified.push(row);
            } catch {
                check();
                skipped++;
            }
        }
        // Only verified, authenticated paths become owned. Do not claim
        // missing or renamed paths or unrelated files from an imported manifest.
        check();
        await prepared.adopt(
            verified.map((row) => ({
                path: row.path,
                size: row.size,
                fingerprint: row.fingerprint!,
            })),
        );
        check();
        for (const row of verified) {
            check();
            await catalog('readwrite', (store) => {
                check();
                return store.put(row);
            });
        }
        announce();
        return { restored: verified.length, skipped };
    });
}

export async function cleanRegisteredOfflineOrphans(
    account: number,
    confirmed: boolean,
): Promise<number> {
    requireOfflineWrite(account);
    if (confirmed !== true)
        throw new Error('Confirm removal of registered orphan files first.');
    const check = catalogGuard(account);
    return navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const rows = await accountRows(account);
        const keep = new Set(
            rows
                .filter((row) => row.storage_driver === 'local')
                .map((row) => row.path),
        );
        if (await localFilesystemStorage.recoveryEnabled(account)) {
            await localFilesystemStorage.verifyManifestAnchor(account);
            const records =
                await localFilesystemStorage.manifestRecords(account);
            for (const row of recoveryRecords(records ?? [], account))
                keep.add(row.path);
        }
        const registered =
            await localFilesystemStorage.registeredPaths(account);
        const folder = await localFilesystemStorage.driver.open(account);
        let removed = 0;
        for (const path of registered) {
            check();
            if (keep.has(path)) continue;
            await folder.remove(path);
            removed++;
        }
        check();
        announce();
        return removed;
    });
}

export async function cleanPrivateOfflineOrphans(
    account: number,
    confirmed: boolean,
): Promise<number> {
    requireOfflineWrite(account);
    if (confirmed !== true)
        throw new Error('Confirm removal of registered orphan files first.');
    const check = catalogGuard(account);
    return navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const paths = await privateOrphanPaths(
            account,
            await accountRows(account),
            check,
        );
        if (!paths.length) return 0;
        const folder = await defaultOfflineStorageDriver.open(account);
        let removed = 0;
        for (const path of paths) {
            check();
            await folder.read(path);
            check();
            await folder.remove(path);
            removed++;
        }
        check();
        announce();
        return removed;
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
    pinOnly = false,
): Promise<{ persistent: boolean; reused?: boolean }> {
    requireOfflineWrite(account);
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
            throw new Error(
                'Offline storage preference changed. Retry the download.',
            );
        const driver = offlineStorageDriver(id);
        const persistent = await driver.persist();
        let reused = false;
        await navigator.locks.request(
            `roxifile-browser-${account}`,
            { signal: controller.signal },
            async () => {
                requireAccount(account);
                controller.signal.throwIfAborted();
                if (preferredOfflineDriver(account) !== driver.id)
                    throw new Error(
                        'Offline storage preference changed. Retry the download.',
                    );
                if (pinOnly) {
                    const state = readPins(account);
                    if (state.paused || !pinMembers(state).has(snapshot.id))
                        throw new Error(
                            'Offline pin membership changed. Sync again.',
                        );
                    // Recheck under the same account lock as manual saves.
                    for (const row of await rowsForId(account, snapshot.id)) {
                        try {
                            const file = await (
                                await offlineStorageDriver(
                                    row.storage_driver,
                                ).open(account)
                            ).read(row.path);
                            if (
                                file.size === row.size &&
                                (!validOfflineFingerprint(row.fingerprint)
                                    ? !row.checksum ||
                                      !!(await fingerprintWithChecksum(
                                          file,
                                          row.checksum,
                                          () =>
                                              controller.signal.throwIfAborted(),
                                      ))
                                    : (await fingerprintFor(
                                          file,
                                          row.fingerprint,
                                          () =>
                                              controller.signal.throwIfAborted(),
                                      )) === row.fingerprint)
                            ) {
                                requireAccount(account);
                                if (browserLogoutEpoch(account) !== epoch)
                                    controller.abort();
                                controller.signal.throwIfAborted();
                                reused = true;
                                return;
                            }
                        } catch {
                            controller.signal.throwIfAborted();
                        }
                    }
                }
                await checkCatalogBudget(account, snapshot.size);
                requireAccount(account);
                controller.signal.throwIfAborted();
                const folder = await driver.open(account);
                const path = crypto.randomUUID();
                let committed = false;
                let written = false;
                try {
                    await folder.write(path, {
                        stream: response.body!,
                        size: snapshot.size,
                        signal: controller.signal,
                        progress,
                    });
                    written = true;
                    requireAccount(account);
                    const storedFile = await folder.read(path);
                    if (storedFile.size !== snapshot.size)
                        throw new Error(
                            'Incomplete browser copy. Refresh it while online.',
                        );
                    const fingerprint = await fingerprintWithChecksum(
                        storedFile,
                        snapshot.checksum,
                        () => {
                            requireAccount(account);
                            if (browserLogoutEpoch(account) !== epoch)
                                controller.abort();
                            controller.signal.throwIfAborted();
                        },
                    );
                    const old = (await catalog('readonly', (store) =>
                        store.get([account, snapshot.id, driver.id]),
                    )) as StoredBrowserCopy | undefined;
                    requireAccount(account);
                    if (browserLogoutEpoch(account) !== epoch)
                        controller.abort();
                    controller.signal.throwIfAborted();
                    if (
                        pinOnly &&
                        (readPins(account).paused ||
                            !pinMembers(readPins(account)).has(snapshot.id))
                    )
                        throw new Error(
                            'Offline pin membership changed. Sync again.',
                        );

                    await catalog('readwrite', (store) => {
                        requireAccount(account);
                        if (browserLogoutEpoch(account) !== epoch)
                            controller.abort();
                        controller.signal.throwIfAborted();
                        if (pinOnly) {
                            const state = readPins(account);
                            if (
                                state.paused ||
                                !pinMembers(state).has(snapshot.id)
                            )
                                throw new Error(
                                    'Offline pin membership changed. Sync again.',
                                );
                        }
                        return store.put({
                            ...snapshot,
                            account,
                            storage_driver: driver.id,
                            path,
                            saved_at: new Date().toISOString(),
                            original_missing: false,
                            fingerprint,
                        } satisfies StoredBrowserCopy);
                    });
                    committed = true;
                    if (old) {
                        await offlineStorageDriver(old.storage_driver)
                            .open(account)
                            .then((directory) => directory.remove(old.path))
                            .catch(() => {});
                    }
                    if (driver.id === 'local')
                        await updateRecoveryAfterMutation(account);
                    announce();
                } finally {
                    if (written && !committed)
                        await folder.remove(path).catch(() => {});
                }
            },
        );
        return reused ? { persistent, reused: true } : { persistent };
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
    requireOfflineWrite(account);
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

                        const fingerprint = validOfflineFingerprint(
                            current.fingerprint,
                        )
                            ? await fingerprintFor(
                                  original,
                                  current.fingerprint,
                                  check,
                              )
                            : await fingerprintWithChecksum(
                                  original,
                                  snapshot.checksum,
                                  check,
                              );
                        if (
                            validOfflineFingerprint(current.fingerprint) &&
                            current.fingerprint !== fingerprint
                        )
                            throw new Error(
                                'Offline copy contents changed. Restore or refresh the copy.',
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
                            if (
                                validOfflineFingerprint(existing.fingerprint) &&
                                existing.fingerprint !==
                                    (existing.fingerprint.split(':')[0] ===
                                    fingerprint.split(':')[0]
                                        ? fingerprint
                                        : await fingerprintFor(
                                              original,
                                              existing.fingerprint,
                                              check,
                                          ))
                            )
                                throw new Error(
                                    'Destination bytes do not match the source. Both copies are preserved.',
                                );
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
                                if (source === 'local')
                                    await updateRecoveryAfterMutation(account, [
                                        current.path,
                                    ]);
                                result.removed++;
                            } else {
                                result.verified++;
                            }
                            return;
                        }

                        await checkCatalogBudget(account, snapshot.size);
                        await ensureMigrationSpace(destination, snapshot.size);
                        check();
                        const path = crypto.randomUUID();
                        let committed = false;
                        let written = false;
                        try {
                            report('copying', 0);
                            await to.write(path, {
                                stream: original.stream(),
                                size: snapshot.size,
                                signal: controller.signal,
                                progress: (bytes) => report('copying', bytes),
                            });
                            written = true;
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
                                    fingerprint,
                                } satisfies StoredBrowserCopy);
                            });
                            committed = true;
                            if (destination === 'local')
                                await updateRecoveryAfterMutation(account);
                            result.copied++;
                        } finally {
                            if (written && !committed)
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
    requireOfflineWrite(account);
    requireAccount(account);
    const epoch = browserLogoutEpoch(account);
    const check = () => {
        requireAccount(account);
        if (browserLogoutEpoch(account) !== epoch)
            throw new Error(
                'The active account changed. Reopen Browser downloads.',
            );
    };
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const rows = (await accountRows(account)).filter(
            (row) =>
                row.id === id &&
                (!exact ||
                    (row.storage_driver === (exact.storage_driver ?? 'opfs') &&
                        row.path === exact.path &&
                        row.saved_at === exact.saved_at)),
        );
        for (const row of rows) {
            check();
            const folder = await offlineStorageDriver(row.storage_driver).open(
                account,
            );
            check();
            await folder.remove(row.path).catch((error) => {
                if (
                    !(
                        error instanceof DOMException &&
                        error.name === 'NotFoundError'
                    )
                )
                    throw error;
            });
            await catalog('readwrite', (store) => store.delete(copyKey(row)));
            if (row.storage_driver === 'local')
                await updateRecoveryAfterMutation(account, [row.path]);
        }
    });
    announce();
}
export async function markBrowserOriginalMissing(
    account: number,
    id: number,
    missing: boolean,
): Promise<void> {
    requireOfflineWrite(account);
    requireAccount(account);
    await navigator.locks.request(`roxifile-browser-${account}`, async () => {
        requireAccount(account);
        for (const row of (await accountRows(account)).filter(
            (row) => row.id === id,
        )) {
            requireAccount(account);
            if (row.original_missing !== missing)
                await catalog('readwrite', (store) =>
                    store.put({ ...row, original_missing: missing }),
                );
        }
        await updateRecoveryAfterMutation(account);
    });
    announce();
}
export async function freeUnpinnedOfflineSpace(
    account: number,
    exact: BrowserCopy,
    confirmed: boolean,
): Promise<number> {
    requireOfflineWrite(account);
    if (confirmed !== true)
        throw new Error('Confirm removal of the offline copy first.');
    const check = catalogGuard(account);
    return navigator.locks.request(`roxifile-browser-${account}`, async () => {
        check();
        const state = readPins(account);
        if (
            state.pins.some((pin) => pin.status !== 'current') ||
            pinMembers(state).has(exact.id)
        )
            throw new Error(
                'Sync or unpin this selection before freeing space.',
            );
        const row = (await accountRows(account)).find(
            (row) =>
                row.id === exact.id &&
                row.storage_driver === exact.storage_driver &&
                row.path === exact.path &&
                row.saved_at === exact.saved_at,
        );
        if (!row) throw new Error('Offline copy changed. Refresh and retry.');
        const folder = await offlineStorageDriver(row.storage_driver).open(
            account,
        );
        check();
        const latest = readPins(account);
        if (
            latest.pins.some((pin) => pin.status !== 'current') ||
            pinMembers(latest).has(row.id)
        )
            throw new Error(
                'Sync or unpin this selection before freeing space.',
            );
        await folder.remove(row.path);
        await catalog('readwrite', (store) => store.delete(copyKey(row)));
        if (row.storage_driver === 'local')
            await updateRecoveryAfterMutation(account, [row.path]);
        announce();
        return row.size;
    });
}

async function performOfflineLogout(
    account: number,
    holdFence: boolean,
): Promise<(() => void) | undefined> {
    // An unrelated authenticated account must never clean a previous user's
    // files, or data quarantined because an installation changed.
    if (browserAccount() !== account) return;
    const retain = retainsBrowserCopies(account);
    const key = logoutKey(account);
    if (localStorage.getItem(key))
        throw new Error('Offline logout cleanup is already running.');
    const token = crypto.randomUUID();
    let complete = false;
    const release = () => {
        if (localStorage.getItem(key) === token) localStorage.removeItem(key);
        announce();
    };
    localStorage.setItem(key, token);
    localStorage.setItem(`roxifile.browser-epoch.${account}`, token);
    localStorage.removeItem(`roxifile.media-resume.${account}`);
    for (const controller of active) controller.abort();
    announce();
    const check = () => {
        if (
            browserAccount() !== account ||
            localStorage.getItem(key) !== token ||
            browserLogoutEpoch(account) !== token
        )
            throw new Error(
                'The active account changed. Reopen Browser downloads.',
            );
    };
    try {
        // Reuse the same retain preference and pending logout fence for TUS.
        // No server cancellation: only this browser's scoped local data.
        await logoutTusStorage(account,token,retain);
        check();
        if (!browserCatalogAvailable()) {
            if (
                !retain &&
                globalThis.indexedDB &&
                ((await accountRows(account)).length ||
                    (await localFilesystemStorage.registeredPaths(account))
                        .length ||
                    (await localFilesystemStorage.recoveryEnabled(account)))
            )
                throw new Error(
                    'Browser file storage is unavailable; saved copies could not be cleared.',
                );
            check();
            if (retain) setRetainedLogout(account, true);
            else {
                clearOfflinePins(account);
                localStorage.removeItem(`roxifile.media-playlists.${account}`);
                localStorage.removeItem(`roxifile.media-playback.${account}`);
                localStorage.removeItem(accountKey);
            }
            complete = true;
            return holdFence ? release : undefined;
        }
        await navigator.locks.request(
            `roxifile-browser-${account}`,
            async () => {
                check();
                if (retain) {
                    // Keep intentional offline reading but disallow new mutations
                    // and foreground requests until an authenticated activation.
                    setRetainedLogout(account, true);
                    return;
                }
                const rows = await accountRows(account);
                check();
                const localRows = rows.filter(
                    (row) => row.storage_driver === 'local',
                );
                const connected =
                    await localFilesystemStorage.clearRegistered(account);
                if (!connected && localRows.length)
                    throw new Error(
                        'Reconnect local offline storage before logout.',
                    );
                check();
                for (const row of localRows)
                    await catalog('readwrite', (store) =>
                        store.delete(copyKey(row)),
                    );
                const opfsRows = rows.filter(
                    (row) => row.storage_driver === 'opfs',
                );
                check();
                if (defaultOfflineStorageDriver.available())
                    await defaultOfflineStorageDriver.clear(account);
                else if (opfsRows.length)
                    throw new Error(
                        'Browser file storage is unavailable; saved copies could not be cleared.',
                    );
                check();
                for (const row of opfsRows)
                    await catalog('readwrite', (store) =>
                        store.delete(copyKey(row)),
                    );
                check();
                clearOfflinePins(account);
                localStorage.removeItem(`roxifile.media-playlists.${account}`);
                localStorage.removeItem(`roxifile.media-playback.${account}`);
                localStorage.removeItem(`roxifile.offline-driver.${account}`);
                setRetainedLogout(account, false);
                localStorage.removeItem(accountKey);
            },
        );
        complete = true;
        return holdFence ? release : undefined;
    } finally {
        if (!complete || !holdFence) release();
        else announce();
    }
}

export async function logoutBrowserCopies(
    account: number,
    holdFence = false,
): Promise<(() => void) | undefined> {
    if (browserAccount() !== account) return;
    if (!navigator.locks) return performOfflineLogout(account, holdFence);
    return new Promise((resolve, reject) => {
        void navigator.locks
            .request(`roxifile-logout-${account}`, async () => {
                try {
                    if (browserAccount() !== account) {
                        resolve(undefined);
                        return;
                    }
                    // A previous crashed tab can leave a marker but not the lock.
                    localStorage.removeItem(logoutKey(account));
                    const finish = await performOfflineLogout(
                        account,
                        holdFence,
                    );
                    if (!finish) {
                        resolve(undefined);
                        return;
                    }
                    await new Promise<void>((unlock) => {
                        resolve(() => {
                            try {
                                finish();
                            } finally {
                                unlock();
                            }
                        });
                    });
                } catch (cause) {
                    reject(cause);
                }
            })
            .catch(reject);
    });
}

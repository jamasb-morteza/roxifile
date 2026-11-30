import { localFilesystemStorageDriver } from './localFilesystemStorage.ts';
import {
    writeOfflineFile,
    requestOfflinePersistence,
} from './offlineStorageStream.ts';

export type OfflineStorageDriverId = 'opfs' | 'local';

export type OfflineStorageWrite = {
    stream: ReadableStream<Uint8Array<ArrayBuffer>>;
    size: number;
    signal: AbortSignal;
    progress: (bytes: number) => void;
};

export interface OfflineStorageDirectory {
    read(path: string): Promise<File>;
    // Optional bounded batch for drivers with an expensive ownership registry.
    readBatch?(
        paths: readonly string[],
    ): Promise<Map<string, { file: File } | { error: unknown }>>;

    // The caller owns the new path until its catalog transaction commits,
    // and removes it on failure; a write must never target an existing copy.
    write(path: string, options: OfflineStorageWrite): Promise<void>;
    validate(path: string, size: number): Promise<boolean>;
    list(): AsyncIterable<string>;
    remove(path: string): Promise<void>;
}

export interface OfflineStorageDriver {
    readonly id: OfflineStorageDriverId;
    available(): boolean;
    persist(): Promise<boolean>;
    open(account: number): Promise<OfflineStorageDirectory>;
    clear(account: number): Promise<void>;
}

async function opfsRoot(): Promise<FileSystemDirectoryHandle> {
    const root = await navigator.storage.getDirectory();
    return root.getDirectoryHandle('roxifile-browser-copies', { create: true });
}

export const opfsStorageDriver: OfflineStorageDriver = {
    id: 'opfs',
    available: () =>
        typeof globalThis.navigator?.storage?.getDirectory === 'function' &&
        globalThis.isSecureContext !== false &&
        (typeof globalThis.FileSystemFileHandle === 'undefined' ||
            typeof globalThis.FileSystemFileHandle.prototype.createWritable ===
                'function'),
    async persist() {
        return requestOfflinePersistence();
    },
    async open(account) {
        const folder = await (
            await opfsRoot()
        ).getDirectoryHandle(String(account), { create: true });
        const read = async (path: string) =>
            (await folder.getFileHandle(path)).getFile();
        return {
            read,
            write: (path, options) => writeOfflineFile(folder, path, options),
            async validate(path, size) {
                try {
                    return (await read(path)).size === size;
                } catch {
                    return false;
                }
            },
            list: () =>
                (folder as unknown as { keys(): AsyncIterable<string> }).keys(),
            async remove(path) {
                try {
                    await folder.removeEntry(path);
                } catch (cause) {
                    if (
                        !(
                            cause instanceof DOMException &&
                            cause.name === 'NotFoundError'
                        )
                    )
                        throw cause;
                }
            },
        };
    },
    async clear(account) {
        await (
            await opfsRoot()
        )
            .removeEntry(String(account), { recursive: true })
            .catch((error) => {
                if (error.name !== 'NotFoundError') throw error;
            });
    },
};

export const defaultOfflineStorageDriver = opfsStorageDriver;

export function offlineStorageDriver(
    id: OfflineStorageDriverId,
): OfflineStorageDriver {
    if (id === opfsStorageDriver.id) return opfsStorageDriver;
    if (id === localFilesystemStorageDriver.id)
        return localFilesystemStorageDriver;
    throw new Error('This offline storage driver is unavailable.');
}

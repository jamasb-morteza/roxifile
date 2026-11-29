export type OfflineStorageDriverId = 'opfs';

export type OfflineStorageWrite = {
    stream: ReadableStream<Uint8Array<ArrayBuffer>>;
    size: number;
    signal: AbortSignal;
    progress: (bytes: number) => void;
};

export interface OfflineStorageDirectory {
    read(path: string): Promise<File>;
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

async function writeFile(
    folder: FileSystemDirectoryHandle,
    path: string,
    { stream, size, signal, progress }: OfflineStorageWrite,
): Promise<void> {
    signal.throwIfAborted();
    const reader = stream.getReader();
    let writer: FileSystemWritableFileStream | undefined;
    const cancelReader = () => {
        void reader.cancel().catch(() => {});
    };
    signal.addEventListener('abort', cancelReader, { once: true });
    try {
        writer = await (
            await folder.getFileHandle(path, { create: true })
        ).createWritable();
        let bytes = 0;
        while (true) {
            signal.throwIfAborted();
            const part = await reader.read();
            if (part.done) break;
            signal.throwIfAborted();
            bytes += part.value.byteLength;
            if (bytes > size)
                throw new Error(
                    'Download size changed. Refresh the file information and retry.',
                );
            await writer.write(part.value);
            progress(bytes);
        }
        signal.throwIfAborted();
        if (bytes !== size)
            throw new Error(
                'Download was interrupted. The previous complete copy is preserved.',
            );
        await writer.close();
        writer = undefined;
        signal.throwIfAborted();
    } finally {
        signal.removeEventListener('abort', cancelReader);
        await reader.cancel().catch(() => {});
        await writer?.abort().catch(() => {});
        reader.releaseLock();
    }
}

export const opfsStorageDriver: OfflineStorageDriver = {
    id: 'opfs',
    available: () =>
        typeof globalThis.navigator?.storage?.getDirectory === 'function',
    async persist() {
        return (await navigator.storage.persist?.().catch(() => false)) ?? false;
    },
    async open(account) {
        const folder = await (await opfsRoot()).getDirectoryHandle(
            String(account),
            { create: true },
        );
        const read = async (path: string) =>
            (await folder.getFileHandle(path)).getFile();
        return {
            read,
            write: (path, options) => writeFile(folder, path, options),
            async validate(path, size) {
                try {
                    return (await read(path)).size === size;
                } catch {
                    return false;
                }
            },
            list: () =>
                (folder as unknown as { keys(): AsyncIterable<string> }).keys(),
            remove: (path) => folder.removeEntry(path),
        };
    },
    async clear(account) {
        await (await opfsRoot())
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
    throw new Error('This offline storage driver is unavailable.');
}

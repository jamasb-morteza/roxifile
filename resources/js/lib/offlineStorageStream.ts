import type { OfflineStorageWrite } from './offlineStorage.ts';

export class OfflineStagingCleanupError extends Error {}

export async function writeOfflineFile(
    folder: FileSystemDirectoryHandle,
    path: string,
    { stream, size, signal, progress }: OfflineStorageWrite,
): Promise<void> {
    signal.throwIfAborted();
    const reader = stream.getReader();
    let writer: FileSystemWritableFileStream | undefined;
    let created = false;
    let complete = false;
    const cancelReader = () => {
        void reader.cancel().catch(() => {});
    };
    signal.addEventListener('abort', cancelReader, { once: true });
    try {
        try {
            await folder.getFileHandle(path);
            throw new Error('Offline copy already exists.');
        } catch (cause) {
            if (
                !(
                    cause instanceof DOMException &&
                    cause.name === 'NotFoundError'
                )
            )
                throw cause;
        }
        signal.throwIfAborted();
        const handle = await folder.getFileHandle(path, { create: true });
        created = true;
        signal.throwIfAborted();
        writer = await handle.createWritable();
        signal.throwIfAborted();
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
        complete = true;
    } finally {
        signal.removeEventListener('abort', cancelReader);
        await reader.cancel().catch(() => {});
        await writer?.abort().catch(() => {});
        reader.releaseLock();
        if (created && !complete) {
            try {
                await folder.getFileHandle(path);
                await folder.removeEntry(path);
            } catch (cause) {
                if (
                    !(
                        cause instanceof DOMException &&
                        cause.name === 'NotFoundError'
                    )
                )
                    throw new OfflineStagingCleanupError(
                        'Staged offline copy could not be cleaned. Reconcile storage.',
                        { cause },
                    );
            }
        }
    }
}

// Persistence is optional: a browser may wait indefinitely for a permission
// prompt. Continue with best-effort storage instead of blocking a download.
export async function requestOfflinePersistence(
    timeoutMs = 1500,
): Promise<boolean> {
    let timer: ReturnType<typeof setTimeout> | undefined;
    try {
        return await Promise.race([
            Promise.resolve()
                .then(() => navigator.storage?.persist?.() ?? false)
                .catch(() => false),
            new Promise<boolean>((resolve) => {
                timer = setTimeout(() => resolve(false), timeoutMs);
            }),
        ]);
    } finally {
        clearTimeout(timer);
    }
}

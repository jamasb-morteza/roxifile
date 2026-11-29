import type { OfflineStorageWrite } from './offlineStorage.ts';

export async function writeOfflineFile(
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

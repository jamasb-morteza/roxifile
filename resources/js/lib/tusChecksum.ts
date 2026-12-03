import { sha256OfflineFile } from './offlineSha256.ts';

const MiB = 1024 * 1024;
type Reply = {type:'progress';bytes:number} | {type:'done';digest:string} | {type:'failed'};

/**
 * Use the existing incremental SHA-256 implementation in a dedicated worker.
 * Only a Blob snapshot is cloned, never a full-file ArrayBuffer or vault key.
 * The main thread owns cancellation and account authorization.
 */
export async function sha256TusFile(file: Blob, check: () => void, signal?: AbortSignal): Promise<string> {
    const guard = () => { signal?.throwIfAborted(); check(); signal?.throwIfAborted(); };
    guard();
    if (file.size <= MiB || typeof Worker === 'undefined')
        return sha256OfflineFile(file,guard);

    let worker: Worker;
    try {
        worker = new Worker(new URL('./tusChecksum.worker.ts', import.meta.url), {type:'module'});
    } catch {
        // Browsers where Worker construction is unavailable still verify
        // every byte using the bounded implementation, never skip integrity.
        return sha256OfflineFile(file,guard);
    }
    return new Promise<string>((resolve,reject) => {
        let settled = false;
        let progress = 0;
        function finish(error: unknown, digest?: string) {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            signal?.removeEventListener('abort',abort);
            worker.terminate();
            if (digest !== undefined) resolve(digest);
            else reject(error);
        }
        const abort = () => finish(signal?.reason ?? new DOMException('Aborted','AbortError'));
        // A stalled worker is a failed verification, not a successful upload.
        let timer = setTimeout(() => finish(new Error('Checksum worker timed out')),30000);
        const resetTimer = () => {
            clearTimeout(timer);
            timer = setTimeout(() => finish(new Error('Checksum worker timed out')),30000);
        };
        worker.onmessage = (event: MessageEvent<Reply>) => {
            try {
                guard();
                const data = event.data;
                if (data?.type === 'progress' && Number.isSafeInteger(data.bytes) &&
                    data.bytes > progress && data.bytes <= file.size) {
                    progress = data.bytes;
                    resetTimer();
                } else if (data?.type === 'done' && progress === file.size && /^[0-9a-f]{64}$/.test(data.digest)) {
                    finish(null,data.digest);
                } else {
                    finish(new Error('Checksum worker verification failed'));
                }
            } catch (error) { finish(error); }
        };
        worker.onerror = event => {
            event.preventDefault();
            finish(new Error('Checksum worker unavailable'));
        };
        worker.onmessageerror = () => finish(new Error('Checksum worker response unavailable'));
        signal?.addEventListener('abort',abort,{once:true});
        try {
            guard();
            worker.postMessage(file);
        } catch (error) { finish(error); }
    });
}

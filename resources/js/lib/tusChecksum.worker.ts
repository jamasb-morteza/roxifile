import { sha256OfflineFile } from './offlineSha256.ts';

// Narrow worker interface keeps DOM-only project typings intact.
const channel = globalThis as unknown as {
    onmessage: ((event: MessageEvent<Blob>) => void) | null;
    postMessage: (message: unknown) => void;
};
channel.onmessage = async ({data}) => {
    // One source per dedicated worker. No network or storage access.
    channel.onmessage = null;
    try {
        if (!(data instanceof Blob)) throw new Error('Invalid checksum source');
        const digest = await sha256OfflineFile(data, () => {}, bytes => channel.postMessage({type:'progress',bytes}));
        channel.postMessage({type:'done',digest});
    } catch {
        channel.postMessage({type:'failed'});
    }
};

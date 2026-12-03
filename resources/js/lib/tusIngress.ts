import { validScope, type OfflineScope } from './browserStorageAccount.ts';
import { sha256TusFile } from './tusChecksum.ts';
import { encryptedSize, type MetadataEnvelope } from './contentsEncryption.ts';

export const TUS_CHUNK_BYTES = 1024 * 1024;
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const digest = /^[0-9a-f]{64}$/;
export type TusScope = OfflineScope;
export type TusSource = { length: number; sha256: string };
export type TusDestination = {
    connectionId: number;
    directoryId: number | null;
    filename: string;
    mode: 'none' | 'contents' | 'contents_and_metadata';
    metadata?: MetadataEnvelope | null;
    plaintextMime?: string | null;
};
export type TusReceipt = TusSource & {
    id: string;
    encrypted: boolean;
    scope: TusScope;
    expiresAt?: string;
};
// A one-use, in-memory proof for the exact immutable Blob snapshot whose
// complete digest was accepted by encrypted registration. No persisted cache,
// filenames, or size/mtime shortcuts; resume always verifies the full source.
const registeredSources = new WeakMap<Blob,TusReceipt>();
export function takeRegisteredTusSource(receipt: TusReceipt, source: Blob): boolean {
    const known = registeredSources.get(source);
    if (!known || !receipt.encrypted || known.id !== receipt.id ||
        known.length !== receipt.length || known.sha256 !== receipt.sha256 ||
        !sameTusScope(known.scope,receipt.scope)) return false;
    registeredSources.delete(source);
    return true;
}
type Context = {
    scope: TusScope;
    cookie: () => string;
    check: () => void;
};

// Scope-bound, exclusive per-receipt ownership across tabs. The server's
// HEAD and offset checks remain authoritative even for non-browser clients.
export async function withTusReceiptLock<T>(scope: string, id: string, signal: AbortSignal, callback: () => Promise<T>): Promise<T> {
    if (!/^[0-9a-f]{64}$/.test(scope) || !uuid.test(id)) throw new Error('Invalid transfer scope');
    signal.throwIfAborted();
    if (!globalThis.navigator?.locks) throw new Error('Transfer coordination unavailable');
    return navigator.locks.request('roxifile-tus:' + scope + ':' + id, {ifAvailable:true}, async lock => {
        signal.throwIfAborted();
        if (!lock) throw new TusIngressError(423);
        return callback();
    });
}

export class TusIngressError extends Error {
    readonly status: number;
    readonly admissionPaused: boolean;
    constructor(status: number, admissionPaused = false) {
        super('Resumable upload request failed (' + status + ')');
        this.status = status;
        this.admissionPaused = admissionPaused;
    }
}

function base64(bytes: Uint8Array): string {
    return btoa(Array.from(bytes, byte => String.fromCharCode(byte)).join(''));
}
function metadataValue(value: string | number): string {
    return base64(new TextEncoder().encode(String(value)));
}
function numericHeader(response: Response, name: string): number {
    const raw = response.headers.get(name);
    if (raw === null || !/^\d+$/.test(raw) || !Number.isSafeInteger(Number(raw))) throw new Error('Invalid upload response');
    return Number(raw);
}
function receiptPath(id: string): string {
    if (!uuid.test(id)) throw new Error('Invalid transfer identifier');
    return '/files/tus/' + id;
}
export function sameTusScope(a: unknown, b: unknown): boolean {
    return validScope(a) && validScope(b) && a.account === b.account && a.instance === b.instance;
}

export function validTusReceipt(value: unknown): value is TusReceipt {
    if (!value || typeof value !== 'object') return false;
    const r = value as TusReceipt;
    return typeof r.id === 'string' && uuid.test(r.id) &&
        Number.isSafeInteger(r.length) && r.length > 0 &&
        typeof r.sha256 === 'string' && digest.test(r.sha256) &&
        typeof r.encrypted === 'boolean' && validScope(r.scope) &&
        (r.expiresAt === undefined || (typeof r.expiresAt === 'string' && Number.isFinite(Date.parse(r.expiresAt))));
}

export async function identifyTusSource(source: Blob, check: () => void, signal?: AbortSignal): Promise<TusSource> {
    if (!Number.isSafeInteger(source.size) || source.size <= 0) throw new Error('A nonempty upload source is required');
    return { length: source.size, sha256: await sha256TusFile(source, check, signal) };
}

// Always hash the complete selected source. Names, timestamps and size alone
// cannot establish identity; for protected uploads this is the ciphertext.
export async function verifyTusSource(receipt: TusSource, source: Blob, check: () => void, signal?: AbortSignal): Promise<void> {
    if (source.size !== receipt.length || !digest.test(receipt.sha256)) throw new Error('Upload source does not match');
    const actual = await identifyTusSource(source, check, signal);
    if (actual.sha256 !== receipt.sha256) throw new Error('Upload source does not match');
}

// A structural guard against accidentally staging plaintext. Authenticity is
// established by the original encryption operation and whole-source digest.
export async function tusCiphertextHeader(source: Blob, connectionId?: number): Promise<Uint8Array> {
    if (source.size < 80) throw new Error('Invalid encrypted upload source');
    const header = new Uint8Array(await source.slice(0, 64).arrayBuffer());
    if (header.length !== 64 || new TextDecoder().decode(header.slice(0, 8)) !== 'ROXIF001') throw new Error('Invalid encrypted upload source');
    const view = new DataView(header.buffer);
    const connection = view.getBigUint64(48);
    if (connection <= 0n || (connectionId !== undefined && connection !== BigInt(connectionId)) ||
        view.getUint32(56) !== TUS_CHUNK_BYTES || view.getUint32(60) !== 0 ||
        encryptedSize(Number(view.getBigUint64(40))) !== source.size) throw new Error('Invalid encrypted upload source');
    return header;
}

export function createTusIngress(context: Context) {
    if (!validScope(context.scope)) throw new Error('Upload account scope unavailable');
    const scope = { ...context.scope };
    let running = false;
    function check(signal?: AbortSignal) {
        signal?.throwIfAborted();
        context.check();
    }
    async function request(path: string, method: string, signal: AbortSignal, headers: Record<string, string> = {}, body?: BodyInit) {
        check(signal);
        const token = decodeURIComponent(context.cookie().split(';').map(v => v.trim()).find(v => v.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
        const response = await fetch(path, {
            method, body, signal, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: { Accept: 'application/json', 'Tus-Resumable': '1.0.0', 'X-XSRF-TOKEN': token, 'X-Roxifile-Offline-Scope': scope.account, ...headers },
        });
        check(signal);
        return response;
    }
    async function head(receipt: TusReceipt, signal: AbortSignal) {
        if (!validTusReceipt(receipt) || !sameTusScope(receipt.scope, scope)) throw new Error('Upload account scope changed');
        const response = await request(receiptPath(receipt.id), 'HEAD', signal);
        if (response.status !== 204) throw new TusIngressError(response.status);
        if (response.headers.get('Tus-Resumable') !== '1.0.0' || numericHeader(response, 'Upload-Length') !== receipt.length) throw new Error('Upload length changed');
        const offset = numericHeader(response, 'Upload-Offset');
        if (offset > receipt.length) throw new Error('Invalid upload offset');
        return offset;
    }
    async function create(source: Blob, destination: TusDestination, signal: AbortSignal): Promise<TusReceipt> {
        if (running) throw new Error('Upload client is busy');
        running = true;
        try {
            const identity = await identifyTusSource(source, () => check(signal), signal);
            const encrypted = destination.mode !== 'none';
            let response: Response;
            if (encrypted) {
                if (!['contents','contents_and_metadata'].includes(destination.mode) || source.size < 80) throw new Error('Invalid encrypted upload source');
                const header = await tusCiphertextHeader(source, destination.connectionId);
                if (destination.mode === 'contents_and_metadata' && (!destination.metadata || destination.plaintextMime || !/^[a-zA-Z0-9_-]{1,128}$/.test(destination.filename))) throw new Error('Protected metadata required');
                if (destination.mode === 'contents' && destination.metadata) throw new Error('Unexpected protected metadata');
                response = await request('/files/tus/register', 'POST', signal, {'Content-Type':'application/json'}, JSON.stringify({
                    length: identity.length, connection_id: destination.connectionId, directory_id: destination.directoryId,
                    filename: destination.filename, encryption_header: base64(header), expected_sha256: identity.sha256,
                    protected_metadata: destination.metadata ?? null, plaintext_mime: destination.plaintextMime ?? null,
                }));
            } else {
                if (destination.metadata || destination.plaintextMime) throw new Error('Unexpected encryption metadata');
                const fields = ['connection_id ' + metadataValue(destination.connectionId), 'filename ' + metadataValue(destination.filename)];
                if (destination.directoryId !== null) fields.push('directory_id ' + metadataValue(destination.directoryId));
                response = await request('/files/tus', 'POST', signal, {'Upload-Length':String(identity.length), 'Upload-Metadata':fields.join(',')});
            }
            // Never replay an ambiguous creation POST: there is no server
            // idempotency key and a lost response may have reserved capacity.
            if (response.status !== 201) throw new TusIngressError(response.status, response.status === 503 && response.headers.get('Roxi-Tus-Admission') === 'paused');
            const location = response.headers.get('Location') ?? '';
            const id = location.slice('/files/tus/'.length);
            if (location !== receiptPath(id) || response.headers.get('Tus-Resumable') !== '1.0.0' || numericHeader(response,'Upload-Offset') !== 0) throw new Error('Invalid upload registration');
            const expires = response.headers.get('Upload-Expires');
            const expiresAt = expires && Number.isFinite(Date.parse(expires)) ? new Date(expires).toISOString() : undefined;
            const receipt: TusReceipt = { ...identity, id, encrypted, scope: { ...scope }, ...(expiresAt ? {expiresAt} : {}) };
            if (encrypted) registeredSources.set(source,{...receipt,scope:{...scope}});
            return receipt;
        } finally { running = false; }
    }
    async function resume(receipt: TusReceipt, source: Blob, signal: AbortSignal, progress: (offset: number) => void = () => {}, waiting?: (until: number | null) => void): Promise<void> {
        if (running) throw new Error('Upload client is busy');
        if (!validTusReceipt(receipt) || !sameTusScope(receipt.scope, scope)) throw new Error('Upload account scope changed');
        running = true;
        try {
            if (receipt.encrypted) await tusCiphertextHeader(source);
            await verifyTusSource(receipt, source, () => check(signal), signal);
            let offset = await head(receipt, signal);
            progress(offset);
            let conflicts = 0;
            let capacityRetries = 0;
            while (offset < receipt.length) {
                check(signal);
                const end = Math.min(offset + TUS_CHUNK_BYTES, receipt.length);
                const bytes = await source.slice(offset, end).arrayBuffer();
                check(signal);
                if (bytes.byteLength !== end - offset) throw new Error('Upload source changed');
                const checksum = base64(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)));
                const response = await request(receiptPath(receipt.id), 'PATCH', signal, {
                    'Content-Type':'application/offset+octet-stream', 'Upload-Offset':String(offset), 'Upload-Checksum':'sha256 ' + checksum,
                }, bytes);
                if (response.status === 409 && conflicts++ < 3) {
                    const actual = await head(receipt, signal);
                    if (actual < offset) throw new Error('Upload offset moved backwards');
                    offset = actual;
                    progress(offset);
                    continue;
                }
                if ((response.status === 503 || response.status === 429) && waiting && capacityRetries++ < 10) {
                    const retry = response.headers.get('Retry-After');
                    const seconds = retry && /^\d+$/.test(retry) ? Number(retry) : 3;
                    const delay = Math.max(1000, Math.min(30000, seconds * 1000));
                    waiting(Date.now() + delay);
                    try {
                        await new Promise<void>((resolve, reject) => {
                            const abort = () => { clearTimeout(timer); signal.removeEventListener('abort',abort); reject(signal.reason); };
                            const timer = setTimeout(() => { signal.removeEventListener('abort',abort); resolve(); },delay);
                            signal.addEventListener('abort',abort,{once:true});
                            if (signal.aborted) abort();
                        });
                        check(signal);
                        const actual = await head(receipt,signal);
                        if (actual < offset) throw new Error('Upload offset moved backwards');
                        offset = actual;
                        progress(offset);
                    } finally { waiting(null); }
                    continue;
                }
                if (response.status !== 204) throw new TusIngressError(response.status);
                if (response.headers.get('Tus-Resumable') !== '1.0.0' || numericHeader(response,'Upload-Offset') !== end) throw new Error('Invalid upload acknowledgement');
                offset = end;
                conflicts = 0;
                capacityRetries = 0;
                progress(offset);
            }
            check(signal);
        } finally { running = false; }
    }
    return { create, head, resume };
}

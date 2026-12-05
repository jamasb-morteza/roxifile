// Small, browser-only ZIP32 collections. Stored entries avoid compression
// memory spikes and do not require a new dependency or a server-side spool.
export const ZIP_COLLECTION_MAX_BYTES = 32 * 1024 * 1024;
export const ZIP_COLLECTION_MAX_FILES = 100;

export type ZipEntry = { name: string; bytes: Uint8Array<ArrayBuffer> };

const encoder = new TextEncoder();
const crcTable = Uint32Array.from({ length: 256 }, (_, value) => {
    for (let bit = 0; bit < 8; bit++) value = (value >>> 1) ^ ((value & 1) ? 0xedb88320 : 0);
    return value >>> 0;
});

export function crc32(bytes: Uint8Array): number {
    let crc = 0xffffffff;
    for (const byte of bytes) crc = (crc >>> 8) ^ crcTable[(crc ^ byte) & 255];
    return (crc ^ 0xffffffff) >>> 0;
}

function safeName(original: string, used: Set<string>): string {
    let name = original.normalize('NFC').replace(/[<>:"/\\|?*\x00-\x1f\x7f]/gu, '_').replace(/[. ]+$/u, '').trim();
    if (!name || name === '.' || name === '..') name = 'file';
    if (/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/iu.test(name)) name = '_' + name;
    // Keep room for deterministic collision suffixes and multibyte names.
    let bounded = '';
    for (const char of name) {
        if (encoder.encode(bounded + char).byteLength > 200) break;
        bounded += char;
    }
    name = bounded.replace(/[. ]+$/u, '') || 'file';
    let candidate = name;
    let suffix = 2;
    const dot = name.lastIndexOf('.');
    const stem = dot > 0 ? name.slice(0, dot) : name;
    const extension = dot > 0 ? name.slice(dot) : '';
    while (used.has(candidate.toLowerCase())) candidate = stem + ' (' + suffix++ + ')' + extension;
    used.add(candidate.toLowerCase());
    return candidate;
}

function header(length: number): [Uint8Array<ArrayBuffer>, DataView] {
    const bytes = new Uint8Array(length);
    return [bytes, new DataView(bytes.buffer)];
}

export function buildZipCollection(entries: ZipEntry[]): Blob {
    if (!entries.length || entries.length > ZIP_COLLECTION_MAX_FILES ||
        entries.reduce((sum, entry) => sum + entry.bytes.byteLength, 0) > ZIP_COLLECTION_MAX_BYTES) {
        throw new Error('ZIP collection exceeds limits');
    }
    const used = new Set<string>();
    const local: BlobPart[] = [];
    const central: BlobPart[] = [];
    let offset = 0;
    let centralSize = 0;
    for (const entry of entries) {
        const name = encoder.encode(safeName(entry.name, used));
        const size = entry.bytes.byteLength;
        const crc = crc32(entry.bytes);
        const [file, f] = header(30);
        f.setUint32(0, 0x04034b50, true);
        f.setUint16(4, 20, true);
        f.setUint16(6, 0x0800, true); // UTF-8 name; stored method
        f.setUint16(12, 0x0021, true); // DOS date 1980-01-01
        f.setUint32(14, crc, true);
        f.setUint32(18, size, true);
        f.setUint32(22, size, true);
        f.setUint16(26, name.byteLength, true);
        local.push(file, name, entry.bytes);
        const [directory, d] = header(46);
        d.setUint32(0, 0x02014b50, true);
        d.setUint16(4, 20, true);
        d.setUint16(6, 20, true);
        d.setUint16(8, 0x0800, true);
        d.setUint16(14, 0x0021, true);
        d.setUint32(16, crc, true);
        d.setUint32(20, size, true);
        d.setUint32(24, size, true);
        d.setUint16(28, name.byteLength, true);
        d.setUint32(42, offset, true);
        central.push(directory, name);
        offset += file.byteLength + name.byteLength + size;
        centralSize += directory.byteLength + name.byteLength;
    }
    const [end, e] = header(22);
    e.setUint32(0, 0x06054b50, true);
    e.setUint16(8, entries.length, true);
    e.setUint16(10, entries.length, true);
    e.setUint32(12, centralSize, true);
    e.setUint32(16, offset, true);
    return new Blob([...local, ...central, end], { type: 'application/zip' });
}

// Enforce the expected length while reading, not only after allocating an
// untrusted response. No partial result may reach the archive builder.
export async function readZipEntry(response: Response, expectedSize: number, signal: AbortSignal): Promise<Uint8Array<ArrayBuffer>> {
    if (response.status !== 200 || !response.body || !Number.isSafeInteger(expectedSize) ||
        expectedSize < 0 || expectedSize > ZIP_COLLECTION_MAX_BYTES) {
        await response.body?.cancel().catch(() => {});
        throw new Error('ZIP source unavailable');
    }
    const result = new Uint8Array(expectedSize);
    const reader = response.body.getReader();
    let offset = 0;
    const abort = () => { void reader.cancel(signal.reason).catch(() => {}); };
    signal.addEventListener('abort', abort, { once: true });
    try {
        signal.throwIfAborted();
        while (true) {
            const { value, done } = await reader.read();
            signal.throwIfAborted();
            if (done) break;
            if (value.byteLength > expectedSize - offset) throw new Error('ZIP source size changed');
            result.set(value, offset);
            offset += value.byteLength;
        }
        if (offset !== expectedSize) throw new Error('ZIP source is incomplete');
        return result;
    } finally {
        signal.removeEventListener('abort', abort);
        await reader.cancel().catch(() => {});
        reader.releaseLock();
    }
}

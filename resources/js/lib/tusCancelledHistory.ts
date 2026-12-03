const ttl = 24 * 60 * 60 * 1000;
const max = 100;
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
export type CancelledReceipt = { id: string; at: number };

function key(scope: string) {
    if (!/^[0-9a-f]{64}$/.test(scope)) throw new Error('Invalid transfer scope');
    return 'roxifile.tus.cancelled.' + scope;
}

// Called only after a scoped authenticated list/mutation. No names,
// destination, size, encryption metadata, or bytes are persisted.
export function readCancelled(scope: string, storage: Storage, now = Date.now()): CancelledReceipt[] {
    try {
        const rows: unknown = JSON.parse(storage.getItem(key(scope)) ?? '[]');
        if (!Array.isArray(rows)) return [];
        const ids = new Set<string>();
        return rows.filter((row): row is CancelledReceipt => {
            if (!row || typeof row.id !== 'string' || !uuid.test(row.id) || !Number.isSafeInteger(row.at) ||
                row.at > now || row.at <= now - ttl || ids.has(row.id)) return false;
            ids.add(row.id);
            return true;
        }).slice(0,max).map(row => ({id:row.id,at:row.at}));
    } catch { return []; }
}
export function writeCancelled(scope: string, storage: Storage, id: string, remove = false, now = Date.now()): CancelledReceipt[] {
    const rows = readCancelled(scope,storage,now).filter(row => row.id !== id);
    if (!remove && uuid.test(id)) rows.unshift({id,at:now});
    const result = rows.slice(0,max);
    try { storage.setItem(key(scope),JSON.stringify(result)); } catch { /* session-only history still returned */ }
    return result;
}

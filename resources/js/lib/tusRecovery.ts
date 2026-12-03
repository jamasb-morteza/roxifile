import { verifyAuthenticatedScope, type OfflineScope } from './browserStorageAccount.ts';
import { sameTusScope, tusCiphertextHeader, validTusReceipt, verifyTusSource, type TusReceipt } from './tusIngress.ts';

const database = 'roxifile-tus-recovery-v1';
const key = (scope: OfflineScope, id: string) => scope.instance + ':' + scope.account + ':' + id;
const OPFS_THRESHOLD = 32 * 1024 * 1024;
const filePattern = /^[0-9a-f-]{36}-[0-9a-f-]{36}$/i;
type Stored = { key: string; receipt: TusReceipt; ciphertext?: Blob; privateFile?: string };

async function privateDirectory(scope: OfflineScope, create: boolean) {
    if (!navigator.storage?.getDirectory) throw new Error('Private transfer storage unavailable');
    const root = await navigator.storage.getDirectory();
    const recovery = await root.getDirectoryHandle(database,{create});
    return recovery.getDirectoryHandle(scope.instance + '-' + scope.account,{create});
}

// Persist only a scoped receipt/digest, and optionally the exact encrypted
// source. Never persist plaintext source bytes, vault keys or filenames here.
export function createTusRecovery(scope: OfflineScope, check: () => void) {
    const bound = { ...scope };
    async function authorize() {
        check();
        await verifyAuthenticatedScope(bound);
        check();
    }
    async function transaction<T>(mode: IDBTransactionMode, operation: (store: IDBObjectStore) => IDBRequest<T>): Promise<T> {
        await authorize();
        const db = await new Promise<IDBDatabase>((resolve, reject) => {
            const request = indexedDB.open(database, 1);
            request.onupgradeneeded = () => request.result.createObjectStore('receipts', {keyPath:'key'});
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
            request.onblocked = () => reject(new Error('Transfer recovery storage unavailable'));
        });
        try {
            check();
            return await new Promise<T>((resolve, reject) => {
                const tx = db.transaction('receipts', mode);
                const request = operation(tx.objectStore('receipts'));
                tx.oncomplete = () => {
                    try { check(); resolve(request.result); } catch (error) { reject(error); }
                };
                tx.onabort = tx.onerror = () => reject(tx.error ?? request.error);
            });
        } finally { db.close(); }
    }
    async function locked<T>(operation: () => Promise<T>): Promise<T> {
        if (!navigator.locks) throw new Error('Transfer recovery coordination unavailable');
        return navigator.locks.request(database + ':' + bound.account,async () => {
            check();
            return operation();
        });
    }
    function assertReceipt(receipt: TusReceipt) {
        if (!validTusReceipt(receipt) || !sameTusScope(receipt.scope,bound)) throw new Error('Upload account scope changed');
    }
    async function read(receipt: TusReceipt): Promise<Stored | undefined> {
        return transaction('readonly',store => store.get(key(bound,receipt.id)));
    }
    async function removePrivate(name?: string) {
        if (!name || !filePattern.test(name)) return;
        try { await (await privateDirectory(bound,false)).removeEntry(name); } catch { /* missing/evicted */ }
    }
    async function save(receipt: TusReceipt, ciphertext?: Blob) {
        assertReceipt(receipt);
        return locked(async () => {
            await authorize();
            if (ciphertext) {
                if (!receipt.encrypted) throw new Error('Plaintext source persistence is not allowed');
                await tusCiphertextHeader(ciphertext);
                await verifyTusSource(receipt,ciphertext,check);
            }
            const previous = await read(receipt);
            // Do not overwrite another tab's retained exact ciphertext with a
            // metadata-only record, or replace a receipt with a different digest.
            if (previous && (previous.receipt.sha256 !== receipt.sha256 || previous.receipt.length !== receipt.length ||
                previous.receipt.encrypted !== receipt.encrypted)) throw new Error('Upload source does not match');
            if (previous && !ciphertext) return;
            const safe: TusReceipt = { id:receipt.id, length:receipt.length, sha256:receipt.sha256, encrypted:receipt.encrypted, scope:{ ...bound }, ...(receipt.expiresAt ? {expiresAt:receipt.expiresAt} : {}) };
            const row: Stored = { key:key(bound,receipt.id), receipt:safe };
            if (ciphertext && ciphertext.size > OPFS_THRESHOLD) {
                // Large ciphertext uses a new private file, then an atomic IDB
                // pointer. No large ArrayBuffer and no plaintext persistence.
                const estimate = await navigator.storage.estimate();
                if (estimate.quota !== undefined && estimate.usage !== undefined &&
                    estimate.quota - estimate.usage < ciphertext.size) throw new Error('Transfer recovery quota exceeded');
                const dir = await privateDirectory(bound,true);
                const name = receipt.id + '-' + crypto.randomUUID();
                const handle = await dir.getFileHandle(name,{create:true});
                try {
                    const writer = await handle.createWritable();
                    try {
                        for (let offset=0;offset<ciphertext.size;offset+=1024*1024) {
                            check();
                            await writer.write(ciphertext.slice(offset,offset+1024*1024));
                        }
                        check();
                        await writer.close();
                    } catch (error) { await writer.abort().catch(()=>{}); throw error; }
                    await verifyTusSource(receipt,await handle.getFile(),check);
                    row.privateFile = name;
                } catch (error) { await removePrivate(name); throw error; }
            } else if (ciphertext) row.ciphertext = ciphertext;
            // Do not remove a newly written file on an ambiguous transaction
            // outcome: it may be referenced. A later scoped orphan sweep handles it.
            await transaction('readwrite',store => store.put(row));
            await removePrivate(previous?.privateFile);
        });
    }
    async function list(): Promise<TusReceipt[]> {
        return locked(async () => {
            const prefix = bound.instance + ':' + bound.account + ':';
            const rows: Stored[] = await transaction('readonly',store => store.getAll(IDBKeyRange.bound(prefix,prefix+'\uffff')));
            // Clean abandoned unreferenced private copies only in this scope,
            // holding the same lock as writers; do not infer server expiration.
            try {
                const dir = await privateDirectory(bound,false);
                const referenced = new Set(rows.map(row => row.privateFile));
                const entries = dir as FileSystemDirectoryHandle & { values(): AsyncIterable<FileSystemHandle> };
                for await (const entry of entries.values()) {
                    check();
                    if (entry.kind !== 'file' || !filePattern.test(entry.name) || referenced.has(entry.name)) continue;
                    const file = await (entry as FileSystemFileHandle).getFile();
                    if (Date.now() - file.lastModified > 24*60*60*1000) await removePrivate(entry.name);
                }
            } catch { /* OPFS unavailable: metadata/IDB recovery still works */ }
            check();
            return rows.filter(row => validTusReceipt(row.receipt) && sameTusScope(row.receipt.scope,bound) && row.key === key(bound,row.receipt.id)).map(row => row.receipt);
        });
    }
    async function source(receipt: TusReceipt): Promise<Blob | undefined> {
        assertReceipt(receipt);
        return locked(async () => {
            const row = await read(receipt);
            if (!row || !receipt.encrypted || !validTusReceipt(row.receipt) || !sameTusScope(row.receipt.scope,bound) || row.receipt.sha256 !== receipt.sha256 || row.receipt.length !== receipt.length || row.receipt.id !== receipt.id || !row.receipt.encrypted) return undefined;
            let ciphertext = row.ciphertext;
            if (row.privateFile && filePattern.test(row.privateFile)) {
                try { ciphertext = await (await (await privateDirectory(bound,false)).getFileHandle(row.privateFile)).getFile(); }
                catch { return undefined; }
            }
            if (!ciphertext) return undefined;
            await tusCiphertextHeader(ciphertext);
            await verifyTusSource(receipt,ciphertext,check);
            return ciphertext;
        });
    }
    async function remove(receipt: TusReceipt) {
        assertReceipt(receipt);
        return locked(async () => {
            const row = await read(receipt);
            await transaction('readwrite',store => store.delete(key(bound,receipt.id)));
            await removePrivate(row?.privateFile);
        });
    }
    return { save, list, source, remove };
}

import { verifyAuthenticatedScope, type OfflineScope } from './browserStorageAccount.ts';
import { sameTusScope, tusCiphertextHeader, validTusReceipt, verifyTusSource, type TusReceipt } from './tusIngress.ts';

const database = 'roxifile-tus-recovery-v1';
const key = (scope: OfflineScope, id: string) => scope.instance + ':' + scope.account + ':' + id;
type Stored = { key: string; receipt: TusReceipt; ciphertext?: Blob };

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
    function assertReceipt(receipt: TusReceipt) {
        if (!validTusReceipt(receipt) || !sameTusScope(receipt.scope,bound)) throw new Error('Upload account scope changed');
    }
    async function save(receipt: TusReceipt, ciphertext?: Blob) {
        assertReceipt(receipt);
        if (ciphertext) {
            if (!receipt.encrypted) throw new Error('Plaintext source persistence is not allowed');
            await tusCiphertextHeader(ciphertext);
            await verifyTusSource(receipt,ciphertext,check);
        }
        // Explicit projection prevents caller extras (keys/metadata) entering IDB.
        const safe: TusReceipt = { id:receipt.id, length:receipt.length, sha256:receipt.sha256, encrypted:receipt.encrypted, scope:{ ...bound } };
        const row: Stored = { key:key(bound,receipt.id), receipt:safe, ...(ciphertext ? {ciphertext} : {}) };
        await transaction('readwrite',store => store.put(row));
    }
    async function list(): Promise<TusReceipt[]> {
        const prefix = bound.instance + ':' + bound.account + ':';
        const rows: Stored[] = await transaction('readonly',store => store.getAll(IDBKeyRange.bound(prefix,prefix+'\uffff')));
        return rows.filter(row => validTusReceipt(row.receipt) && sameTusScope(row.receipt.scope,bound) && row.key === key(bound,row.receipt.id)).map(row => row.receipt);
    }
    async function source(receipt: TusReceipt): Promise<Blob | undefined> {
        assertReceipt(receipt);
        const row: Stored | undefined = await transaction('readonly',store => store.get(key(bound,receipt.id)));
        if (!row || !receipt.encrypted || !row.ciphertext || !validTusReceipt(row.receipt) || !sameTusScope(row.receipt.scope,bound) || row.receipt.sha256 !== receipt.sha256 || row.receipt.length !== receipt.length || row.receipt.id !== receipt.id || !row.receipt.encrypted) return undefined;
        await tusCiphertextHeader(row.ciphertext);
        await verifyTusSource(receipt,row.ciphertext,check);
        return row.ciphertext;
    }
    async function remove(receipt: TusReceipt) {
        assertReceipt(receipt);
        await transaction('readwrite',store => store.delete(key(bound,receipt.id)));
    }
    return { save, list, source, remove };
}

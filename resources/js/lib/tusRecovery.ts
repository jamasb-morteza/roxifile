import { validScope, verifyAuthenticatedScope, type OfflineScope } from './browserStorageAccount.ts';
import { adoptTusStage, isTusStageName, readTusStage, removeTusStageIfIdle } from './tusStaging.ts';
import { sameTusScope, takeRegisteredTusSource, tusCiphertextHeader, validTusReceipt, verifyTusSource, type TusReceipt } from './tusIngress.ts';

const database = 'roxifile-tus-recovery-v1';
const key = (scope: OfflineScope, id: string) => scope.instance + ':' + scope.account + ':' + id;
export const TUS_RECOVERY_OPFS_THRESHOLD = 32 * 1024 * 1024;
const uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const filePattern = new RegExp('^' + uuid + '-' + uuid + '$','i');
const belongsTo = (name: unknown, id: string): name is string =>
    typeof name === 'string' && filePattern.test(name) && name.startsWith(id + '-');

function projectReceipt(receipt: TusReceipt, scope: OfflineScope): TusReceipt {
    return {id:receipt.id,length:receipt.length,sha256:receipt.sha256,encrypted:receipt.encrypted,
        scope:{...scope},...(receipt.expiresAt ? {expiresAt:receipt.expiresAt} : {})};
}
type Stored = { key: string; receipt: TusReceipt; ciphertext?: Blob; privateFile?: string; stageFile?: string };

async function privateDirectory(scope: OfflineScope, create: boolean) {
    if (!navigator.storage?.getDirectory) throw new Error('Private transfer storage unavailable');
    const root = await navigator.storage.getDirectory();
    const recovery = await root.getDirectoryHandle(database,{create});
    return recovery.getDirectoryHandle(scope.instance + '-' + scope.account,{create});
}

// Persist only a scoped receipt/digest, and optionally the exact encrypted
// source. Never persist plaintext source bytes, vault keys or filenames here.
export function createTusRecovery(scope: OfflineScope, check: () => void) {
    const bound = {...scope};
    const {save,list,source,remove,referencedStages} = openRecovery(bound,check,()=>verifyAuthenticatedScope(bound));
    return {save,list,source,remove,referencedStages};
}

// The only non-network authorization path is fenced local logout erasure.
// It is not exposed as a recovery read/write API.
function openRecovery(scope: OfflineScope, check: () => void, verify: () => Promise<void>) {
    if (!validScope(scope)) throw new Error('Upload account scope unavailable');
    const bound = { ...scope };
    function guard(signal?: AbortSignal) {
        signal?.throwIfAborted();
        check();
    }
    async function authorize(signal?: AbortSignal) {
        guard(signal);
        await verify();
        guard(signal);
    }
    async function transaction<T>(mode: IDBTransactionMode, operation: (store: IDBObjectStore) => IDBRequest<T>, signal?: AbortSignal): Promise<T> {
        await authorize(signal);
        const db = await new Promise<IDBDatabase>((resolve, reject) => {
            const request = indexedDB.open(database, 1);
            request.onupgradeneeded = () => request.result.createObjectStore('receipts', {keyPath:'key'});
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
            request.onblocked = () => reject(new Error('Transfer recovery storage unavailable'));
        });
        try {
            guard(signal);
            return await new Promise<T>((resolve, reject) => {
                const tx = db.transaction('receipts', mode);
                let request: IDBRequest<T>;
                try {request = operation(tx.objectStore('receipts'));}
                catch (error) {tx.abort();reject(error);return;}
                const abort = () => { try { tx.abort(); } catch { /* already committed */ } };
                const cleanup = () => signal?.removeEventListener('abort',abort);
                tx.oncomplete = () => {
                    cleanup();
                    try { guard(signal); resolve(request.result); } catch (error) { reject(error); }
                };
                tx.onabort = tx.onerror = () => { cleanup(); reject(signal?.aborted ? signal.reason : tx.error ?? request.error ?? new Error("Transfer recovery transaction failed")); };
                signal?.addEventListener('abort',abort,{once:true});
                if (signal?.aborted) abort();
            });
        } finally { db.close(); }
    }
    async function locked<T>(operation: () => Promise<T>, signal?: AbortSignal): Promise<T> {
        if (!navigator.locks) throw new Error('Transfer recovery coordination unavailable');
        guard(signal);
        return navigator.locks.request(database + ':' + bound.instance + ':' + bound.account,signal ? {signal} : {},async () => {
            guard(signal);
            return operation();
        });
    }
    function assertReceipt(receipt: TusReceipt) {
        if (!validTusReceipt(receipt) || !sameTusScope(receipt.scope,bound)) throw new Error('Upload account scope changed');
    }
    async function read(receipt: TusReceipt, signal?: AbortSignal): Promise<Stored | undefined> {
        return transaction('readonly',store => store.get(key(bound,receipt.id)),signal);
    }
    async function stageReferences(signal?: AbortSignal): Promise<Set<string>> {
        const prefix=bound.instance+':'+bound.account+':';
        const rows=await transaction<Stored[]>('readonly',store=>store.getAll(IDBKeyRange.bound(prefix,prefix+'\uffff')),signal);
        return new Set(rows.filter(row=>typeof row.key==='string' && row.key.startsWith(prefix) && isTusStageName(row.stageFile)).map(row=>row.stageFile!));
    }
    async function referencedStages(signal?: AbortSignal) {
        return locked(()=>stageReferences(signal),signal);
    }
    async function removeStage(name?: string) {
        if (!isTusStageName(name) || (await stageReferences()).has(name)) return;
        await removeTusStageIfIdle(bound,name,()=>guard());
    }
    async function removePrivate(name?: string) {
        if (!name || !filePattern.test(name)) return;
        try { await (await privateDirectory(bound,false)).removeEntry(name); } catch { /* missing/evicted */ }
    }
    async function save(receipt: TusReceipt, ciphertext?: Blob, signal?: AbortSignal) {
        assertReceipt(receipt);
        return locked(async () => {
            await authorize(signal);
            if (ciphertext) {
                if (!receipt.encrypted) throw new Error('Plaintext source persistence is not allowed');
                await tusCiphertextHeader(ciphertext);
                if (ciphertext.size !== receipt.length) throw new Error('Upload source does not match');
                // Only an exact, just-registered immutable ciphertext Blob
                // may reuse its already-completed pre-copy verification.
                // All other sources are fully verified before persistence.
                if (ciphertext.size <= TUS_RECOVERY_OPFS_THRESHOLD || !takeRegisteredTusSource(receipt,ciphertext))
                    await verifyTusSource(receipt,ciphertext,() => guard(signal),signal);
            }
            const previous = await read(receipt,signal);
            // Do not overwrite another tab's retained exact ciphertext with a
            // metadata-only record, or replace a receipt with a different digest.
            if (previous && (!validTusReceipt(previous.receipt) || !sameTusScope(previous.receipt.scope,bound) || previous.receipt.id !== receipt.id || previous.receipt.sha256 !== receipt.sha256 || previous.receipt.length !== receipt.length ||
                previous.receipt.encrypted !== receipt.encrypted)) throw new Error('Upload source does not match');
            if (previous && !ciphertext) return;
            const safe = projectReceipt(receipt,bound);
            const row: Stored = { key:key(bound,receipt.id), receipt:safe };
            let persistedSource: Blob | undefined;
            if (ciphertext && ciphertext.size > TUS_RECOVERY_OPFS_THRESHOLD) {
                // In-place promotion: no move(), no second writer, no quota
                // reservation for duplicate bytes. The exact immutable Blob
                // has already been fully verified (or registration-bound).
                const adopted = await adoptTusStage(bound,ciphertext,async name=>{
                    guard(signal);
                    // Never let one stage become the owner of two receipts.
                    if ((await stageReferences(signal)).has(name)) throw new Error('Transfer staging already referenced');
                    row.stageFile=name;
                    await transaction('readwrite',store=>store.put(row),signal);
                });
                if (adopted) {
                    if (belongsTo(previous?.privateFile,receipt.id)) await removePrivate(previous.privateFile);
                    await removeStage(previous?.stageFile);
                    guard(signal);
                    return ciphertext;
                }

                // Large ciphertext uses a new private file, then an atomic IDB
                // pointer. No large ArrayBuffer and no plaintext persistence.
                const estimate = await navigator.storage.estimate();
                if (estimate.quota !== undefined && estimate.usage !== undefined &&
                    estimate.quota - estimate.usage < ciphertext.size) throw new Error('Transfer recovery quota exceeded');
                guard(signal);
                const dir = await privateDirectory(bound,true);
                const name = receipt.id + '-' + crypto.randomUUID();
                const handle = await dir.getFileHandle(name,{create:true});
                try {
                    const writer = await handle.createWritable();
                    try {
                        for (let offset=0;offset<ciphertext.size;offset+=1024*1024) {
                            guard(signal);
                            await writer.write(ciphertext.slice(offset,offset+1024*1024));
                        }
                        guard(signal);
                        await writer.close();
                    } catch (error) { await writer.abort().catch(()=>{}); throw error; }
                    const snapshot = await handle.getFile();
                    await tusCiphertextHeader(snapshot);
                    await verifyTusSource(receipt,snapshot,() => guard(signal),signal);
                    persistedSource = snapshot;
                    row.privateFile = name;
                } catch (error) { await removePrivate(name); throw error; }
            } else if (ciphertext) { row.ciphertext = ciphertext; persistedSource = ciphertext; }
            // Do not remove a newly written file on an ambiguous transaction
            // outcome: it may be referenced. A later scoped orphan sweep handles it.
            await transaction('readwrite',store => store.put(row),signal);
            if (belongsTo(previous?.privateFile,receipt.id)) await removePrivate(previous.privateFile);
            await removeStage(previous?.stageFile);
            guard(signal);
            return persistedSource;
        },signal);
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
            return rows.filter(row => validTusReceipt(row.receipt) && sameTusScope(row.receipt.scope,bound) && row.key === key(bound,row.receipt.id)).map(row => projectReceipt(row.receipt,bound));
        });
    }
    async function source(receipt: TusReceipt, signal?: AbortSignal): Promise<Blob | undefined> {
        assertReceipt(receipt);
        return locked(async () => {
            const row = await read(receipt,signal);
            if (!row || !receipt.encrypted || !validTusReceipt(row.receipt) || !sameTusScope(row.receipt.scope,bound) || row.receipt.sha256 !== receipt.sha256 || row.receipt.length !== receipt.length || row.receipt.id !== receipt.id || !row.receipt.encrypted) return undefined;
            let ciphertext = row.ciphertext;
            if (row.privateFile) {
                if (!belongsTo(row.privateFile,receipt.id)) return undefined;
                try { ciphertext = await (await (await privateDirectory(bound,false)).getFileHandle(row.privateFile)).getFile(); }
                catch { return undefined; }
            }
            if (row.stageFile) {
                if (!isTusStageName(row.stageFile) || row.privateFile || row.ciphertext) return undefined;
                // Validate exclusivity: a corrupted duplicate pointer is not
                // a valid recovery source. Deletion also respects all refs.
                const prefix=bound.instance+':'+bound.account+':';
                const rows=await transaction<Stored[]>('readonly',store=>store.getAll(IDBKeyRange.bound(prefix,prefix+'\uffff')),signal);
                if (rows.filter(item=>item.stageFile===row.stageFile).length!==1) return undefined;
                try {ciphertext=await readTusStage(bound,row.stageFile);} catch {return undefined;}
            }
            if (!ciphertext) return undefined;
            await tusCiphertextHeader(ciphertext);
            await verifyTusSource(receipt,ciphertext,() => guard(signal),signal);
            guard(signal);
            return ciphertext;
        },signal);
    }
    async function remove(receipt: TusReceipt) {
        assertReceipt(receipt);
        return locked(async () => {
            const row = await read(receipt);
            await transaction('readwrite',store => store.delete(key(bound,receipt.id)));
            if (belongsTo(row?.privateFile,receipt.id)) await removePrivate(row.privateFile);
            await removeStage(row?.stageFile);
        });
    }
    async function eraseForLogout(signal: AbortSignal) {
        const prefix = bound.instance + ':' + bound.account + ':';
        const rows = await locked(()=>transaction<Stored[]>('readonly',store =>
            store.getAll(IDBKeyRange.bound(prefix,prefix+'\uffff')),signal),signal);
        // Never hold the storage lock while waiting for the receipt lock:
        // ingress/cleanup take the receipt lock first. The logout fence
        // prevents this account's other tabs from creating new recovery rows.
        for (const row of rows) {
            guard(signal);
            if (typeof row.key !== 'string' || !row.key.startsWith(prefix)) continue;
            const id = row.key.slice(prefix.length);
            const erase = () => locked(()=>transaction('readwrite',store=>store.delete(row.key),signal),signal);
            if (new RegExp('^'+uuid+'$','i').test(id))
                await navigator.locks.request('roxifile-tus:'+bound.account+':'+id,{signal},erase);
            else await erase();
        }
        // Scope-private directory only. Strictly propagate real deletion
        // failures, so logout does not claim that recovery was erased.
        await locked(async()=>{
            guard(signal);
            if (!navigator.storage?.getDirectory) {
                if (rows.some(row=>row.privateFile || row.stageFile)) throw new Error('Transfer recovery storage unavailable');
                return;
            }
            try {
                const root = await navigator.storage.getDirectory();
                const parent = await root.getDirectoryHandle(database);
                guard(signal);
                await parent.removeEntry(bound.instance+'-'+bound.account,{recursive:true});
            } catch (error) {
                if (!(error instanceof DOMException && error.name === 'NotFoundError')) throw error;
            }
            guard(signal);
        },signal);
    }
    return { save, list, source, remove, eraseForLogout, referencedStages };
}

/** Internal logout operation; the caller must hold the account logout fence. */
export async function eraseTusRecoveryOnLogout(scope: OfflineScope, check: () => void, signal: AbortSignal) {
    check();
    if (!globalThis.indexedDB) throw new Error('Transfer recovery storage unavailable');
    await openRecovery(scope,check,async()=>check()).eraseForLogout(signal);
}

export async function referencedTusStagesOnLogout(scope: OfflineScope,check:()=>void,signal:AbortSignal) {
    return openRecovery(scope,check,async()=>check()).referencedStages(signal);
}

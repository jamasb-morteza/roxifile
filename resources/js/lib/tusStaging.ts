import { validScope, type OfflineScope } from './browserStorageAccount.ts';

const directory = 'roxifile-tus-staging-v1';
const filename = /^stage-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const age = 24 * 60 * 60 * 1000;
const scopeName = (scope: OfflineScope) => scope.instance + '-' + scope.account;
const scopeLock = (scope: OfflineScope) => directory + ':' + scopeName(scope);
const fileLock = (scope: OfflineScope, name: string) => scopeLock(scope) + ':' + name;
type Ownership = {scope: OfflineScope; check: () => void};
export type TusStagingOwnership = Ownership;
type Sink = {write: (bytes: Uint8Array<ArrayBuffer>) => Promise<void>; finish: () => Promise<Blob>; dispose: () => Promise<void>};

async function folder(scope: OfflineScope, create: boolean) {
    const root = await navigator.storage.getDirectory();
    const parent = await root.getDirectoryHandle(directory,{create});
    return parent.getDirectoryHandle(scopeName(scope),{create});
}
function missing(error: unknown) { return error instanceof DOMException && error.name === 'NotFoundError'; }

/** The two locks are held until the Blob's consumer disposes it, or the tab dies. */
export async function createTusStaging(ownership: Ownership, signal?: AbortSignal): Promise<Sink> {
    if (!validScope(ownership.scope) || !navigator.locks) throw new Error('Transfer staging unavailable');
    const scope = {...ownership.scope};
    const check = () => {signal?.throwIfAborted(); ownership.check(); signal?.throwIfAborted();};
    check();
    const name = 'stage-' + crypto.randomUUID();
    let ready!: (sink: Sink) => void;
    let reject!: (error: unknown) => void;
    const result = new Promise<Sink>((resolve,fail) => { ready=resolve; reject=fail; });
    const task = navigator.locks.request(scopeLock(scope),{mode:'shared',...(signal ? {signal} : {})},async () => {
        check();
        await navigator.locks.request(fileLock(scope,name),async () => {
            check();
            const dir = await folder(scope,true);
            check();
            const handle = await dir.getFileHandle(name,{create:true});
            let writer: FileSystemWritableFileStream | undefined;
            try {
                check();
                writer = await handle.createWritable();
                check();
            } catch (error) {
                await writer?.abort().catch(()=>{});
                await dir.removeEntry(name).catch(()=>{});
                throw error;
            }
            const stream = writer;
            let release!: () => void;
            const held = new Promise<void>(resolve => {release=resolve;});
            let closed = false;
            let disposing: Promise<void> | undefined;
            ready({
                write: async bytes => {check(); await stream.write(bytes); check();},
                finish: async () => {check(); await stream.close(); closed=true; check(); const snapshot=await handle.getFile(); check(); return snapshot;},
                dispose: () => disposing ??= (async () => {
                    try {
                        if (!closed) await stream.abort().catch(()=>{});
                        await dir.removeEntry(name).catch(()=>{});
                    } finally {release();}
                })(),
            });
            await held;
        });
    });
    void task.catch(reject);
    return result;
}

/** Never age out a live file, including a slow reader or paused upload. */
export async function collectTusStaging(ownership: Ownership, now = Date.now()): Promise<number> {
    if (!validScope(ownership.scope) || !navigator.locks || !navigator.storage?.getDirectory) return 0;
    const scope = {...ownership.scope};
    ownership.check();
    return navigator.locks.request(scopeLock(scope),{mode:'shared',ifAvailable:true},async lock => {
        if (!lock) return 0;
        ownership.check();
        let dir: FileSystemDirectoryHandle;
        try {dir = await folder(scope,false);} catch (error) {if (missing(error)) return 0; throw error;}
        let removed = 0;
        const entries = dir as FileSystemDirectoryHandle & {values(): AsyncIterable<FileSystemHandle>};
        for await (const entry of entries.values()) {
            ownership.check();
            if (entry.kind !== 'file' || !filename.test(entry.name)) continue;
            await navigator.locks.request(fileLock(scope,entry.name),{ifAvailable:true},async file => {
                if (!file) return;
                ownership.check();
                try {
                    const snapshot = await (entry as FileSystemFileHandle).getFile();
                    if (snapshot.lastModified > now - age) return;
                    ownership.check();
                    await dir.removeEntry(entry.name);
                    removed++;
                } catch (error) {if (!missing(error)) throw error;}
            });
            if (removed >= 64) break;
        }
        return removed;
    });
}

/** Logout holds the exclusive scope fence; unlike GC it may erase fresh orphans. */
export async function clearTusStaging(ownership: Ownership, signal: AbortSignal): Promise<void> {
    if (!validScope(ownership.scope)) throw new Error('Transfer scope unavailable');
    ownership.check();
    if (!navigator.storage?.getDirectory) return;
    if (!navigator.locks) throw new Error('Transfer staging unavailable');
    const scope = {...ownership.scope};
    await navigator.locks.request(scopeLock(scope),{signal},async () => {
        ownership.check();
        signal.throwIfAborted();
        try {
            const root = await navigator.storage.getDirectory();
            const parent = await root.getDirectoryHandle(directory);
            ownership.check();
            signal.throwIfAborted();
            await parent.removeEntry(scopeName(scope),{recursive:true});
        } catch (error) {if (!missing(error)) throw error;}
    });
}

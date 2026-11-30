// Browser-only synthetic benchmark. Native IndexedDB and OPFS; only the first
// 32 snapshots have real backing bytes. Never benchmark a user's profile.
export async function benchmarkOfflineCatalog() {
    const workflow = await import('/resources/js/lib/browserDownloads.ts');
    const pins = await import('/resources/js/lib/offlinePinState.ts');
    const account = 987654;
    workflow.setBrowserAccount(account);
    const snapshot = {
        name: 'benchmark.bin',
        mime_type: 'application/octet-stream',
        size: 5,
        directory_path: '',
        description: null,
        tags: [],
    };
    const signal = new AbortController().signal;
    const save = (id) =>
        workflow.saveBrowserCopy(
            account,
            { ...snapshot, id },
            new Response('hello'),
            signal,
            () => {},
            'opfs',
        );
    const median = async (fn) => {
        const samples = [];
        await fn();
        for (let i = 0; i < 5; i++) {
            const start = performance.now();
            await fn();
            samples.push(performance.now() - start);
        }
        return Number(samples.sort((a, b) => a - b)[2].toFixed(2));
    };
    const persist = Object.getOwnPropertyDescriptor(
        navigator.storage,
        'persist',
    );
    Object.defineProperty(navigator.storage, 'persist', {
        configurable: true,
        value: async () => false,
    });
    try {
        for (let id = 1; id <= 32; id++) await save(id);
        const real = await workflow.listBrowserCopies(account);
        const db = await new Promise((resolve, reject) => {
            const request = indexedDB.open('roxifile-browser-downloads', 3);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        const addRows = async (from, to) => {
            for (let start = from; start <= to; start += 1000) {
                await new Promise((resolve, reject) => {
                    const tx = db.transaction('driverCopies', 'readwrite');
                    const store = tx.objectStore('driverCopies');
                    for (let id = start; id <= Math.min(start + 999, to); id++)
                        store.put({
                            ...real[0],
                            id,
                            path: crypto.randomUUID(),
                            health: undefined,
                            available: undefined,
                        });
                    tx.oncomplete = resolve;
                    tx.onabort = tx.onerror = () => reject(tx.error);
                });
            }
        };
        const selected = new Set(real.map((row) => row.id));
        let previous = 32;
        const results = [];
        try {
            for (const count of [1000, 10000, 50000]) {
                const seedStart = performance.now();
                await addRows(previous + 1, count);
                previous = count;
                const seedMs = performance.now() - seedStart;
                const metadataMs = await median(async () => {
                    const rows = await workflow.listBrowserCopies(
                        account,
                        new Set(),
                    );
                    if (rows.length !== count)
                        throw Error('Unexpected catalog length');
                });
                const selected32Ms = await median(async () => {
                    const rows = await workflow.listBrowserCopies(
                        account,
                        selected,
                    );
                    if (
                        rows.length !== count ||
                        rows.filter((row) => row.available).length !== 32
                    )
                        throw Error('Unexpected selected availability');
                });
                const exactReadMs = await median(async () => {
                    if (
                        (await (
                            await workflow.readBrowserCopy(account, 1)
                        ).text()) !== 'hello'
                    )
                        throw Error('Wrong copy');
                });
                const unlimitedReplaceMs = await median(() => save(1));
                await pins.setPinBudget(account, 1000000000);
                const budgetReplaceMs = await median(() => save(1));
                await pins.setPinBudget(account, null);
                results.push({
                    count,
                    seedMs: Number(seedMs.toFixed(2)),
                    metadataMs,
                    selected32Ms,
                    exactReadMs,
                    unlimitedReplaceMs,
                    budgetReplaceMs,
                });
            }
        } finally {
            // The other benchmark data has no physical files; delete it in a
            // single native transaction rather than testing 50k deletions.
            try {
                await new Promise((resolve, reject) => {
                    const tx = db.transaction('driverCopies', 'readwrite');
                    tx.objectStore('driverCopies').delete(
                        IDBKeyRange.bound(
                            [account, 33],
                            [account, []],
                            false,
                            true,
                        ),
                    );
                    tx.oncomplete = resolve;
                    tx.onabort = tx.onerror = () => reject(tx.error);
                });
            } finally {
                db.close();
            }
        }
        return results;
    } finally {
        if (persist)
            Object.defineProperty(navigator.storage, 'persist', persist);
        else delete navigator.storage.persist;
        await workflow.logoutBrowserCopies(account);
    }
}

// Large standard digest, real browser Blob, OPFS readback and mismatch rejection.
export async function verifyLargeOfflineChecksum(expected) {
    const w = await import('/resources/js/lib/browserDownloads.ts');
    const { sha256OfflineFile } =
        await import('/resources/js/lib/offlineSha256.ts');
    const chunk = new Uint8Array(1024 * 1024).fill(97);
    const blob = new Blob([...Array(33).fill(chunk), new Uint8Array([255])]);
    let maxSlice = 0;
    const start = performance.now();
    const digest = await sha256OfflineFile(
        {
            size: blob.size,
            arrayBuffer() {
                throw Error('Whole-file read forbidden');
            },
            slice(from, to) {
                maxSlice = Math.max(maxSlice, to - from);
                return blob.slice(from, to);
            },
        },
        () => {},
    );
    const hashMs = performance.now() - start;
    if (digest !== expected) throw Error('Standard SHA-256 mismatch');
    const account = 987653;
    w.setBrowserAccount(account);
    const snapshot = {
        id: 1,
        name: 'large.bin',
        mime_type: 'application/octet-stream',
        size: blob.size,
        directory_path: '',
        description: null,
        tags: [],
        checksum: expected,
    };
    const signal = new AbortController().signal;
    try {
        const saveStart = performance.now();
        await w.saveBrowserCopy(
            account,
            snapshot,
            new Response(blob),
            signal,
            () => {},
            'opfs',
        );
        const saveMs = performance.now() - saveStart;
        const row = (await w.listBrowserCopies(account))[0];
        const bad = new Blob([...Array(33).fill(chunk), new Uint8Array([254])]);
        let rejected = false;
        try {
            await w.saveBrowserCopy(
                account,
                snapshot,
                new Response(bad),
                signal,
                () => {},
                'opfs',
            );
        } catch (error) {
            rejected = error.message.includes('server checksum');
        }
        const latest = (await w.listBrowserCopies(account))[0];
        if (
            !rejected ||
            latest.path !== row.path ||
            latest.fingerprint !== 'sha256:' + expected ||
            latest.checksum !== expected ||
            !latest.available
        )
            throw Error('Checksum replacement was not safely rejected');
        return {
            bytes: blob.size,
            maxSlice,
            hashMs: Number(hashMs.toFixed(2)),
            saveMs: Number(saveMs.toFixed(2)),
        };
    } finally {
        await w.logoutBrowserCopies(account);
    }
}

// Optional full native scan: every row refers to its own real zero-byte OPFS
// file, so the result isolates file-open/metadata/hash overhead from I/O size.
// Run incrementally at the three library sizes to avoid repeated seeding.
export async function benchmarkFullOfflineScan(count) {
    const w = await import('/resources/js/lib/browserDownloads.ts');
    const account = 987652;
    w.setBrowserAccount(account);
    const root = await navigator.storage.getDirectory();
    const folder = await (
        await root.getDirectoryHandle('roxifile-browser-copies', {
            create: true,
        })
    ).getDirectoryHandle(String(account), { create: true });
    const db = await new Promise((resolve, reject) => {
        const request = indexedDB.open('roxifile-browser-downloads', 3);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
    const range = IDBKeyRange.bound([account], [account, []], false, true);
    try {
        const previous = await new Promise((resolve, reject) => {
            const request = db
                .transaction('driverCopies', 'readonly')
                .objectStore('driverCopies')
                .count(range);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        const seedStart = performance.now();
        const checksum =
            'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
        const template = w.sanitizeBrowserSnapshot({
            id: 1,
            name: 'empty.bin',
            mime_type: 'application/octet-stream',
            size: 0,
            checksum,
            directory_path: '',
            description: null,
            tags: [],
        });
        for (let start = previous + 1; start <= count; start += 1000) {
            const end = Math.min(start + 999, count);
            const rows = [];
            let next = start;
            // Bound native file creation concurrency and the metadata batch.
            await Promise.all(
                Array.from({ length: 8 }, async () => {
                    while (next <= end) {
                        const id = next++;
                        const path = crypto.randomUUID();
                        await folder.getFileHandle(path, { create: true });
                        rows.push({
                            ...template,
                            id,
                            path,
                            account,
                            storage_driver: 'opfs',
                            fingerprint: 'sha256:' + checksum,
                            saved_at: '2026-11-30T00:00:00.000Z',
                            original_missing: false,
                        });
                    }
                }),
            );
            await new Promise((resolve, reject) => {
                const tx = db.transaction('driverCopies', 'readwrite');
                const store = tx.objectStore('driverCopies');
                for (const row of rows) store.add(row);
                tx.oncomplete = resolve;
                tx.onabort = tx.onerror = () => reject(tx.error);
            });
        }
        const seedMs = performance.now() - seedStart;
        const scanStart = performance.now();
        const rows = await w.listBrowserCopies(account);
        const scanMs = performance.now() - scanStart;
        if (rows.length !== count || rows.some((row) => row.health !== 'ready'))
            throw Error('Native full scan did not verify every file');
        return {
            count,
            seedMs: Number(seedMs.toFixed(2)),
            scanMs: Number(scanMs.toFixed(2)),
            verified: rows.length,
        };
    } finally {
        db.close();
    }
}

export async function clearFullOfflineScan() {
    const w = await import('/resources/js/lib/browserDownloads.ts');
    const account = 987652;
    w.setBrowserAccount(account);
    const db = await new Promise((resolve, reject) => {
        const request = indexedDB.open('roxifile-browser-downloads', 3);
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
    try {
        await new Promise((resolve, reject) => {
            const tx = db.transaction('driverCopies', 'readwrite');
            tx.objectStore('driverCopies').delete(
                IDBKeyRange.bound([account], [account, []], false, true),
            );
            tx.oncomplete = resolve;
            tx.onabort = tx.onerror = () => reject(tx.error);
        });
    } finally {
        db.close();
    }
    await w.logoutBrowserCopies(account);
}

// Compare opaque stored bytes with bounded memory, without decrypting them.
// This establishes equality to the saved source, not authenticity to Telegram.
export async function equalOfflineBytes(
    source: Blob,
    destination: Blob,
    check: () => void,
    progress: (bytes: number) => void,
): Promise<boolean> {
    check();
    if (source.size !== destination.size) return false;
    const chunkSize = 1024 * 1024;
    for (let offset = 0; offset < source.size; offset += chunkSize) {
        check();
        const end = Math.min(offset + chunkSize, source.size);
        const [left, right] = await Promise.all([
            source.slice(offset, end).arrayBuffer(),
            destination.slice(offset, end).arrayBuffer(),
        ]);
        check();
        const a = new Uint8Array(left);
        const b = new Uint8Array(right);
        if (a.length !== end - offset || b.length !== a.length) return false;
        for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return false;
        progress(end);
        check();
    }
    return true;
}

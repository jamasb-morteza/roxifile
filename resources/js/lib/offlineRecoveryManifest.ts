import { sha256OfflineFile } from './offlineSha256.ts';

// The recovery code is a separate high-entropy capability. Never store it in
// the external directory, send it to a server, or use it as a vault password.
export const managedCopyPath =
    /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
export const recoveryManifestLimit = 16 * 1024 * 1024;
const encoder = new TextEncoder();
const legacyMagic = encoder.encode('ROXIR001');
const scopedMagic = encoder.encode('ROXIR002');
const hex = (bytes: Uint8Array) =>
    Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
export type RecoveryBinding = {
    id: string;
    secret: string;
    scope?: string;
    trustedDigest?: string;
    pending?: { previous: string | null; digest: string };
};
export type RecoveryCode = RecoveryBinding & { directory: string };

export function createRecoveryCode(directory: string): string {
    if (!managedCopyPath.test(directory))
        throw new Error('Invalid recovery directory.');
    return [
        'roxifile-recovery-v1',
        directory,
        crypto.randomUUID(),
        hex(crypto.getRandomValues(new Uint8Array(32))),
    ].join('.');
}

export function parseRecoveryCode(code: string): RecoveryCode {
    const [version, directory, id, secret, ...extra] = code.trim().split('.');
    if (
        version !== 'roxifile-recovery-v1' ||
        !managedCopyPath.test(directory ?? '') ||
        !managedCopyPath.test(id ?? '') ||
        !/^[0-9a-f]{64}$/.test(secret ?? '') ||
        extra.length
    )
        throw new Error('Invalid offline recovery code.');
    return { directory, id, secret };
}

export function recoveryManifestName(binding: RecoveryBinding): string {
    if (!managedCopyPath.test(binding.id))
        throw new Error('Invalid offline recovery code.');
    return 'roxifile-recovery-' + binding.id + '.bin';
}

async function recoveryKey(binding: RecoveryBinding): Promise<CryptoKey> {
    if (!/^[0-9a-f]{64}$/.test(binding.secret))
        throw new Error('Invalid offline recovery code.');
    return crypto.subtle.importKey(
        'raw',
        Uint8Array.from(binding.secret.match(/../g)!, (byte) =>
            parseInt(byte, 16),
        ),
        'AES-GCM',
        false,
        ['encrypt', 'decrypt'],
    );
}

function associatedData(
    account: number,
    directory: string,
    binding: RecoveryBinding,
): Uint8Array<ArrayBuffer> {
    // Origin includes scheme/host/port, and the secret is unique per binding.
    const origin = globalThis.location?.origin;
    if (
        !origin ||
        origin === 'null' ||
        !Number.isSafeInteger(account) ||
        account < 1 ||
        !managedCopyPath.test(directory)
    )
        throw new Error('Invalid offline recovery scope.');
    return encoder.encode(
        JSON.stringify([
            binding.scope ? 'roxifile-recovery-v2' : 'roxifile-recovery-v1',
            origin,
            account,
            directory,
            binding.id,
            ...(binding.scope ? [binding.scope] : []),
        ]),
    );
}

export async function sealRecoveryManifest(
    account: number,
    directory: string,
    binding: RecoveryBinding,
    records: unknown[],
): Promise<Blob> {
    const payload = encoder.encode(
        JSON.stringify({ version: binding.scope ? 2 : 1, records }),
    );
    if (payload.length > recoveryManifestLimit)
        throw new Error('Offline recovery manifest is too large.');
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const encrypted = await crypto.subtle.encrypt(
        {
            name: 'AES-GCM',
            iv,
            additionalData: associatedData(account, directory, binding),
        },
        await recoveryKey(binding),
        payload,
    );
    return new Blob([binding.scope ? scopedMagic : legacyMagic, iv, encrypted]);
}

export async function openRecoveryManifest(
    account: number,
    directory: string,
    binding: RecoveryBinding,
    file: Blob,
): Promise<unknown[]> {
    if (file.size < 36 || file.size > recoveryManifestLimit + 36)
        throw new Error('Invalid offline recovery manifest.');
    try {
        const bytes = new Uint8Array(await file.arrayBuffer());
        const magic = binding.scope ? scopedMagic : legacyMagic;
        if (!magic.every((byte, index) => bytes[index] === byte))
            throw new Error('Unknown manifest version');
        const clear = await crypto.subtle.decrypt(
            {
                name: 'AES-GCM',
                iv: bytes.slice(8, 20),
                additionalData: associatedData(account, directory, binding),
            },
            await recoveryKey(binding),
            bytes.slice(20),
        );
        const payload = JSON.parse(
            new TextDecoder('utf-8', { fatal: true }).decode(clear),
        );
        if (
            payload?.version !== (binding.scope ? 2 : 1) ||
            !Array.isArray(payload.records) ||
            payload.records.length > 100000
        )
            throw new Error('Invalid manifest records');
        return payload.records;
    } catch {
        throw new Error(
            'Offline recovery manifest could not be authenticated.',
        );
    }
}

// Domain-separated SHA-256 chain over fixed 1 MiB chunks, including length.
// Not a standard full-file SHA-256, but covers every byte with bounded memory.
export async function offlineFingerprint(
    file: Blob,
    check: () => void,
): Promise<string> {
    const chunk = 1024 * 1024;
    let state = new Uint8Array(
        await crypto.subtle.digest(
            'SHA-256',
            encoder.encode('roxifile-fingerprint-v1:' + file.size),
        ),
    );
    for (let offset = 0; offset < file.size; offset += chunk) {
        check();
        const bytes = new Uint8Array(
            await file.slice(offset, offset + chunk).arrayBuffer(),
        );
        check();
        if (bytes.length !== Math.min(chunk, file.size - offset))
            throw new Error('Offline file changed during verification.');
        const input = new Uint8Array(state.length + bytes.length);
        input.set(state);
        input.set(bytes, state.length);
        state = new Uint8Array(await crypto.subtle.digest('SHA-256', input));
    }
    check();
    return 'v1:' + hex(state);
}
export const validOfflineFingerprint = (value: unknown): value is string =>
    typeof value === 'string' && /^(v1|sha256):[0-9a-f]{64}$/.test(value);

// Preserve old manifest/catalog fingerprints without reinterpreting their bytes.
export async function fingerprintFor(
    file: Blob,
    expected: string | undefined,
    check: () => void,
): Promise<string> {
    return expected?.startsWith('sha256:')
        ? 'sha256:' + (await sha256OfflineFile(file, check))
        : offlineFingerprint(file, check);
}

export async function fingerprintWithChecksum(
    file: Blob,
    checksum: string | null | undefined,
    check: () => void,
): Promise<string> {
    if (!checksum) return offlineFingerprint(file, check);
    const actual = await sha256OfflineFile(file, check);
    if (actual !== checksum)
        throw new Error('Downloaded bytes do not match the server checksum.');
    return 'sha256:' + actual;
}

// The manifest is bounded to 16 MiB, so standard SHA-256 is safe here.
export async function recoveryManifestDigest(file: Blob): Promise<string> {
    if (file.size < 36 || file.size > recoveryManifestLimit + 36)
        throw new Error('Invalid offline recovery manifest.');
    return hex(
        new Uint8Array(
            await crypto.subtle.digest('SHA-256', await file.arrayBuffer()),
        ),
    );
}

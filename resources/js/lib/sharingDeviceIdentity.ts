import {
    createSharingDeviceKey,
    sharingDeviceFingerprint,
} from './contentsEncryption.ts';

export type LocalSharingDevice = {
    scope: string;
    fingerprint: string;
    name: string;
    publicKey: CryptoKey;
    privateKey: CryptoKey;
};

export type DeviceChallenge = { challenge_id: string; ciphertext: string };

const databaseName = 'roxifile-sharing-device-keys';
const storeName = 'devices';
const validDigest = (value: unknown): boolean =>
    typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);

function validateScope(scope: string): void {
    if (!validDigest(scope)) throw new Error('Sharing device account changed.');
}

function encode(bytes: Uint8Array): string {
    return btoa(String.fromCharCode(...bytes));
}

async function openDatabase(): Promise<IDBDatabase> {
    if (
        !globalThis.isSecureContext ||
        !globalThis.indexedDB ||
        !globalThis.crypto?.subtle
    ) {
        throw new Error('Sharing device storage is unavailable.');
    }
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(databaseName, 1);
        request.onupgradeneeded = () => {
            const store = request.result.createObjectStore(storeName, {
                keyPath: ['scope', 'fingerprint'],
            });
            store.createIndex('scope', 'scope');
        };
        request.onerror = () => reject(request.error);
        request.onblocked = () =>
            reject(new Error('Sharing device storage is unavailable.'));
        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => db.close();
            resolve(db);
        };
    });
}

async function transaction<T>(
    mode: IDBTransactionMode,
    operation: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await openDatabase();
    try {
        return await new Promise<T>((resolve, reject) => {
            const tx = db.transaction(storeName, mode);
            const request = operation(tx.objectStore(storeName));
            tx.oncomplete = () => resolve(request.result);
            tx.onabort = () =>
                reject(
                    tx.error ??
                        new Error('Sharing device storage is unavailable.'),
                );
            tx.onerror = () => reject(tx.error ?? request.error);
        });
    } finally {
        db.close();
    }
}

async function validateDevice(
    device: LocalSharingDevice,
    scope: string,
): Promise<void> {
    if (
        device.scope !== scope ||
        !validDigest(device.fingerprint) ||
        device.privateKey.type !== 'private' ||
        device.privateKey.extractable ||
        device.privateKey.algorithm.name !== 'RSA-OAEP' ||
        (device.privateKey.algorithm as RsaHashedKeyAlgorithm).hash?.name !==
            'SHA-256' ||
        (device.privateKey.algorithm as RsaHashedKeyAlgorithm).modulusLength !==
            3072 ||
        !device.privateKey.usages.includes('unwrapKey') ||
        (await sharingDeviceFingerprint(device.publicKey)) !==
            device.fingerprint
    ) {
        throw new Error('Sharing device key is invalid.');
    }
}

export async function localSharingDevices(
    scope: string,
): Promise<LocalSharingDevice[]> {
    validateScope(scope);
    const rows = (await transaction('readonly', (store) =>
        store.index('scope').getAll(scope),
    )) as LocalSharingDevice[];
    const valid = [];
    for (const row of rows) {
        await validateDevice(row, scope);
        valid.push(row);
    }
    return valid;
}

/** Persist before enrollment so a lost server response never loses the private key. */
export async function createLocalSharingDevice(
    scope: string,
    name: string,
): Promise<LocalSharingDevice> {
    validateScope(scope);
    const keys = await createSharingDeviceKey();
    const device = {
        ...keys,
        scope,
        name,
        fingerprint: await sharingDeviceFingerprint(keys.publicKey),
    };
    await validateDevice(device, scope);
    await transaction('readwrite', (store) => store.add(device));
    return device;
}

export async function forgetLocalSharingDevice(
    scope: string,
    fingerprint: string,
): Promise<void> {
    validateScope(scope);
    if (!validDigest(fingerprint))
        throw new Error('Sharing device key is invalid.');
    await transaction('readwrite', (store) =>
        store.delete([scope, fingerprint]),
    );
}

export async function sharingDevicePublicKey(
    device: LocalSharingDevice,
    scope: string,
): Promise<string> {
    await validateDevice(device, scope);
    return encode(
        new Uint8Array(await crypto.subtle.exportKey('spki', device.publicKey)),
    );
}

/** Enrollment uses OAEP's empty label; file-key wraps use a distinct nonempty label. */
export async function proveSharingDevice(
    device: LocalSharingDevice,
    scope: string,
    challenge: DeviceChallenge,
): Promise<string> {
    await validateDevice(device, scope);
    if (
        typeof challenge.challenge_id !== 'string' ||
        !/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(
            challenge.challenge_id,
        ) ||
        typeof challenge.ciphertext !== 'string' ||
        challenge.ciphertext.length !== 512
    ) {
        throw new Error('Invalid sharing device challenge.');
    }
    const bytes = Uint8Array.from(atob(challenge.ciphertext), (char) =>
        char.charCodeAt(0),
    );
    if (bytes.length !== 384 || encode(bytes) !== challenge.ciphertext) {
        throw new Error('Invalid sharing device challenge.');
    }
    const proofKey = await crypto.subtle.unwrapKey(
        'raw',
        bytes,
        device.privateKey,
        { name: 'RSA-OAEP' },
        { name: 'HMAC', hash: 'SHA-256', length: 256 },
        false,
        ['sign'],
    );
    const message = new TextEncoder().encode(
        `roxifile:device-enrollment:v1:${challenge.challenge_id}:${scope}:${device.fingerprint}`,
    );
    const proof = new Uint8Array(
        await crypto.subtle.sign('HMAC', proofKey, message),
    );
    return Array.from(proof, (byte) => byte.toString(16).padStart(2, '0')).join(
        '',
    );
}

/** Experimental Phase C: a new challenge is needed for each exact grant operation.
 * The current recipient fingerprint must come from the independently verified grant,
 * not from the challenge response. This is intentionally not used by production UI. */
export async function proveEncryptedGrant(
    device: LocalSharingDevice,
    scope: string,
    grantId: string,
    operation: 'prepare' | 'status' | 'key' | 'download',
    expectedFingerprint: string,
    challenge: DeviceChallenge,
): Promise<string> {
    await validateDevice(device, scope);
    const uuid =
        /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
    if (
        device.fingerprint !== expectedFingerprint ||
        !uuid.test(grantId) ||
        !uuid.test(challenge.challenge_id) ||
        !['prepare', 'status', 'key', 'download'].includes(operation) ||
        typeof challenge.ciphertext !== 'string' ||
        challenge.ciphertext.length !== 512
    ) {
        throw new Error('Invalid encrypted grant challenge.');
    }
    const bytes = Uint8Array.from(atob(challenge.ciphertext), (char) =>
        char.charCodeAt(0),
    );
    if (bytes.length !== 384 || encode(bytes) !== challenge.ciphertext)
        throw new Error('Invalid encrypted grant challenge.');
    const key = await crypto.subtle.unwrapKey(
        'raw',
        bytes,
        device.privateKey,
        { name: 'RSA-OAEP' },
        { name: 'HMAC', hash: 'SHA-256', length: 256 },
        false,
        ['sign'],
    );
    const message = new TextEncoder().encode(
        `roxifile:encrypted-grant-proof:v1:${grantId}:${challenge.challenge_id}:${operation}:${scope}:${expectedFingerprint}`,
    );
    const proof = new Uint8Array(
        await crypto.subtle.sign('HMAC', key, message),
    );
    return Array.from(proof, (byte) => byte.toString(16).padStart(2, '0')).join(
        '',
    );
}

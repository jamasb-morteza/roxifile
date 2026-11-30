import {
    createContactCard,
    createContactSigningKey,
    validContactDigest,
    verifyContactCard,
} from './sharingContactCrypto.ts';
import type { LocalSharingDevice } from './sharingDeviceIdentity.ts';

export type OwnContactCard = {
    scope: string;
    fingerprint: string;
    jws: string;
    digest: string;
    signingKeys: CryptoKeyPair;
};
export type TrustedContact = {
    scope: string;
    digest: string;
    fingerprint: string;
    userId: number;
    jws: string;
    label: string;
    revoked: boolean;
};

const dbName = 'roxifile-sharing-contact-trust';
function checkScope(scope: string): void {
    if (!validContactDigest(scope))
        throw new Error('Sharing device account changed.');
}
async function database(): Promise<IDBDatabase> {
    if (
        !globalThis.isSecureContext ||
        !globalThis.indexedDB ||
        !globalThis.crypto?.subtle
    )
        throw new Error('Sharing device storage is unavailable.');
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(dbName, 1);
        req.onupgradeneeded = () => {
            req.result
                .createObjectStore('own', { keyPath: ['scope', 'digest'] })
                .createIndex('scope', 'scope');
            req.result
                .createObjectStore('trusted', { keyPath: ['scope', 'digest'] })
                .createIndex('scope', 'scope');
        };
        req.onerror = () => reject(req.error);
        req.onblocked = () =>
            reject(new Error('Sharing device storage is unavailable.'));
        req.onsuccess = () => {
            req.result.onversionchange = () => req.result.close();
            resolve(req.result);
        };
    });
}
async function query<T>(
    storeName: 'own' | 'trusted',
    mode: IDBTransactionMode,
    operation: (store: IDBObjectStore) => IDBRequest<T>,
): Promise<T> {
    const db = await database();
    try {
        return await new Promise<T>((resolve, reject) => {
            const tx = db.transaction(storeName, mode);
            const req = operation(tx.objectStore(storeName));
            tx.oncomplete = () => resolve(req.result);
            tx.onabort = () =>
                reject(
                    tx.error ?? new Error('Sharing contact storage failed.'),
                );
            tx.onerror = () => reject(tx.error ?? req.error);
        });
    } finally {
        db.close();
    }
}
export async function ownContactCards(
    scope: string,
    instance: string,
    userId: number,
): Promise<OwnContactCard[]> {
    checkScope(scope);
    const rows = (await query('own', 'readonly', (store) =>
        store.index('scope').getAll(scope),
    )) as OwnContactCard[];
    for (const row of rows) {
        const card = await verifyContactCard(row.jws, instance, row.digest);
        const expectedPublicKey = new Uint8Array(
            await crypto.subtle.exportKey('spki', card.signingKey),
        );
        if (
            row.scope !== scope ||
            card.userId !== userId ||
            card.fingerprint !== row.fingerprint ||
            row.signingKeys.privateKey.extractable ||
            row.signingKeys.privateKey.type !== 'private' ||
            row.signingKeys.privateKey.algorithm.name !== 'ECDSA' ||
            (row.signingKeys.privateKey.algorithm as EcKeyAlgorithm)
                .namedCurve !== 'P-256' ||
            !row.signingKeys.privateKey.usages.includes('sign') ||
            (await crypto.subtle.exportKey('spki', row.signingKeys.publicKey))
                .byteLength !== expectedPublicKey.byteLength ||
            new Uint8Array(
                await crypto.subtle.exportKey(
                    'spki',
                    row.signingKeys.publicKey,
                ),
            ).some((byte, index) => byte !== expectedPublicKey[index])
        )
            throw new Error('Invalid local contact card.');
    }
    return rows;
}
export async function newOwnContactCard(
    scope: string,
    instance: string,
    userId: number,
    device: LocalSharingDevice,
): Promise<OwnContactCard> {
    checkScope(scope);
    if (device.scope !== scope)
        throw new Error('Sharing device account changed.');
    const signingKeys = await createContactSigningKey();
    const card = await createContactCard(
        instance,
        userId,
        device.publicKey,
        signingKeys,
    );
    if (card.fingerprint !== device.fingerprint)
        throw new Error('Invalid local contact card.');
    const row = {
        scope,
        fingerprint: card.fingerprint,
        jws: card.jws,
        digest: card.digest,
        signingKeys,
    };
    const db = await database();
    try {
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction('own', 'readwrite');
            const store = tx.objectStore('own');
            const req = store.index('scope').getAll(scope);
            req.onsuccess = () => {
                const rows = req.result as OwnContactCard[];
                if (
                    rows.length >= 200 ||
                    rows.filter((old) => old.fingerprint === row.fingerprint)
                        .length >= 25
                ) {
                    tx.abort();
                    return;
                }
                store.add(row);
            };
            tx.oncomplete = () => resolve();
            tx.onabort = () =>
                reject(
                    tx.error ??
                        new Error('Remove an unused local contact card.'),
                );
            tx.onerror = () => reject(tx.error);
        });
    } finally {
        db.close();
    }
    return row;
}
export async function forgetOwnContactCard(
    scope: string,
    digest: string,
): Promise<void> {
    checkScope(scope);
    if (!validContactDigest(digest))
        throw new Error('Invalid local contact card.');
    await query('own', 'readwrite', (store) => store.delete([scope, digest]));
}
export async function trustedContacts(
    scope: string,
    instance: string,
): Promise<TrustedContact[]> {
    checkScope(scope);
    const rows = (await query('trusted', 'readonly', (store) =>
        store.index('scope').getAll(scope),
    )) as TrustedContact[];
    for (const row of rows) {
        const card = await verifyContactCard(row.jws, instance, row.digest);
        if (
            row.scope !== scope ||
            row.userId !== card.userId ||
            row.fingerprint !== card.fingerprint ||
            typeof row.revoked !== 'boolean'
        )
            throw new Error('Invalid trusted contact.');
    }
    return rows;
}

/** Atomic pin: revoked pins are tombstones, replacements for the same RSA device require
 * explicit revocation first, and separate devices of the same recipient are independent. */
export async function pinContact(
    scope: string,
    instance: string,
    selfId: number,
    jws: string,
    independentDigest: string,
    label: string,
): Promise<void> {
    checkScope(scope);
    const card = await verifyContactCard(jws, instance, independentDigest);
    if (card.userId === selfId || !label.trim() || label.length > 80)
        throw new Error('Invalid trusted contact.');
    const row: TrustedContact = {
        scope,
        digest: card.digest,
        fingerprint: card.fingerprint,
        userId: card.userId,
        jws,
        label: label.trim(),
        revoked: false,
    };
    const db = await database();
    try {
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction('trusted', 'readwrite');
            const store = tx.objectStore('trusted');
            const req = store.index('scope').getAll(scope);
            req.onsuccess = () => {
                const rows = req.result as TrustedContact[];
                if (
                    rows.length >= 200 ||
                    rows.some(
                        (old) =>
                            old.digest === card.digest ||
                            (!old.revoked &&
                                old.userId === card.userId &&
                                old.fingerprint === card.fingerprint),
                    )
                ) {
                    tx.abort();
                    return;
                }
                store.add(row);
            };
            tx.oncomplete = () => resolve();
            tx.onabort = () =>
                reject(
                    tx.error ??
                        new Error(
                            'Revoke the previous trusted card or request a fresh card.',
                        ),
                );
            tx.onerror = () => reject(tx.error);
        });
    } finally {
        db.close();
    }
}
export async function revokeContactTrust(
    scope: string,
    contactDigest: string,
): Promise<void> {
    checkScope(scope);
    if (!validContactDigest(contactDigest))
        throw new Error('Invalid trusted contact.');
    const db = await database();
    try {
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction('trusted', 'readwrite');
            const store = tx.objectStore('trusted');
            const req = store.get([scope, contactDigest]);
            req.onsuccess = () => {
                if (!req.result) {
                    tx.abort();
                    return;
                }
                store.put({ ...req.result, revoked: true });
            };
            tx.oncomplete = () => resolve();
            tx.onabort = () =>
                reject(tx.error ?? new Error('Invalid trusted contact.'));
            tx.onerror = () => reject(tx.error);
        });
    } finally {
        db.close();
    }
}

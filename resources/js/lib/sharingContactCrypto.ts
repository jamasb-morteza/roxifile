import {
    sharingDeviceFingerprint,
    wrapSharedFileKey,
    openSharedFileStream,
    type SharedFileKeyScope,
    type SharedFileKeyEnvelope,
} from './contentsEncryption.ts';

const encoder = new TextEncoder();
const decoder = new TextDecoder('utf-8', { fatal: true });
const cardType = 'roxifile-contact-card+jws';
const distributionType = 'roxifile-file-key+jws';
export const validContactDigest = (value: unknown): value is string =>
    typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const validId = (value: unknown): value is number =>
    typeof value === 'number' && Number.isSafeInteger(value) && value > 0;
const fail = (): never => {
    throw new Error('Invalid or unverified sharing contact.');
};

function base64url(bytes: Uint8Array): string {
    return btoa(String.fromCharCode(...bytes))
        .replace(/=/g, '')
        .replace(/\+/g, '-')
        .replace(/\//g, '_');
}
function decode(value: unknown, max: number): Uint8Array<ArrayBuffer> {
    if (
        typeof value !== 'string' ||
        !value.length ||
        value.length > max ||
        !/^[A-Za-z0-9_-]+$/.test(value)
    )
        return fail();
    const bytes = Uint8Array.from(
        atob(value.replace(/-/g, '+').replace(/_/g, '/')),
        (char) => char.charCodeAt(0),
    );
    if (base64url(bytes) !== value) return fail();
    return bytes;
}
function canonical(value: unknown): string {
    return JSON.stringify(value);
}
async function digest(bytes: Uint8Array<ArrayBuffer>): Promise<string> {
    return Array.from(
        new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)),
        (byte) => byte.toString(16).padStart(2, '0'),
    ).join('');
}
function header(type: string): string {
    return base64url(encoder.encode(canonical({ alg: 'ES256', typ: type })));
}
function assertSigningKey(key: CryptoKey, type: 'public' | 'private'): void {
    if (
        key.type !== type ||
        key.algorithm.name !== 'ECDSA' ||
        (key.algorithm as EcKeyAlgorithm).namedCurve !== 'P-256' ||
        !key.usages.includes(type === 'private' ? 'sign' : 'verify') ||
        (type === 'private' && key.extractable)
    )
        fail();
}
async function sign(
    type: string,
    payload: unknown,
    key: CryptoKey,
): Promise<string> {
    assertSigningKey(key, 'private');
    const input =
        header(type) + '.' + base64url(encoder.encode(canonical(payload)));
    const signature = new Uint8Array(
        await crypto.subtle.sign(
            { name: 'ECDSA', hash: 'SHA-256' },
            key,
            encoder.encode(input),
        ),
    );
    if (signature.length !== 64) return fail();
    return input + '.' + base64url(signature);
}
function parse(
    jws: string,
    type: string,
): {
    payload: unknown;
    bytes: Uint8Array<ArrayBuffer>;
    input: Uint8Array<ArrayBuffer>;
    signature: Uint8Array<ArrayBuffer>;
} {
    if (typeof jws !== 'string' || jws.length > 8192) return fail();
    const parts = jws.split('.');
    if (parts.length !== 3 || parts[0] !== header(type)) return fail();
    const bytes = decode(parts[1], 7000);
    const payload: unknown = JSON.parse(decoder.decode(bytes));
    if (canonical(payload) !== decoder.decode(bytes)) return fail();
    const signature = decode(parts[2], 86);
    if (signature.length !== 64) return fail();
    return {
        payload,
        bytes,
        input: encoder.encode(parts[0] + '.' + parts[1]),
        signature,
    };
}
async function verify(
    parsed: ReturnType<typeof parse>,
    key: CryptoKey,
): Promise<void> {
    assertSigningKey(key, 'public');
    if (
        !(await crypto.subtle.verify(
            { name: 'ECDSA', hash: 'SHA-256' },
            key,
            parsed.signature,
            parsed.input,
        ))
    )
        fail();
}

export type ContactCard = Readonly<{
    jws: string;
    digest: string;
    instance: string;
    userId: number;
    fingerprint: string;
    encryptionKey: CryptoKey;
    signingKey: CryptoKey;
}>;

export async function createContactSigningKey(): Promise<CryptoKeyPair> {
    return crypto.subtle.generateKey(
        { name: 'ECDSA', namedCurve: 'P-256' },
        false,
        ['sign', 'verify'],
    );
}

/** Self-signed contact card: signature proves signing-key possession, not account identity.
 * A separate trusted channel must establish the full digest of the card payload. */
export async function createContactCard(
    instance: string,
    userId: number,
    encryptionKey: CryptoKey,
    signingKeys: CryptoKeyPair,
): Promise<ContactCard> {
    if (!validContactDigest(instance) || !validId(userId)) return fail();
    assertSigningKey(signingKeys.publicKey, 'public');
    const fingerprint = await sharingDeviceFingerprint(encryptionKey);
    const rsa = base64url(
        new Uint8Array(await crypto.subtle.exportKey('spki', encryptionKey)),
    );
    const ec = base64url(
        new Uint8Array(
            await crypto.subtle.exportKey('spki', signingKeys.publicKey),
        ),
    );
    const nonce = base64url(crypto.getRandomValues(new Uint8Array(32)));
    const payload = [
        'roxifile:contact-card:experimental:1',
        instance,
        userId,
        fingerprint,
        rsa,
        ec,
        nonce,
    ];
    return inspectContactCard(
        await sign(cardType, payload, signingKeys.privateKey),
        instance,
    );
}

export async function inspectContactCard(
    jws: string,
    instance: string,
): Promise<ContactCard> {
    const parsed = parse(jws, cardType);
    const p = parsed.payload;
    if (
        !validContactDigest(instance) ||
        !Array.isArray(p) ||
        p.length !== 7 ||
        p[0] !== 'roxifile:contact-card:experimental:1' ||
        p[1] !== instance ||
        !validId(p[2]) ||
        !validContactDigest(p[3]) ||
        decode(p[6], 43).length !== 32
    )
        return fail();
    const rsa = decode(p[4], 1024);
    const ec = decode(p[5], 256);
    const encryptionKey = await crypto.subtle.importKey(
        'spki',
        rsa,
        { name: 'RSA-OAEP', hash: 'SHA-256' },
        true,
        ['wrapKey'],
    );
    const signingKey = await crypto.subtle.importKey(
        'spki',
        ec,
        { name: 'ECDSA', namedCurve: 'P-256' },
        true,
        ['verify'],
    );
    if (
        (await sharingDeviceFingerprint(encryptionKey)) !== p[3] ||
        base64url(
            new Uint8Array(
                await crypto.subtle.exportKey('spki', encryptionKey),
            ),
        ) !== p[4] ||
        base64url(
            new Uint8Array(await crypto.subtle.exportKey('spki', signingKey)),
        ) !== p[5]
    )
        return fail();
    await verify(parsed, signingKey);
    return Object.freeze({
        jws,
        digest: await digest(parsed.bytes),
        instance,
        userId: p[2],
        fingerprint: p[3],
        encryptionKey,
        signingKey,
    });
}

/** This must be the independently obtained digest, never one copied from the untrusted card itself. */
export async function verifyContactCard(
    jws: string,
    instance: string,
    expectedDigest: string,
): Promise<ContactCard> {
    if (!validContactDigest(expectedDigest)) return fail();
    const card = await inspectContactCard(jws, instance);
    if (card.digest !== expectedDigest) return fail();
    return card;
}

function scopeSnapshot(scope: SharedFileKeyScope): SharedFileKeyScope {
    return Object.freeze({
        instance: scope.instance,
        grantId: scope.grantId,
        owner: Object.freeze({
            userId: scope.owner.userId,
            connectionId: scope.owner.connectionId,
        }),
        fileId: scope.fileId,
        recipientId: scope.recipientId,
        recipientFingerprint: scope.recipientFingerprint,
        header: scope.header,
    });
}
function distributionPayload(
    scope: SharedFileKeyScope,
    sender: ContactCard,
    recipient: ContactCard,
    envelope: SharedFileKeyEnvelope,
): unknown[] {
    if (
        sender.instance !== scope.instance ||
        recipient.instance !== scope.instance ||
        sender.userId !== scope.owner.userId ||
        recipient.userId !== scope.recipientId ||
        recipient.fingerprint !== scope.recipientFingerprint ||
        sender.userId === recipient.userId ||
        envelope.version !== 1 ||
        envelope.algorithm !== 'RSA-OAEP-256' ||
        typeof envelope.wrappedKey !== 'string' ||
        !/^[A-Za-z0-9+/]{512}$/.test(envelope.wrappedKey)
    )
        return fail();
    return [
        'roxifile:file-key-distribution:experimental:1',
        scope.instance,
        scope.grantId,
        scope.owner.userId,
        scope.owner.connectionId,
        scope.fileId,
        scope.recipientId,
        scope.recipientFingerprint,
        scope.header,
        sender.digest,
        recipient.digest,
        envelope.version,
        envelope.algorithm,
        envelope.wrappedKey,
    ];
}

/** Isolated JWS ES256 prototype, not a release protocol. Callers still require
 * independent pinned identities, current online status, grants and authorization.
 * Nothing here publishes or persists experimental file-key envelopes. */
export async function wrapAuthenticatedFileKey(
    vault: CryptoKey,
    senderJws: string,
    senderDigest: string,
    signingKey: CryptoKey,
    recipientJws: string,
    recipientPin: string,
    expectedScope: SharedFileKeyScope,
): Promise<string> {
    const scope = scopeSnapshot(expectedScope);
    const sender = await verifyContactCard(
        senderJws,
        scope.instance,
        senderDigest,
    );
    const recipient = await verifyContactCard(
        recipientJws,
        scope.instance,
        recipientPin,
    );
    // Validate identities before deriving or wrapping anything.
    distributionPayload(scope, sender, recipient, {
        version: 1,
        algorithm: 'RSA-OAEP-256',
        wrappedKey: 'A'.repeat(512),
    });
    const envelope = await wrapSharedFileKey(
        vault,
        recipient.encryptionKey,
        scope,
    );
    const jws = await sign(
        distributionType,
        distributionPayload(scope, sender, recipient, envelope),
        signingKey,
    );
    await verify(parse(jws, distributionType), sender.signingKey);
    return jws;
}

export async function openAuthenticatedFileStream(
    input: Blob,
    recipientPrivateKey: CryptoKey,
    senderJws: string,
    senderPin: string,
    recipientJws: string,
    recipientDigest: string,
    expectedScope: SharedFileKeyScope,
    jws: string,
    signal?: AbortSignal,
): Promise<ReadableStream<Uint8Array<ArrayBuffer>>> {
    signal?.throwIfAborted();
    const scope = scopeSnapshot(expectedScope);
    const sender = await verifyContactCard(
        senderJws,
        scope.instance,
        senderPin,
    );
    const recipient = await verifyContactCard(
        recipientJws,
        scope.instance,
        recipientDigest,
    );
    const parsed = parse(jws, distributionType);
    const p = parsed.payload;
    if (!Array.isArray(p) || p.length !== 14) return fail();
    const envelope = {
        version: p[11],
        algorithm: p[12],
        wrappedKey: p[13],
    } as SharedFileKeyEnvelope;
    if (
        canonical(p) !==
        canonical(distributionPayload(scope, sender, recipient, envelope))
    )
        return fail();
    await verify(parsed, sender.signingKey);
    signal?.throwIfAborted();
    return openSharedFileStream(
        input,
        recipientPrivateKey,
        scope,
        envelope,
        signal,
    );
}

export type CollectionGrantContext = readonly [string, string, string, string];
export type PresentationCommitment = Readonly<{
    collectionContext?: CollectionGrantContext | null;
    size: number;
    checksum: string;
    expiresAt: string;
    downloadLimit: number;
    envelope: string;
    sidecar: Readonly<{
        header: string;
        checksum: string;
        envelope: string;
    }> | null;
}>;
const manifestType = 'roxifile-grant-presentation+jws';
async function manifestPayload(
    scope: SharedFileKeyScope,
    senderDigest: string,
    recipientDigest: string,
    data: PresentationCommitment,
): Promise<unknown[]> {
    const s = scopeSnapshot(scope);
    const { size, checksum, expiresAt, downloadLimit, envelope, sidecar } =
        data;
    if (
        !Number.isSafeInteger(size) ||
        size < 80 ||
        size > 64 * 1024 * 1024 ||
        !validContactDigest(checksum) ||
        !validContactDigest(senderDigest) ||
        !validContactDigest(recipientDigest) ||
        !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(expiresAt) ||
        !Number.isFinite(Date.parse(expiresAt)) ||
        !Number.isInteger(downloadLimit) ||
        downloadLimit < 1 ||
        downloadLimit > 100 ||
        typeof envelope !== 'string' ||
        envelope.length > 8192 ||
        (sidecar !== null &&
            (!validContactDigest(sidecar.checksum) ||
                sidecar.header === s.header ||
                typeof sidecar.envelope !== 'string' ||
                sidecar.envelope.length > 8192))
    )
        return fail();
    const context =
        data.collectionContext == null ? null : [...data.collectionContext];
    if (
        context !== null &&
        (context.length !== 4 ||
            context.some(
                (value) =>
                    !/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(
                        value,
                    ),
            ))
    )
        return fail();
    return [
        context === null
            ? 'roxifile:grant-presentation:experimental:1'
            : 'roxifile:grant-presentation:experimental:2',
        s.instance,
        s.grantId,
        s.owner.userId,
        s.owner.connectionId,
        s.fileId,
        s.recipientId,
        s.recipientFingerprint,
        s.header,
        senderDigest,
        recipientDigest,
        size,
        checksum,
        expiresAt,
        downloadLimit,
        await digest(encoder.encode(envelope)),
        sidecar === null
            ? null
            : [
                  sidecar.header,
                  sidecar.checksum,
                  await digest(encoder.encode(sidecar.envelope)),
              ],
        ...(context === null ? [] : [context]),
    ];
}
export async function signGrantPresentation(
    scope: SharedFileKeyScope,
    sender: ContactCard,
    recipientDigest: string,
    data: PresentationCommitment,
    signingKey: CryptoKey,
): Promise<string> {
    if (
        sender.userId !== scope.owner.userId ||
        sender.instance !== scope.instance
    )
        return fail();
    const jws = await sign(
        manifestType,
        await manifestPayload(scope, sender.digest, recipientDigest, data),
        signingKey,
    );
    await verify(parse(jws, manifestType), sender.signingKey);
    return jws;
}
export async function verifyGrantPresentation(
    jws: string,
    scope: SharedFileKeyScope,
    sender: ContactCard,
    recipientDigest: string,
    data: PresentationCommitment,
): Promise<void> {
    if (
        sender.userId !== scope.owner.userId ||
        sender.instance !== scope.instance
    )
        return fail();
    const parsed = parse(jws, manifestType);
    if (
        canonical(parsed.payload) !==
        canonical(
            await manifestPayload(scope, sender.digest, recipientDigest, data),
        )
    )
        fail();
    await verify(parsed, sender.signingKey);
}

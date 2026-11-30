import {
    encryptFile,
    encryptedSize,
    type SharedFileKeyScope,
    type StagedFile,
    type VaultContext,
    type ProtectedMetadata,
} from './contentsEncryption.ts';
import {
    openAuthenticatedFileStream,
    wrapAuthenticatedFileKey,
    verifyContactCard,
    validContactDigest,
} from './sharingContactCrypto.ts';
import type { OwnContactCard, TrustedContact } from './sharingContactStore.ts';
import { sha256OfflineFile } from './offlineSha256.ts';

export const SHARING_PRESENTATION_LIMIT = 8 * 1024 * 1024;
const metadataLimit = 16 * 1024;
export type DisclosedDetails = {
    name?: string;
    mime?: string;
    description?: string;
};
export type DisclosureSelection = {
    name: boolean;
    mime: boolean;
    description: boolean;
};
export type CardPin = Readonly<{ jws: string; digest: string }>;
export type Disclosure = Readonly<{
    header: string;
    ciphertext: Blob;
    signedEnvelope: string;
    dispose: () => Promise<void>;
}>;
export type SharedPresentation = Readonly<{
    scope: SharedFileKeyScope;
    signedEnvelope: string;
    checksum: string;
    ciphertext: Blob;
    disclosure: Disclosure | null;
}>;

function invalid(): never {
    throw new Error('Invalid encrypted sharing presentation.');
}
function snapshot(scope: SharedFileKeyScope): SharedFileKeyScope {
    return Object.freeze({
        ...scope,
        owner: Object.freeze({ ...scope.owner }),
    });
}
export function selectDisclosedDetails(
    metadata: Pick<ProtectedMetadata, 'name' | 'mime' | 'description'>,
    selected: DisclosureSelection,
): DisclosedDetails {
    return validateDetails({
        ...(selected.name ? { name: metadata.name } : {}),
        ...(selected.mime ? { mime: metadata.mime } : {}),
        ...(selected.description ? { description: metadata.description } : {}),
    });
}
function validateDetails(input: unknown): DisclosedDetails {
    if (
        !input ||
        typeof input !== 'object' ||
        Array.isArray(input) ||
        Object.keys(input).some(
            (key) => !['name', 'mime', 'description'].includes(key),
        )
    )
        return invalid();
    const value = input as DisclosedDetails;
    if (
        'name' in value &&
        (typeof value.name !== 'string' ||
            !value.name.trim() ||
            value.name.length > 255 ||
            /[\\/\x00-\x1f\x7f\u202a-\u202e\u2066-\u2069]/u.test(value.name) ||
            ['.', '..'].includes(value.name))
    )
        return invalid();
    if (
        'mime' in value &&
        (typeof value.mime !== 'string' ||
            value.mime.length > 100 ||
            !/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i.test(value.mime))
    )
        return invalid();
    if (
        'description' in value &&
        (typeof value.description !== 'string' ||
            value.description.length > 4000)
    )
        return invalid();
    return Object.freeze({
        ...(value.name !== undefined ? { name: value.name } : {}),
        ...(value.mime !== undefined ? { mime: value.mime.toLowerCase() } : {}),
        ...(value.description !== undefined
            ? { description: value.description }
            : {}),
    });
}
async function headerOf(blob: Blob): Promise<string> {
    return btoa(
        String.fromCharCode(
            ...new Uint8Array(await blob.slice(0, 64).arrayBuffer()),
        ),
    );
}
async function ephemeralVault(): Promise<CryptoKey> {
    const bytes = crypto.getRandomValues(new Uint8Array(32));
    try {
        return await crypto.subtle.importKey('raw', bytes, 'HKDF', false, [
            'deriveKey',
        ]);
    } finally {
        bytes.fill(0);
    }
}
function assertBound(blob: Blob, limit: number): void {
    if (blob.size > encryptedSize(limit) || blob.size < 80) invalid();
}

/** Bounded memory only; no plaintext is staged in OPFS or committed before authenticated EOF. */
async function fullyRead(
    stream: ReadableStream<Uint8Array<ArrayBuffer>>,
    maximum: number,
    signal?: AbortSignal,
): Promise<Blob> {
    const reader = stream.getReader();
    const chunks: Uint8Array<ArrayBuffer>[] = [];
    let total = 0;
    const abort = () => {
        void reader.cancel(signal?.reason).catch(() => {});
    };
    signal?.addEventListener('abort', abort, { once: true });
    try {
        signal?.throwIfAborted();
        while (true) {
            const { done, value } = await reader.read();
            signal?.throwIfAborted();
            if (done) break;
            total += value.byteLength;
            if (total > maximum) invalid();
            chunks.push(value);
        }
        signal?.throwIfAborted();
        return new Blob(chunks, { type: 'application/octet-stream' });
    } finally {
        signal?.removeEventListener('abort', abort);
        await reader.cancel().catch(() => {});
        reader.releaseLock();
        for (const chunk of chunks) chunk.fill(0);
        chunks.length = 0;
    }
}

/** Sidecar review candidate: reuse ROXIF001 and B2 signing with a fresh ephemeral
 * master key, never the owner's metadata or connection master key. The encrypted
 * inner record explicitly binds the content header and exact grant. No server
 * transport or persistence is defined for this sidecar. */
export async function createDisclosure(
    details: DisclosedDetails,
    scopeInput: SharedFileKeyScope,
    sender: CardPin,
    signingKey: CryptoKey,
    recipient: CardPin,
    signal?: AbortSignal,
): Promise<Disclosure | null> {
    const scope = snapshot(scopeInput);
    const selected = validateDetails(details);
    if (!Object.keys(selected).length) return null;
    signal?.throwIfAborted();
    const plaintext = new Blob([
        JSON.stringify([
            'roxifile:metadata-disclosure:experimental:1',
            scope.grantId,
            scope.header,
            selected,
        ]),
    ]);
    if (plaintext.size > metadataLimit) invalid();
    const ephemeral = await ephemeralVault();
    const staged = await encryptFile(plaintext, ephemeral, scope.owner, signal);
    try {
        const header = await headerOf(staged.file);
        if (header === scope.header) invalid();
        const signedEnvelope = await wrapAuthenticatedFileKey(
            ephemeral,
            sender.jws,
            sender.digest,
            signingKey,
            recipient.jws,
            recipient.digest,
            { ...scope, header },
        );
        signal?.throwIfAborted();
        return Object.freeze({
            header,
            ciphertext: staged.file,
            signedEnvelope,
            dispose: staged.dispose,
        });
    } catch (error) {
        await staged.dispose();
        throw error;
    }
}
export async function openDisclosure(
    disclosure: Disclosure | null,
    scopeInput: SharedFileKeyScope,
    sender: CardPin,
    recipient: CardPin,
    privateKey: CryptoKey,
    signal?: AbortSignal,
): Promise<DisclosedDetails> {
    if (disclosure === null) return Object.freeze({});
    const scope = snapshot(scopeInput);
    const { header, ciphertext, signedEnvelope } = disclosure;
    assertBound(ciphertext, metadataLimit);
    if (header === scope.header) invalid();
    const stream = await openAuthenticatedFileStream(
        ciphertext,
        privateKey,
        sender.jws,
        sender.digest,
        recipient.jws,
        recipient.digest,
        { ...scope, header },
        signedEnvelope,
        signal,
    );
    const plain = await fullyRead(stream, metadataLimit, signal);
    const p: unknown = JSON.parse(await plain.text());
    signal?.throwIfAborted();
    if (
        !Array.isArray(p) ||
        p.length !== 4 ||
        p[0] !== 'roxifile:metadata-disclosure:experimental:1' ||
        p[1] !== scope.grantId ||
        p[2] !== scope.header
    )
        invalid();
    return validateDetails(p[3]);
}

/** A caller must load pins from the current account's trust store and check
 * exact-card status before and after building the grant. This is not a network grant. */
export async function buildSharePresentation(input: {
    scope: SharedFileKeyScope;
    ciphertext: Blob;
    vault: CryptoKey;
    sender: OwnContactCard;
    recipient: TrustedContact;
    accountScope: string;
    details: DisclosedDetails;
    assertCurrent: () => Promise<void>;
    signal?: AbortSignal;
}): Promise<SharedPresentation> {
    const { ciphertext, vault, accountScope, assertCurrent, signal } = input;
    const scope = snapshot(input.scope);
    const sender = { ...input.sender };
    const recipient = { ...input.recipient };
    const details = validateDetails(input.details);
    assertBound(ciphertext, SHARING_PRESENTATION_LIMIT);
    if (
        sender.scope !== accountScope ||
        recipient.scope !== accountScope ||
        recipient.revoked ||
        recipient.userId !== scope.recipientId ||
        recipient.fingerprint !== scope.recipientFingerprint ||
        !validContactDigest(accountScope)
    )
        invalid();
    const senderCard = await verifyContactCard(
        sender.jws,
        scope.instance,
        sender.digest,
    );
    if (
        senderCard.fingerprint !== sender.fingerprint ||
        senderCard.userId !== scope.owner.userId ||
        (await headerOf(ciphertext)) !== scope.header
    )
        invalid();
    await assertCurrent();
    signal?.throwIfAborted();
    const signedEnvelope = await wrapAuthenticatedFileKey(
        vault,
        sender.jws,
        sender.digest,
        sender.signingKeys.privateKey,
        recipient.jws,
        recipient.digest,
        scope,
    );
    const checksum = await sha256OfflineFile(ciphertext, () =>
        signal?.throwIfAborted(),
    );
    const disclosure = await createDisclosure(
        details,
        scope,
        sender,
        sender.signingKeys.privateKey,
        recipient,
        signal,
    );
    try {
        await assertCurrent();
        signal?.throwIfAborted();
        return Object.freeze({
            scope,
            ciphertext,
            signedEnvelope,
            checksum,
            disclosure,
        });
    } catch (error) {
        await disclosure?.dispose();
        throw error;
    }
}

/** Explicit independent expected scope/pins, never values inferred from the envelope.
 * No network authority: assertCurrent must check account, current trust and grant.
 * The checksum is a transport check; AES-GCM and signed scope authenticate bytes. */
export async function openSharePresentation(input: {
    presentation: SharedPresentation;
    expectedScope: SharedFileKeyScope;
    sender: CardPin;
    recipient: CardPin;
    privateKey: CryptoKey;
    assertCurrent: () => Promise<void>;
    signal?: AbortSignal;
}): Promise<{ file: Blob; details: DisclosedDetails }> {
    const { presentation, privateKey, signal, assertCurrent } = input;
    const scope = snapshot(input.expectedScope);
    const sender = { ...input.sender },
        recipient = { ...input.recipient };
    const { ciphertext, signedEnvelope, checksum, disclosure } = presentation;
    assertBound(ciphertext, SHARING_PRESENTATION_LIMIT);
    await assertCurrent();
    signal?.throwIfAborted();
    if (
        !validContactDigest(checksum) ||
        (await sha256OfflineFile(ciphertext, () =>
            signal?.throwIfAborted(),
        )) !== checksum
    )
        invalid();
    const stream = await openAuthenticatedFileStream(
        ciphertext,
        privateKey,
        sender.jws,
        sender.digest,
        recipient.jws,
        recipient.digest,
        scope,
        signedEnvelope,
        signal,
    );
    const file = await fullyRead(stream, SHARING_PRESENTATION_LIMIT, signal);
    const details = await openDisclosure(
        disclosure,
        scope,
        sender,
        recipient,
        privateKey,
        signal,
    );
    await assertCurrent();
    signal?.throwIfAborted();
    return { file, details };
}

/** Only inert text preview. Never render HTML, SVG, PDF or arbitrary active content. */
export async function inertTextPreview(
    file: Blob,
    details: DisclosedDetails,
): Promise<string | null> {
    if (details.mime !== 'text/plain' || file.size > 64 * 1024) return null;
    return new TextDecoder('utf-8', { fatal: true }).decode(
        await file.arrayBuffer(),
    );
}

/** Produce an independently encrypted copy. Never upload or commit here.
 * Destination vault belongs to the recipient and must be separately unlocked. */
export async function reencryptShareCopy(
    file: Blob,
    recipientId: number,
    destinationKey: CryptoKey,
    destination: VaultContext,
    assertCurrent: () => Promise<void>,
    signal?: AbortSignal,
): Promise<StagedFile> {
    if (
        destination.userId !== recipientId ||
        !Number.isSafeInteger(recipientId) ||
        recipientId < 1 ||
        !Number.isSafeInteger(destination.connectionId) ||
        destination.connectionId < 1 ||
        file.size > SHARING_PRESENTATION_LIMIT
    )
        invalid();
    await assertCurrent();
    signal?.throwIfAborted();
    const staged = await encryptFile(file, destinationKey, destination, signal);
    try {
        await assertCurrent();
        signal?.throwIfAborted();
        return staged;
    } catch (error) {
        await staged.dispose();
        throw error;
    }
}

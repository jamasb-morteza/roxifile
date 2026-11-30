import {
    createSharingDeviceKey,
    encryptFile,
    decryptFileStream,
    type StagedFile,
} from './contentsEncryption.ts';
import {
    createContactCard,
    createContactSigningKey,
    type ContactCard,
} from './sharingContactCrypto.ts';
import {
    buildSharePresentation,
    openSharePresentation,
    reencryptShareCopy,
    selectDisclosedDetails,
    type DisclosureSelection,
    type SharedPresentation,
    type DisclosedDetails,
} from './encryptedSharePresentation.ts';
import type { OwnContactCard, TrustedContact } from './sharingContactStore.ts';

/** Synthetic fixtures only. Never reads application credentials, files, pins, or APIs. */
export async function createSharingDemo(signal: AbortSignal) {
    const hex = () =>
        Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
    const vault = async () => {
        const bytes = crypto.getRandomValues(new Uint8Array(32));
        try {
            return await crypto.subtle.importKey('raw', bytes, 'HKDF', false, [
                'deriveKey',
            ]);
        } finally {
            bytes.fill(0);
        }
    };
    const instance = hex(),
        accountScope = hex();
    const owner = { userId: 1, connectionId: 1 };
    const senderKeys = await createSharingDeviceKey();
    const senderSigning = await createContactSigningKey();
    const senderCard = await createContactCard(
        instance,
        owner.userId,
        senderKeys.publicKey,
        senderSigning,
    );
    const sender: OwnContactCard = {
        scope: accountScope,
        fingerprint: senderCard.fingerprint,
        jws: senderCard.jws,
        digest: senderCard.digest,
        signingKeys: senderSigning,
    };
    const recipients: {
        keys: CryptoKeyPair;
        card: ContactCard;
        pin: TrustedContact;
    }[] = [];
    for (const label of ['Demo laptop', 'Demo phone']) {
        signal.throwIfAborted();
        const keys = await createSharingDeviceKey();
        const card = await createContactCard(
            instance,
            2,
            keys.publicKey,
            await createContactSigningKey(),
        );
        const pin: TrustedContact = {
            scope: accountScope,
            fingerprint: card.fingerprint,
            userId: card.userId,
            jws: card.jws,
            digest: card.digest,
            label,
            revoked: false,
        };
        recipients.push({ keys, card, pin });
    }
    const text =
        'RoxiFile encrypted sharing demo. This document contains synthetic data only.';
    const sourceVault = await vault();
    signal.throwIfAborted();
    const encrypted = await encryptFile(
        new Blob([text]),
        sourceVault,
        owner,
        signal,
    );
    const header = btoa(
        String.fromCharCode(
            ...new Uint8Array(await encrypted.file.slice(0, 64).arrayBuffer()),
        ),
    );
    let disposed = false;
    const grants = new Set<DemoGrant>();

    type DemoGrant = {
        presentation: SharedPresentation;
        device: number;
        expiresAt: number;
        limit: number;
        used: number;
        revoked: boolean;
    };
    function active(grant: DemoGrant): void {
        if (
            disposed ||
            !grants.has(grant) ||
            grant.revoked ||
            Date.now() >= grant.expiresAt ||
            grant.used >= grant.limit
        )
            throw new Error('Demo grant is unavailable.');
    }

    return {
        devices: recipients.map(({ pin }) => ({
            fingerprint: pin.fingerprint,
            digest: pin.digest,
            label: pin.label,
        })),
        async create(
            device: number,
            selection: DisclosureSelection,
            minutes: number,
            limit: number,
            operation: AbortSignal,
        ): Promise<DemoGrant> {
            if (
                disposed ||
                !Number.isInteger(device) ||
                !recipients[device] ||
                !Number.isInteger(minutes) ||
                minutes < 1 ||
                minutes > 30 ||
                !Number.isInteger(limit) ||
                limit < 1 ||
                limit > 5 ||
                grants.size >= 10
            )
                throw new Error('Invalid demo grant.');
            const recipient = recipients[device];
            const scope = {
                instance,
                grantId: crypto.randomUUID(),
                owner,
                fileId: 1,
                recipientId: 2,
                recipientFingerprint: recipient.pin.fingerprint,
                header,
            };
            const assertCurrent = async () => {
                operation.throwIfAborted();
                if (disposed) throw new Error('Demo closed.');
            };
            const presentation = await buildSharePresentation({
                scope,
                ciphertext: encrypted.file,
                vault: sourceVault,
                sender,
                recipient: recipient.pin,
                accountScope,
                details: selectDisclosedDetails(
                    {
                        name: 'demo.txt',
                        mime: 'text/plain',
                        description:
                            'A synthetic document for testing encrypted sharing.',
                    },
                    selection,
                ),
                assertCurrent,
                signal: operation,
            });
            if (disposed || operation.aborted) {
                await presentation.disclosure?.dispose();
                throw new Error('Demo closed.');
            }
            const grant = {
                presentation,
                device,
                expiresAt: Date.now() + minutes * 60000,
                limit,
                used: 0,
                revoked: false,
            };
            grants.add(grant);
            return grant;
        },
        async open(
            grant: DemoGrant,
            device: number,
            operation: AbortSignal,
        ): Promise<{ file: Blob; details: DisclosedDetails }> {
            active(grant);
            if (device !== grant.device) throw new Error('Wrong demo device.');
            const recipient = recipients[device];
            const assertCurrent = async () => {
                operation.throwIfAborted();
                active(grant);
            };
            const result = await openSharePresentation({
                presentation: grant.presentation,
                expectedScope: grant.presentation.scope,
                sender: senderCard,
                recipient: recipient.card,
                privateKey: recipient.keys.privateKey,
                assertCurrent,
                signal: operation,
            });
            active(grant);
            grant.used++;
            return result;
        },
        revoke(grant: DemoGrant): void {
            if (grants.has(grant)) grant.revoked = true;
        },
        async copy(file: Blob, operation: AbortSignal): Promise<boolean> {
            const destination = { userId: 2, connectionId: 2 };
            const assertCurrent = async () => {
                operation.throwIfAborted();
                if (disposed) throw new Error('Demo closed.');
            };
            const key = await vault();
            let staged: StagedFile | undefined;
            try {
                staged = await reencryptShareCopy(
                    file,
                    2,
                    key,
                    destination,
                    assertCurrent,
                    operation,
                );
                const decrypted = await decryptFileStream(
                    staged.file,
                    key,
                    destination,
                    operation,
                );
                const content = await new Response(decrypted).text();
                await assertCurrent();
                return content === text;
            } finally {
                await staged?.dispose();
            }
        },
        async dispose(): Promise<void> {
            disposed = true;
            for (const grant of grants)
                await grant.presentation.disclosure?.dispose();
            grants.clear();
            await encrypted.dispose();
        },
    };
}
export type SharingDemo = Awaited<ReturnType<typeof createSharingDemo>>;
export type DemoGrant = Awaited<ReturnType<SharingDemo['create']>>;

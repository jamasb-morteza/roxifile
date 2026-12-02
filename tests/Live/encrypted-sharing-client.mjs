import { realServiceFetch } from './production-like-browser.mjs';
import { qaBrowserBudget } from './qa-browser-budget.mjs';
import {
    createVault,
    encryptFile,
    encryptMetadata,
    decryptFileStream,
    decryptMetadata,
} from '../../resources/js/lib/contentsEncryption.ts';
import { encryptedGrantClient } from '../../resources/js/lib/encryptedGrantClient.ts';
import {
    createLocalSharingDevice,
    sharingDevicePublicKey,
    proveSharingDevice,
    proveEncryptedGrant,
} from '../../resources/js/lib/sharingDeviceIdentity.ts';
import {
    newOwnContactCard,
    pinContact,
} from '../../resources/js/lib/sharingContactStore.ts';

const assert = (condition, message) => {
    if (!condition) throw new Error(message);
};
const {
    identities,
    token,
    live,
    plaintextSize,
    exerciseFaults,
    allowReupload,
} = window.qaConfig;
let role = 'sender';
let stage = 'initialization';
const originalFetch = window.fetch.bind(window);
const encode = async (blob) => {
    const bytes = new Uint8Array(await blob.arrayBuffer());
    let binary = '';
    for (let offset = 0; offset < bytes.length; offset += 16384) {
        binary += String.fromCharCode(
            ...bytes.subarray(offset, offset + 16384),
        );
    }
    return btoa(binary);
};
const digest = async (blob) =>
    Array.from(
        new Uint8Array(
            await crypto.subtle.digest('SHA-256', await blob.arrayBuffer()),
        ),
        (b) => b.toString(16).padStart(2, '0'),
    ).join('');

const signal = AbortSignal.timeout(qaBrowserBudget(live, plaintextSize).clientMs);
const real = window.qaConfig.realServices ? realServiceFetch(originalFetch, window.qaConfig, () => role, signal) : null;
window.fetch = async (path, options = {}) => {
    assert(
        typeof path === 'string' &&
            path.startsWith('/') &&
            !path.startsWith('//'),
        'Unexpected browser request',
    );
    if (real) return real.fetch(path, options);
    const headers = new Headers(options.headers);
    let body;
    if (options.body instanceof FormData) {
        body = { protected_metadata: {} };
        for (const [key, value] of options.body) {
            if (key === 'file')
                body.file = { name: value.name, bytes: await encode(value) };
            else if (key.startsWith('protected_metadata['))
                body.protected_metadata[key.slice(19, -1)] = value;
            else body[key] = value;
        }
    } else if (options.body) body = JSON.parse(options.body);
    const response = await originalFetch('/__qa_rpc', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-QA-Token': token },
        body: JSON.stringify({
            type: 'request',
            role,
            path,
            method: options.method ?? 'GET',
            scope: headers.get('X-Roxifile-Sharing-Scope'),
            body,
        }),
        signal: options.signal,
    });
    return response;
};
async function api(path, method = 'GET', body) {
    const response = await fetch(path, {
        method,
        signal,
        headers: {
            'X-Roxifile-Sharing-Scope': identities[role].account,
            Accept: 'application/json',
        },
        body:
            body instanceof FormData
                ? body
                : body === undefined
                  ? undefined
                  : JSON.stringify(body),
    });
    assert(
        response.ok,
        'API rejected ' + path.split('?')[0] + ' (' + response.status + ')',
    );
    return response;
}

async function run() {
    const local = {};
    for (const name of ['sender', 'recipient']) {
        stage = 'enrollment ' + name;
        role = name;
        const identity = identities[name],
            context = {
                userId: identity.userId,
                connectionId: identity.connectionId,
            };
        const credential = crypto.randomUUID() + '-synthetic-vault';
        const vault = await createVault(credential, context);
        await api(
            '/telegram/connections/' + context.connectionId + '/encryption',
            'POST',
            { scope: 'contents_and_metadata', envelope: vault.envelope },
        );
        const device = await createLocalSharingDevice(
            identity.account,
            'QA ' + name,
        );
        const challenge = await (
            await api('/settings/sharing-devices/challenge', 'POST', {
                name: device.name,
                fingerprint: device.fingerprint,
                public_key: await sharingDevicePublicKey(
                    device,
                    identity.account,
                ),
            })
        ).json();
        await api('/settings/sharing-devices/confirm', 'POST', {
            challenge_id: challenge.challenge_id,
            proof: await proveSharingDevice(
                device,
                identity.account,
                challenge,
            ),
        });
        const card = await newOwnContactCard(
            identity.account,
            identity.instance,
            identity.userId,
            device,
        );
        await api('/settings/trusted-recipients/card', 'PUT', {
            fingerprint: card.fingerprint,
            expected: null,
            digest: card.digest,
        });
        local[name] = { identity, context, credential, vault, card, device };
    }
    stage = 'contact pins';
    for (const [name, peer] of [
        ['sender', 'recipient'],
        ['recipient', 'sender'],
    ]) {
        const a = local[name],
            b = local[peer];
        await pinContact(
            a.identity.account,
            a.identity.instance,
            a.identity.userId,
            b.card.jws,
            b.card.digest,
            peer,
        );
    }
    role = 'sender';
    stage = 'protected source upload';
    const a = local.sender,
        b = local.recipient;
    assert(
        [0, 73, 1048593, 3145745].includes(plaintextSize),
        'Unexpected QA fixture size',
    );
    const bytes = new Uint8Array(plaintextSize);
    for (let offset = 0; offset < bytes.length; offset += 65536) {
        crypto.getRandomValues(
            bytes.subarray(offset, Math.min(offset + 65536, bytes.length)),
        );
    }
    const original = new Blob([bytes]);
    const protectedFile = await encryptFile(
        original,
        a.vault.key,
        a.context,
        signal,
    );
    const storageName = crypto.randomUUID();
    try {
        const metadata = await encryptMetadata(
            {
                name: 'private-qa.txt',
                mime: 'text/plain',
                description: 'private-description',
                tags: ['private-tag'],
            },
            a.vault.key,
            a.context,
            storageName,
        );
        const form = new FormData();
        form.append('file', protectedFile.file, storageName);
        form.append('connection_id', String(a.context.connectionId));
        form.append('encrypted', '1');
        for (const [key, value] of Object.entries(metadata))
            form.append('protected_metadata[' + key + ']', String(value));
        let source = await (await api('/files/upload', 'POST', form)).json();
        if (allowReupload && source.status === 'failed') {
            stage = 'verify consumed stream cannot be retried';
            const refused = await fetch(
                '/file-operations/' + source.operation_id + '/retry',
                {
                    method: 'POST',
                    signal,
                    headers: {
                        'X-Roxifile-Sharing-Scope': a.identity.account,
                        Accept: 'application/json',
                    },
                },
            );
            assert(
                refused.status === 422,
                'Missing upload stream was incorrectly retryable',
            );
            stage = 'resubmit same encrypted source once';
            const failed = source;
            source = await (await api('/files/upload', 'POST', form)).json();
            assert(
                source.status === 'completed' &&
                    source.operation_id !== failed.operation_id &&
                    source.file_id !== failed.file_id,
                'Stream resubmission failed',
            );
        }
        if (real) source = await real.completed(source);
        const senderClient = encryptedGrantClient(
            a.identity,
            () => identities[role],
            signal,
        );
        stage = 'create signed grant';
        const grantInput = {
            fileId: source.file_id,
            credential: a.credential,
            senderDigest: a.card.digest,
            recipientDigest: b.card.digest,
            selection: { name: true, mime: true, description: false },
            expiresAt: new Date(Date.now() + 600000)
                .toISOString()
                .replace(/\.\d{3}Z$/, 'Z'),
            downloadLimit: 1,
        };
        const grant = await senderClient.create(grantInput);
        role = 'recipient';
        stage = 'receive and verify grant';
        const recipientClient = encryptedGrantClient(
            b.identity,
            () => identities[role],
            signal,
        );
        const inbox = await recipientClient.received();
        assert(
            inbox.data.length === 1 && inbox.data[0].id === grant.id,
            'Incorrect grant inventory',
        );
        const proofFor = async (grantId, operation) => {
            const challenge = await (
                await api(
                    '/encrypted-grants/' + grantId + '/challenge/' + operation,
                    'POST',
                )
            ).json();
            return {
                challenge_id: challenge.challenge_id,
                proof: await proveEncryptedGrant(
                    b.device,
                    b.identity.account,
                    grantId,
                    operation,
                    b.card.fingerprint,
                    challenge,
                ),
            };
        };
        const access = (grantId, operation, proof) =>
            fetch('/encrypted-grants/' + grantId + '/access/' + operation, {
                method: 'POST',
                signal,
                headers: {
                    'X-Roxifile-Sharing-Scope': b.identity.account,
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(proof),
            });
        if (exerciseFaults) {
            stage = 'failed real download preparation';
            let rejected = false;
            try {
                await recipientClient.open(inbox.data[0]);
            } catch {
                rejected = true;
            }
            assert(rejected, 'Corrupted preparation was accepted');
            const unchanged = await recipientClient.received();
            assert(
                unchanged.data[0]?.download_count === 0,
                'Failed preparation spent download quota',
            );
            const failedProof = await proofFor(grant.id, 'download');
            assert(
                (await access(grant.id, 'download', failedProof)).status ===
                    409,
                'Failed preparation delivered bytes',
            );
            assert(
                (await access(grant.id, 'download', failedProof)).status ===
                    404,
                'Failed proof was replayable',
            );
            stage = 'retry with fresh challenge';
        }
        if (real && window.qaConfig.grantRace) {
            await real.prepareSecondaryProof(grant.id, challenge => proveEncryptedGrant(
                b.device, b.identity.account, grant.id, 'download', b.card.fingerprint, challenge,
            ));
        }
        const opened = await recipientClient.open(inbox.data[0], (phase) => {
            stage = 'grant ' + phase;
        });
        assert(
            (await digest(opened.file)) === (await digest(original)),
            'Grant plaintext digest mismatch',
        );
        assert(
            opened.details.name === 'private-qa.txt' &&
                !('description' in opened.details),
            'Metadata disclosure mismatch',
        );
        stage = 'independent recipient copy';
        let copied = await recipientClient.saveCopy(
            opened,
            b.context.connectionId,
            b.credential,
        );
        if (real) copied = await real.completed(copied);
        const copySource = await (
            await api('/encrypted-grants/source/' + copied.file_id)
        ).json();
        assert(
            copySource.checksum !== (await digest(protectedFile.file)),
            'Copy reused source ciphertext',
        );
        const copyMetadata = await decryptMetadata(
            copySource.protected_metadata,
            b.vault.key,
            b.context,
            copySource.storage_name,
        );
        assert(
            copyMetadata.name === 'private-qa.txt' &&
                copyMetadata.description === '' &&
                copyMetadata.tags.length === 0,
            'Copy metadata mismatch',
        );
        let preparation = await (
            await api('/files/' + copied.file_id + '/prepare-download', 'POST')
        ).json();
        if (real) preparation = await real.completed(preparation);
        if (preparation.status === 'retrying') {
            const previousOperation = preparation.operation_id;
            preparation = await (
                await api(
                    '/files/' + copied.file_id + '/prepare-download',
                    'POST',
                )
            ).json();
            assert(
                preparation.operation_id === previousOperation,
                'Prepared copy lost its retry operation',
            );
        }
        assert(
            preparation.status === 'completed',
            'Copy download preparation incomplete',
        );
        const downloaded = await (
            await api(
                '/files/' +
                    copied.file_id +
                    '/download?operation_id=' +
                    preparation.operation_id,
            )
        ).blob();
        const decrypted = await new Response(
            await decryptFileStream(
                downloaded,
                b.vault.key,
                b.context,
                signal,
                copySource.header,
            ),
        ).blob();
        assert(
            (await digest(decrypted)) === (await digest(original)),
            'Copy plaintext digest mismatch',
        );
        assert(
            (await recipientClient.received()).data.length === 0,
            'Download quota was not enforced',
        );
        role = 'sender';
        stage = 'revoke';
        await senderClient.revoke(grant.id);
        role = 'recipient';
        const denied = await fetch(
            '/encrypted-grants/' + grant.id + '/challenge/key',
            {
                method: 'POST',
                headers: { 'X-Roxifile-Sharing-Scope': b.identity.account },
                signal,
            },
        );
        assert(denied.status === 404, 'Revoked grant is still accessible');
        if (exerciseFaults) {
            stage = 'expiry after challenge issuance';
            role = 'sender';
            const expiring = await senderClient.create({
                ...grantInput,
                expiresAt: new Date(Date.now() + 60000)
                    .toISOString()
                    .replace(/\.\d{3}Z$/, 'Z'),
            });
            role = 'recipient';
            const proof = await proofFor(expiring.id, 'key');
            assert(
                (await access(expiring.id, 'key', proof)).status === 404,
                'Expired grant delivered its key',
            );
            role = 'sender';
            await senderClient.revoke(expiring.id);
        }
    } finally {
        await protectedFile.dispose();
    }
}

run().then(
    () => {
        window.qaResult = { passed: true, ...(real?.summary() ?? {}) };
        real?.close();
    },
    (error) => {
        real?.close();
        window.qaResult = {
            passed: false,
            error:
                stage +
                ': ' +
                (error instanceof Error ? error.message : 'failed'),
        };
    },
);

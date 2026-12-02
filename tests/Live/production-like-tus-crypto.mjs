import { readFileSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import { createVault, encryptFile, encryptMetadata, unlockVault, decryptFile, decryptMetadata } from '../../resources/js/lib/contentsEncryption.ts';

const root = process.env.ROXI_SHARING_QA_ROOT;
if (!root || root !== process.cwd() || !/^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root) ||
    process.env.ROXI_QA_TUS !== '1' || (process.env.ROXI_QA_TRANSPORT !== 'synthetic' && !(process.env.ROXI_QA_TRANSPORT === 'live' && process.env.ROXI_QA_TUS_LIVE_RECOVERY === '1'))) {
    throw new Error('Isolated tus crypto fixture required');
}
const input = JSON.parse(readFileSync(0, 'utf8'));
const context = input.context;
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const name = 'opaque-' + 'a'.repeat(32);
if (process.argv[2] === 'generate') {
    const password = crypto.randomUUID();
    const vault = await createVault(password, context);
    const plain = randomBytes(1048576 + 17);
    const source = await encryptFile(new Blob([plain]), vault.key, context);
    try {
        const bytes = Buffer.from(await source.file.arrayBuffer());
        const metadata = await encryptMetadata({
            name: 'synthetic-private-name.bin', mime: 'application/octet-stream',
            description: 'd'.repeat(9000), tags: Array.from({length: 100}, (_, i) => String(i).padEnd(180, 'x')),
        }, vault.key, context, name);
        process.stdout.write(JSON.stringify({
            bytes: bytes.toString('base64'), plaintextDigest: digest(plain), password, envelope: vault.envelope,
            registration: {connection_id: context.connectionId, filename: name, length: bytes.length,
                encryption_header: bytes.subarray(0,64).toString('base64'), expected_sha256: digest(bytes), protected_metadata: metadata},
        }));
    } finally {
        await source.dispose();
    }
} else if (process.argv[2] === 'verify') {
    const key = await unlockVault(input.envelope, input.password, context);
    const file = await decryptFile(new Blob([Buffer.from(input.bytes,'base64')]), key, context);
    try {
        if (digest(Buffer.from(await file.file.arrayBuffer())) !== input.plaintextDigest) throw new Error('Ciphertext authentication failed');
        const metadata = await decryptMetadata(input.metadata, key, context, name);
        if (metadata.name !== 'synthetic-private-name.bin' || metadata.tags.length !== 100) throw new Error('Metadata mismatch');
        process.stdout.write(JSON.stringify({verified:true}));
    } finally {
        await file.dispose();
    }
} else {
    throw new Error('Unknown fixture mode');
}

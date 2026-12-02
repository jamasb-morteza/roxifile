import { readFileSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import { createVault, encryptFile, encryptMetadata, unlockVault, decryptFile } from '../../resources/js/lib/contentsEncryption.ts';

const input = JSON.parse(readFileSync(0,'utf8'));
const root = process.env.ROXI_SHARING_QA_ROOT;
if (!root || root !== process.cwd() || !/^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root) ||
    process.env.ROXI_QA_STRESS !== '1' || process.env.ROXI_QA_TRANSPORT !== 'synthetic') {
    throw new Error('Isolated encrypted stress fixture required');
}
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
if (!Array.isArray(input.identities) || input.identities.length !== 8) throw new Error('Bounded user count required');
if (process.argv[2] === 'generate') {
    if (input.tasks.length !== 45) throw new Error('Bounded fixture count required');
    const vaults = await Promise.all(input.identities.map(async context => {
        const password = crypto.randomUUID();
        const vault = await createVault(password, context);
        return {password,...vault};
    }));
    const files = [];
    for (const [user,name] of input.tasks) {
        const context = input.identities[user];
        const vault = vaults[user];
        if (!context || !/^(normal|retry|crash|uncertain)-[a-f0-9]{32}$/.test(name)) throw new Error('Invalid synthetic fixture');
        const plaintext = randomBytes(131072 - 80);
        const encrypted = await encryptFile(new Blob([plaintext]), vault.key, context);
        try {
            const metadata = await encryptMetadata({
                name: 'synthetic-stress.bin', mime: 'application/octet-stream',
                description: '', tags: [],
            }, vault.key, context, name);
            const bytes = Buffer.from(await encrypted.file.arrayBuffer());
            if (bytes.length !== 131072) throw new Error('Unexpected encrypted size');
            files.push({name,bytes:bytes.toString('base64'),metadata,plaintextDigest:digest(plaintext)});
        } finally {
            await encrypted.dispose();
        }
    }
    process.stdout.write(JSON.stringify({
        vaults:vaults.map(({password,envelope}) => ({password,envelope})),files,
    }));
} else if (process.argv[2] === 'verify') {
    if (input.files.length !== 42 || input.vaults.length !== 8) throw new Error('Bounded verification required');
    const keys = await Promise.all(input.vaults.map((vault,i) => unlockVault(vault.envelope,vault.password,input.identities[i])));
    for (const file of input.files) {
        const bytes = Buffer.from(file.bytes,'base64');
        if (bytes.length !== 131072) throw new Error('Invalid returned ciphertext size');
        const opened = await decryptFile(new Blob([bytes]),keys[file.user],input.identities[file.user]);
        try {
            if (digest(Buffer.from(await opened.file.arrayBuffer())) !== file.plaintextDigest) {
                throw new Error('Decrypted stress fixture mismatch');
            }
        } finally {
            await opened.dispose();
        }
    }
    process.stdout.write(JSON.stringify({verified:input.files.length}));
} else {
    throw new Error('Invalid crypto fixture mode');
}

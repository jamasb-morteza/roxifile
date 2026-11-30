// Local synthetic data only. No application, Telegram, credentials or network.
import { createHash, randomBytes, randomUUID } from 'node:crypto';
import { mkdir, writeFile, readFile, lstat } from 'node:fs/promises';
import { join, resolve } from 'node:path';

const sizes = { 'empty.txt': 0, 'small.txt': 73, 'multi.bin': 1048593 };
const sha256 = (bytes) => createHash('sha256').update(bytes).digest('hex');
const [mode, directory, downloadedDirectory] = process.argv.slice(2);
if (
    !directory ||
    !['generate', 'verify'].includes(mode) ||
    (mode === 'generate' && downloadedDirectory) ||
    (mode === 'verify' && !downloadedDirectory)
) {
    console.error(
        'Usage: node tests/Live/telegram-fixtures.mjs generate NEW_DIRECTORY | verify FIXTURE_DIRECTORY DOWNLOAD_DIRECTORY',
    );
    process.exit(1);
}
const root = resolve(directory);
if (mode === 'generate') {
    await mkdir(root, { mode: 0o700 }); // Never overwrite an existing directory.
    const runId = randomUUID();
    const files = [];
    for (const [suffix, size] of Object.entries(sizes)) {
        const name = 'roxifile-f3-' + runId + '-' + suffix;
        const bytes = suffix.endsWith('.txt')
            ? Buffer.from('X'.repeat(size))
            : randomBytes(size);
        await writeFile(join(root, name), bytes, { flag: 'wx', mode: 0o600 });
        files.push({ name, size, sha256: sha256(bytes) });
    }
    await writeFile(
        join(root, 'manifest.json'),
        JSON.stringify({ version: 1, runId, files }, null, 2) + '\n',
        { flag: 'wx', mode: 0o600 },
    );
    console.log('Generated 3 synthetic fixtures and manifest.json in ' + root);
} else {
    const manifest = JSON.parse(
        await readFile(join(root, 'manifest.json'), 'utf8'),
    );
    if (
        manifest.version !== 1 ||
        !/^[a-f0-9-]{36}$/.test(manifest.runId) ||
        !Array.isArray(manifest.files) ||
        manifest.files.length !== 3
    ) {
        throw new Error('Invalid QA manifest.');
    }
    const expected = new Map(
        Object.entries(sizes).map(([suffix, size]) => [
            'roxifile-f3-' + manifest.runId + '-' + suffix,
            size,
        ]),
    );
    for (const file of manifest.files) {
        if (
            !expected.has(file.name) ||
            expected.get(file.name) !== file.size ||
            !/^[a-f0-9]{64}$/.test(file.sha256)
        )
            throw new Error('Invalid QA fixture record.');
        expected.delete(file.name);
        const path = join(resolve(downloadedDirectory), file.name);
        const stat = await lstat(path);
        if (
            !stat.isFile() ||
            stat.size !== file.size ||
            sha256(await readFile(path)) !== file.sha256
        )
            throw new Error('Downloaded fixture mismatch: ' + file.name);
        console.log('PASS ' + file.name + ' (' + file.size + ' bytes)');
    }
    console.log('All downloaded plaintext fixture checks passed.');
}

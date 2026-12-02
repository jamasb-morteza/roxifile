import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createHash } from 'node:crypto';

const root = process.env.ROXI_SHARING_QA_ROOT;
if (!root || root !== process.cwd() || !/^\/tmp\/roxifile-sharing-qa\.[A-Za-z0-9]{8}$/.test(root) ||
    process.env.ROXI_QA_TUS !== '1' || process.env.ROXI_QA_TRANSPORT !== 'synthetic') {
    throw new Error('Isolated tus client fixture required');
}
const { Upload } = createRequire(root + '/tus-client/package.json')('tus-js-client');
const input = JSON.parse(readFileSync(0,'utf8'));
const url = new URL(input.url);
if (url.protocol !== 'http:' || url.hostname !== '127.0.0.1' || url.origin !== process.env.APP_URL ||
    !/^\/files\/tus\/[0-9a-f-]{36}$/.test(url.pathname) || url.search || url.hash) {
    throw new Error('Unexpected isolated upload URL');
}
const bytes = Buffer.from(input.bytes,'base64');
const chunkSize = 524288;
const requests = [];
const chunks = [];
const pause = input.mode === 'pause';
if (!pause && input.mode !== 'resume') throw new Error('Unknown client mode');
let upload;
let timer;
try {
    await new Promise((resolve, reject) => {
        timer = setTimeout(() => {
            upload.abort(false).catch(() => {});
            reject(new Error('Bounded client deadline exceeded'));
        }, 30000);
        upload = new Upload(bytes, {
            uploadUrl: url.href,
            chunkSize,
            headers: input.headers,
            storeFingerprintForResuming: false,
            retryDelays: [],
            onBeforeRequest: request => {
                if (request.getURL() !== url.href) throw new Error('Unexpected upload destination');
                const method = request.getMethod();
                const offset = request.getHeader('Upload-Offset');
                requests.push({method, offset: offset ?? null});
                if (method === 'PATCH') {
                    const start = Number(offset);
                    const chunk = bytes.subarray(start, start + chunkSize);
                    request.setHeader('Upload-Checksum', 'sha256 ' + createHash('sha256').update(chunk).digest('base64'));
                }
            },
            onChunkComplete: (size, accepted) => {
                chunks.push({size, accepted});
                if (pause) upload.abort(false).then(resolve, reject);
            },
            onSuccess: () => pause ? reject(new Error('Pause missed first chunk')) : resolve(),
            onError: error => reject(new Error('tus-js-client transfer failed: ' + (error.originalResponse?.getStatus() ?? 'no status'))),
        });
        upload.start();
    });
} finally {
    clearTimeout(timer);
}
process.stdout.write(JSON.stringify({requests,chunks}));

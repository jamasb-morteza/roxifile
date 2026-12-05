import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import {
    createHmac,
    publicEncrypt,
    constants,
    randomBytes,
    randomUUID,
} from 'node:crypto';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { once } from 'node:events';

void test(
    'Chromium decrypts authenticated media chunks directly into MediaSource',
    { skip: !process.env.CHROME_BIN, timeout: 180000 },
    async () => {
        const { createServer } = await import('vite');
        const root = path.resolve(import.meta.dirname, '../..');
        const directory = await mkdtemp(
            path.join(tmpdir(), 'roxifile-encrypted-media-'),
        );
        const server = await createServer({
            configFile: false,
            root,
            cacheDir: path.join(directory, 'vite-cache'),
            resolve: { alias: { '@': path.join(root, 'resources/js') } },
            server: { host: '127.0.0.1', port: 0 },
        });
        server.middlewares.stack.unshift({
            route: '',
            handle: async (req, res, next) => {
                if (req.url !== '/__encrypted_media_test') return next();
                res.setHeader('Content-Type', 'text/html');
                res.end(
                    await server.transformIndexHtml(
                        req.url,
                        `<html><body><video controls></video><script type="module">
                        import { encryptFile, decryptFileStream, createSharingDeviceKey, sharingDeviceFingerprint, wrapSharedFileKey, openSharedFileStream } from '/resources/js/lib/contentsEncryption.ts';
                        import { prepareEncryptedStorageCopy, blobDigest, encryptedStorageCopySupported, compareResumedEncryptedCopy } from '/resources/js/lib/encryptedStorageCopy.ts';
                        window.runLargeEncryptedMigration = async () => {
                            const size=33*1024*1024+3;
                            const fromContext={userId:7,connectionId:31},toContext={userId:7,connectionId:32};
                            const from=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(7),'HKDF',false,['deriveKey']);
                            const to=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(8),'HKDF',false,['deriveKey']);
                            const root=await navigator.storage.getDirectory();
                            const count=async()=>{let n=0;for await(const [name] of root.entries())if(name.startsWith('roxifile-transfer-'))n++;return n;};
                            const before=await count();
                            const original=await encryptFile(new Blob([new Uint8Array(size).fill(91)]),from,fromContext);
                            let result,verified=false,onlyCiphertext=false;
                            try{
                                const source={id:1,size:original.file.size,connection_id:31,encryption_mode:'contents',encryption_header:btoa(String.fromCharCode(...new Uint8Array(await original.file.slice(0,64).arrayBuffer()))),checksum:await blobDigest(original.file),storage_name:'fixture.bin',name:'fixture.bin',mime_type:'application/octet-stream',metadata_protected:false,protected_metadata:null};
                                if(!encryptedStorageCopySupported(source.size,64*1024*1024))throw Error('Large encrypted copy should use OPFS');
                                result=await prepareEncryptedStorageCopy(source,new Response(original.file),from,to,toContext,()=>{},new AbortController().signal,64*1024*1024);
                                onlyCiphertext=true;
                                for await(const [name,handle] of root.entries()){
                                    if(name.startsWith('roxifile-transfer-')&&handle.kind==='file'){
                                        const staged=await handle.getFile();
                                        if(await staged.slice(0,8).text()!=='ROXIF001')onlyCiphertext=false;
                                    }
                                }
                                const reader=(await decryptFileStream(result.staged.file,to,toContext)).getReader();
                                let total=0,matching=true;
                                try{for(;;){const {done,value}=await reader.read();if(done)break;total+=value.length;if(value.some(v=>v!==91))matching=false;}}
                                finally{reader.releaseLock();}
                                const target={...source,id:2,connection_id:32,checksum:result.digest,encryption_header:btoa(String.fromCharCode(...new Uint8Array(await result.staged.file.slice(0,64).arrayBuffer())))};
                                await compareResumedEncryptedCopy(source,original.file,from,target,result.staged.file,to,7,()=>{},new AbortController().signal);
                                verified=matching&&total===size&&result.digest!==source.checksum;
                            }finally{await result?.staged.dispose();await original.dispose();}
                            return {verified,onlyCiphertext,cleaned:await count()===before};
                        };
                        import { createLocalSharingDevice, localSharingDevices, sharingDevicePublicKey, proveSharingDevice, forgetLocalSharingDevice } from '/resources/js/lib/sharingDeviceIdentity.ts';
                        import { newOwnContactCard, ownContactCards, trustedContacts, pinContact, revokeContactTrust, forgetOwnContactCard } from '/resources/js/lib/sharingContactStore.ts';
                        import { wrapAuthenticatedFileKey, openAuthenticatedFileStream } from '/resources/js/lib/sharingContactCrypto.ts';
                        import { runGrantIntegrationBrowser } from '/tests/frontend/encryptedGrantBrowserFixture.mjs';
                        window.runGrantIntegrationBrowser = runGrantIntegrationBrowser;
                        window.createDeviceTest = async () => {
                            const scope = 'a'.repeat(64);
                            const device = await createLocalSharingDevice(scope, 'Chromium test');
                            const card = await newOwnContactCard(scope, 'c'.repeat(64), 7, device);
                            return { fingerprint: device.fingerprint, publicKey: await sharingDevicePublicKey(device, scope), extractable: device.privateKey.extractable, cardDigest: card.digest };
                        };
                        window.proveDeviceTest = async (challenge, fingerprint, cardDigest) => {
                            const scope = 'a'.repeat(64);
                            const rows = await localSharingDevices(scope);
                            const device = rows.find(row => row.fingerprint === fingerprint);
                            if (!device) throw new Error('Persisted device is missing');
                            const proof = await proveSharingDevice(device, scope, challenge);
                            const isolated = (await localSharingDevices('b'.repeat(64))).length === 0;
                            const wrong = await createLocalSharingDevice('b'.repeat(64), 'Other account');
                            let wrongDeviceDenied = false;
                            let wrongScopeDenied = false;
                            try { await proveSharingDevice(wrong, 'b'.repeat(64), challenge); } catch { wrongDeviceDenied = true; }
                            try { await proveSharingDevice(device, 'b'.repeat(64), challenge); } catch { wrongScopeDenied = true; }
                            const instance = 'c'.repeat(64);
                            const otherScope = 'b'.repeat(64);
                            const persisted = (await ownContactCards(scope, instance, 7)).find(row => row.digest === cardDigest);
                            const signingPersisted = !!persisted && !persisted.signingKeys.privateKey.extractable;
                            if (!signingPersisted) throw new Error('Signing key not persisted');
                            const peer = await newOwnContactCard(otherScope, instance, 9, wrong);
                            const replacement = await newOwnContactCard(otherScope, instance, 9, wrong);
                            let wrongPinDenied = false;
                            let replacementDenied = false;
                            let revokedDenied = false;
                            try { await pinContact(scope, instance, 7, peer.jws, 'f'.repeat(64), 'Peer'); } catch { wrongPinDenied = true; }
                            await pinContact(scope, instance, 7, peer.jws, peer.digest, 'Peer');
                            try { await pinContact(scope, instance, 7, replacement.jws, replacement.digest, 'Peer'); } catch { replacementDenied = true; }
                            await revokeContactTrust(scope, peer.digest);
                            try { await pinContact(scope, instance, 7, peer.jws, peer.digest, 'Peer'); } catch { revokedDenied = true; }
                            await pinContact(scope, instance, 7, replacement.jws, replacement.digest, 'Peer');
                            const extra = await createLocalSharingDevice(otherScope, 'Second device');
                            const extraCard = await newOwnContactCard(otherScope, instance, 9, extra);
                            await pinContact(scope, instance, 7, extraCard.jws, extraCard.digest, 'Peer 2');
                            const pins = await trustedContacts(scope, instance);
                            const contactIsolation = (await trustedContacts(otherScope, instance)).length === 0;
                            const multipleDevices = pins.filter(row => !row.revoked).length === 2;
                            const master = await crypto.subtle.importKey('raw', crypto.getRandomValues(new Uint8Array(32)), 'HKDF', false, ['deriveKey']);
                            const owner = { userId: 7, connectionId: 19 };
                            const encrypted = await encryptFile(new Blob(['signed browser fixture']), master, owner);
                            let authenticatedRoundTrip = false;
                            try {
                                const header = btoa(String.fromCharCode(...new Uint8Array(await encrypted.file.slice(0, 64).arrayBuffer())));
                                const fileScope = { instance, grantId: 'browser-grant', owner, fileId: 8, recipientId: 9, recipientFingerprint: wrong.fingerprint, header };
                                const envelope = await wrapAuthenticatedFileKey(master, persisted.jws, persisted.digest, persisted.signingKeys.privateKey, replacement.jws, replacement.digest, fileScope);
                                const stream = await openAuthenticatedFileStream(encrypted.file, wrong.privateKey, persisted.jws, persisted.digest, replacement.jws, replacement.digest, fileScope, envelope);
                                authenticatedRoundTrip = await new Response(stream).text() === 'signed browser fixture';
                            } finally { await encrypted.dispose(); }
                            await forgetOwnContactCard(scope, persisted.digest);
                            const signingRemoved = (await ownContactCards(scope, instance, 7)).length === 0;
                            await forgetOwnContactCard(otherScope, peer.digest);
                            await forgetOwnContactCard(otherScope, replacement.digest);
                            await forgetOwnContactCard(otherScope, extraCard.digest);
                            await forgetLocalSharingDevice(otherScope, extra.fingerprint);
                            await forgetLocalSharingDevice(scope, fingerprint);
                            await forgetLocalSharingDevice('b'.repeat(64), wrong.fingerprint);
                            return { proof, isolated, wrongDeviceDenied, wrongScopeDenied, removed: (await localSharingDevices(scope)).length === 0, signingPersisted, signingRemoved, wrongPinDenied, replacementDenied, revokedDenied, contactIsolation, multipleDevices, authenticatedRoundTrip };
                        };
                        import { createSharingDemo } from '/resources/js/lib/encryptedSharingDemo.ts';
                        import { inertTextPreview } from '/resources/js/lib/encryptedSharePresentation.ts';
                        window.runPresentationDemo = async () => {
                            const signal = new AbortController().signal;
                            const demo = await createSharingDemo(signal);
                            try {
                                const grant = await demo.create(0, {name:true,mime:true,description:false}, 10, 1, signal);
                                let wrongDenied = false;
                                try { await demo.open(grant, 1, signal); } catch { wrongDenied = true; }
                                const opened = await demo.open(grant, 0, signal);
                                const preview = await inertTextPreview(opened.file, opened.details);
                                const copyVerified = await demo.copy(opened.file, signal);
                                let exhaustedDenied = false;
                                try { await demo.open(grant, 0, signal); } catch { exhaustedDenied = true; }
                                const revoked = await demo.create(1, {name:false,mime:false,description:false}, 10, 2, signal);
                                demo.revoke(revoked);
                                let revokedDenied = false;
                                try { await demo.open(revoked, 1, signal); } catch { revokedDenied = true; }
                                return { wrongDenied, exhaustedDenied, revokedDenied, copyVerified, name: opened.details.name, descriptionHidden: !('description' in opened.details), previewMatches: preview === await opened.file.text() };
                            } finally { await demo.dispose(); }
                        };
                        window.runEncryptedSharingTest = async () => {
                            const owner = { userId: 7, connectionId: 19 };
                            const material = crypto.getRandomValues(new Uint8Array(32));
                            const vault = await crypto.subtle.importKey('raw', material, 'HKDF', false, ['deriveKey']);
                            material.fill(0);
                            const bytes = new Uint8Array(1048576 + 17).fill(42);
                            const encrypted = await encryptFile(new Blob([bytes]), vault, owner);
                            try {
                                const device = await createSharingDeviceKey();
                                const other = await createSharingDeviceKey();
                                const header = btoa(String.fromCharCode(...new Uint8Array(await encrypted.file.slice(0, 64).arrayBuffer())));
                                const scope = { instance: 'browser-test', grantId: 'grant-a', owner, fileId: 8, recipientId: 9, recipientFingerprint: await sharingDeviceFingerprint(device.publicKey), header };
                                const envelope = await wrapSharedFileKey(vault, device.publicKey, scope);
                                const stream = await openSharedFileStream(encrypted.file, device.privateKey, scope, envelope);
                                const result = new Uint8Array(await new Response(stream).arrayBuffer());
                                let denied = false;
                                try {
                                    await openSharedFileStream(encrypted.file, other.privateKey, scope, envelope);
                                } catch {
                                    denied = true;
                                }
                                return {
                                    matchingBytes: result.length === bytes.length && result.every(byte => byte === 42),
                                    privateKeyExtractable: device.privateKey.extractable,
                                    wrongDeviceDenied: denied,
                                };
                            } finally {
                                await encrypted.dispose();
                            }
                        };
                        window.runEncryptedMediaTest = async () => {
                            const mime = 'video/webm;codecs=vp8';
                            if (!MediaSource.isTypeSupported(mime)) {
                                return { supported: false, mime };
                            }
                            const canvas = document.createElement('canvas');
                            canvas.width = 320;
                            canvas.height = 240;
                            const context2d = canvas.getContext('2d');
                            const pixels = context2d.createImageData(320, 240);
                            let random = 0x12345678;
                            const chunks = [];
                            const recordingStream = canvas.captureStream(24);
                            const recorder = new MediaRecorder(recordingStream, {
                                mimeType: mime,
                                videoBitsPerSecond: 12000000,
                            });
                            recorder.ondataavailable = event => {
                                if (event.data.size) chunks.push(event.data);
                            };
                            const stopped = new Promise(resolve => recorder.addEventListener('stop', resolve, { once: true }));
                            recorder.start();
                            for (let frame = 0; frame < 96; frame++) {
                                for (let index = 0; index < pixels.data.length; index += 4) {
                                    random ^= random << 13;
                                    random ^= random >>> 17;
                                    random ^= random << 5;
                                    pixels.data[index] = random & 255;
                                    pixels.data[index + 1] = (random >>> 8) & 255;
                                    pixels.data[index + 2] = (random >>> 16) & 255;
                                    pixels.data[index + 3] = 255;
                                }
                                context2d.putImageData(pixels, 0, 0);
                                await new Promise(resolve => setTimeout(resolve, 42));
                            }
                            recorder.stop();
                            await stopped;
                            recordingStream.getTracks().forEach(track => track.stop());
                            const plaintext = new Blob(chunks, { type: mime });
                            if (plaintext.size <= 1048576) {
                                throw new Error('The browser fixture did not exceed one authenticated chunk.');
                            }
                            const identity = { userId: 7, connectionId: 19 };
                            const rawKey = crypto.getRandomValues(new Uint8Array(32));
                            const key = await crypto.subtle.importKey('raw', rawKey, 'HKDF', false, ['deriveKey']);
                            const encrypted = await encryptFile(plaintext, key, identity);
                            const header = new Uint8Array(await encrypted.file.slice(0, 64).arrayBuffer());
                            const expectedHeader = btoa(String.fromCharCode(...header));
                            const stream = await decryptFileStream(encrypted.file, key, identity, undefined, expectedHeader);
                            const mediaSource = new MediaSource();
                            const objectUrl = URL.createObjectURL(mediaSource);
                            const video = document.querySelector('video');
                            video.src = objectUrl;
                            await new Promise((resolve, reject) => {
                                mediaSource.addEventListener('sourceopen', resolve, { once: true });
                                mediaSource.addEventListener('sourceclose', () => reject(new Error('MediaSource closed before opening.')), { once: true });
                            });
                            const sourceBuffer = mediaSource.addSourceBuffer(mime);
                            const reader = stream.getReader();
                            let decryptedBytes = 0;
                            let decryptedChunks = 0;
                            let largestChunk = 0;
                            const append = bytes => new Promise((resolve, reject) => {
                                const onUpdateEnd = () => {
                                    sourceBuffer.removeEventListener('error', onError);
                                    bytes.fill(0);
                                    resolve();
                                };
                                const onError = () => reject(new Error('MediaSource rejected decrypted media.'));
                                sourceBuffer.addEventListener('updateend', onUpdateEnd, { once: true });
                                sourceBuffer.addEventListener('error', onError, { once: true });
                                sourceBuffer.appendBuffer(bytes);
                            });
                            while (true) {
                                const { done, value } = await reader.read();
                                if (done) break;
                                decryptedChunks++;
                                decryptedBytes += value.byteLength;
                                largestChunk = Math.max(largestChunk, value.byteLength);
                                await append(value);
                            }
                            mediaSource.endOfStream();
                            if (video.readyState < 1) {
                                await Promise.race([
                                    new Promise(resolve => video.addEventListener('loadedmetadata', resolve, { once: true })),
                                    new Promise((_, reject) => setTimeout(() => reject(new Error('MediaSource did not expose WebM metadata.')), 10000)),
                                ]);
                            }
                            await video.play();
                            video.pause();
                            const result = {
                                supported: true,
                                mime,
                                plaintextBytes: plaintext.size,
                                ciphertextBytes: encrypted.file.size,
                                decryptedBytes,
                                decryptedChunks,
                                largestChunk,
                                videoWidth: video.videoWidth,
                                videoHeight: video.videoHeight,
                                mediaSourceEnded: mediaSource.readyState === 'ended',
                                sourceIsMediaSource: video.src === objectUrl,
                                streamedFileRemainedCiphertextUntilDispose: encrypted.file.size > plaintext.size,
                            };
                            video.pause();
                            video.removeAttribute('src');
                            video.load();
                            URL.revokeObjectURL(objectUrl);
                            await encrypted.dispose();
                            rawKey.fill(0);
                            return result;
                        };
                        </script></body></html>`,
                    ),
                );
            },
        });

        let chrome;
        let socket;
        try {
            await server.listen();
            const origin = `http://127.0.0.1:${server.httpServer.address().port}`;
            chrome = spawn(
                process.env.CHROME_BIN,
                [
                    '--no-sandbox',
                    '--headless',
                    '--disable-gpu',
                    '--autoplay-policy=no-user-gesture-required',
                    '--remote-debugging-port=0',
                    `--user-data-dir=${path.join(directory, 'profile')}`,
                    'about:blank',
                ],
                { stdio: ['ignore', 'ignore', 'pipe'] },
            );
            const endpoint = await new Promise((resolve, reject) => {
                let output = '';
                chrome.once('error', reject);
                chrome.once('exit', () =>
                    reject(new Error(`Browser exited: ${output}`)),
                );
                chrome.stderr.on('data', (chunk) => {
                    output += chunk;
                    const match = output.match(
                        /DevTools listening on (ws:\/\/[^\s]+)/,
                    );
                    if (match) resolve(match[1]);
                });
            });
            socket = new WebSocket(endpoint);
            await once(socket, 'open');
            let sequence = 0;
            const pending = new Map();
            socket.addEventListener('message', (event) => {
                const response = JSON.parse(event.data);
                const callback = pending.get(response.id);
                if (!callback) return;
                pending.delete(response.id);
                if (response.error) {
                    callback.reject(new Error(response.error.message));
                } else {
                    callback.resolve(response.result);
                }
            });
            function send(method, params = {}, sessionId) {
                const id = ++sequence;
                return new Promise((resolve, reject) => {
                    const timeout = setTimeout(() => {
                        pending.delete(id);
                        reject(
                            new Error(
                                `CDP timeout: ${method} ${params.expression?.slice(0, 40) ?? ''}`,
                            ),
                        );
                    }, 30000);
                    pending.set(id, {
                        resolve: (value) => {
                            clearTimeout(timeout);
                            resolve(value);
                        },
                        reject: (error) => {
                            clearTimeout(timeout);
                            reject(error);
                        },
                    });
                    socket.send(
                        JSON.stringify({ id, method, params, sessionId }),
                    );
                });
            }
            const { targetId } = await send('Target.createTarget', {
                url: 'about:blank',
            });
            const { sessionId } = await send('Target.attachToTarget', {
                targetId,
                flatten: true,
            });
            await send('Runtime.enable', {}, sessionId);
            await send('Page.enable', {}, sessionId);
            await send(
                'Page.navigate',
                { url: `${origin}/__encrypted_media_test` },
                sessionId,
            );
            for (let attempt = 0; attempt < 200; attempt++) {
                const ready = await send(
                    'Runtime.evaluate',
                    {
                        expression:
                            'typeof window.runEncryptedMediaTest === "function"',
                        returnByValue: true,
                    },
                    sessionId,
                );
                if (ready.result.value) break;
                if (attempt === 199) {
                    assert.fail('Browser harness page did not finish loading.');
                }
                await new Promise((resolve) => setTimeout(resolve, 25));
            }
            const created = await send(
                'Runtime.evaluate',
                {
                    expression: 'createDeviceTest()',
                    awaitPromise: true,
                    returnByValue: true,
                },
                sessionId,
            );
            assert.equal(
                created.exceptionDetails,
                undefined,
                JSON.stringify(created.exceptionDetails),
            );
            const { publicKey, fingerprint, extractable, cardDigest } =
                created.result.value;
            assert.equal(extractable, false);
            const secret = randomBytes(32);
            const challenge_id = randomUUID();
            const ciphertext = publicEncrypt(
                {
                    key: Buffer.from(publicKey, 'base64'),
                    type: 'spki',
                    format: 'der',
                    padding: constants.RSA_PKCS1_OAEP_PADDING,
                    oaepHash: 'sha256',
                },
                secret,
            ).toString('base64');
            const expected = createHmac('sha256', secret)
                .update(
                    'roxifile:device-enrollment:v1:' +
                        challenge_id +
                        ':' +
                        'a'.repeat(64) +
                        ':' +
                        fingerprint,
                )
                .digest('hex');
            const { targetId: secondTarget } = await send(
                'Target.createTarget',
                { url: 'about:blank' },
            );
            const { sessionId: secondSession } = await send(
                'Target.attachToTarget',
                { targetId: secondTarget, flatten: true },
            );
            await send('Runtime.enable', {}, secondSession);
            await send('Page.enable', {}, secondSession);
            await send(
                'Page.navigate',
                { url: origin + '/__encrypted_media_test' },
                secondSession,
            );
            for (let attempt = 0; attempt < 200; attempt++) {
                const ready = await send(
                    'Runtime.evaluate',
                    {
                        expression:
                            'typeof window.proveDeviceTest === "function"',
                        returnByValue: true,
                    },
                    secondSession,
                );
                if (ready.result?.value) break;
                if (attempt === 199)
                    assert.fail(
                        'Second device test page did not finish loading.',
                    );
                await new Promise((resolve) => setTimeout(resolve, 50));
            }
            const proof = await send(
                'Runtime.evaluate',
                {
                    expression:
                        'proveDeviceTest(' +
                        JSON.stringify({ challenge_id, ciphertext }) +
                        ',' +
                        JSON.stringify(fingerprint) +
                        ',' +
                        JSON.stringify(cardDigest) +
                        ')',
                    awaitPromise: true,
                    returnByValue: true,
                },
                secondSession,
            );
            assert.equal(
                proof.exceptionDetails,
                undefined,
                JSON.stringify(proof.exceptionDetails),
            );
            assert.deepEqual(proof.result.value, {
                proof: expected,
                isolated: true,
                wrongDeviceDenied: true,
                wrongScopeDenied: true,
                removed: true,
                signingPersisted: true,
                signingRemoved: true,
                wrongPinDenied: true,
                replacementDenied: true,
                revokedDenied: true,
                contactIsolation: true,
                multipleDevices: true,
                authenticatedRoundTrip: true,
            });
            await send('Target.closeTarget', { targetId: secondTarget });
            await send('Target.activateTarget', { targetId });
            const integration = await send(
                'Runtime.evaluate',
                {
                    expression: 'runGrantIntegrationBrowser()',
                    awaitPromise: true,
                    returnByValue: true,
                },
                sessionId,
            );
            assert.equal(
                integration.exceptionDetails,
                undefined,
                JSON.stringify(integration.exceptionDetails),
            );
            assert.deepEqual(integration.result.value, {
                created: true,
                opened: true,
                metadataHidden: true,
                uploadVerified: true,
                proofs: 4,
                staleDenied: true,
                saved: true,
            });
            const presentation = await send(
                'Runtime.evaluate',
                {
                    expression: 'runPresentationDemo()',
                    awaitPromise: true,
                    returnByValue: true,
                },
                sessionId,
            );
            assert.equal(
                presentation.exceptionDetails,
                undefined,
                JSON.stringify(presentation.exceptionDetails),
            );
            assert.deepEqual(presentation.result.value, {
                wrongDenied: true,
                exhaustedDenied: true,
                revokedDenied: true,
                copyVerified: true,
                name: 'demo.txt',
                descriptionHidden: true,
                previewMatches: true,
            });
            const sharing = await send(
                'Runtime.evaluate',
                {
                    expression: 'runEncryptedSharingTest()',
                    awaitPromise: true,
                    returnByValue: true,
                },
                sessionId,
            );
            assert.equal(
                sharing.exceptionDetails,
                undefined,
                JSON.stringify(sharing.exceptionDetails),
            );
            assert.deepEqual(sharing.result.value, {
                matchingBytes: true,
                privateKeyExtractable: false,
                wrongDeviceDenied: true,
            });
            const migration = await send('Runtime.evaluate', {
                expression: 'runLargeEncryptedMigration()', awaitPromise: true, returnByValue: true,
            }, sessionId);
            assert.equal(migration.exceptionDetails, undefined, JSON.stringify(migration.exceptionDetails));
            assert.deepEqual(migration.result.value, {verified:true,onlyCiphertext:true,cleaned:true});
            const result = await send(
                'Runtime.evaluate',
                {
                    expression: 'runEncryptedMediaTest()',
                    awaitPromise: true,
                    returnByValue: true,
                },
                sessionId,
            );
            assert.equal(
                result.exceptionDetails,
                undefined,
                JSON.stringify(result.exceptionDetails),
            );
            const value = result.result.value;
            assert.equal(value.supported, true, JSON.stringify(value));
            assert.ok(value.plaintextBytes > 1048576, JSON.stringify(value));
            assert.equal(value.decryptedBytes, value.plaintextBytes);
            assert.ok(value.decryptedChunks > 1, JSON.stringify(value));
            assert.ok(value.largestChunk <= 1048576, JSON.stringify(value));
            assert.ok(value.videoWidth > 0, JSON.stringify(value));
            assert.ok(value.videoHeight > 0, JSON.stringify(value));
            assert.equal(value.mediaSourceEnded, true);
            assert.equal(value.sourceIsMediaSource, true);
            assert.equal(
                value.streamedFileRemainedCiphertextUntilDispose,
                true,
            );
        } catch (error) {
            process.stderr.write(`${error.stack ?? error}\n`);
            throw error;
        } finally {
            socket?.close();
            chrome?.kill();
            await server.close();
            if (chrome && chrome.exitCode === null) await once(chrome, 'exit');
            await rm(directory, { recursive: true, force: true });
        }
    },
);

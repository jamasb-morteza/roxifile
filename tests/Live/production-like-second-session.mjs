/** A second real Fortify HTTP session, only for the isolated quota race. */
export function secondSessionHandler(initial, token) {
    if (!initial.realServices || !initial.grantRace || initial.live || !/^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/.test(initial.httpOrigin)) {
        throw new Error('Second session requires isolated synthetic grant race');
    }
    const cookies = new Map();
    let authenticated = false;
    let grantId;
    let issuedChallenge;
    let sent = false;

    async function request(path, body) {
        const headers = {
            Accept: 'application/json',
            Cookie: Array.from(cookies, ([key,value]) => key + '=' + value).join('; '),
        };
        if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            headers['X-XSRF-TOKEN'] = decodeURIComponent(cookies.get('XSRF-TOKEN') ?? '');
            headers['X-Roxifile-Sharing-Scope'] = initial.identities.recipient.account;
        }
        const response = await fetch(initial.httpOrigin + path, {
            method: body === undefined ? 'GET' : 'POST',
            headers, body: body === undefined ? undefined : JSON.stringify(body),
            redirect: 'manual', signal: AbortSignal.timeout(15000),
        });
        for (const header of response.headers.getSetCookie()) {
            const pair = header.split(';',1)[0], separator = pair.indexOf('=');
            cookies.set(pair.slice(0,separator),pair.slice(separator+1));
        }
        return response;
    }

    async function login() {
        for (const [path,body] of [
            ['/login',undefined],
            ['/login',initial.credentials.recipient],
            ['/user/confirm-password',{password:initial.credentials.recipient.password}],
        ]) {
            const response = await request(path,body);
            if (!response.ok) throw new Error('Second session authentication failed');
            await response.body?.cancel();
        }
        authenticated = true;
    }

    return async (req, res) => {
        if (req.method !== 'POST' || req.headers['x-qa-token'] !== token) {
            res.statusCode = 403;
            res.end();
            return;
        }
        try {
            let body = '';
            for await (const chunk of req) {
                body += chunk;
                if (body.length > 4096) throw new Error('Invalid bounded quota race request');
            }
            const input = JSON.parse(body);
            if (!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(input.grantId)) throw new Error('Invalid QA grant ID');
            let response;
            if (req.url === '/__qa_second_challenge' && !grantId) {
                grantId = input.grantId;
                await login();
                response = await request('/encrypted-grants/' + grantId + '/challenge/download', {});
                if (!response.ok) throw new Error('Second session challenge rejected');
                const challenge = await response.json();
                issuedChallenge = challenge.challenge_id;
                res.setHeader('Content-Type','application/json');
                res.setHeader('Cache-Control','no-store');
                res.end(JSON.stringify(challenge));
                return;
            }
            if (req.url !== '/__qa_second_download' || !authenticated || sent || input.grantId !== grantId ||
                input.proof?.challenge_id !== issuedChallenge || typeof input.proof?.proof !== 'string' || !/^[a-f0-9]{64}$/.test(input.proof.proof)) {
                throw new Error('Unexpected quota race operation');
            }
            sent = true;
            response = await request('/encrypted-grants/' + grantId + '/access/download', input.proof);
            const bytes = Buffer.from(await response.arrayBuffer());
            if (bytes.length > 2 * 1024 * 1024) throw new Error('Oversized quota race response');
            res.statusCode = response.status;
            res.setHeader('Content-Type',response.headers.get('Content-Type') ?? 'application/json');
            res.setHeader('Cache-Control','no-store');
            res.end(bytes);
        } catch {
            res.statusCode = 500;
            res.end();
        }
    };
}

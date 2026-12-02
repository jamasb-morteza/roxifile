/** Real same-origin HTTP, Fortify sessions, CSRF and private Reverb channels. */
export function realServiceFetch(originalFetch, config, currentRole, signal) {
    let activeRole;
    let socket;
    const events = [];
    const proofRaces = [];
    let secondaryProof;
    const csrf = () => decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
    const request = (path, options = {}) => {
        const headers = new Headers(options.headers);
        headers.set('Accept', 'application/json');
        if (options.method && options.method !== 'GET') headers.set('X-XSRF-TOKEN', csrf());
        if (typeof options.body === 'string') headers.set('Content-Type', 'application/json');
        return originalFetch(path, { ...options, headers, credentials: 'same-origin', signal: options.signal ?? signal });
    };
    async function requireOk(response, label) {
        if (!response.ok) throw new Error(label + ' HTTP ' + response.status);
        return response;
    }
    const wait = (ms) => new Promise(resolve => setTimeout(resolve, ms));
    async function subscribe(role) {
        const channel = 'private-App.Models.User.' + config.identities[role].userId;
        const other = 'private-App.Models.User.' + config.identities[role === 'sender' ? 'recipient' : 'sender'].userId;
        socket = new WebSocket(config.reverbUrl);
        const ws = socket;
        let resolveConnected, resolveSubscribed;
        const connected = new Promise(resolve => { resolveConnected = resolve; });
        const subscribed = new Promise(resolve => { resolveSubscribed = resolve; });
        ws.addEventListener('message', ({data}) => {
            const packet = JSON.parse(data);
            const payload = typeof packet.data === 'string' && packet.data !== '' ? JSON.parse(packet.data) : packet.data;
            if (packet.event === 'pusher:connection_established') resolveConnected(payload.socket_id);
            else if (packet.event === 'pusher_internal:subscription_succeeded') resolveSubscribed();
            else if (packet.event.startsWith('file.') && packet.channel === channel) events.push({role, event: packet.event, ...payload});
        });
        const within = promise => Promise.race([promise, wait(10000).then(() => { throw new Error('Reverb handshake timeout'); })]);
        const socket_id = await within(connected);
        const deny = await request('/broadcasting/auth', {method:'POST', body:JSON.stringify({socket_id, channel_name:other})});
        if (deny.status !== 403) throw new Error('Cross-user private channel authorization not denied: ' + deny.status);
        const authorization = await (await requireOk(await request('/broadcasting/auth', {method:'POST', body:JSON.stringify({socket_id, channel_name:channel})}), 'Reverb auth')).json();
        ws.send(JSON.stringify({event:'pusher:subscribe', data:{channel, auth:authorization.auth}}));
        await within(subscribed);
    }
    async function login(role) {
        if (activeRole === role) return;
        socket?.close();
        if (activeRole) await request('/logout', {method:'POST', redirect:'manual'});
        await requireOk(await originalFetch('/login', {credentials:'same-origin', signal}), 'Login page');
        if (!csrf()) throw new Error('Missing real CSRF cookie');
        await requireOk(await request('/login', {method:'POST', body:JSON.stringify(config.credentials[role])}), 'Fortify login');
        await requireOk(await request('/user/confirm-password', {method:'POST', body:JSON.stringify({password:config.credentials[role].password})}), 'Fortify password confirmation');
        activeRole = role;
        await subscribe(role);
    }
    return {
        async fetch(path, options = {}) {
            await login(currentRole());
            if (config.grantRace && options.method === 'POST' &&
                (path === '/settings/sharing-devices/confirm' || /\/access\/(key|download)$/.test(path))) {
                const requests = Array.from({length: 6}, () => request(path, options));
                const independent = path.endsWith('/access/download') && secondaryProof;
                if (independent) {
                    const primary = JSON.parse(options.body);
                    if (primary.challenge_id === secondaryProof.proof.challenge_id) throw new Error('Distinct proof required');
                    requests.push(originalFetch('/__qa_second_download', {
                        method:'POST', headers:{'X-QA-Token':config.token,'Content-Type':'application/json'},
                        body:JSON.stringify(secondaryProof), signal,
                    }));
                }
                const replies = await Promise.all(requests);
                const accepted = replies.filter(reply => reply.ok);
                const denied = replies.filter(reply => !reply.ok);
                if (accepted.length !== 1 || denied.length !== requests.length - 1 || denied.some(reply => ![404, 422].includes(reply.status))) {
                    throw new Error('Proof race violated single-use contract: '+path.split('/').at(-1)+' '+replies.map(reply => reply.status).join(','));
                }
                proofRaces.push({operation:path.split('/').at(-1),accepted:1,denied:requests.length-1,independentSessions:independent ? 2 : 1,statuses:replies.map(reply => reply.status)});
                await Promise.all(denied.map(reply => reply.body?.cancel()));
                return accepted[0];
            }
            return request(path, options);
        },
        async prepareSecondaryProof(grantId, prove) {
            if (!config.grantRace) return;
            const challenge = await (await requireOk(await originalFetch('/__qa_second_challenge', {
                method:'POST', headers:{'X-QA-Token':config.token,'Content-Type':'application/json'},
                body:JSON.stringify({grantId}), signal,
            }), 'Second session challenge')).json();
            secondaryProof = {grantId, proof: {challenge_id:challenge.challenge_id, proof:await prove(challenge)}};
        },
        async completed(result) {
            for (let attempt = 0; attempt < 900; attempt++) {
                if (signal.aborted) throw signal.reason;
                const reply = await requireOk(await request('/file-operations?ids%5B%5D=' + result.operation_id), 'Operation status');
                const operation = (await reply.json()).operations[0];
                if (!operation || operation.operation_id !== result.operation_id) throw new Error('Operation missing or cross-user');
                if (operation.status === 'completed') {
                    // Prepared downloads are deliberately polled; only upload/delete operations broadcast completion.
                    if (operation.operation === 'download') return {...result, ...operation};
                    // The worker also consumes the real queued Reverb broadcasts.
                    for (let i=0; i<50; i++) {
                        if (events.some(event => event.role === activeRole && event.operation_id === result.operation_id && event.status === 'completed')) {
                            return {...result, ...operation};
                        }
                        await wait(200);
                    }
                    throw new Error('Missing Reverb completion for '+activeRole+' operation '+result.operation_id+'; observed '+JSON.stringify(events.map(({role,event,operation_id,status}) => ({role,event,operation_id,status})))+'; socket='+socket?.readyState);
                }
                if (['failed','cancelled','needs_review'].includes(operation.status)) throw new Error('Operation '+operation.operation+' '+operation.status+': '+operation.error);
                await wait(1000);
            }
            throw new Error('Operation polling expired');
        },
        summary() { return {privateEvents: events.length, completedEvents: events.filter(e => e.status === 'completed').length, ...(config.grantRace ? {proofRaces} : {})}; },
        close() { socket?.close(); },
    };
}

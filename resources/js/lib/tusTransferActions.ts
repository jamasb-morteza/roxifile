import type { TranslationKey } from './localization.js';

export type TusAction = 'retry' | 'cancel' | 'clear';
type ActionRow = { id: string; state: string; telegram_state: string; received: number; acknowledged: number; length: number };

const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

// These are conservative presentation hints, not authorization or capability
// claims. The server checks the current lease, publication and ownership.
export function tusActions(row: ActionRow): TusAction[] {
    if (!uuid.test(row.id)) return [];
    if (row.state === 'cleaned' && row.telegram_state === 'published' &&
        row.received === row.length && row.acknowledged === row.length) return ['clear'];
    if (!['receiving', 'received'].includes(row.state)) return [];
    if (row.telegram_state === 'failed') {
        return row.acknowledged < row.received ? ['retry', 'cancel'] : ['cancel'];
    }
    return ['waiting', 'forwarding', 'retrying', 'parts_ready'].includes(row.telegram_state) ? ['cancel'] : [];
}

export function tusActionError(status: number): TranslationKey {
    if ([401, 403, 419].includes(status)) return 'Transfer access expired or denied';
    if ([404, 410].includes(status)) return 'Transfer no longer available';
    if (status === 409) return 'Transfer state changed or action is unsafe';
    if (status === 429) return 'Too many transfer requests. Try again later.';
    return 'Transfer action failed. Refresh before trying again.';
}

export async function requestTusAction(id: string, action: TusAction, cookie: string, signal: AbortSignal): Promise<void> {
    if (!uuid.test(id)) throw new Error('Invalid transfer identifier');
    const token = decodeURIComponent(cookie.split(';').map(value => value.trim()).find(value => value.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) ?? '');
    const response = await fetch('/files/tus/' + id + (action === 'retry' ? '/retry' : ''), {
        method: action === 'retry' ? 'POST' : 'DELETE',
        credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal,
        headers: { Accept: 'application/json', 'Tus-Resumable': '1.0.0', 'X-XSRF-TOKEN': token },
    });
    if (response.status !== 204) throw new TusActionError(response.status);
}

export class TusActionError extends Error {
    readonly status: number;
    constructor(status: number) {
        super('Transfer action rejected');
        this.status = status;
    }
}

import type { TranslationKey } from './localization.js';

export type TusAction = 'retry' | 'cancel' | 'clear';
type ActionRow = { id: string; state: string; telegram_state: string; received: number; acknowledged: number; length: number; actions?: Partial<Record<TusAction, boolean>> };

const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

// These are conservative presentation hints, not authorization or capability
// claims. The server checks the current lease, publication and ownership.
export function tusActions(row: ActionRow): TusAction[] {
    if (!uuid.test(row.id)) return [];
    if (row.actions) return (['retry','cancel','clear'] as const).filter(action => row.actions?.[action] === true);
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
    if (status === 423) return 'Transfer is active in another browser tab';
    if (status === 409) return 'Transfer state changed or action is unsafe';
    if (status === 429) return 'Too many transfer requests. Try again later.';
    return 'Transfer action failed. Refresh before trying again.';
}

export type TusActionOutcome = 'cancelled' | 'cleared' | null;
export async function requestTusAction(id: string, action: TusAction, cookie: string, signal: AbortSignal, scope?: string): Promise<TusActionOutcome> {
    if (!uuid.test(id)) throw new Error('Invalid transfer identifier');
    const token = decodeURIComponent(cookie.split(';').map(value => value.trim()).find(value => value.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) ?? '');
    const response = await fetch('/files/tus/' + id + (action === 'retry' ? '/retry' : ''), {
        method: action === 'retry' ? 'POST' : 'DELETE',
        credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal,
        headers: { Accept: 'application/json', 'Tus-Resumable': '1.0.0', 'X-XSRF-TOKEN': token, ...(scope ? {'X-Roxifile-Offline-Scope':scope} : {}), ...(action !== 'retry' ? {'Roxi-Transfer-Action':action} : {}) },
    });
    if (response.status !== 204) throw new TusActionError(response.status);
    const outcome = response.headers.get('Roxi-Transfer-Outcome');
    return action === 'cancel' && outcome === 'cancelled' ? 'cancelled'
        : action === 'clear' && outcome === 'cleared' ? 'cleared' : null;
}

export class TusActionError extends Error {
    readonly status: number;
    constructor(status: number) {
        super('Transfer action rejected');
        this.status = status;
    }
}

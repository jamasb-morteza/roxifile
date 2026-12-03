import type { TranslationKey } from './localization.js';
type NoticeRow = { id: string; state: string; telegram_state: string; received: number; acknowledged: number; length: number; generation: number; publication_confirmed?: boolean };
export type TusNotice = 'completed' | 'failed' | 'review' | 'retrying';
export type TusNoticeEvent = { id: string; generation: number; type: TusNotice };
export const tusNoticeLabels: Record<TusNotice,TranslationKey> = {
    completed: 'Telegram transfer completed',
    failed: 'Telegram transfer failed',
    review: 'Telegram transfer requires review',
    retrying: 'Telegram transfer retry scheduled',
};
function notice(row: NoticeRow): TusNotice | null {
    if (row.state === 'retiring' || row.state === 'cancelled') return null;
    if (row.publication_confirmed !== false && row.telegram_state === 'published' && row.received === row.length && row.acknowledged === row.length) return 'completed';
    if (row.telegram_state === 'failed') return 'failed';
    if (row.telegram_state === 'needs_review') return 'review';
    if (row.telegram_state === 'retrying') return 'retrying';
    return null;
}
export function createTusNotifications() {
    // Baseline first snapshot (no toast flood on reload). Preserve seen IDs
    // through transient polling errors/truncated snapshots; bounded memory.
    const previous = new Map<string,string>();
    let initialized = false;
    return {
        update(rows: NoticeRow[]): TusNoticeEvent[] {
            const result: TusNoticeEvent[] = [];
            for (const row of rows) {
                const state = row.generation + ':' + row.state + ':' + row.telegram_state;
                const old = previous.get(row.id);
                if (old === state) continue;
                previous.delete(row.id); previous.set(row.id,state);
                const event = notice(row);
                // received->cleaned published is the same terminal event.
                const sameEvent = old?.endsWith(':' + row.telegram_state) && old.startsWith(row.generation + ':');
                if (initialized && event && !sameEvent) result.push({id:row.id,generation:row.generation,type:event});
            }
            initialized = true;
            while(previous.size > 500) previous.delete(previous.keys().next().value!);
            return result;
        },
    };
}

// Deduplicate across mounted tabs and reloads for each receipt/generation/type.
// No filenames, keys or destination information in the local ledger.
export async function claimTusNotice(scope: string, event: TusNoticeEvent, check: () => boolean): Promise<boolean> {
    if (!/^[0-9a-f]{64}$/.test(scope) || !navigator.locks || !check()) return false;
    const key = 'roxifile.tus.notices.' + scope;
    return navigator.locks.request(key, async () => {
        if (!check()) return false;
        const now = Date.now();
        const identity = event.id + ':' + event.generation + ':' + event.type;
        try {
            const raw = JSON.parse(localStorage.getItem(key) ?? '[]');
            const records: {key:string;at:number}[] = Array.isArray(raw)
                ? raw.filter(row => row && typeof row.key === 'string' && Number.isSafeInteger(row.at) && row.at <= now && row.at > now - 86400000)
                : [];
            if (records.some(row => row.key === identity)) return false;
            localStorage.setItem(key,JSON.stringify([{key:identity,at:now},...records].slice(0,500)));
            return true;
        } catch { return false; }
    });
}

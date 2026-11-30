import { offlineScopeHeaders, isRetainedLogout, browserLogoutEpoch } from './browserStorageAccount.ts';

export type PendingPlayback = { fileId: number; eventId: string; listenedMs?: number };

function storageKey(account: number): string {
    return `roxifile.media-playback.${account}`;
}

export function queueMediaPlayback(
    storage: Pick<Storage, 'getItem' | 'setItem'>,
    account: number,
    playback: PendingPlayback,
): void {
    const pending = readPending(storage, account);
    const index = pending.findIndex(item => item.eventId === playback.eventId);
    if (index >= 0) {
        const previous = pending[index];
        if (previous.fileId !== playback.fileId || (previous.listenedMs ?? 0) >= (playback.listenedMs ?? 0)) return;
        pending[index] = playback;
    } else pending.push(playback);
    storage.setItem(storageKey(account), JSON.stringify(pending));
}

export function pendingMediaPlayback(
    storage: Pick<Storage, 'getItem'>,
    account: number,
): PendingPlayback[] {
    return readPending(storage, account);
}

function readPending(
    storage: Pick<Storage, 'getItem'>,
    account: number,
): PendingPlayback[] {
    try {
        const pending = JSON.parse(
            storage.getItem(storageKey(account)) ?? '[]',
        );
        return Array.isArray(pending)
            ? pending.filter(
                  (item): item is PendingPlayback =>
                      Number.isSafeInteger(item?.fileId) &&
                      typeof item?.eventId === 'string' && (item.listenedMs === undefined || (Number.isSafeInteger(item.listenedMs) && item.listenedMs >= 0)),
              )
            : [];
    } catch {
        return [];
    }
}

export async function syncMediaPlayback(
    storage: Pick<Storage, 'getItem' | 'setItem'>,
    account: number,
    endpoint: (fileId: number) => string,
): Promise<number[]> {
    if (
        Number(storage.getItem('roxifile.browser-account')) !== account ||
        typeof document === 'undefined'
    )
        return [];
    if (isRetainedLogout(account)) return [];
    const epoch=browserLogoutEpoch(account);
    const headers=offlineScopeHeaders(account);
    const token = decodeURIComponent(
        document.cookie
            .split('; ')
            .find((row) => row.startsWith('XSRF-TOKEN='))
            ?.slice('XSRF-TOKEN='.length) ?? '',
    );
    const synced: number[] = [];
    for (const item of readPending(storage, account)) {
        if (Number(storage.getItem('roxifile.browser-account')) !== account || browserLogoutEpoch(account)!==epoch || isRetainedLogout(account))
            break;
        try {
            const response = await fetch(endpoint(item.fileId), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': token,
                    ...headers,
                },
                body: JSON.stringify({ event_id: item.eventId, ...(item.listenedMs === undefined ? {} : { listened_ms: item.listenedMs }) }),
                keepalive: true,
            });
            if (!response.ok) continue;
            if (browserLogoutEpoch(account)!==epoch || isRetainedLogout(account) || Number(storage.getItem('roxifile.browser-account'))!==account) break;
            const remaining = readPending(storage, account).filter(
                (pending) => pending.eventId !== item.eventId || (pending.listenedMs ?? 0) > (item.listenedMs ?? 0),
            );
            storage.setItem(storageKey(account), JSON.stringify(remaining));
            synced.push(item.fileId);
        } catch {
            break;
        }
    }
    return synced;
}

export type PlaybackSample = { position: number; clock: number; rate: number; playing: boolean; seeking: boolean };

export function listenedMilliseconds(previous: PlaybackSample | null, next: PlaybackSample): number {
    if (!previous || !previous.playing || previous.seeking || next.seeking || previous.rate <= 0) return 0;
    const elapsed = (next.clock - previous.clock) / 1000;
    const advanced = next.position - previous.position;
    if (!Number.isFinite(elapsed) || !Number.isFinite(advanced) || elapsed <= 0 || advanced <= 0) return 0;
    // A seek must never be counted as listening. Small timing variations are normal.
    if (advanced > elapsed * previous.rate + 0.5) return 0;
    return Math.min(elapsed, advanced / previous.rate) * 1000;
}

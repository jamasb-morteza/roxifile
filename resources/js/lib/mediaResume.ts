import type { RepeatMode } from './mediaQueue';

export type MediaResume = {
    version: 1;
    epoch: string | null;
    playlistId: number | null;
    queue: number[];
    unshuffled: number[];
    trackId: number;
    position: number;
    shuffle: boolean;
    repeat: RepeatMode;
};

export function mediaResumeKey(account: number): string {
    return `roxifile.media-resume.${account}`;
}

function validId(value: unknown): value is number {
    return typeof value === 'number' && Number.isSafeInteger(value) && value !== 0;
}

function ids(value: unknown): number[] {
    return Array.isArray(value) ? [...new Set(value.filter(validId))] : [];
}

export function readMediaResume(storage: Pick<Storage, 'getItem'>, account: number, epoch: string | null): MediaResume | null {
    try {
        const saved = JSON.parse(storage.getItem(mediaResumeKey(account)) ?? 'null');
        if (!saved || saved.version !== 1 || saved.epoch !== epoch || !validId(saved.trackId)) return null;
        const queue = ids(saved.queue);
        if (!queue.includes(saved.trackId)) return null;
        const queueIds = new Set(queue);
        const order = ids(saved.unshuffled).filter(id => queueIds.has(id));
        const orderedIds = new Set(order);
        return {
            version: 1, epoch,
            playlistId: validId(saved.playlistId) && saved.playlistId > 0 ? saved.playlistId : null,
            queue, unshuffled: [...order, ...queue.filter(id => !orderedIds.has(id))],
            trackId: saved.trackId,
            position: typeof saved.position === 'number' && Number.isFinite(saved.position) ? Math.max(0, saved.position) : 0,
            shuffle: saved.shuffle === true,
            repeat: saved.repeat === 'track' || saved.repeat === 'playlist' ? saved.repeat : 'off',
        };
    } catch {
        return null;
    }
}

export function writeMediaResume(storage: Pick<Storage, 'setItem'>, account: number, state: MediaResume): void {
    try { storage.setItem(mediaResumeKey(account), JSON.stringify(state)); } catch {
        // Playback still works if storage is blocked or full.
    }
}

export function resumeQueue<T extends { id: number }>(state: MediaResume, tracks: T[]) {
    const catalog = new Map(tracks.map(track => [track.id, track]));
    const queue = state.queue.filter(id => catalog.has(id));
    return {
        track: catalog.get(state.trackId),
        queue,
        unshuffled: state.unshuffled.filter(id => catalog.has(id)),
        tracks: queue.flatMap(id => catalog.get(id) ?? []),
    };
}

export function resumePosition(position: number, duration: number): number {
    return Number.isFinite(duration) && duration > 0
        ? Math.min(Math.max(0, position), Math.max(0, duration - 0.25))
        : Math.max(0, position);
}

export function resumeTimeLabel(position: number): string {
    const seconds = Math.floor(position);
    const minutes = Math.floor(seconds / 60);
    return `${minutes}:${String(seconds % 60).padStart(2, '0')}`;
}

export type MusicConnection = { id: number; name: string; shared: boolean };
export type MusicChat = { id: string; name: string; type: 'private' | 'group' | 'supergroup' | 'channel' };
export type ChatTrack = { id: number; name: string; mime_type: string; size: number; published_at?: number | null; details: { title?: string | null; artist?: string | null; duration?: number | null } | null };

// Negative IDs reserve a separate namespace in the existing playback queue.
export function chatPlaybackId(id: number): number { return -id; }
export function chatStreamUrl(id: number): string { return '/media/chat-tracks/' + Math.abs(id) + '/stream'; }

export async function musicRequest<T>(url: string, data?: object, signal?: AbortSignal): Promise<T> {
    const token = decodeURIComponent(document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
    const response = await fetch(url, {
        method: data === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(data === undefined ? {} : { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token }) },
        body: data === undefined ? undefined : JSON.stringify(data),
        signal,
    });
    if (!response.ok) {
        const error = await response.json().catch(() => ({}));
        throw new Error(response.status === 404 ? 'This chat or connection is no longer available.' : response.status === 429 ? 'Too many requests. Please try again shortly.' : error.message || 'Telegram request failed.');
    }
    return response.json();
}

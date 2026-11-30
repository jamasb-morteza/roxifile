import { offlineScopeHeaders, requireOfflineWrite } from './browserStorageAccount.ts';
import type { OfflineStorageDriverId } from './offlineStorage';
import type { BrowserSnapshot, MediaTag } from './browserDownloads';
export type MusicConnection = { id: number; name: string; shared: boolean };
export type MusicChat = { id: string; name: string; type: 'private' | 'group' | 'supergroup' | 'channel' };
export type ChatTrack = { play_count?: number; favorite?: boolean; rating?: number | null; tags?: MediaTag[]; id: number; name: string; mime_type: string; size: number; published_at?: number | null; details: { title?: string | null; artist?: string | null; duration?: number | null } | null };

export type ChatQueueTrack = [id: number, filename: string, mime: string, title: string | null];
export type ChatTrackPage = { tracks: ChatTrack[]; count: number; total: number; page: number; per_page: number; last_page: number; complete: boolean };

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

export function playlistPlaybackIds(playlist: { file_ids: number[]; chat_track_ids?: number[] }): number[] {
    return [...playlist.file_ids, ...(playlist.chat_track_ids ?? []).map(chatPlaybackId)];
}

export function chatBrowserSnapshot(track: ChatTrack): BrowserSnapshot {
    return { id: chatPlaybackId(track.id), media_source: 'telegram-chat', name: track.name, storage_name: track.name,
        mime_type: track.mime_type, size: track.size, directory_path: '', description: null, tags: track.tags ?? [], connection_id: null,
        encryption_mode: 'none', encryption_header: null, metadata_protected: false, protected_metadata: null, vault_envelope: null };
}

export async function saveChatMusicOffline(account: number, track: ChatTrack, signal: AbortSignal, progress: (bytes: number, total: number) => void, expectedDriver?: OfflineStorageDriverId, pinOnly = false) {
    const { installOfflineShell, saveBrowserCopy, selectedDownloadDriver, browserAccount, browserLogoutEpoch } = await import('./browserDownloads');
    requireOfflineWrite(account);
    const epoch = browserLogoutEpoch(account);
    const driver = await selectedDownloadDriver(account);
    if (expectedDriver && driver !== expectedDriver) throw new Error('Offline storage preference changed. Retry the download.');
    await installOfflineShell();
    const response = await fetch(chatStreamUrl(track.id), { credentials: 'same-origin', headers: offlineScopeHeaders(account), cache: 'no-store', signal });
    if (response.status !== 200 || !response.headers.get('Content-Type')?.startsWith('audio/')) {
        await response.body?.cancel();
        throw new Error('Telegram music could not be downloaded. Try again online.');
    }
    try {
        signal.throwIfAborted();
        if (browserAccount() !== account || browserLogoutEpoch(account) !== epoch)
            throw new Error('The active account changed. Reopen Browser downloads.');
        return await saveBrowserCopy(account, chatBrowserSnapshot(track), response, signal, bytes => progress(bytes, track.size), driver, pinOnly);
    } finally {
        await response.body?.cancel().catch(() => {});
    }
}

export async function changeChatPlaylistMembership(playlist: number, track: number, remove = false): Promise<void> {
    const token = decodeURIComponent(document.cookie.split('; ').find(part => part.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
    const response = await fetch('/media/playlists/' + playlist + '/chat-tracks/' + track, {
        method: remove ? 'DELETE' : 'POST', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    });
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || 'Playlist could not be updated.');
}

import assert from 'node:assert/strict';
import test from 'node:test';
import { chatPlaybackId, chatStreamUrl, chatBrowserSnapshot, playlistPlaybackIds } from '../../resources/js/lib/chatMusic.ts';
import { playbackQueue, nextTrack } from '../../resources/js/lib/mediaQueue.ts';

test('Telegram tracks use distinct playback IDs and the independent stream route', () => {
    assert.notEqual(chatPlaybackId(42), 42);
    assert.equal(chatStreamUrl(chatPlaybackId(42)), '/media/chat-tracks/42/stream');
    const ids = [42, chatPlaybackId(42), chatPlaybackId(43)];
    assert.deepEqual(playbackQueue(ids, -42, false), ids);
    assert.equal(nextTrack(ids, -42, 'off'), -43);
});

test('chat snapshots are distinct from file manager copies and cached playlist IDs remain playable', async () => {
    const { sanitizeBrowserSnapshot, fileBrowserCopies } = await import('../../resources/js/lib/browserDownloads.ts');
    const snapshot = chatBrowserSnapshot({id: 42, name: 'Song.mp3', mime_type: 'audio/mpeg', size: 10, details: null});
    assert.equal(sanitizeBrowserSnapshot(snapshot).id, -42);
    assert.equal(sanitizeBrowserSnapshot(snapshot).media_source, 'telegram-chat');
    assert.throws(() => sanitizeBrowserSnapshot({...snapshot, media_source: undefined}));
    assert.throws(() => sanitizeBrowserSnapshot({...snapshot, id: 42}));
    assert.deepEqual(fileBrowserCopies([snapshot, {...snapshot, id: 42}]).map(copy => copy.id), [42]);
    assert.deepEqual(playlistPlaybackIds({file_ids: [42], chat_track_ids: [42, 43]}), [42, -42, -43]);
});

test('chat music offline snapshots retain canonical track tags', async () => {
    const { sanitizeBrowserSnapshot } = await import('../../resources/js/lib/browserDownloads.ts');
    const tags = [{ id: 7, name: 'Focus', color: '#123456' }];
    const snapshot = chatBrowserSnapshot({ id: 42, name: 'Song.mp3', mime_type: 'audio/mpeg', size: 10, details: null, tags });
    assert.equal(sanitizeBrowserSnapshot(snapshot).tags[0].id, 7);
    assert.equal(sanitizeBrowserSnapshot(snapshot).tags[0].name, 'Focus');
});
